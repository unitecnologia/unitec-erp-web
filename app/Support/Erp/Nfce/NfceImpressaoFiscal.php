<?php

namespace App\Support\Erp\Nfce;

use App\Models\PdvVenda;
use App\Models\PdvVendaNfce;
use App\Support\Fiscal\NfceXmlProtocolo;

/**
 * Impressão fiscal (cupom/DANFE NFC-e): autorizada, cancelada já autorizada ou contingência cujo
 * XML assinado é de fato de contingência (tpEmis 9, com aviso "EMITIDA EM CONTINGÊNCIA").
 * Emissão normal pendente só imprime depois de recuperada a autorização. Simulado mantém o fluxo não fiscal.
 */
final class NfceImpressaoFiscal
{
    public static function motivoBloqueio(?PdvVendaNfce $nfce): ?string
    {
        if ($nfce === null || $nfce->simulada || (string) $nfce->status === PdvVendaNfce::STATUS_SIMULADA) {
            return null;
        }

        $numero = 'NFC-e nº '.($nfce->numero ?: '—');

        return match ((string) $nfce->status) {
            PdvVendaNfce::STATUS_AUTORIZADA => preg_match('/^\d{44}$/', (string) $nfce->chave) === 1 && filled($nfce->protocolo)
                ? null
                : $numero.' autorizada sem chave/protocolo gravados. Use F4 Recuperar antes de imprimir.',
            PdvVendaNfce::STATUS_CONTINGENCIA,
            PdvVendaNfce::STATUS_PENDENTE => self::motivoBloqueioContingencia($nfce, $numero),
            PdvVendaNfce::STATUS_CANCELADA => filled($nfce->protocolo)
                ? null
                : $numero.' cancelada sem protocolo de autorização.',
            PdvVendaNfce::STATUS_REJEITADA => $numero.' rejeitada pela SEFAZ: não é documento fiscal válido.',
            PdvVendaNfce::STATUS_DENEGADA => $numero.' com uso denegado pela SEFAZ: não pode ser impressa como DANFE.',
            PdvVendaNfce::STATUS_DUPLICIDADE => $numero.' em duplicidade (539): resolva na aba Duplicidade antes de imprimir.',
            default => $numero.' ('.$nfce->status.') não pode ser impressa.',
        };
    }

    /** Emissão normal (tpEmis 1) gravada e ainda sem autorização: o DANFE depende do protocolo. */
    public static function emissaoNormalPendente(?PdvVendaNfce $nfce): bool
    {
        if ($nfce === null || $nfce->simulada || (string) $nfce->status !== PdvVendaNfce::STATUS_PENDENTE) {
            return false;
        }

        $nfe = NfceXmlProtocolo::nfe($nfce->xml);

        return $nfe !== null && NfceXmlProtocolo::tpEmis($nfe) !== 9;
    }

    public static function abortSeBloqueada(PdvVenda $venda): void
    {
        $motivo = self::motivoBloqueio($venda->nfce);

        abort_if($motivo !== null, 422, $motivo ?? '');
    }

    private static function motivoBloqueioContingencia(PdvVendaNfce $nfce, string $numero): ?string
    {
        if (self::emissaoNormalPendente($nfce)) {
            return $numero.' aguardando autorização da SEFAZ (emissão normal): recupere a autorização '
                .'(F4 Recuperar ou F5 Transmitir) antes de imprimir o DANFE.';
        }

        $chave = (string) $nfce->chave;
        $nfe = NfceXmlProtocolo::nfe($nfce->xml);
        $xmlContingencia = preg_match('/^\d{44}$/', $chave) === 1
            && $chave[34] === '9'
            && $nfe !== null
            && NfceXmlProtocolo::tpEmis($nfe) === 9
            && str_contains($nfe, 'Id="NFe'.$chave.'"');

        return $xmlContingencia
            ? null
            : $numero.' sem XML assinado em contingência (tpEmis 9) desta chave: transmita (F5) antes de imprimir o DANFE.';
    }
}
