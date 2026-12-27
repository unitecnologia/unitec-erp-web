<?php

namespace App\Support\Erp\Pdv;

use App\Models\Empresa;
use App\Models\PdvVenda;
use App\Models\PdvVendaNfce;
use App\Models\VendasParametro;
use App\Support\Erp\Pdv\PdvNfeModelo55;
use App\Support\Fiscal\NfceTerminalSequencia;
use App\Support\Fiscal\PdvNfceEmissionService;
use App\Support\Fiscal\PdvNfceFiscalPayloadBuilder;
use Unitec\FiscalEngine\Exception\FiscalEngineException;

final class PdvVendaNfceService
{
    public function __construct(
        private readonly PdvNfceFiscalPayloadBuilder $payloadBuilder = new PdvNfceFiscalPayloadBuilder(),
        private readonly PdvNfceEmissionService $emissionService = new PdvNfceEmissionService(),
    ) {}

    /**
     * @param  (callable(int, string): void)|null  $onProgress
     * @param  bool  $fechamentoPdv  limita a espera da SEFAZ ao tempo configurado: não enviada vira contingência
     *                              com o mesmo número; enviada sem resposta fica pendente com a mesma chave
     */
    public function registrar(
        PdvVenda $venda,
        ?Empresa $empresa,
        string $operacao,
        ?callable $onProgress = null,
        bool $fechamentoPdv = false,
    ): PdvVendaNfce {
        if ($empresa === null) {
            throw new FiscalEngineException('Empresa não configurada para emissão fiscal.');
        }

        if (PdvNfeModelo55::vendaExigeNfe55($venda)) {
            throw new FiscalEngineException(PdvNfeModelo55::mensagemBloqueioNfce());
        }

        $parametros = VendasParametro::forEmpresa((int) $empresa->id);

        if (! $this->emissionService->operacaoSuportaEmissaoReal($operacao)
            || ! $this->payloadBuilder->podeEmitirReal($parametros, $empresa, $operacao)) {
            $motivos = $this->payloadBuilder->motivosBloqueioEmissaoReal($parametros, $empresa, $operacao);
            $mensagem = 'NFC-e real não configurada. '.($motivos !== []
                ? implode(' ', $motivos)
                : 'Verifique certificado, CSC, responsável técnico e UF (SC ou PR).')
                .' Cupom simulado foi desativado.';

            $terminal = TerminalResolver::make()->current();
            $this->emissionService->gravarPendenciaPreTransmissao(
                $venda,
                $empresa,
                $parametros,
                $operacao,
                NfceTerminalSequencia::serieEfetivaInt($terminal, $parametros),
                null,
                new FiscalEngineException($mensagem),
            );

            throw new FiscalEngineException($mensagem);
        }

        if ($operacao === PdvFinalizarOperacao::NFCE_CONTINGENCIA) {
            return $this->emissionService->emitirContingencia($venda, $empresa, $parametros, $operacao);
        }

        return $this->emissionService->emitir(
            $venda,
            $empresa,
            $parametros,
            $operacao,
            $onProgress,
            limiteEsperaSegundos: $fechamentoPdv ? PdvNfceEmissionService::limiteEsperaPdv($parametros) : null,
        );
    }
}
