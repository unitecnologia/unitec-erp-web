<?php

namespace Tests\Unit;

use App\Models\PdvVendaNfce;
use App\Support\Fiscal\NfceDescontoCabecalhoRateio;
use App\Support\Fiscal\NfceXmlTotaisConsistencia;
use Tests\TestCase;
use Unitec\FiscalEngine\Dto\ConsultarNfceResponse;

class NfceDescontoCabecalhoRateioTest extends TestCase
{
    public function test_sem_desconto_nao_altera_itens(): void
    {
        $r = NfceDescontoCabecalhoRateio::aplicar([
            ['valor_bruto' => 10.00, 'desconto_item' => 0, 'acrescimo_item' => 0, 'liquido' => 10.00],
        ], 0, 0, 10.00);

        $this->assertSame(0.0, $r['valor_desconto']);
        $this->assertSame(10.0, $r['valor_nota']);
        $this->assertSame(0.0, $r['linhas'][0]['desconto_xml']);
        $this->assertEqualsWithDelta(10.0, $r['linhas'][0]['liquido_xml'], 0.001);
    }

    public function test_desconto_somente_item_nao_duplica(): void
    {
        $r = NfceDescontoCabecalhoRateio::aplicar([
            ['valor_bruto' => 20.00, 'desconto_item' => 5.90, 'acrescimo_item' => 0, 'liquido' => 14.10],
        ], 0, 0, 14.10);

        $this->assertEqualsWithDelta(5.90, $r['valor_desconto'], 0.001);
        $this->assertEqualsWithDelta(5.90, $r['linhas'][0]['desconto_xml'], 0.001);
        $this->assertSame(0.0, $r['linhas'][0]['rateio_desconto']);
    }

    public function test_desconto_somente_fechamento_rateia_nos_itens(): void
    {
        $r = NfceDescontoCabecalhoRateio::aplicar([
            ['valor_bruto' => 100.00, 'desconto_item' => 0, 'acrescimo_item' => 0, 'liquido' => 100.00],
            ['valor_bruto' => 43.80, 'desconto_item' => 0, 'acrescimo_item' => 0, 'liquido' => 43.80],
        ], 7.19, 0, 136.61);

        $this->assertEqualsWithDelta(7.19, $r['valor_desconto'], 0.001);
        $this->assertEqualsWithDelta(
            $r['valor_desconto'],
            $r['linhas'][0]['desconto_xml'] + $r['linhas'][1]['desconto_xml'],
            0.001,
        );
        $this->assertGreaterThan(0, $r['linhas'][0]['desconto_xml']);
        $this->assertGreaterThan(0, $r['linhas'][1]['desconto_xml']);
        $this->assertEqualsWithDelta(136.61, $r['valor_produtos'] - $r['valor_desconto'] + $r['valor_acrescimo'], 0.001);
        $this->assertSame(136.61, $r['valor_nota']);
    }

    public function test_descontos_combinados_preserva_individual_e_soma_cabecalho(): void
    {
        $r = NfceDescontoCabecalhoRateio::aplicar([
            ['valor_bruto' => 50.00, 'desconto_item' => 8.00, 'acrescimo_item' => 0, 'liquido' => 42.00],
            ['valor_bruto' => 33.70, 'desconto_item' => 13.00, 'acrescimo_item' => 0, 'liquido' => 20.70],
        ], 4.39, 0, 58.31);

        $this->assertGreaterThanOrEqual(8.00, $r['linhas'][0]['desconto_xml']);
        $this->assertGreaterThanOrEqual(13.00, $r['linhas'][1]['desconto_xml']);
        $this->assertEqualsWithDelta(4.39, $r['linhas'][0]['rateio_desconto'] + $r['linhas'][1]['rateio_desconto'], 0.001);
        $this->assertEqualsWithDelta(25.39, $r['valor_desconto'], 0.001);
        $this->assertEqualsWithDelta(58.31, $r['valor_produtos'] - $r['valor_desconto'], 0.001);
    }

