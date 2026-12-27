<?php

namespace App\Support\Fiscal;

use App\Models\Empresa;
use App\Models\Nfe;
use App\Models\VendasParametro;
use Unitec\FiscalEngine\Dto\ConsultarNfceRequest;
use Unitec\FiscalEngine\Dto\ConsultarNfceResponse;
use Unitec\FiscalEngine\Exception\FiscalEngineException;
use Unitec\FiscalEngine\FiscalEngine;

final class NfeConsultaService
{
    public const CSTAT_NAO_CONSTA = '217';

    public function __construct(
        private readonly NfeFiscalPayloadBuilder $payloadBuilder = new NfeFiscalPayloadBuilder(),
        private readonly FiscalEngine $engine = new FiscalEngine(),
    ) {}

    public function consultarChave(string $chave, Empresa $empresa, VendasParametro $parametros): ConsultarNfceResponse
    {
        if (! $this->payloadBuilder->podeEmitirReal($parametros, $empresa)) {
            throw new FiscalEngineException('Consulta real de NF-e não está configurada para esta empresa/UF.');
        }

        return $this->engine->consultarNfe(new ConsultarNfceRequest(
            certificate: NfceFiscalCertificateResolver::resolve($empresa, $parametros),
            chave: $chave,
            tpAmb: NfceFiscalCertificateResolver::tpAmb($parametros),
        ));
    }

    public function consultarNfe(Nfe $nfe, Empresa $empresa): ConsultarNfceResponse
    {
        $chave = preg_replace('/\D/', '', (string) ($nfe->chave ?? '')) ?? '';

        if (strlen($chave) !== 44) {
            throw new FiscalEngineException('NF-e sem chave de acesso para consulta na SEFAZ.');
        }

        $parametros = VendasParametro::forEmpresa((int) $empresa->id);

        if ($parametros === null) {
            throw new FiscalEngineException('Parâmetros fiscais da empresa não encontrados para consultar a NF-e.');
        }

        return $this->consultarChave($chave, $empresa, $parametros);
    }

    /**
     * Promove o rascunho local quando a SEFAZ confirma autorização.
     */
    public function aplicarAutorizacao(Nfe $nfe, ConsultarNfceResponse $response): Nfe
    {
        $updates = [
            'chave' => $response->chave !== '' ? $response->chave : $nfe->chave,
            'status' => Nfe::STATUS_TRANSMITIDA,
            'situacao' => Nfe::SITUACAO_TRANSMITIDA,
        ];

        if (blank($nfe->protocolo) && filled($response->protocolo)) {
            $updates['protocolo'] = $response->protocolo;
        }

        if (filled($response->xml) && blank($nfe->xml)) {
            $updates['xml'] = $response->xml;
        }

        $nfe->update($updates);

        return $nfe->fresh() ?? $nfe;
    }
}
