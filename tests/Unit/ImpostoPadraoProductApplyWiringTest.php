<?php

namespace Tests\Unit;

use App\Support\Erp\ImpostoPadraoProductApply;
use PHPUnit\Framework\TestCase;

class ImpostoPadraoProductApplyWiringTest extends TestCase
{
    public function test_batch_size_and_null_safe_skip_are_wired(): void
    {
        $apply = file_get_contents(dirname(__DIR__, 2).'/app/Support/Erp/ImpostoPadraoProductApply.php');
        $trait = file_get_contents(dirname(__DIR__, 2).'/app/Filament/Resources/EmpresaResource/Pages/Concerns/ManagesEmpresaImpostoPadraoApply.php');
        $modal = file_get_contents(dirname(__DIR__, 2).'/resources/views/filament/components/erp/empresas/form/imposto-padrao-apply-modal.blade.php');
        $js = file_get_contents(dirname(__DIR__, 2).'/public/js/erp-empresas-form.js');

        $this->assertIsString($apply);
        $this->assertIsString($trait);
        $this->assertIsString($modal);
        $this->assertIsString($js);

        $this->assertSame(2000, ImpostoPadraoProductApply::BATCH);
        $this->assertCount(35, ImpostoPadraoProductApply::COLUMNS);
        $this->assertStringContainsString('NOT (`\'.$column.\'` <=> ?)', $apply);
        $this->assertStringContainsString('NOT (`cclass_trib_descricao` <=> ?)', $apply);
        $this->assertStringContainsString('ImpostoPadraoProductApply::BATCH', $trait);
        $this->assertStringContainsString('skipRender()', $trait);
        $this->assertStringContainsString('erpImpostoPadraoApplyProgress', $trait);
        $this->assertStringContainsString('data-erp-imp-apply-progress', $modal);
        $this->assertStringContainsString('erpImpostoPadraoApplyProgress', $js);
    }
}
