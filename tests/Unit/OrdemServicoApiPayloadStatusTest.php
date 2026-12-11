<?php

namespace Tests\Unit;

use App\Models\OrdemServico;
use App\Support\UnitecOs\OrdemServicoApiPayload;
use PHPUnit\Framework\TestCase;

class OrdemServicoApiPayloadStatusTest extends TestCase
{
    public function test_situacao_from_app_so_permite_operacionais(): void
    {
        $this->assertSame(OrdemServico::SITUACAO_ABERTA, OrdemServicoApiPayload::situacaoFromApp('Pendente'));
        $this->assertSame(OrdemServico::SITUACAO_ANDAMENTO, OrdemServicoApiPayload::situacaoFromApp('Em andamento'));
        $this->assertNull(OrdemServicoApiPayload::situacaoFromApp('Em faturamento'));
        $this->assertNull(OrdemServicoApiPayload::situacaoFromApp('Finalizada'));
        $this->assertNull(OrdemServicoApiPayload::situacaoFromApp('Cancelada'));
    }

    public function test_status_proibido_sem_fluxo_oficial(): void
    {
        $this->assertTrue(OrdemServicoApiPayload::statusProibidoSemFluxoOficial('Finalizada'));
        $this->assertTrue(OrdemServicoApiPayload::statusProibidoSemFluxoOficial('Cancelada'));
        $this->assertFalse(OrdemServicoApiPayload::statusProibidoSemFluxoOficial('Em faturamento'));
        $this->assertFalse(OrdemServicoApiPayload::statusProibidoSemFluxoOficial('Em andamento'));
        $this->assertFalse(OrdemServicoApiPayload::statusProibidoSemFluxoOficial('Pendente'));
    }
}
