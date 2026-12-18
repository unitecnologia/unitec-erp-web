<?php

namespace App\Support\Fiscal;

use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cronômetro leve do fechamento do PDV com NFC-e: uma linha JSON por venda em storage/logs/nfce-tempos-*.log.
 * Só ids, contagens, status, cStat e milissegundos — nunca chave, XML, CPF, nomes, valores ou mensagens livres.
 */
final class NfceTransmissaoTempos
{
    /** Etapa que termina quando o motor fiscal reporta o passo seguinte. */
    private const ETAPA_ATE_PASSO = [
        FiscalTransmitProgress::STEP_VALIDAR => 'recarregar_venda',
        FiscalTransmitProgress::STEP_XML => 'validar_numeracao',
        FiscalTransmitProgress::STEP_ASSINAR => 'montar_payload',
        FiscalTransmitProgress::STEP_SEFAZ => 'xml_assinatura_gravacao',
        FiscalTransmitProgress::STEP_AUTORIZACAO => 'sefaz',
    ];

    private readonly float $inicio;

    private float $ultimo;

    /** @var array<string, int> */
    private array $etapas = [];

    private ?int $passoFiscal = null;

    public function __construct()
    {
        $this->inicio = $this->ultimo = hrtime(true) / 1e6;
    }

    public function marcar(string $etapa): void
    {
        $agora = hrtime(true) / 1e6;
        $this->etapas[$etapa] = ($this->etapas[$etapa] ?? 0) + (int) round($agora - $this->ultimo);
        $this->ultimo = $agora;
    }

    /**
     * @return callable(int, string): void
     */
    public function progresso(): callable
    {
        return function (int $passo, string $label): void {
            $this->passoFiscal = $passo;
            $this->marcar(self::ETAPA_ATE_PASSO[$passo] ?? 'passo_'.$passo);
        };
    }

    /** Nome da etapa fiscal em andamento (para fechar o trecho final: autorização, falha ou contingência). */
    public function etapaFiscalAtual(): string
    {
        return match ($this->passoFiscal) {
            null => 'emissao_sem_passos',
            FiscalTransmitProgress::STEP_VALIDAR => 'validar_numeracao',
            FiscalTransmitProgress::STEP_XML => 'montar_payload',
            FiscalTransmitProgress::STEP_ASSINAR => 'xml_assinatura_gravacao',
            FiscalTransmitProgress::STEP_SEFAZ => 'sefaz',
            default => 'pos_autorizacao',
        };
    }

    /**
     * @param  array<string, int|string|bool|null>  $contexto
     */
    public function registrar(array $contexto): void
    {
        try {
            $linha = $contexto + [
                'etapas_ms' => $this->etapas,
                'total_ms' => (int) round(hrtime(true) / 1e6 - $this->inicio),
            ];

            Log::build([
                'driver' => 'daily',
                'path' => storage_path('logs/nfce-tempos.log'),
                'days' => 14,
                'level' => 'info',
            ])->info('nfce-tempos', $linha);
        } catch (Throwable) {
            // Log de diagnóstico nunca interfere na venda.
        }
    }
}
