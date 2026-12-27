<?php

namespace App\Support\Fiscal;

use App\Models\Empresa;
use App\Models\PdvVendaNfce;
use App\Support\Erp\Nfce\NfceSubstituicaoPendente;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Throwable;
use Unitec\FiscalEngine\Exception\FiscalEngineException;

/**
 * Transmissão automática das NFC-e em contingência (agendador do servidor), com o mesmo XML
 * assinado, chave e número do DANFE impresso.
 *
 * - Só contingência válida (XML tpEmis 9 consistente com chave/QR), fora de substituição antiga.
 * - Falha de comunicação pausa a rotina inteira (2, 4, 8 até 15 min) até a SEFAZ responder.
 * - Rejeição da SEFAZ interrompe a nota: fica na aba Contingência para o operador (F5).
 * - Outras falhas: nova tentativa em 15, 30, 60 e 120 min; depois disso, só pelo F5.
 *
 * Nunca cancela, inutiliza, substitui nem renumera, e não grava nada na nota além do resultado
 * da própria transmissão. O estado das tentativas fica no cache do banco (servidor e estações).
 */
final class NfceContingenciaTransmissaoAutomatica
{
    public const CHAVE_ESTADO = 'erp:nfce:contingencia-auto:estado';

    private const CHAVE_EXECUCAO = 'erp:nfce:contingencia-auto:execucao';

    private const MAX_AVALIADAS_POR_EXECUCAO = 50;

    /** Minutos até a próxima tentativa por falha que não é comunicação nem rejeição. */
    private const ESPERA_FALHA_MINUTOS = [15, 30, 60, 120];

    private const PAUSA_COMUNICACAO_MAX_MINUTOS = 15;

    /**
     * @param  PdvNfceTransmissaoService|object  $transmissao  precisa de transmitirContingenciaAutomatica()
     */
    public function __construct(
        private readonly object $transmissao = new PdvNfceTransmissaoService(),
    ) {}