    public function test_desconto_automatico_finalizadora_e_mesmo_rateio_de_cabecalho(): void
    {
        $r = NfceDescontoCabecalhoRateio::aplicar([
            ['valor_bruto' => 80.00, 'desconto_item' => 0, 'acrescimo_item' => 0, 'liquido' => 80.00],
        ], 4.00, 0, 76.00);

        $this->assertEqualsWithDelta(4.00, $r['valor_desconto'], 0.001);
        $this->assertEqualsWithDelta(4.00, $r['linhas'][0]['desconto_xml'], 0.001);
        $this->assertEqualsWithDelta(76.00, $r['linhas'][0]['liquido_xml'], 0.001);
    }

    public function test_acrescimo_de_cabecalho_vira_voutro_nos_itens(): void
    {
        $r = NfceDescontoCabecalhoRateio::aplicar([
            ['valor_bruto' => 50.00, 'desconto_item' => 0, 'acrescimo_item' => 0, 'liquido' => 50.00],
            ['valor_bruto' => 50.00, 'desconto_item' => 0, 'acrescimo_item' => 2.00, 'liquido' => 52.00],
        ], 0, 3.00, 105.00);

        $this->assertEqualsWithDelta(5.00, $r['valor_acrescimo'], 0.001);
        $this->assertGreaterThanOrEqual(2.00, $r['linhas'][1]['acrescimo_xml']);
        $this->assertEqualsWithDelta(105.00, $r['valor_produtos'] - $r['valor_desconto'] + $r['valor_acrescimo'], 0.001);
    }

    public function test_residuo_de_centavos_fecha_no_ultimo_elegivel(): void
    {
        $r = NfceDescontoCabecalhoRateio::aplicar([
            ['valor_bruto' => 10.00, 'desconto_item' => 0, 'acrescimo_item' => 0, 'liquido' => 10.00],
            ['valor_bruto' => 10.00, 'desconto_item' => 0, 'acrescimo_item' => 0, 'liquido' => 10.00],
            ['valor_bruto' => 10.00, 'desconto_item' => 0, 'acrescimo_item' => 0, 'liquido' => 10.00],
        ], 0.10, 0, 29.90);

        $this->assertEqualsWithDelta(0.10, $r['valor_desconto'], 0.001);
        $this->assertEqualsWithDelta(
            0.10,
            $r['linhas'][0]['desconto_xml'] + $r['linhas'][1]['desconto_xml'] + $r['linhas'][2]['desconto_xml'],
            0.001,
        );
        $this->assertEqualsWithDelta(29.90, $r['valor_produtos'] - $r['valor_desconto'], 0.001);
    }

    public function test_pagamentos_mistos_nao_inventam_troco_quando_vpag_igual_vnf(): void
    {
        $this->assertSame(0.0, NfceDescontoCabecalhoRateio::valorTrocoXml(50.00 + 86.61, 136.61, 0));
    }

    public function test_troco_13279_usa_diferenca_ja_existente_sem_novo_pagamento(): void
    {
        $this->assertSame(5.0, NfceDescontoCabecalhoRateio::valorTrocoXml(99.90, 94.90, 5.00));
        $this->assertSame(5.0, NfceDescontoCabecalhoRateio::valorTrocoXml(99.90, 94.90, 0));
    }

