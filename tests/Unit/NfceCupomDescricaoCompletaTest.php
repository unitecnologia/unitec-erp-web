<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Models\PdvVenda;
use App\Models\PdvVendaItem;
use App\Support\Erp\Pdv\PdvDavCupomLayout;
use App\Support\Erp\Pdv\PdvFinalizarOperacao;
use App\Support\Erp\Pdv\PdvNfceSimuladaService;
use App\Support\Erp\Printing\EscPos\EscPosBobinaLargura;
use Carbon\Carbon;
use Tests\TestCase;

class NfceCupomDescricaoCompletaTest extends TestCase
{
    public function test_bobina_80mm_desabilitado_abrevia_em_uma_linha_e_preserva_valores(): void
    {
        $item = $this->itemLongo();
        $w = EscPosBobinaLargura::CHARS_80;

        $linhas = PdvDavCupomLayout::formatItemLines($item, $w, false);

        $this->assertCount(1, $linhas);
        $this->assertSame($w, mb_strlen($linhas[0]));
        $this->assertStringContainsString('7899', $linhas[0]);
        $this->assertStringContainsString('KIT POR.', $linhas[0]);
        $this->assertStringNotContainsString('TRAVESSEIRO', $linhas[0]);
        $this->assertStringContainsString('1', $linhas[0]);
        $this->assertStringContainsString('UN', $linhas[0]);
        $this->assertStringContainsString('30,00', $linhas[0]);
        $this->assertStringContainsString('0,00', $linhas[0]);
        $this->assertStringContainsString('23,15', $linhas[0]);
        $this->assertMatchesRegularExpression('/30,00\s+0,00\s+23,15$/', $linhas[0]);
    }

    public function test_bobina_80mm_habilitado_mantem_descricao_completa_em_varias_linhas(): void
    {
        $item = $this->itemLongo();
        $w = EscPosBobinaLargura::CHARS_80;

        $linhas = PdvDavCupomLayout::formatItemLines($item, $w, true);

        $this->assertGreaterThan(1, count($linhas));
        $this->assertSame($w, mb_strlen($linhas[0]));
        $this->assertStringContainsString('30,00', $linhas[0]);
        $this->assertStringContainsString('23,15', $linhas[0]);
        $this->assertStringContainsString('TRAVESSEIRO', implode('', $linhas));
        $this->assertMatchesRegularExpression('/30,00\s+0,00\s+23,15$/', $linhas[0]);
    }

    public function test_bobina_estreita_desabilitado_nao_quebra_descricao_e_mantem_valores_a_direita(): void
    {
        $item = $this->itemLongo();

        foreach ([EscPosBobinaLargura::CHARS_58, 42] as $w) {
            $linhas = PdvDavCupomLayout::formatItemLines($item, $w, false);

            $this->assertCount(2, $linhas, "largura {$w}");
            $this->assertLessThanOrEqual($w, mb_strlen($linhas[0]));
            $this->assertSame($w, mb_strlen($linhas[1]));
            $this->assertStringEndsWith('.', $linhas[0]);
            $this->assertStringContainsString('30,00', $linhas[1]);
            $this->assertStringContainsString('23,15', $linhas[1]);
            $this->assertMatchesRegularExpression('/^\s+\S/', $linhas[1]);
        }
    }

    public function test_bobina_estreita_habilitado_mantem_quebra_da_descricao(): void
    {
        $item = $this->itemLongo();
        $w = 42;

        $linhas = PdvDavCupomLayout::formatItemLines($item, $w, true);

        $this->assertGreaterThan(2, count($linhas));
        foreach ($linhas as $linha) {
            $this->assertLessThanOrEqual($w, mb_strlen($linha));
        }
        $this->assertStringContainsString('30,00', $linhas[array_key_last($linhas)]);
        $this->assertStringContainsString('23,15', $linhas[array_key_last($linhas)]);
    }

