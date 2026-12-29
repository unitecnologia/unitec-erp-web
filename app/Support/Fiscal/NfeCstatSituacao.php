<?php

namespace App\Support\Fiscal;

/**
 * Classifica cStat da NF-e para decidir se a situação fiscal está definida.
 * Consulta e transmissão usam o mesmo código com significados diferentes:
 * na consulta, só 217 comprova que a nota não está na SEFAZ.
 */
final class NfeCstatSituacao
{
    public const NAO_CONSTA = '217';

    /** @var list<string> */
    public const AUTORIZADA = ['100', '150'];

    /** @var list<string> */
    public const CANCELADA = ['101', '151', '155'];

    /** @var list<string> */
    public const DENEGADA = ['110', '301', '302', '303'];

    /** Lote recebido, processado ou ainda em processamento. */
    public const PROCESSANDO = ['103', '104', '105', '106'];

    /** A chave ou o número pode já existir na SEFAZ — exige consulta. */
    public const DUPLICIDADE = ['204', '539', '613'];

    /**
     * Serviço parado, consumo indevido ou erro sem catálogo: o documento
     * pode ter sido recebido.
     *
     * @var list<string>
     */
    public const INCONCLUSIVO = ['108', '109', '656', '999'];

    public static function normalizar(?string $cStat): string
    {
        $digits = preg_replace('/\D/', '', (string) $cStat) ?? '';

        return strlen($digits) === 3 ? $digits : '';
    }

    public static function naoConsta(?string $cStat): bool
    {
        return self::normalizar($cStat) === self::NAO_CONSTA;
    }

    public static function processando(?string $cStat): bool
    {
        return in_array(self::normalizar($cStat), self::PROCESSANDO, true);
    }

    public static function duplicidade(?string $cStat): bool
    {
        return in_array(self::normalizar($cStat), self::DUPLICIDADE, true);
    }

    /**
     * Transmissão recusada pela SEFAZ, sem autorização, denegação,
     * cancelamento, duplicidade ou processamento pendente.
     */
    public static function rejeicaoDefinitivaTransmissao(?string $cStat): bool
    {
        $codigo = self::normalizar($cStat);

        if ($codigo === '') {
            return false;
        }

        $indefinidos = array_merge(
            self::AUTORIZADA,
            self::CANCELADA,
            self::DENEGADA,
            self::PROCESSANDO,
            self::DUPLICIDADE,
            self::INCONCLUSIVO,
            [self::NAO_CONSTA, '526'],
        );

        return ! in_array($codigo, $indefinidos, true);
    }
}
