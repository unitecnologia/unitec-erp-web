<?php

namespace Tests\Unit;

use App\Support\Erp\Terminais\TerminalFormOptions;
use App\Support\Erp\Terminais\WindowsPrinterEnumerator;
use PHPUnit\Framework\TestCase;

class WindowsPrinterEnumeratorTest extends TestCase
{
    public function test_normalize_names_keeps_custom_names_without_brand_filter(): void
    {
        $names = WindowsPrinterEnumerator::normalizeNames([
            'BAR',
            ['name' => 'CAIXA1'],
            ['Name' => 'COZINHA1'],
            'RAW:PEIXE',
            '  ',
            'Name',
            'BAR',
        ]);

        $this->assertSame(['BAR', 'CAIXA1', 'COZINHA1', 'PEIXE'], $names);
    }

    public function test_portas_impressora_includes_raw_for_any_windows_name(): void
    {
        $portas = TerminalFormOptions::portasImpressora(['BAR', 'CAIXA1', 'COZINHA1', 'PEIXE']);

        $this->assertContains('RAW:BAR', $portas);
        $this->assertContains('RAW:CAIXA1', $portas);
        $this->assertContains('RAW:COZINHA1', $portas);
        $this->assertContains('RAW:PEIXE', $portas);
        $this->assertContains('COM1', $portas);
    }
}
