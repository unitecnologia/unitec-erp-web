<?php

namespace Tests\Unit;

use App\Models\NfeItem;
use App\Support\Fiscal\IbscbsImpostoFactory;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class NfeIpiDevolvidoFactoryTest extends TestCase
{
    #[Test]
    public function devolucao_move_o_ipi_gravado_para_v_ipi_devol_e_preserva_o_cst(): void
    {
        $item = new NfeItem([
            'cst_ipi' => '53',
            'aliq_ipi' => 5.20,
            'base_ipi' => 432.51,
            'valor_ipi' => 22.49,
            'cst_pis' => '99',
            'cst_cofins' => '99',
        ]);

        $devolucao = IbscbsImpostoFactory::fromNfeItem(
            item: $item,
            origem: 0,
            csosn: '900',
            crt: 1,
            dataEmissao: new DateTimeImmutable('2026-07-12'),
            ipiDevolvido: true,
            pDevol: 100,
        );

        $this->assertSame('53', $devolucao->cstIpi);
        $this->assertSame(0.0, $devolucao->vIpi);
        $this->assertSame(0.0, $devolucao->pIpi);
        $this->assertSame(0.0, $devolucao->vBcIpi);
        $this->assertSame(22.49, $devolucao->vIpiDevol);
        $this->assertSame(100.0, $devolucao->pDevol);

        $venda = IbscbsImpostoFactory::fromNfeItem(
            item: $item,
            origem: 0,
            csosn: '900',
            crt: 1,
            dataEmissao: new DateTimeImmutable('2026-07-12'),
        );

        $this->assertSame('53', $venda->cstIpi);
        $this->assertSame(22.49, $venda->vIpi);
        $this->assertSame(5.2, $venda->pIpi);
        $this->assertSame(432.51, $venda->vBcIpi);
        $this->assertSame(0.0, $venda->vIpiDevol);
        $this->assertNull($venda->pDevol);
    }

    #[Test]
    public function devolucao_sem_ipi_nao_abre_o_grupo(): void
    {
        $item = new NfeItem([
            'cst_ipi' => '99',
            'valor_ipi' => 0,
            'cst_pis' => '99',
            'cst_cofins' => '99',
        ]);

        $dto = IbscbsImpostoFactory::fromNfeItem(
            item: $item,
            origem: 0,
            csosn: '900',
            crt: 1,
            dataEmissao: new DateTimeImmutable('2026-07-12'),
            ipiDevolvido: true,
            pDevol: 100,
        );

        $this->assertSame('99', $dto->cstIpi);
        $this->assertSame(0.0, $dto->vIpiDevol);
        $this->assertNull($dto->pDevol);
    }
}
