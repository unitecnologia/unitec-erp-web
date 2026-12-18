<?php

namespace App\Support\Fiscal;

/**
 * Confirmação fiscal de inutilização (NF-e e NFC-e).
 * Só aceita o que a SEFAZ devolveu: cStat 102 ou 563, protocolo e XML procInutNFe/inutNFe.
 * Não reconstrói XML nem protocolo de registros antigos.
 */
final class InutilizacaoFiscalConfirmacao
{
    /** @var list<string> */
    public const CODIGOS = ['102', '563'];

    public static function codigoValido(?string $codigo): bool
    {
        $codigo = trim((string) $codigo);

        return in_array($codigo, self::CODIGOS, true);
    }

    /**
     * Código em branco é legado já gravado com protocolo; 102 e 563 são as confirmações atuais.
     */
    public static function codigoAceitoNoPacote(?string $codigo): bool
    {
        $codigo = trim((string) $codigo);

        return $codigo === '' || self::codigoValido($codigo);
    }

    public static function xmlDeInutilizacao(?string $xml): bool
    {
        $xml = trim((string) $xml);

        if ($xml === '') {
            return false;
        }

        return str_contains($xml, '<procInutNFe')
            || str_contains($xml, '<inutNFe')
            || str_contains($xml, ':procInutNFe')
            || str_contains($xml, ':inutNFe');
    }

    public static function protocoloPresente(?string $protocolo): bool
    {
        return trim((string) $protocolo) !== '';
    }

    public static function confirmacaoValida(?string $xml, ?string $protocolo, ?string $codigo): bool
    {
        return self::xmlDeInutilizacao($xml)
            && self::protocoloPresente($protocolo)
            && self::codigoAceitoNoPacote($codigo);
    }

    public static function idFromXml(?string $xml): string
    {
        $xml = (string) $xml;

        if (preg_match('/\bId\s*=\s*["\'](ID\d+)["\']/', $xml, $encontrado) === 1) {
            return $encontrado[1];
        }

        return '';
    }
}
