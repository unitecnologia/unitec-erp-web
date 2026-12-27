<?php

namespace App\Support\Fiscal;

use App\Models\Empresa;
use App\Models\Nfe;
use App\Models\NfeEvento;
use App\Models\VendasParametro;
use App\Support\ContadorCloud\ContadorCloudPortalHookService;
use App\Support\Erp\Nfe\NfeDevolucaoCompraService;
use App\Support\Erp\Nfe\NfeEstoqueService;
use App\Support\Erp\Nfe\NfeEventoLogger;
use Unitec\FiscalEngine\Exception\FiscalEngineException;
use Unitec\FiscalEngine\FiscalEngine;
use Unitec\FiscalEngine\Util\CaBundleResolver;

final class NfeEmissionService
{
    public function __construct(
        private readonly NfeFiscalPayloadBuilder $payloadBuilder = new NfeFiscalPayloadBuilder(),
        private readonly FiscalEngine $engine = new FiscalEngine(),
        private readonly NfeTransmissaoDatasService $datasService = new NfeTransmissaoDatasService(),
    ) {}

    /**
     * @param  (callable(int, string): void)|null  $onProgress
     */
    public function transmitir(Nfe $nfe, Empresa $empresa, ?callable $onProgress = null): Nfe
    {
        // NF-e de devolução de compra: só transmite se o rascunho ainda confere com a devolução
        // finalizada (vale para qualquer tela/lote que chegue aqui, não só o modal da NF-e).
        if ((int) ($nfe->devolucao_compra_id ?? 0) > 0) {
            $motivo = app(NfeDevolucaoCompraService::class)->motivoBloqueioTransmissao($nfe);

            if ($motivo !== null) {
                throw new FiscalEngineException($motivo);
            }
        }

        $motivoPdv = app(\App\Support\Erp\Nfe\NfePdvVendaService::class)->motivoTotalDivergenteDaVenda($nfe);

        if ($motivoPdv !== null) {
            throw new FiscalEngineException($motivoPdv);
        }

        $vendaId = (int) ($nfe->venda_id ?? 0);

        if ($vendaId <= 0) {
            return $this->transmitirSemTrava($nfe, $empresa, $onProgress);
        }

        return VendaFiscalLock::executar($vendaId, function () use ($nfe, $empresa, $onProgress, $vendaId): Nfe {
            $nfe->refresh();

            if (VendaFiscalLock::vendaTemNfceValida($vendaId)) {
                throw new FiscalEngineException(VendaFiscalLock::MENSAGEM_NFCE_BLOQUEIA_NFE);
            }

            return $this->transmitirSemTrava($nfe, $empresa, $onProgress);
        });
    }

    /**
     * @param  (callable(int, string): void)|null  $onProgress
     */
    private function transmitirSemTrava(Nfe $nfe, Empresa $empresa, ?callable $onProgress = null): Nfe
    {
        if ($nfe->status !== Nfe::STATUS_ABERTA) {
            throw new FiscalEngineException('Somente NF-e aberta pode ser transmitida.');
        }

        FiscalTransmitProgress::report($onProgress, FiscalTransmitProgress::STEP_VALIDAR);

        $parametros = VendasParametro::forEmpresa((int) $empresa->id);

        if (! $this->payloadBuilder->podeEmitirReal($parametros, $empresa)) {
            throw new FiscalEngineException('Transmissão real de NF-e não está configurada para esta empresa/UF.');
        }

        CaBundleResolver::setProjectRoot(base_path());

        (new NfeEstoqueService())->validarAntesDeTransmitir($nfe, $empresa);

        // 1ª transmissão (aberta, sem chave/protocolo): dhEmi/dhSaiEnt = agora (fuso ERP).
        // Persistido antes do XML para bater com assinatura, chave (AAMM) e DANFE.
        $nfe = $this->datasService->sincronizarNaPrimeiraTransmissao($nfe);

        FiscalTransmitProgress::report($onProgress, FiscalTransmitProgress::STEP_XML);

        $request = $this->payloadBuilder->build($nfe, $empresa, $parametros);

        FiscalTransmitProgress::report($onProgress, FiscalTransmitProgress::STEP_ASSINAR);

        $prepared = $this->engine->prepararNfeAssinada($request);

        // PDV: grava a chave antes da SEFAZ para consultar a situação se o retorno for incerto.
        if ((bool) ($nfe->origem_pdv ?? false)) {
            $nfe->update([
                'chave' => $prepared['chave'],
                'cnf' => str_pad((string) $request->ide->cNf, 8, '0', STR_PAD_LEFT),
                'xml' => $prepared['nfeXml'],
            ]);
            $nfe->refresh();
        }

        FiscalTransmitProgress::report($onProgress, FiscalTransmitProgress::STEP_SEFAZ);

        $response = $this->engine->autorizarNfeAssinada(
            nfeXml: $prepared['nfeXml'],
            certificate: $request->certificate,
            tpAmb: $request->ide->tpAmb,
            chave: $prepared['chave'],
            numero: $request->ide->numero,
            serie: $request->ide->serie,
            cNf: $request->ide->cNf,
        );

        FiscalTransmitProgress::report($onProgress, FiscalTransmitProgress::STEP_AUTORIZACAO);

        $nfe->update([
            'chave' => $response->chave,
            'cnf' => str_pad((string) $response->cNf, 8, '0', STR_PAD_LEFT),
            'protocolo' => $response->protocolo,
            'xml' => $response->xml,
            'status' => Nfe::STATUS_TRANSMITIDA,
            'situacao' => Nfe::SITUACAO_TRANSMITIDA,
            'tipo_emissao' => '1',
        ]);

        NfeEventoLogger::registrar(
            nfeId: (int) $nfe->id,
            tipo: NfeEvento::TIPO_TRANSMITIDA,
            titulo: 'NF-e transmitida',
            descricao: trim('Protocolo: ' . $response->protocolo . '. Chave: ' . $response->chave . '.'),
        );

        $nfe = $nfe->fresh() ?? $nfe;

        (new ContadorCloudPortalHookService())->onNfeAutorizada($nfe, $empresa);

        (new NfeEstoqueService())->baixarSeAplicavel($nfe, $empresa);

        return $nfe->fresh() ?? $nfe;
    }
}
