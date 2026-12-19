<?php

namespace App\Support\Fiscal;

use App\Models\Empresa;
use App\Models\PdvVendaNfce;
use App\Models\VendasParametro;
use App\Support\ContadorCloud\ContadorCloudPortalHookService;
use App\Support\Erp\Audit\ErpOperacaoLogService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;
use Unitec\FiscalEngine\Dto\CancelarNfceRequest;
use Unitec\FiscalEngine\Dto\CancelarNfceResponse;
use Unitec\FiscalEngine\Dto\ConsultarNfceResponse;
use Unitec\FiscalEngine\Dto\InutilizarNfceResponse;
use Unitec\FiscalEngine\Exception\FiscalEngineException;
use Unitec\FiscalEngine\FiscalEngine;

/**
 * Regularização (agendador, fora do caixa) da NFC-e original que ficou sem resposta no fechamento
 * do PDV e foi substituída por contingência com outro número. A venda tem um único registro
 * fiscal (a substituta); esta fila guarda só a original até ela ser resolvida na SEFAZ:
 * autorizada = cancelamento por substituição (110112) depois da substituta autorizada;
 * não recebida = número inutilizado. Estoque, financeiro, caixa e pagamentos não são tocados.
 */
class NfceSubstituicaoService
{
    public const TABELA = 'nfce_substituicoes';

    public const PENDENTE = 'pendente';

    public const CANCELADA = 'cancelada';

    public const INUTILIZADA = 'inutilizada';

    public const ENCERRADA = 'encerrada';

    /** "Não consta" logo após o envio pode ser a SEFAZ ainda processando: só inutiliza depois disso. */
    private const MINUTOS_ANTES_DE_INUTILIZAR = 10;

    private const LIMITE_POR_EXECUCAO = 10;

    private const ORCAMENTO_SEGUNDOS = 45;

    private const ESPERA_MAXIMA_MINUTOS = 30;

    private const JUSTIFICATIVA_SUBSTITUICAO = 'NFC-e substituida por contingencia emitida sem resposta da SEFAZ';

    private const JUSTIFICATIVA_VENDA_CANCELADA = 'Venda cancelada; NFC-e enviada sem resposta da SEFAZ e substituida';

    private const JUSTIFICATIVA_INUTILIZACAO = 'NFC-e nao recebida pela SEFAZ, substituida por contingencia com outro numero';

    public function __construct(
        private readonly PdvNfceEmissionService $emissionService = new PdvNfceEmissionService(),
        private readonly PdvNfceTransmissaoService $transmissaoService = new PdvNfceTransmissaoService(),
        private readonly PdvNfceInutilizacaoService $inutilizacaoService = new PdvNfceInutilizacaoService(),
        private readonly FiscalEngine $engine = new FiscalEngine(),
    ) {}