    /**
     * Consulta leve para o agendador: sem contingência elegível agora (ou em pausa), nada é iniciado.
     */
    public static function haPendencias(): bool
    {
        try {
            $estado = self::estado();

            if (($estado['pausa_ate'] ?? 0) > time()) {
                return false;
            }

            $ignorar = array_keys(array_filter(
                $estado['notas'] ?? [],
                static fn (array $nota): bool => ! empty($nota['parado']) || ($nota['proxima'] ?? 0) > time(),
            ));

            return self::queryContingencias()
                ->when($ignorar !== [], fn ($q) => $q->whereNotIn('id', $ignorar))
                ->exists();
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array{transmitidas: int, interrompidas: int, adiadas: int, ignoradas: int, pausa: bool, mensagens: list<string>}
     */
    public function executar(int $limite = 3): array
    {
        $resumo = ['transmitidas' => 0, 'interrompidas' => 0, 'adiadas' => 0, 'ignoradas' => 0, 'pausa' => false, 'mensagens' => []];
        $execucao = Cache::lock(self::CHAVE_EXECUCAO, 900);

        if (! $execucao->get()) {
            $resumo['mensagens'][] = 'Outra execução em andamento.';

            return $resumo;
        }

        try {
            $estado = self::estado();
            $agora = time();

            if (($estado['pausa_ate'] ?? 0) > $agora) {
                $resumo['pausa'] = true;

                return $resumo;
            }

            $ids = self::queryContingencias()->orderBy('id')->pluck('id')->map(fn ($id): int => (int) $id)->all();
            $estado['notas'] = array_intersect_key($estado['notas'] ?? [], array_flip($ids));
            $avaliadas = 0;

            foreach ($ids as $id) {
                $nota = $estado['notas'][$id] ?? [];

                if (! empty($nota['parado']) || ($nota['proxima'] ?? 0) > $agora) {
                    continue;
                }

                if ($resumo['transmitidas'] + $resumo['interrompidas'] + $resumo['adiadas'] >= max(1, $limite)
                    || ++$avaliadas > self::MAX_AVALIADAS_POR_EXECUCAO) {
                    break;
                }

                $nfce = PdvVendaNfce::query()->find($id);

                if ($nfce === null || $nfce->simulada || $nfce->status !== PdvVendaNfce::STATUS_CONTINGENCIA) {
                    continue;
                }

                if (($inelegivel = self::motivoInelegivel($nfce)) !== null) {
                    $estado['notas'][$id] = ['parado' => true, 'motivo' => $inelegivel, 'em' => $agora];
                    $resumo['ignoradas']++;
                    $resumo['mensagens'][] = 'NFC-e '.$nfce->numero.' (#'.$id.') fora da transmissão automática: '.$inelegivel;

                    continue;
                }

                $resultado = $this->transmitirUma($nfce, $nota, $agora);

                if ($resultado['pausa']) {
                    $falhas = (int) ($estado['pausa_falhas'] ?? 0) + 1;
                    $estado['pausa_falhas'] = $falhas;
                    $estado['pausa_ate'] = $agora + 60 * min(self::PAUSA_COMUNICACAO_MAX_MINUTOS, 2 ** $falhas);
                    $estado['pausa_motivo'] = $resultado['mensagem'];
                    $resumo['pausa'] = true;
                    $resumo['mensagens'][] = 'SEFAZ sem comunicação: '.$resultado['mensagem'].'. Nova tentativa às '.date('H:i', $estado['pausa_ate']).'.';

                    break;
                }

                if ($resultado['nota'] === null) {
                    unset($estado['notas'][$id]);
                } else {
                    $estado['notas'][$id] = $resultado['nota'];
                }

                $estado['pausa_falhas'] = 0;
                $resumo[$resultado['tipo']]++;
                $resumo['mensagens'][] = 'NFC-e '.$nfce->numero.' (#'.$id.'): '.$resultado['mensagem'];
            }

            if (! $resumo['pausa']) {
                unset($estado['pausa_ate'], $estado['pausa_motivo']);
            }

            self::salvarEstado($estado);

            return $resumo;
        } finally {
            $execucao->release();
        }
    }

    /**
     * Texto do rodapé da aba Contingência (null = rotina sem registro para a nota).
     */
    public static function situacao(PdvVendaNfce $nfce): ?string
    {
        try {
            $estado = self::estado();
        } catch (Throwable) {
            return null;
        }

        $nota = $estado['notas'][(int) $nfce->id] ?? null;

        if (is_array($nota) && ! empty($nota['parado'])) {
            return 'Transmissão automática interrompida: '.rtrim((string) ($nota['motivo'] ?? ''), '. ').'. Confira e use F5 | Transmitir.';
        }

        if (($estado['pausa_ate'] ?? 0) > time()) {
            return 'Transmissão automática aguardando a SEFAZ voltar a responder (nova tentativa às '
                .date('H:i', (int) $estado['pausa_ate']).'). F5 | Transmitir envia agora.';
        }

        if (is_array($nota) && ($nota['proxima'] ?? 0) > time()) {
            return 'Transmissão automática: nova tentativa às '.date('H:i', (int) $nota['proxima'])
                .' ('.rtrim((string) ($nota['motivo'] ?? ''), '. ').'). F5 | Transmitir envia agora.';
        }

        return null;
    }

    public static function motivoInelegivel(PdvVendaNfce $nfce): ?string
    {
        if ($nfce->pdv_venda_id === null) {
            return 'sem venda vinculada';
        }

        if (($inconsistencia = NfceContingenciaConsistencia::motivo($nfce)) !== null) {
            return 'contingência inconsistente ('.$inconsistencia.')';
        }

        if (NfceSubstituicaoPendente::resultado((int) $nfce->id) !== null) {
            return 'contingência de substituição antiga';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $nota
     * @return array{tipo: string, pausa: bool, nota: array<string, mixed>|null, mensagem: string}
     */
    private function transmitirUma(PdvVendaNfce $nfce, array $nota, int $agora): array
    {
        $empresa = Empresa::query()->find($nfce->empresa_id);

        try {
            if ($empresa === null) {
                throw new FiscalEngineException('empresa da NFC-e não encontrada');
            }

            $transmitida = $this->transmissao->transmitirContingenciaAutomatica($nfce, $empresa);
        } catch (FiscalEngineException $exception) {
            $mensagem = mb_substr(trim($exception->getMessage()), 0, 300, 'UTF-8');

            if (filled($exception->sefazCodigo)) {
                return [
                    'tipo' => 'interrompidas',
                    'pausa' => false,
                    'nota' => ['parado' => true, 'motivo' => 'SEFAZ cStat '.$exception->sefazCodigo.' — '.$mensagem, 'em' => $agora],
                    'mensagem' => 'rejeitada (cStat '.$exception->sefazCodigo.'), segue em contingência para o F5: '.$mensagem,
                ];
            }

            if (NfceFiscalComunicacao::isIndisponivel($exception)) {
                return ['tipo' => 'adiadas', 'pausa' => true, 'nota' => $nota ?: null, 'mensagem' => $mensagem];
            }

            return $this->adiar($nota, $mensagem, $agora);
        } catch (Throwable $exception) {
            return $this->adiar($nota, mb_substr(trim($exception->getMessage()), 0, 300, 'UTF-8'), $agora);
        }

        if ($transmitida === null) {
            return ['tipo' => 'ignoradas', 'pausa' => false, 'nota' => $nota ?: null, 'mensagem' => 'em uso por outro processo (F5); fica para a próxima execução'];
        }

        if ($transmitida->status === PdvVendaNfce::STATUS_CONTINGENCIA) {
            return $this->adiar($nota, 'SEFAZ não confirmou a autorização', $agora);
        }

        return ['tipo' => 'transmitidas', 'pausa' => false, 'nota' => null, 'mensagem' => 'transmitida ('.$transmitida->status.', mesma chave '.$transmitida->chave.')'];
    }

    /**
     * @param  array<string, mixed>  $nota
     * @return array{tipo: string, pausa: bool, nota: array<string, mixed>, mensagem: string}
     */
    private function adiar(array $nota, string $mensagem, int $agora): array
    {
        $tentativas = (int) ($nota['tentativas'] ?? 0) + 1;

        if ($tentativas > count(self::ESPERA_FALHA_MINUTOS)) {
            return [
                'tipo' => 'interrompidas',
                'pausa' => false,
                'nota' => ['parado' => true, 'tentativas' => $tentativas, 'motivo' => $mensagem, 'em' => $agora],
                'mensagem' => 'tentativas automáticas esgotadas, segue em contingência para o F5: '.$mensagem,
            ];
        }

        $proxima = $agora + 60 * self::ESPERA_FALHA_MINUTOS[$tentativas - 1];

        return [
            'tipo' => 'adiadas',
            'pausa' => false,
            'nota' => ['tentativas' => $tentativas, 'proxima' => $proxima, 'motivo' => $mensagem, 'em' => $agora],
            'mensagem' => 'falhou ('.$mensagem.'); nova tentativa às '.date('H:i', $proxima),
        ];
    }

    private static function queryContingencias()
    {
        return PdvVendaNfce::query()
            ->where('status', PdvVendaNfce::STATUS_CONTINGENCIA)
            ->where(fn ($q) => $q->where('simulada', false)->orWhereNull('simulada'));
    }

    /**
     * @return array{pausa_ate?: int, pausa_falhas?: int, pausa_motivo?: string, notas?: array<int, array<string, mixed>>}
     */
    private static function estado(): array
    {
        $estado = self::cache()->get(self::CHAVE_ESTADO);

        return is_array($estado) ? $estado : [];
    }

    /** @param  array<string, mixed>  $estado */
    private static function salvarEstado(array $estado): void
    {
        self::cache()->forever(self::CHAVE_ESTADO, $estado);
    }

    /** Cache do banco: o agendador roda no servidor e o rodapé pode estar numa estação. */
    private static function cache(): Repository
    {
        return Cache::store('database');
    }
}
