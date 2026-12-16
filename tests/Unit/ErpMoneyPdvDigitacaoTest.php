<?php

namespace Tests\Unit;

use App\Support\Erp\ErpMoney;
use PHPUnit\Framework\TestCase;

class ErpMoneyPdvDigitacaoTest extends TestCase
{
    public function test_trinta_inteiro_grava_trinta_reais_nao_tres(): void
    {
        $this->assertSame(30.0, ErpMoney::parseBr('30'));
        $this->assertSame('30,00', ErpMoney::formatBr(ErpMoney::parseBr('30')));
        $this->assertNotSame('3,00', ErpMoney::formatBr(ErpMoney::parseBr('30')));
    }

    public function test_parcial_com_virgula_e_centavos(): void
    {
        $this->assertSame(30.5, ErpMoney::parseBr('30,5'));
        $this->assertSame(30.5, ErpMoney::parseBr('30,50'));
        $this->assertSame('30,50', ErpMoney::formatBr(ErpMoney::parseBr('30,5')));
    }

    public function test_misto_pix_e_dinheiro_somam_sem_arredondar_errado(): void
    {
        $pix = ErpMoney::parseBr('30,00');
        $dinheiro = ErpMoney::parseBr('20,00');
        $total = ErpMoney::parseBr('50,00');

        $this->assertSame(50.0, round($pix + $dinheiro, 2));
        $this->assertSame(0.0, (float) max(0, round($total - $pix - $dinheiro, 2)));
        $this->assertSame(0.0, (float) max(0, round($pix + $dinheiro - $total, 2)));
    }

    public function test_troco_quando_pago_maior_que_total(): void
    {
        $pago = ErpMoney::parseBr('80,00');
        $total = ErpMoney::parseBr('50,91');

        $this->assertSame(29.09, max(0, round($pago - $total, 2)));
    }
}
