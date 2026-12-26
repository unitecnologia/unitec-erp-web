<?php

namespace App\Support\ContadorCloud;

use App\Models\PdvVendaNfce;
use App\Support\Erp\ErpTimezone;
use App\Support\Fiscal\NfceXmlProtocolo;

/**
 * Competência da NFC-e: dhEmi do XML; se ausente, data fiscal original do ERP.
 * Nunca usa data de sincronização, created_at da migração nem now().
 */
final class ContadorCloudNfceDataFiscal
{
    public static function dataEmissao(PdvVendaNfce $nfce): ?string
    {
        $doXml = self::dataDoXml((string) ($nfce->xml ?? ''));
        if ($doXml !== null) {
            return $doXml;
        }

        $doCancelamento = self::dataDoXml((string) ($nfce->xml_cancelamento ?? ''));
        if ($doCancelamento !== null) {
            return $doCancelamento;
        }

        $nfce->loadMissing('pdvVenda');

        if ($nfce->autorizada_em) {
            return ErpTimezone::toLocal($nfce->autorizada_em)->toDateString();
        }

        if ($nfce->pdvVenda?->fechado_em) {
            return ErpTimezone::toLocal($nfce->pdvVenda->fechado_em)->toDateString();
        }

        if ($nfce->cancelada_em) {
            return ErpTimezone::toLocal($nfce->cancelada_em)->toDateString();
        }

        return null;
    }

    public static function competencia(PdvVendaNfce $nfce): ?string
    {
        $data = self::dataEmissao($nfce);

        return $data !== null ? substr($data, 0, 7) : null;
    }

    private static function dataDoXml(string $xml): ?string
    {
        $dhEmi = NfceXmlProtocolo::dhEmi($xml);
        if ($dhEmi === '') {
            return null;
        }

        try {
            return ErpTimezone::toLocal($dhEmi)->toDateString();
        } catch (\Throwable) {
            return preg_match('/^(\d{4}-\d{2}-\d{2})/', $dhEmi, $m) === 1 ? $m[1] : null;
        }
    }
}
