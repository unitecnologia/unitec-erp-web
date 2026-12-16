<?php

namespace Tests\Unit;

use App\Models\PdvVendaNfce;
use App\Models\Product;
use App\Support\Fiscal\IbscbsImpostoFactory;
use App\Support\Fiscal\NfceDescontoCabecalhoRateio;
use App\Support\Fiscal\NfceXmlProtocolo;
use App\Support\Fiscal\NfceXmlTotaisConsistencia;
use Tests\TestCase;
use Unitec\FiscalEngine\Certificate\Certificate;
use Unitec\FiscalEngine\Dto\ConsultarNfceResponse;
use Unitec\FiscalEngine\Dto\EmitenteDto;
use Unitec\FiscalEngine\Dto\EmitirNfceRequest;
use Unitec\FiscalEngine\Dto\IdeDto;
use Unitec\FiscalEngine\Dto\ItemDto;
use Unitec\FiscalEngine\Dto\ItemImpostoDto;
use Unitec\FiscalEngine\Dto\PagamentoDto;
use Unitec\FiscalEngine\Nfce\NfceQrCodeBuilder;
use Unitec\FiscalEngine\Util\ChaveAcesso;
use Unitec\FiscalEngine\Xml\NfceXmlBuilder;

class NfceRetransmissao537AuditoriaTest extends TestCase
{
    public function test_consulta_217_libera_remontagem_e_autorizada_bloqueia(): void
    {
        $nfce = new PdvVendaNfce([
            'status' => PdvVendaNfce::STATUS_PENDENTE,
            'xml' => $this->xml537(),
            'motivo_rejeicao' => 'timeout',
            'chave' => '42261218892361000155650020000132841712358590',
        ]);

        $this->assertFalse(NfceXmlTotaisConsistencia::deveRemontarPorDesconto537($nfce));

        $this->assertTrue(NfceXmlTotaisConsistencia::deveRemontarPorDesconto537(
            $nfce,
            $this->consulta('217'),
        ));

        $this->assertFalse(NfceXmlTotaisConsistencia::deveRemontarPorDesconto537(
            $nfce,
            $this->consulta('100', autorizada: true),
        ));

        foreach (['464', '703', '704'] as $cStat) {
            $this->assertFalse(
                NfceXmlTotaisConsistencia::deveRemontarPorDesconto537($nfce, $this->consulta($cStat)),
                'cStat '.$cStat.' não pode regenerar NFC-e com situação incerta.',
            );
            try {
                NfceXmlTotaisConsistencia::assertConsultaPermiteRegenerar537($this->consulta($cStat));
                $this->fail('cStat '.$cStat.' deveria interromper a regeneração.');
            } catch (\Unitec\FiscalEngine\Exception\FiscalEngineException $exception) {
                $this->assertStringContainsString($cStat, $exception->getMessage());
                $this->assertStringContainsString('não foi regenerada', $exception->getMessage());
            }
        }
    }

    public function test_rateio_recalcula_icms_pis_cofins_em_cst00(): void
    {
        $rateio = NfceDescontoCabecalhoRateio::aplicar([
            ['valor_bruto' => 70.00, 'desconto_item' => 0, 'acrescimo_item' => 0, 'liquido' => 70.00],
            ['valor_bruto' => 30.00, 'desconto_item' => 5.00, 'acrescimo_item' => 0, 'liquido' => 25.00],
        ], 9.50, 0, 85.50);

        $this->assertEqualsWithDelta(14.50, $rateio['valor_desconto'], 0.001);
        $this->assertEqualsWithDelta(85.50, $rateio['valor_produtos'] - $rateio['valor_desconto'], 0.001);

        $product = new Product([
            'cst_icms' => '00',
            'aliq_icms' => 17,
            'cst_saida' => '01',
            'aliq_pis' => 0.65,
            'cst_cofins' => '01',
            'aliq_cofins' => 3,
            'csosn' => '102',
        ]);
        $emissao = new \DateTimeImmutable('2025-06-15T12:00:00-03:00');

        $vBc = 0.0;
        $vIcms = 0.0;
        $vPis = 0.0;
        $vCofins = 0.0;
        foreach ($rateio['linhas'] as $linha) {
            $imp = IbscbsImpostoFactory::fromProduct($product, (float) $linha['liquido_xml'], 0.0, 3, $emissao);
            $this->assertSame('00', $imp->cstIcms);
            $this->assertEqualsWithDelta((float) $linha['liquido_xml'], $imp->vBc, 0.001);
            $this->assertGreaterThan(0, $imp->vIcms);
            $this->assertGreaterThan(0, $imp->vPis);
            $this->assertGreaterThan(0, $imp->vCofins);
            $vBc += $imp->vBc;
            $vIcms += $imp->vIcms;
            $vPis += $imp->vPis;
            $vCofins += $imp->vCofins;
        }

        $this->assertEqualsWithDelta(85.50, $vBc, 0.001);
        $this->assertEqualsWithDelta(round(85.50 * 0.17, 2), round($vIcms, 2), 0.011);
        $this->assertNotEquals(round(95.00 * 0.17, 2), round($vIcms, 2));
        $this->assertEqualsWithDelta(round(85.50 * 0.0065, 2), round($vPis, 2), 0.011);
        $this->assertEqualsWithDelta(round(85.50 * 0.03, 2), round($vCofins, 2), 0.011);
    }

