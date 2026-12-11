<?php

namespace App\Support\Erp\Printing\EscPos;

use Mike42\Escpos\Printer;

/**
 * Estilos ESC/POS do cupom PDV/NFC-e.
 *
 * - Font A explícita (ESC ! 0 + ESC M 0): Font B deixava a área de itens em branco.
 * - Entrelinha padrão (ESC 2): evita ESC 3 customizado herdado de jobs anteriores.
 * - Tamanho normal (GS ! 0): sem dupla largura/altura.
 */
final class EscPosCupomStyle
{
    public static function reset(Printer $p): void
    {
        $p->selectPrintMode(Printer::MODE_FONT_A); // ESC ! 0
        $p->setFont(Printer::FONT_A); // ESC M 0
        $p->setTextSize(1, 1); // GS ! 0
        $p->setEmphasis(false);
        $p->setLineSpacing(); // ESC 2 (padrão da impressora)
        $p->setJustification(Printer::JUSTIFY_LEFT);
    }

    /** Antes da seção de itens: não herdar Font B / tamanho / entrelinha de trechos anteriores. */
    public static function beforeItems(Printer $p): void
    {
        self::reset($p);
    }

    public static function fontA(Printer $p): void
    {
        $p->selectPrintMode(Printer::MODE_FONT_A);
        $p->setFont(Printer::FONT_A);
        $p->setTextSize(1, 1);
    }
}
