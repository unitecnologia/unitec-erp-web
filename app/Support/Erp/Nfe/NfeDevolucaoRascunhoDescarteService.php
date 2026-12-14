<?php

namespace App\Support\Erp\Nfe;

use App\Models\DevolucaoCompra;
use App\Models\Nfe;
use App\Models\NfeEvento;
use Throwable;

/**
 * NF-e vinculada a uma devolução de compra ao reabrir (F8). Tudo local: não acessa SEFAZ,
 * certificado nem senha.
 *
 * - Rascunho (aberta) comprovadamente nunca transmitido: é descartado localmente e desvinculado.
 *   Itens e totais são zerados e o status vira "descartada" (oculto de listagem/Monitor/F7 pelo
 *   escopo global de Nfe, sem edição nem transmissão). O registro permanece com empresa, série,
 *   número e histórico: o rascunho já consumiu o número fiscal (a sequência avança ao salvar) e
 *   o número é inutilizado depois pela rotina normal (F5 por faixa), que então o marca inutilizado.
 * - NF-e autorizada, em contingência, denegada ou com transmissão pendente/indefinida: bloqueia a
 *   reabertura até a regularização (cancelamento fiscal etc.).
 */
final class NfeDevolucaoRascunhoDescarteService
{
    /** Eventos que um rascunho nunca transmitido pode ter no histórico. */
    private const EVENTOS_DE_RASCUNHO = [
        NfeEvento::TIPO_CRIADA,
        NfeEvento::TIPO_EDITADA,
        NfeEvento::TIPO_IMPRESSAO,
    ];

    /**
     * Texto = motivo que impede a reabertura. Null = pode reabrir (sem NF-e, só cancelada/inutilizada,
     * ou só rascunho comprovadamente nunca transmitido).
     */
    public function motivoBloqueioReabertura(DevolucaoCompra $devolucao, string $acao = 'reabrir'): ?string
    {
        $nfes = Nfe::query()
            ->where('devolucao_compra_id', $devolucao->id)
            ->whereNotIn('status', [Nfe::STATUS_CANCELADA, Nfe::STATUS_INUTILIZADA])
            ->orderBy('id')
            ->get();

        foreach ($nfes as $nfe) {
            $numero = $this->numeroAmigavel($nfe);

            switch ($nfe->status) {
                case Nfe::STATUS_TRANSMITIDA:
                    return "A NF-e nº {$numero} está autorizada. Cancele-a fiscalmente antes de {$acao} a devolução.";
                case Nfe::STATUS_CONTINGENCIA:
                    return "A NF-e nº {$numero} está em contingência. Regularize a transmissão antes de {$acao} a devolução.";
                case Nfe::STATUS_ABERTA:
                    try {
                        $motivo = $this->motivoNaoComprovadaSemTransmissao($nfe);
                    } catch (Throwable $e) {
                        report($e);
                        $motivo = 'não foi possível verificar o histórico da NF-e.';
                    }

                    if ($motivo !== null) {
                        return "A NF-e nº {$numero} tem transmissão pendente ou indefinida ({$motivo}) "
                            ."Regularize antes de {$acao} a devolução.";
                    }

                    break;
                default:
                    $status = Nfe::statusLabels()[$nfe->status] ?? (string) $nfe->status;

                    return "A NF-e nº {$numero} está com status {$status}. Regularize antes de {$acao} a devolução.";
            }
        }

        return null;
    }

    /**
     * Descarta localmente os rascunhos vinculados (já validados por {@see motivoBloqueioReabertura()}).
     * Deve rodar dentro da transação da reabertura: qualquer falha desfaz tudo.
     *
     * @return list<array{id: int, numero: string}>
     */
    public function descartar(DevolucaoCompra $devolucao, string $acao = 'reabrir'): array
    {
        $descartadas = [];

        $rascunhos = Nfe::query()
            ->where('devolucao_compra_id', $devolucao->id)
            ->where('status', Nfe::STATUS_ABERTA)
            ->orderBy('id')
            ->get();

        foreach ($rascunhos as $nfe) {
            $numero = $this->numeroAmigavel($nfe);

            $this->zerar($nfe);

            // Descartada: sai das consultas (escopo global), não edita nem transmite, e mantém
            // empresa/série/número para a inutilização posterior (F5 por faixa marca como inutilizada).
            $nfe->update([
                'devolucao_compra_id' => null,
                'status' => Nfe::STATUS_DESCARTADA,
                'situacao' => Nfe::SITUACAO_DESCARTADA,
            ]);

            NfeEventoLogger::registrar(
                (int) $nfe->id,
                NfeEvento::TIPO_EDITADA,
                'Rascunho descartado junto com a devolução',
                'Devolução de compra nº '.$devolucao->numero.' ('.$acao.'): rascunho descartado localmente e desvinculado. '
                    .'O número '.$numero.' (série '.($nfe->serie ?: '1').') não foi transmitido e deve ser inutilizado depois.',
                referenciaTipo: 'devolucao_compra',
                referenciaId: (int) $devolucao->id,
            );

            $descartadas[] = ['id' => (int) $nfe->id, 'numero' => $numero];
        }

        return $descartadas;
    }

    /**
     * Null = comprovadamente nunca transmitida. Texto = por que não foi possível comprovar.
     */
    public function motivoNaoComprovadaSemTransmissao(Nfe $nfe): ?string
    {
        if ($nfe->status !== Nfe::STATUS_ABERTA) {
            return 'a NF-e não está em rascunho.';
        }

        foreach (['chave', 'protocolo', 'protocolo_cancelamento', 'xml', 'xml_cancelamento'] as $campo) {
            if (filled($nfe->{$campo})) {
                return 'a NF-e já possui dados de transmissão ('.$campo.').';
            }
        }

        $temEventoDeTransmissao = NfeEvento::query()
            ->where('nfe_id', $nfe->id)
            ->whereNotIn('tipo', self::EVENTOS_DE_RASCUNHO)
            ->exists();

        if ($temEventoDeTransmissao) {
            return 'o histórico da NF-e tem eventos de transmissão ou cancelamento.';
        }

        return null;
    }

    private function numeroAmigavel(Nfe $nfe): string
    {
        return ltrim((string) $nfe->numero, '0') ?: (string) $nfe->numero;
    }

    /**
     * Mesmo zeramento de {@see \App\Filament\Resources\NfeResource\Pages\Concerns\ManagesNfeCancelamento::zerarItensNfeAberta()}.
     */
    private function zerar(Nfe $nfe): void
    {
        $nfe->itens()->delete();
        $nfe->faturas()->delete();
        $nfe->referencias()->delete();

        $nfe->update([
            'subtotal' => 0,
            'desconto' => 0,
            'frete' => 0,
            'seguro' => 0,
            'despesas' => 0,
            'outros' => 0,
            'troco' => 0,
            'total' => 0,
            'base_icms' => 0,
            'total_icms' => 0,
            'base_icms_st' => 0,
            'valor_icms_st' => 0,
            'base_ipi' => 0,
            'total_ipi' => 0,
            'base_icms_pis' => 0,
            'total_icms_pis' => 0,
            'base_icms_cofins' => 0,
            'total_icms_cofins' => 0,
            'total_desoneracao' => 0,
            'cliente_id' => null,
            'obs_fisco' => null,
            'obs_contribuinte' => null,
        ]);
    }
}