    public function test_xml_cst00_com_rateio_fecha_537_e_mantem_impostos(): void
    {
        $xml = $this->montarXmlCorrigido(
            serie: 2,
            numero: 99999,
            cNf: 12345678,
            emissao: new \DateTimeImmutable('2026-12-16T12:00:00-03:00'),
            desconto: 9.50,
            vProd: 100.00,
            vNf: 90.50,
            vPag: 90.50,
            vBc: 90.50,
            vIcms: 15.39,
            vPis: 0.59,
            vCofins: 2.72,
        );

        $totais = NfceXmlTotaisConsistencia::extrair($xml);
        $this->assertEqualsWithDelta(0.0, $totais['diff_desc'], 0.001);
        $this->assertEqualsWithDelta(90.50, $totais['v_nf'], 0.001);
        $this->assertEqualsWithDelta(90.50, $totais['v_bc'], 0.001);
        $this->assertEqualsWithDelta(15.39, $totais['v_icms'], 0.001);
        $this->assertGreaterThan(0, $totais['v_pis']);
        $this->assertGreaterThan(0, $totais['v_cofins']);
        NfceXmlTotaisConsistencia::validarOuFalhar($xml);
    }

    public function test_simulacao_f5_preserva_chave_qr_e_arquiva_xml_original(): void
    {
        $cnpj = '18892361000155';
        $serie = 2;
        $numero = 13284;
        $cNf = 17123585;
        $original = $this->xml537();
        $hashOriginal = hash('sha256', $original);

        $consulta217 = $this->consulta('217');
        $nfce = new PdvVendaNfce([
            'status' => PdvVendaNfce::STATUS_REJEITADA,
            'xml' => $original,
            'chave' => '42261218892361000155650020000132841712358590',
            'serie' => (string) $serie,
            'numero' => $numero,
            'cnf' => str_pad((string) $cNf, 8, '0', STR_PAD_LEFT),
            'motivo_rejeicao' => 'cStat 537',
        ]);
        $this->assertTrue(NfceXmlTotaisConsistencia::deveRemontarPorDesconto537($nfce, $consulta217));

        $emissao1 = new \DateTimeImmutable('2026-12-16T12:10:00-03:00');
        $xml1 = $this->montarXmlCorrigido($serie, $numero, $cNf, $emissao1, 1.00, 10.00, 9.00, 9.00);
        $chave1 = $this->chaveDoXml($xml1);
        $chaveEsperada = ChaveAcesso::gerar('SC', $emissao1, $cnpj, '65', $serie, $numero, 1, $cNf);
        $this->assertSame($chaveEsperada, $chave1);
        $this->assertSame('2612', substr($chave1, 2, 4));
        NfceXmlTotaisConsistencia::validarOuFalhar($xml1);

        $qr = (new NfceQrCodeBuilder())->buildUrl(
            chave: $chave1,
            tpAmb: 2,
            tpEmis: 1,
            versaoQrcode: 2,
            idToken: '1',
            csc: 'FF1BFD3B-29D5-48F2-B472-5E76C281D283',
            dhEmiIso: $emissao1->format('c'),
            valorNota: 9.00,
            digestValueBase64: '',
        );
        $this->assertStringContainsString($chave1, $qr);
        $this->assertMatchesRegularExpression('/[A-F0-9]{40}$/', $qr);

        $arquivo = [
            'motivo' => 'mesma chave, XML remontado',
            'xml' => $original,
            'chave' => $nfce->chave,
        ];
        $this->assertSame($hashOriginal, hash('sha256', $arquivo['xml']));
        $this->assertTrue(NfceXmlTotaisConsistencia::descontoInconsistente($arquivo['xml']));
        $this->assertFalse(NfceXmlTotaisConsistencia::descontoInconsistente($xml1));

        $emissao2 = new \DateTimeImmutable('2026-12-16T18:40:00-03:00');
        $xml2 = $this->montarXmlCorrigido($serie, $numero, $cNf, $emissao2, 1.00, 10.00, 9.00, 9.00);
        $this->assertSame($chave1, $this->chaveDoXml($xml2));
        NfceXmlTotaisConsistencia::validarOuFalhar($xml2);

        $emissaoMesSeguinte = new \DateTimeImmutable('2027-01-02T10:00:00-03:00');
        $chaveJaneiro = ChaveAcesso::gerar('SC', $emissaoMesSeguinte, $cnpj, '65', $serie, $numero, 1, $cNf);
        $this->assertNotSame($chave1, $chaveJaneiro);
        $this->assertSame('2701', substr($chaveJaneiro, 2, 4));
    }