    public function test_xml_537_e_detectado_e_autorizada_nunca_remonta(): void
    {
        $xmlRuim = '<?xml version="1.0"?><NFe xmlns="http://www.portalfiscal.inf.br/nfe"><infNFe>'
            .'<det nItem="1"><prod><vProd>10.00</vProd></prod></det>'
            .'<total><ICMSTot><vProd>10.00</vProd><vDesc>1.00</vDesc><vOutro>0.00</vOutro><vNF>9.00</vNF>'
            .'<vBC>0.00</vBC><vICMS>0.00</vICMS><vPIS>0.00</vPIS><vCOFINS>0.00</vCOFINS></ICMSTot></total>'
            .'<pag><detPag><vPag>9.00</vPag></detPag></pag>'
            .'</infNFe></NFe>';

        $this->assertTrue(NfceXmlTotaisConsistencia::descontoInconsistente($xmlRuim));
        $this->assertNotEmpty(NfceXmlTotaisConsistencia::inconsistencias($xmlRuim));

        $autorizada = new PdvVendaNfce([
            'status' => PdvVendaNfce::STATUS_AUTORIZADA,
            'xml' => $xmlRuim,
            'motivo_rejeicao' => null,
        ]);
        $this->assertFalse(NfceXmlTotaisConsistencia::deveRemontarPorDesconto537($autorizada));

        $rejeitada = new PdvVendaNfce([
            'status' => PdvVendaNfce::STATUS_REJEITADA,
            'xml' => $xmlRuim,
            'motivo_rejeicao' => 'cStat 537: Total do Desconto difere do somatorio dos itens',
        ]);
        $this->assertTrue(NfceXmlTotaisConsistencia::deveRemontarPorDesconto537($rejeitada));

        $pendente217 = new PdvVendaNfce([
            'status' => PdvVendaNfce::STATUS_PENDENTE,
            'xml' => $xmlRuim,
            'motivo_rejeicao' => 'cStat 217: NF-e nao consta na base de dados da SEFAZ',
        ]);
        $this->assertFalse(
            NfceXmlTotaisConsistencia::deveRemontarPorDesconto537($pendente217),
            'Pendente 217 local não remonta sem consulta SEFAZ atual.',
        );
        $this->assertTrue(NfceXmlTotaisConsistencia::deveRemontarPorDesconto537(
            $pendente217,
            new ConsultarNfceResponse('0', '217', 'Nao consta', '', '', false, false, false),
        ));
        $this->assertFalse(NfceXmlTotaisConsistencia::deveRemontarPorDesconto537(
            $pendente217,
            new ConsultarNfceResponse('0', '100', 'Autorizado', '1', '', true, false, false),
        ));
        $this->assertFalse(NfceXmlTotaisConsistencia::deveRemontarPorDesconto537(
            $rejeitada,
            new ConsultarNfceResponse('0', '100', 'Autorizado', '1', '', true, false, false),
        ));

        $pendenteIncerto = new PdvVendaNfce([
            'status' => PdvVendaNfce::STATUS_PENDENTE,
            'xml' => $xmlRuim,
            'motivo_rejeicao' => 'Situacao desconhecida na SEFAZ',
        ]);
        $this->assertFalse(NfceXmlTotaisConsistencia::deveRemontarPorDesconto537($pendenteIncerto));
        $this->assertTrue(NfceXmlTotaisConsistencia::deveRemontarPorDesconto537(
            $pendenteIncerto,
            new ConsultarNfceResponse('0', '217', 'Nao consta', '', '', false, false, false),
        ));
    }

    public function test_xml_corrigido_passa_na_validacao_local(): void
    {
        $xml = '<?xml version="1.0"?><NFe xmlns="http://www.portalfiscal.inf.br/nfe"><infNFe>'
            .'<det nItem="1"><prod><vProd>10.00</vProd><vDesc>1.00</vDesc></prod></det>'
            .'<total><ICMSTot><vProd>10.00</vProd><vDesc>1.00</vDesc><vOutro>0.00</vOutro><vNF>9.00</vNF>'
            .'<vBC>0.00</vBC><vICMS>0.00</vICMS><vPIS>0.00</vPIS><vCOFINS>0.00</vCOFINS></ICMSTot></total>'
            .'<pag><detPag><vPag>9.00</vPag></detPag></pag>'
            .'</infNFe></NFe>';

        $this->assertSame([], NfceXmlTotaisConsistencia::inconsistencias($xml));
        NfceXmlTotaisConsistencia::validarOuFalhar($xml);
        $this->assertTrue(true);
    }

    public function test_f5_rejeitada_e_pendente_217_entram_na_remontagem(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2).'/app/Support/Fiscal/PdvNfceTransmissaoService.php');
        $this->assertStringContainsString('NfceXmlTotaisConsistencia::deveRemontarPorDesconto537($nfce, $consulta)', $src);
        $this->assertStringContainsString('assertConsultaPermiteRegenerar537', $src);
        $this->assertStringContainsString('confirmarSituacao', $src);
        $this->assertLessThan(
            strpos($src, 'deveRemontarPorDesconto537($nfce, $consulta)'),
            strpos($src, 'confirmarSituacao($nfce'),
            'F5 precisa consultar a SEFAZ antes de decidir regenerar o XML.',
        );
        $this->assertStringContainsString('arquivarSeSubstituida', (string) file_get_contents(
            dirname(__DIR__, 2).'/app/Support/Fiscal/PdvNfceEmissionService.php'
        ));
    }
}
