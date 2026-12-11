<?php

namespace Tests\Unit;

use App\Support\Erp\Nfe\NfeCalculoService;
use Tests\TestCase;

/**
 * Impostos digitados na devolução não podem ser zerados no recálculo do gravar.
 */
class NfeCalculoDevolucaoImpostosManuaisTest extends TestCase
{
    public function test_devolucao_grava_impostos_manuais_e_total_com_ipi(): void
    {
        $service = app(NfeCalculoService::class);

        $primeira = $service->calcular([$this->linhaCliente()], null, 'SC');
        $row = $primeira['rows'][0];

        $this->assertSame(108.13, $row['desconto']);
        $this->assertSame(432.51, $row['base_icms']);
        $this->assertSame(51.90, $row['valor_icms']);
        $this->assertSame(0.0, $row['base_ipi']);
        $this->assertSame(22.49, $row['valor_ipi']);
        $this->assertSame(5.20, $row['aliq_ipi']);
        $this->assertSame(0.0, $row['base_pis_icms']);
        $this->assertSame(2.81, $row['valor_pis_icms']);
        $this->assertSame(0.0, $row['base_cofins_icms']);
        $this->assertSame(12.98, $row['valor_cofins_icms']);
        $this->assertSame(455.00, $primeira['totais']['total']);
        $this->assertSame(22.49, $primeira['totais']['valor_ipi']);
        $this->assertSame(2.81, $primeira['totais']['valor_pis']);
        $this->assertSame(12.98, $primeira['totais']['valor_cofins']);

        $segunda = $service->calcular([[
            ...$row,
            'devolucao_compra_fiscal' => true,
            'aliq_ipi' => '5,20',
            'valor_ipi' => '22,49',
            'valor_pis_icms' => '2,81',
            'valor_cofins_icms' => '12,98',
            'base_icms' => '432,51',
            'valor_icms' => '51,90',
            'aliq_icms' => '12,00',
            'desconto' => '108,13',
        ]], null, 'SC');

        $this->assertSame(22.49, $segunda['rows'][0]['valor_ipi']);
        $this->assertSame(2.81, $segunda['rows'][0]['valor_pis_icms']);
        $this->assertSame(12.98, $segunda['rows'][0]['valor_cofins_icms']);
        $this->assertSame(51.90, $segunda['rows'][0]['valor_icms']);
        $this->assertSame(108.13, $segunda['rows'][0]['desconto']);
        $this->assertSame(455.00, $segunda['totais']['total']);
    }

    public function test_devolucao_com_base_da_entrada_nao_troca_pela_base_de_icms(): void
    {
        $resultado = app(NfeCalculoService::class)->calcular([[
            ...$this->linhaCliente(),
            'base_ipi' => 100.00,
            'aliq_ipi' => 5.00,
            'valor_ipi' => 4.00,
            'base_pis_icms' => 80.00,
            'aliq_pis_icms' => 1.65,
            'valor_pis_icms' => 1.32,
            'base_cofins_icms' => 80.00,
            'aliq_cofins_icms' => 7.60,
            'valor_cofins_icms' => 6.08,
        ]], null, 'SC');

        $row = $resultado['rows'][0];

        $this->assertSame(100.00, $row['base_ipi']);
        $this->assertSame(4.00, $row['valor_ipi']);
        $this->assertSame(5.00, $row['aliq_ipi']);
        $this->assertSame(80.00, $row['base_pis_icms']);
        $this->assertSame(1.32, $row['valor_pis_icms']);
        $this->assertSame(80.00, $row['base_cofins_icms']);
        $this->assertSame(6.08, $row['valor_cofins_icms']);
        $this->assertNotSame(432.51, $row['base_ipi']);
    }