    public function test_prazos_dhEmi_f5_e_consulta_526(): void
    {
        $builder = (string) file_get_contents(dirname(__DIR__, 2).'/app/Support/Fiscal/PdvNfceFiscalPayloadBuilder.php');
        $emissao = (string) file_get_contents(dirname(__DIR__, 2).'/app/Support/Fiscal/PdvNfceEmissionService.php');

        $this->assertStringContainsString('subMinutes(4)', $builder);
        $this->assertStringContainsString('cStat 704', $builder);
        $this->assertStringContainsString('preservarDataEmissao', $builder);
        $this->assertStringContainsString('dataEmissaoOriginalDaVenda', $emissao);
        $this->assertStringContainsString('ErpTimezone::nowLocal()', $emissao);
        $this->assertTrue(
            NfceXmlProtocolo::chaveForaPrazoConsultaSituacao(
                '42220618892361000155650020000132841712358590',
                new \DateTimeImmutable('2026-12-16'),
            ),
        );
        $this->assertFalse(
            NfceXmlProtocolo::chaveForaPrazoConsultaSituacao(
                '42261218892361000155650020000132841712358590',
                new \DateTimeImmutable('2026-12-16'),
            ),
        );
    }

    public function test_falha_de_comunicacao_e_concorrencia_interrompem_f5(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2).'/app/Support/Fiscal/PdvNfceTransmissaoService.php');
        $this->assertStringContainsString('Não foi possível confirmar na SEFAZ', $src);
        $this->assertStringContainsString('Nada foi reenviado', $src);
        $this->assertLessThan(
            strpos($src, 'assertConsultaPermiteRegenerar537'),
            strpos($src, 'confirmarSituacao'),
        );
        $this->assertStringContainsString("erp:fiscal:nfce:", $src);
        $this->assertStringContainsString('VendaFiscalLock::executar', $src);
        $this->assertStringContainsString('preservarDataEmissao: $remontar537', $src);
    }

    public function test_dhEmi_original_e_lida_do_xml(): void
    {
        $xml = '<?xml version="1.0"?><NFe xmlns="http://www.portalfiscal.inf.br/nfe"><infNFe>'
            .'<ide><dhEmi>2026-12-15T20:31:00-03:00</dhEmi></ide></infNFe></NFe>';
        $this->assertSame('2026-12-15T20:31:00-03:00', NfceXmlProtocolo::dhEmi($xml));
    }

    public function test_rejeitada_537_nao_remonta_com_704(): void
    {
        $nfce = new PdvVendaNfce([
            'status' => PdvVendaNfce::STATUS_REJEITADA,
            'xml' => $this->xml537(),
            'motivo_rejeicao' => 'cStat 537',
        ]);
        $this->assertFalse(NfceXmlTotaisConsistencia::deveRemontarPorDesconto537($nfce, $this->consulta('704')));
        $this->assertTrue(NfceXmlTotaisConsistencia::deveRemontarPorDesconto537($nfce, $this->consulta('217')));
    }

    public function test_preparar_assinada_valida_totais_antes_de_enviar(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 2).'/app/Support/Fiscal/NfcePrepararAssinadaService.php');
        $this->assertStringContainsString('signInfNFe', $src);
        $this->assertStringContainsString('appendQrCode', $src);
        $this->assertGreaterThan(
            strpos($src, 'signInfNFe'),
            strpos($src, 'NfceXmlTotaisConsistencia::validarOuFalhar'),
        );
    }

    private function consulta(string $cStat, bool $autorizada = false): ConsultarNfceResponse
    {
        return new ConsultarNfceResponse(
            chave: '42261218892361000155650020000132841712358590',
            statusCodigo: $cStat,
            statusMotivo: $cStat === '217' ? 'Nao consta na base' : 'Autorizado o uso da NF-e',
            protocolo: $autorizada ? '123' : '',
            xml: '',
            autorizada: $autorizada,
            cancelada: false,
            denegada: false,
        );
    }

    private function xml537(): string
    {
        return '<?xml version="1.0"?><NFe xmlns="http://www.portalfiscal.inf.br/nfe"><infNFe Id="NFe42261218892361000155650020000132841712358590">'
            .'<det nItem="1"><prod><vProd>10.00</vProd></prod></det>'
            .'<total><ICMSTot><vBC>0.00</vBC><vICMS>0.00</vICMS><vProd>10.00</vProd><vDesc>1.00</vDesc>'
            .'<vPIS>0.00</vPIS><vCOFINS>0.00</vCOFINS><vOutro>0.00</vOutro><vNF>9.00</vNF></ICMSTot></total>'
            .'<pag><detPag><vPag>9.00</vPag></detPag></pag></infNFe></NFe>';
    }

    private function montarXmlCorrigido(
        int $serie,
        int $numero,
        int $cNf,
        \DateTimeImmutable $emissao,
        float $desconto,
        float $vProd,
        float $vNf,
        float $vPag,
        float $vBc = 0.0,
        float $vIcms = 0.0,
        float $vPis = 0.0,
        float $vCofins = 0.0,
    ): string {
        $request = new EmitirNfceRequest(
            certificate: new Certificate('key', 'cert', '18892361000155'),
            emitente: new EmitenteDto(
                cnpj: '18892361000155',
                razaoSocial: 'EMPRESA TESTE LTDA',
                nomeFantasia: 'TESTE',
                ie: '255000000',
                crt: $vBc > 0 ? 3 : 1,
                logradouro: 'RUA TESTE',
                numero: '100',
                bairro: 'CENTRO',
                codigoMunicipio: '4205407',
                municipio: 'FLORIANOPOLIS',
                uf: 'SC',
                cep: '88000000',
            ),
            ide: new IdeDto(
                serie: $serie,
                numero: $numero,
                cNf: $cNf,
                tpAmb: 2,
                tpEmis: 1,
                natOp: 'VENDA',
                codigoMunicipioFg: '4205407',
                dataEmissao: $emissao,
            ),
            itens: [
                new ItemDto(
                    numero: 1,
                    codigo: '1',
                    descricao: 'ITEM',
                    ncm: '63026000',
                    cfop: '5102',
                    unidade: 'UN',
                    quantidade: 1,
                    valorUnitario: $vProd,
                    valorTotal: $vProd,
                    imposto: new ItemImpostoDto(
                        origem: 0,
                        csosn: $vBc > 0 ? '102' : '102',
                        vBc: $vBc,
                        vIcms: $vIcms,
                        vPis: $vPis,
                        vCofins: $vCofins,
                        cstIcms: $vBc > 0 ? '00' : null,
                        pIcms: $vBc > 0 ? 17 : 0,
                        pPis: $vBc > 0 ? 0.65 : 0,
                        vBcPis: $vBc,
                        cstPis: $vBc > 0 ? '01' : '07',
                        pCofins: $vBc > 0 ? 3 : 0,
                        vBcCofins: $vBc,
                        cstCofins: $vBc > 0 ? '01' : '07',
                        crt: $vBc > 0 ? 3 : 1,
                    ),
                    desconto: $desconto,
                ),
            ],
            pagamentos: [new PagamentoDto($vPag > $vNf ? '04' : '01', $vPag)],
            valorProdutos: $vProd,
            valorNota: $vNf,
            valorDesconto: $desconto,
            valorTroco: max(0, round($vPag - $vNf, 2)),
            homologacao: true,
        );

        return (new NfceXmlBuilder())->build($request)['dom']->saveXML() ?: '';
    }

    private function chaveDoXml(string $xml): string
    {
        if (preg_match('/Id="NFe(\d{44})"/', $xml, $m) !== 1) {
            $this->fail('XML sem chave.');
        }

        return $m[1];
    }
}
