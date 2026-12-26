<?php

namespace App\Support\ContadorCloud;

use App\Models\Compra;
use App\Models\ContadorCloudSyncLog;
use App\Models\Empresa;
use App\Models\Nfe;
use App\Models\Nfse;
use App\Models\NotaFornecedor;
use App\Models\PdvVendaNfce;
use Illuminate\Support\Facades\Log;

final class ContadorCloudPortalHookService
{
    public function __construct(
        private readonly ContadorCloudDocumentPayloadBuilder $payloadBuilder = new ContadorCloudDocumentPayloadBuilder(),
        private readonly ContadorCloudSyncService $syncService = new ContadorCloudSyncService(),
    ) {}

    public function onNfeAutorizada(Nfe $nfe, Empresa $empresa): void
    {
        $this->safeDispatch(
            $empresa,
            $this->payloadBuilder->fromNfe($nfe, $empresa, ContadorCloudDocumentPayloadBuilder::EVENTO_AUTORIZADO),
        );
    }

    public function onNfeCancelada(Nfe $nfe, Empresa $empresa): void
    {
        $this->safeDispatch(
            $empresa,
            $this->payloadBuilder->fromNfe($nfe, $empresa, ContadorCloudDocumentPayloadBuilder::EVENTO_CANCELADO),
        );
    }

    public function onNfceAutorizada(PdvVendaNfce $nfce, Empresa $empresa): void
    {
        if ($nfce->simulada) {
            return;
        }

        // Regularização de contingência: reenvia a mesma chave como emitida, sem criar outro documento.
        $force = (string) ($nfce->tipo_emissao ?? '') === '9';

        $this->enfileirarNfce($nfce, $empresa, ContadorCloudDocumentPayloadBuilder::EVENTO_AUTORIZADO, $force);
    }

    public function onNfceCancelada(PdvVendaNfce $nfce, Empresa $empresa): void
    {
        if ($nfce->simulada) {
            return;
        }

        $nfce->loadMissing('pdvVenda');

        $this->safeDispatch(
            $empresa,
            $this->payloadBuilder->fromNfce($nfce, $empresa, ContadorCloudDocumentPayloadBuilder::EVENTO_CANCELADO),
            immediate: true,
            force: true,
        );
    }

    public function onNfceContingencia(PdvVendaNfce $nfce, Empresa $empresa): void
    {
        if ($nfce->simulada) {
            return;
        }

        $this->enfileirarNfce($nfce, $empresa, ContadorCloudDocumentPayloadBuilder::EVENTO_CONTINGENCIA);
    }

    public function onNfeContingencia(Nfe $nfe, Empresa $empresa): void
    {
        $this->safeDispatch(
            $empresa,
            $this->payloadBuilder->fromNfe($nfe, $empresa, ContadorCloudDocumentPayloadBuilder::EVENTO_CONTINGENCIA),
        );
    }

    public function onNfseAutorizada(Nfse $nfse, Empresa $empresa): void
    {
        if (blank($nfse->xml_nfse)) {
            return;
        }

        $this->safeDispatch(
            $empresa,
            $this->payloadBuilder->fromNfse($nfse, $empresa, ContadorCloudDocumentPayloadBuilder::EVENTO_AUTORIZADO),
        );
    }

    public function onNfseCancelada(Nfse $nfse, Empresa $empresa): void
    {
        $this->safeDispatch(
            $empresa,
            $this->payloadBuilder->fromNfse($nfse, $empresa, ContadorCloudDocumentPayloadBuilder::EVENTO_CANCELADO),
        );
    }

    public function onNotaFornecedorImportada(
        NotaFornecedor $nota,
        Empresa $empresa,
        ?string $xml = null,
        bool $immediate = true,
    ): void {
        $this->safeDispatch(
            $empresa,
            $this->payloadBuilder->fromNotaFornecedor($nota, $empresa, $xml),
            $immediate,
        );
    }

    public function onInutilizacaoRegistrada(object $row, Empresa $empresa, string $modelo): void
    {
        $documento = $this->payloadBuilder->fromInutilizacao($row, $empresa, $modelo);

        if ($documento === null) {
            return;
        }

        $this->safeDispatch($empresa, $documento);
    }

    public function onCompraRegistrada(Compra $compra, Empresa $empresa): void
    {
        if (blank($compra->chave_nfe)) {
            return;
        }

        $this->safeDispatch(
            $empresa,
            $this->payloadBuilder->fromCompra($compra, $empresa),
        );
    }

    /**
     * NFC-e emitida: grava o XML na fila persistente e envia ao portal só depois da resposta HTTP,
     * para o PDV liberar a venda e imprimir sem esperar o portal. Falha fica para contador-cloud:retry.
     */
    private function enfileirarNfce(PdvVendaNfce $nfce, Empresa $empresa, string $evento, bool $force = false): void
    {
        $documento = null;

        try {
            $nfce->loadMissing('pdvVenda');
            $documento = $this->payloadBuilder->fromNfce($nfce, $empresa, $evento);
            $log = $this->syncService->dispatch($empresa, $documento, immediate: false, force: $force);

            if ($log !== null && $log->status === ContadorCloudSyncLog::STATUS_PENDING) {
                ContadorCloudSyncService::agendarEnvioRegistro($log);
            }
        } catch (\Throwable $exception) {
            Log::error('Portal do Contador: erro inesperado ao enfileirar NFC-e.', [
                'empresa_id' => $empresa->id,
                'nfce_id' => $nfce->id,
                'evento' => $evento,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $documento
     */
    private function safeDispatch(Empresa $empresa, array $documento, bool $immediate = true, bool $force = false): void
    {
        try {
            $this->syncService->dispatch($empresa, $documento, $immediate, $force);
        } catch (\Throwable $exception) {
            Log::error('Portal do Contador: erro inesperado no envio.', [
                'empresa_id' => $empresa->id,
                'chave' => $documento['chave'] ?? null,
                'tipo' => $documento['tipo'] ?? null,
                'message' => $exception->getMessage(),
            ]);
        }
    }
}