    public function test_devolucao_recalcula_ipi_pela_base_da_entrada_ao_editar_aliquota(): void
    {
        $resultado = app(NfeCalculoService::class)->calcular([[
            ...$this->linhaCliente(),
            'base_ipi' => 200.00,
            'aliq_ipi' => 10.00,
            'valor_ipi' => 4.00,
        ]], null, 'SC', ['index' => 0, 'field' => 'aliq_ipi']);

        $row = $resultado['rows'][0];

        $this->assertSame(200.00, $row['base_ipi']);
        $this->assertSame(20.00, $row['valor_ipi']);
        $this->assertSame(432.51, $row['base_icms']);
    }

    public function test_cst_pis_nao_tributado_na_devolucao_zera_valor_digitado(): void
    {
        $resultado = app(NfeCalculoService::class)->calcular([[
            ...$this->linhaCliente(),
            'cst_pis' => '07',
            'valor_pis_icms' => 2.81,
        ]], null, 'SC');

        $this->assertSame(0.0, $resultado['rows'][0]['valor_pis_icms']);
        $this->assertSame(0.0, $resultado['rows'][0]['base_pis_icms']);
        $this->assertSame(22.49, $resultado['rows'][0]['valor_ipi']);
    }

    public function test_devolucao_sem_imposto_digitado_permanece_zerada(): void
    {
        $resultado = app(NfeCalculoService::class)->calcular([[
            'devolucao_compra_fiscal' => true,
            'cfop' => '5202',
            'csosn' => '900',
            'quantidade' => 1,
            'valor_unitario' => 540.64,
            'desconto' => 108.13,
            'base_ipi' => 0,
            'aliq_ipi' => 0,
            'valor_ipi' => 0,
            'base_pis_icms' => 0,
            'aliq_pis_icms' => 0,
            'valor_pis_icms' => 0,
            'cst_pis' => '99',
            'base_cofins_icms' => 0,
            'aliq_cofins_icms' => 0,
            'valor_cofins_icms' => 0,
            'cst_cofins' => '99',
        ]], null, 'SC');

        $row = $resultado['rows'][0];

        $this->assertSame(0.0, $row['valor_ipi']);
        $this->assertSame(0.0, $row['valor_pis_icms']);
        $this->assertSame(0.0, $row['valor_cofins_icms']);
        $this->assertSame(108.13, $row['desconto']);
        $this->assertSame(432.51, $resultado['totais']['total']);
    }

    public function test_venda_normal_recalcula_valor_pela_aliquota(): void
    {
        $resultado = app(NfeCalculoService::class)->calcular([[
            'cfop' => '5102',
            'quantidade' => 1,
            'valor_unitario' => 100,
            'desconto' => 10,
            'base_icms' => 90,
            'aliq_icms' => 12,
            'valor_icms' => 1,
            'aliq_ipi' => 5,
            'valor_ipi' => 99,
        ]], null, 'SC');

        $row = $resultado['rows'][0];

        $this->assertSame(10.0, $row['desconto']);
        $this->assertSame(4.50, $row['valor_ipi']);
        $this->assertSame(10.80, $row['valor_icms']);
        $this->assertSame(94.50, $resultado['totais']['total']);
    }

    /**
     * @return array<string, mixed>
     */
    private function linhaCliente(): array
    {
        return [
            'devolucao_compra_fiscal' => true,
            'cfop' => '5202',
            'csosn' => '900',
            'cst_ipi' => '99',
            'cst_pis' => '99',
            'cst_cofins' => '99',
            'quantidade' => 1,
            'valor_unitario' => 540.64,
            'desconto' => 108.13,
            'base_icms' => 432.51,
            'aliq_icms' => 12,
            'valor_icms' => 51.90,
            'base_ipi' => 0,
            'aliq_ipi' => 5.20,
            'valor_ipi' => 22.49,
            'base_pis_icms' => 0,
            'aliq_pis_icms' => 0,
            'valor_pis_icms' => 2.81,
            'base_cofins_icms' => 0,
            'aliq_cofins_icms' => 0,
            'valor_cofins_icms' => 12.98,
        ];
    }
}