    public function test_html_pdf_respeita_parametro_desabilitado_da_empresa(): void
    {
        $data = $this->buildCupom(descricaoCompleta: false, charsPerLine: 48);
        $linhas = $data['itemLines'][0];

        $this->assertCount(1, $linhas);
        $this->assertSame(48, mb_strlen($linhas[0]));
        $this->assertStringContainsString('KIT POR.', $linhas[0]);
        $this->assertStringContainsString('23,15', $linhas[0]);
        $this->assertSame(48, $data['bobinaWidth']);
    }

    public function test_html_pdf_respeita_parametro_habilitado_da_empresa(): void
    {
        $data = $this->buildCupom(descricaoCompleta: true, charsPerLine: 48);
        $linhas = $data['itemLines'][0];

        $this->assertGreaterThan(1, count($linhas));
        $this->assertStringContainsString('TRAVESSEIRO', implode('', $linhas));
        $this->assertStringContainsString('23,15', $linhas[0]);
    }

    public function test_html_pdf_respeita_largura_da_bobina_informada(): void
    {
        $data = $this->buildCupom(descricaoCompleta: false, charsPerLine: 42);
        $linhas = $data['itemLines'][0];

        $this->assertSame(42, $data['bobinaWidth']);
        $this->assertCount(2, $linhas);
        $this->assertSame(42, mb_strlen($linhas[1]));
        $this->assertStringContainsString('23,15', $linhas[1]);
    }

    public function test_dav_continua_com_descricao_completa(): void
    {
        $fonte = (string) file_get_contents(app_path('Support/Erp/Pdv/PdvDavCupomLayout.php'));

        $this->assertStringContainsString('descricaoCompleta: true', $fonte);
        $this->assertStringNotContainsString('nfceDescricaoCompleta', $fonte);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildCupom(bool $descricaoCompleta, int $charsPerLine): array
    {
        $empresa = new Empresa([
            'fantasia' => 'Loja Teste',
            'razao_social' => 'Loja Teste LTDA',
            'cnpj' => '12345678000190',
            'uf' => 'SC',
            'cidade' => 'Florianópolis',
            'param_pdv_nfce_descricao_completa' => $descricaoCompleta,
        ]);
        $venda = new PdvVenda([
            'id' => 5,
            'numero' => 1,
            'subtotal' => 23.15,
            'total' => 23.15,
            'forma_pagamento' => 'DINHEIRO',
            'fiscal' => true,
            'nfce_operacao' => PdvFinalizarOperacao::NFCE_TRANSMITIR,
            'fechado_em' => Carbon::parse('2026-06-30 12:00:00'),
        ]);
        $item = new PdvVendaItem([
            'codigo' => '7899',
            'descricao' => 'KIT PORTA TRAVESSEIRO MATELADO ESTAMPADO 2PÇS',
            'unidade' => 'UN',
            'quantidade' => 1,
            'preco_unitario' => 30.00,
            'desconto' => 0,
            'acrescimo' => 0,
            'total' => 23.15,
        ]);
        $item->setRelation('product', null);
        $venda->setRelation('itens', collect([$item]));
        $venda->setRelation('pagamentos', collect());
        $venda->setRelation('person', null);
        $venda->setRelation('nfce', null);
        $venda->setRelation('venda', null);
        $venda->setRelation('vendedor', null);

        return (new PdvNfceSimuladaService())->buildViewData(
            $venda,
            $empresa,
            'Operador',
            PdvFinalizarOperacao::NFCE_TRANSMITIR,
            charsPerLine: $charsPerLine,
        );
    }

    private function itemLongo(): object
    {
        return (object) [
            'codigo' => '7899',
            'descricao' => 'KIT PORTA TRAVESSEIRO MATELADO ESTAMPADO 2PÇS',
            'unidade' => 'UN',
            'quantidade' => 1,
            'preco_unitario' => 30.00,
            'desconto' => 0,
            'acrescimo' => 0,
            'total' => 23.15,
        ];
    }
}