    /**
     * @param  array{chave: string, serie: int, numero: int, ambiente: int, xml: string}  $original
     */
    public static function registrar(PdvVendaNfce $substituta, array $original): void
    {
        try {
            DB::table(self::TABELA)->insertOrIgnore([
                'empresa_id' => (int) $substituta->empresa_id,
                'pdv_venda_nfce_id' => (int) $substituta->id,
                'pdv_venda_id' => $substituta->pdv_venda_id,
                'chave_original' => $original['chave'],
                'serie' => $original['serie'],
                'numero' => $original['numero'],
                'ambiente' => $original['ambiente'],
                'xml_original' => $original['xml'],
                'situacao' => self::PENDENTE,
                'chave_substituta' => (string) $substituta->chave,
                'proxima_tentativa_em' => now()->addMinute(),
                'ultimo_retorno' => 'Original enviada sem resposta; substituída pela contingência nº '.$substituta->numero.'.',
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (Throwable $e) {
            // Original continua no histórico de tentativas (nfce_tentativas); o caixa não é bloqueado.
            report($e);
            Log::error('NFC-e: falha ao registrar a original substituída por contingência.', [
                'pdv_venda_nfce_id' => $substituta->id,
                'chave_original' => $original['chave'],
                'erro' => $e->getMessage(),
            ]);
        }
    }

    public static function temPendente(): bool
    {
        try {
            return Schema::hasTable(self::TABELA) && self::pendentesVencidas()->exists();
        } catch (Throwable) {
            return false;
        }
    }

    public function processarPendentes(): int
    {
        $lock = Cache::lock('erp:fiscal:nfce-substituicoes', 600);

        if (! $lock->get()) {
            return 0;
        }

        try {
            $inicio = microtime(true);
            $processadas = 0;

            foreach (self::pendentesVencidas()->orderBy('proxima_tentativa_em')->orderBy('id')->limit(self::LIMITE_POR_EXECUCAO)->get() as $linha) {
                if (microtime(true) - $inicio > self::ORCAMENTO_SEGUNDOS) {
                    break;
                }

                $this->processar($linha);
                $processadas++;
            }

            return $processadas;
        } finally {
            $lock->release();
        }
    }

    public function processar(object $linha): string
    {
        try {
            $resultado = $this->avancar($linha);
        } catch (Throwable $e) {
            $resultado = ['situacao' => self::PENDENTE, 'retorno' => trim($e->getMessage())];
        }

        $this->gravar($linha, $resultado);

        return $resultado['situacao'];
    }

    /**
     * @return array<string, mixed>
     */
    private function avancar(object $linha): array
    {
        $substituta = PdvVendaNfce::query()->find((int) $linha->pdv_venda_nfce_id);
        $empresa = Empresa::query()->find((int) $linha->empresa_id);

        if ($substituta === null || $empresa === null) {
            return $this->pendente('NFC-e substituta ou empresa não encontrada.');
        }

        if ($substituta->status === PdvVendaNfce::STATUS_CONTINGENCIA) {
            $substituta = $this->transmitirSubstituta($substituta, $empresa);
        }

        $status = (string) $substituta->status;

        if (! in_array($status, [PdvVendaNfce::STATUS_AUTORIZADA, PdvVendaNfce::STATUS_CANCELADA], true)) {
            return $this->pendente('Aguardando autorização da NFC-e substituta nº '.$substituta->numero.' ('.$status.').');
        }

        $parametros = $this->parametros($empresa);
        $consulta = $this->consultarOriginal((string) $linha->chave_original, $empresa, $parametros);

        if ($consulta === null) {
            return $this->pendente('Consulta da NFC-e original sem resposta da SEFAZ.');
        }

        if ($consulta->cancelada) {
            return ['situacao' => self::CANCELADA, 'retorno' => 'Original já consta cancelada na SEFAZ.'];
        }

        if ($consulta->denegada) {
            return ['situacao' => self::ENCERRADA, 'retorno' => 'Original com uso denegado: número consumido sem valor fiscal.'];
        }

        if ($consulta->autorizada) {
            return $this->cancelarOriginal($linha, $substituta, $empresa, $parametros, $consulta);
        }

        if ($consulta->statusCodigo !== PdvNfceConsultaService::CSTAT_NAO_CONSTA) {
            return $this->pendente('Consulta da original inconclusiva (cStat '.$consulta->statusCodigo.' '.$consulta->statusMotivo.').');
        }

        if (now()->subMinutes(self::MINUTOS_ANTES_DE_INUTILIZAR)->lt($linha->created_at)) {
            return $this->pendente('Original ainda não consta na SEFAZ; aguardando antes de inutilizar o número.');
        }

        return $this->inutilizarOriginal($linha, $empresa);
    }

    /**
     * Substituta autorizada: 110112 referenciando a chave impressa. Venda cancelada (substituta
     * cancelada): cancelamento comum, pois não há documento válido que substitua a original.
     *
     * @return array<string, mixed>
     */
    private function cancelarOriginal(
        object $linha,
        PdvVendaNfce $substituta,
        Empresa $empresa,
        VendasParametro $parametros,
        ConsultarNfceResponse $consulta,
    ): array {
        $porSubstituicao = $substituta->status === PdvVendaNfce::STATUS_AUTORIZADA;
        $protocolo = $consulta->protocolo !== '' ? $consulta->protocolo : $this->protocoloDoXml($consulta->xml);

        $response = $this->enviarCancelamento(new CancelarNfceRequest(
            certificate: NfceFiscalCertificateResolver::resolve($empresa, $parametros),
            cnpj: (string) $empresa->cnpj,
            chave: (string) $linha->chave_original,
            protocoloAutorizacao: $protocolo,
            justificativa: $porSubstituicao ? self::JUSTIFICATIVA_SUBSTITUICAO : self::JUSTIFICATIVA_VENDA_CANCELADA,
            tpAmb: NfceFiscalCertificateResolver::tpAmb($parametros),
            chaveSubstituta: $porSubstituicao ? (string) $substituta->chave : null,
            verAplic: 'UNITEC '.config('unitec.versao'),
        ));

        try {
            $this->notificarPortal($this->originalCancelada($linha, $substituta, $consulta, $protocolo, $response), $empresa);
        } catch (Throwable $e) {
            report($e);
        }

        return [
            'situacao' => self::CANCELADA,
            'retorno' => ($porSubstituicao
                ? 'Original cancelada por substituição pela NFC-e nº '.$substituta->numero
                : 'Original cancelada (venda cancelada)')
                .' — cStat '.$response->statusCodigo.' '.$response->statusMotivo,
            'chave_substituta' => (string) $substituta->chave,
            'protocolo_original' => $protocolo,
            'protocolo_regularizacao' => $response->protocoloEvento,
            'xml_regularizacao' => $response->xml,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function inutilizarOriginal(object $linha, Empresa $empresa): array
    {
        try {
            $response = $this->enviarInutilizacao($empresa, (int) $linha->serie, (int) $linha->numero, self::JUSTIFICATIVA_INUTILIZACAO);
        } catch (FiscalEngineException $e) {
            if ($e->sefazCodigo === '256') {
                return ['situacao' => self::INUTILIZADA, 'retorno' => 'Número '.$linha->numero.' já estava inutilizado na SEFAZ.'];
            }

            throw $e;
        }

        return [
            'situacao' => self::INUTILIZADA,
            'retorno' => 'Original não recebida pela SEFAZ: número '.$linha->numero.' inutilizado.',
            'protocolo_regularizacao' => $response->protocolo,
            'xml_regularizacao' => $response->xml,
        ];
    }

    /**
     * @param  array<string, mixed>  $resultado
     */
    private function gravar(object $linha, array $resultado): void
    {
        $situacao = (string) $resultado['situacao'];
        $tentativas = (int) $linha->tentativas + 1;
        $final = $situacao !== self::PENDENTE;

        $dados = [
            'situacao' => $situacao,
            'tentativas' => $tentativas,
            'proxima_tentativa_em' => $final ? null : now()->addMinutes(min(self::ESPERA_MAXIMA_MINUTOS, 2 ** min($tentativas, 5))),
            'ultimo_retorno' => mb_substr(trim((string) $resultado['retorno']), 0, 500, 'UTF-8'),
            'regularizada_em' => $final ? now() : null,
            'updated_at' => now(),
        ];

        foreach (['chave_substituta', 'protocolo_original', 'protocolo_regularizacao', 'xml_regularizacao'] as $campo) {
            if (filled($resultado[$campo] ?? null)) {
                $dados[$campo] = $campo === 'xml_regularizacao'
                    ? (string) $resultado[$campo]
                    : mb_substr((string) $resultado[$campo], 0, $campo === 'chave_substituta' ? 44 : 30, 'UTF-8');
            }
        }

        DB::table(self::TABELA)->where('id', $linha->id)->update($dados);

        if (! $final) {
            return;
        }

        try {
            app(ErpOperacaoLogService::class)->registrar(
                operacao: 'NFCE_SUBSTITUICAO_REGULARIZADA',
                resumo: 'NFC-e nº '.$linha->numero.' (original sem resposta): '.$dados['ultimo_retorno'],
                origem: 'nfce',
                documentoTipo: 'pdv_venda_nfce',
                documentoId: (int) $linha->pdv_venda_nfce_id,
                documentoNumero: (string) $linha->numero,
                detalhes: [
                    'chave_original' => $linha->chave_original,
                    'chave_substituta' => $dados['chave_substituta'] ?? $linha->chave_substituta,
                    'situacao' => $situacao,
                    'protocolo_regularizacao' => $dados['protocolo_regularizacao'] ?? null,
                ],
                empresaId: (int) $linha->empresa_id,
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Original como NFC-e cancelada (não gravada): o portal recebe XML autorizado + evento com a
     * chave da original, separada da substituta, então o faturamento conta só a substituta.
     */
    private function originalCancelada(
        object $linha,
        PdvVendaNfce $substituta,
        ConsultarNfceResponse $consulta,
        string $protocolo,
        CancelarNfceResponse $response,
    ): PdvVendaNfce {
        $nfe = NfceXmlProtocolo::nfe((string) $linha->xml_original);
        $protNFe = NfceXmlProtocolo::protNFe($consulta->xml);
        $xml = $nfe !== null && $protNFe !== null && NfceXmlProtocolo::digestConfere($nfe, $protNFe)
            ? NfceXmlProtocolo::montarNfeProc($nfe, $protNFe)
            : (string) $linha->xml_original;

        $original = (new PdvVendaNfce())->forceFill([
            'pdv_venda_id' => $substituta->pdv_venda_id,
            'empresa_id' => $substituta->empresa_id,
            'modelo' => '65',
            'serie' => (string) $linha->serie,
            'numero' => (int) $linha->numero,
            'chave' => (string) $linha->chave_original,
            'ambiente' => (int) $linha->ambiente,
            'tipo_emissao' => '1',
            'simulada' => false,
            'status' => PdvVendaNfce::STATUS_CANCELADA,
            'protocolo' => $protocolo,
            'protocolo_cancelamento' => $response->protocoloEvento !== '' ? $response->protocoloEvento : null,
            'xml' => $xml,
            'xml_cancelamento' => $response->xml,
            'autorizada_em' => $substituta->autorizada_em,
            'cancelada_em' => now(),
        ]);
        $original->setRelation('pdvVenda', $substituta->pdvVenda()->with('person')->first());

        return $original;
    }

    protected function notificarPortal(PdvVendaNfce $originalCancelada, Empresa $empresa): void
    {
        (new ContadorCloudPortalHookService())->onNfceCancelada($originalCancelada, $empresa);
    }

    protected function parametros(Empresa $empresa): VendasParametro
    {
        return VendasParametro::forEmpresa((int) $empresa->id);
    }

    protected function transmitirSubstituta(PdvVendaNfce $substituta, Empresa $empresa): PdvVendaNfce
    {
        return $this->transmissaoService->transmitir($substituta, $empresa);
    }

    protected function consultarOriginal(string $chave, Empresa $empresa, VendasParametro $parametros): ?ConsultarNfceResponse
    {
        return $this->emissionService->consultarSemFalhar($chave, $empresa, $parametros);
    }

    protected function enviarCancelamento(CancelarNfceRequest $request): CancelarNfceResponse
    {
        return $this->engine->cancelarNfce($request);
    }

    protected function enviarInutilizacao(Empresa $empresa, int $serie, int $numero, string $justificativa): InutilizarNfceResponse
    {
        return $this->inutilizacaoService->inutilizar($empresa, $serie, $numero, $numero, $justificativa);
    }

    /**
     * @return array{situacao: string, retorno: string}
     */
    private function pendente(string $retorno): array
    {
        return ['situacao' => self::PENDENTE, 'retorno' => $retorno];
    }

    private function protocoloDoXml(string $xml): string
    {
        return preg_match('/<nProt>(\d+)<\/nProt>/', $xml, $m) === 1 ? $m[1] : '';
    }

    private static function pendentesVencidas(): \Illuminate\Database\Query\Builder
    {
        return DB::table(self::TABELA)
            ->where('situacao', self::PENDENTE)
            ->where(fn ($q) => $q->whereNull('proxima_tentativa_em')->orWhere('proxima_tentativa_em', '<=', now()));
    }
}
