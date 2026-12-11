<?php

namespace App\Support\Erp\Printing\Documents;

use App\Models\Empresa;
use App\Models\PdvVenda;
use App\Support\Erp\Pdv\PdvDavCupomLayout;
use App\Support\Erp\Printing\EscPos\EscPosCharset;
use App\Support\Erp\Printing\EscPos\EscPosCupomStyle;
use App\Support\Erp\Printing\EscPos\Mike42EscPosWriter;
use App\Support\Erp\Printing\PrintDocument;
use App\Support\Erp\Printing\PrintTarget;
use Carbon\CarbonInterface;

/**
 * Cupom PDV não fiscal (DAV) → ESC/POS para Device Service.
 */
final class PdvCupomPrintDocument implements PrintDocument
{
    public function __construct(
        private readonly PdvVenda $venda,
        private readonly ?Empresa $empresa,
        private readonly string $usuario,
        private readonly CarbonInterface|null $printedAt = null,
    ) {}

    public function key(): string
    {
        return 'pdv_cupom';
    }

    public function htmlUrl(bool $autoPrint = false, int $copies = 1): string
    {
        return route('erp.reports.pdv-cupom', [
            'venda' => $this->venda->id,
            'auto' => $autoPrint ? 1 : 0,
            'copias' => max(1, min(3, $copies)),
        ]);
    }

    public function clientPayload(PrintTarget $target): array
    {
        $copies = max(1, min(3, $target->copies));
        $mode = $target->impressoraA4() ? 'browser' : $target->preferredMode();
        $useDevice = $mode === 'device' && $target->hasPrinter();

        return [
            'document' => $this->key(),
            'url' => $this->htmlUrl(autoPrint: ! $useDevice, copies: $copies),
            'mode' => $mode,
            'copias' => $copies,
            'printer' => $target->printerName,
            'tipo' => $target->tipoImpressora,
            'vendaId' => (int) $this->venda->id,
            'escposUrl' => $useDevice
                ? route('erp.print.pdv-escpos', [
                    'venda' => $this->venda->id,
                    'copias' => $copies,
                ])
                : null,
        ];
    }

    /**
     * @return array{printer: string|null, raw_base64: string, copias: int}
     */
    public function buildEscPosPayload(PrintTarget $target): array
    {
        $layout = PdvDavCupomLayout::build(
            $this->venda,
            $this->empresa,
            $this->printedAt,
            $target->charsPerLine,
        );

        $writer = new Mike42EscPosWriter;
        $p = $writer->printer();

        // CP850 — acentos PT-BR (Á É Í Ó Ú Ã Õ Ç etc.)
        $p->selectCharacterTable(EscPosCharset::TABLE_PC850);
        EscPosCupomStyle::reset($p);

        foreach ($layout['lines'] as $row) {
            $text = EscPosCharset::encode((string) ($row['text'] ?? ''));
            $bold = (bool) ($row['bold'] ?? false);

            $p->setEmphasis($bold);
            $p->textRaw($text."\n");
            $p->setEmphasis(false);
        }

        EscPosCupomStyle::reset($p);
        $p->feed(2);
        $p->cut();

        return [
            'printer' => $target->printerName,
            'copias' => max(1, min(3, $target->copies)),
            'raw_base64' => base64_encode($writer->getData()),
        ];
    }
}
