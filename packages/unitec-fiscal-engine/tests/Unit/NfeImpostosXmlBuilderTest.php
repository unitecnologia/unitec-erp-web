<?php

declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Unitec\FiscalEngine\Certificate\Certificate;
use Unitec\FiscalEngine\Dto\EmitenteDto;
use Unitec\FiscalEngine\Dto\EmitirNfeRequest;
use Unitec\FiscalEngine\Dto\IdeDto;
use Unitec\FiscalEngine\Dto\ItemDto;
use Unitec\FiscalEngine\Dto\ItemImpostoDto;
use Unitec\FiscalEngine\Dto\NfeDestinatarioDto;
use Unitec\FiscalEngine\Dto\PagamentoDto;
use Unitec\FiscalEngine\Xml\NfeXmlBuilder;

final class NfeImpostosXmlBuilderTest extends TestCase
{
    public function test_inclui_icms_ipi_pis_cofins_no_item_e_totais(): void
    {
        $builder = new NfeXmlBuilder();
        $request = new EmitirNfeRequest(
            certificate: new Certificate('key', 'cert', '22469772000100'),
            emitente: new EmitenteDto(
                cnpj: '22469772000100',
                razaoSocial: 'EMPRESA TESTE LTDA',
                nomeFantasia: 'EMPRESA TESTE',
                ie: '255000000',
                crt: 1,
                logradouro: 'RUA TESTE',
                numero: '100',
                bairro: 'CENTRO',
                codigoMunicipio: '4205407',
                municipio: 'FLORIANOPOLIS',
                uf: 'SC',
                cep: '88000000',
            ),
            ide: new IdeDto(
                serie: 1,
                numero: 3,
                cNf: 12345680,
                tpAmb: 2,
                tpEmis: 1,
                natOp: 'VENDA',
                codigoMunicipioFg: '4205407',
                dataEmissao: new \DateTimeImmutable('2026-07-12T10:00:00-03:00'),
            ),
            destinatario: new NfeDestinatarioDto(
                cpf: '12345678909',
                cnpj: null,
                nome: 'CLIENTE TESTE',
                logradouro: 'RUA A',
                numero: '10',
                bairro: 'CENTRO',
                codigoMunicipio: '4205407',
                municipio: 'FLORIANOPOLIS',
                uf: 'SC',
                cep: '88000000',
                indIeDest: 9,
            ),
            itens: [
                new ItemDto(
                    numero: 1,
                    codigo: '1',
                    descricao: 'PRODUTO IMPOSTOS',
                    ncm: '84713012',
                    cfop: '5102',
                    unidade: 'UN',
                    quantidade: 1,
                    valorUnitario: 120,
                    valorTotal: 120,
                    imposto: new ItemImpostoDto(
                        origem: 0,
                        csosn: '102',
                        vBc: 120,
                        vIcms: 14.4,
                        vPis: 1.98,
                        vCofins: 9.12,
                        vTotTrib: 0,
                        pIcms: 12,
                        pPis: 1.65,
                        vBcPis: 120,
                        cstPis: '01',
                        pCofins: 7.6,
                        vBcCofins: 120,
                        cstCofins: '01',
                        vIpi: 14.4,
                        pIpi: 12,
                        vBcIpi: 120,
                        cstIpi: '99',
                        crt: 1,
                    ),
                ),
            ],
            valorProdutos: 120,
            valorNota: 120,
            idDest: 1,
            indFinal: 1,
            finNFe: 1,
            modFrete: 9,
            pagamentos: [new PagamentoDto('01', 120)],
            homologacao: true,
        );

        $built = $builder->build($request);
        $xml = $built['dom']->saveXML() ?: '';

        $this->assertStringContainsString('<ICMSSN900>', $xml);
        $this->assertStringContainsString('<modBC>3</modBC>', $xml);
        $this->assertStringContainsString('<vBC>120.00</vBC>', $xml);
        $this->assertStringContainsString('<pICMS>12.0000</pICMS>', $xml);
        $this->assertStringContainsString('<vICMS>14.40</vICMS>', $xml);
        $this->assertStringContainsString('<IPITrib>', $xml);
        $this->assertStringContainsString('<vIPI>14.40</vIPI>', $xml);
        $this->assertMatchesRegularExpression(
            '/<IPI><cEnq>999<\/cEnq><IPITrib><CST>99<\/CST><vBC>120\.00<\/vBC><pIPI>12\.00<\/pIPI><vIPI>14\.40<\/vIPI><\/IPITrib><\/IPI>/',
            $xml,
        );
        $this->assertStringContainsString('<PISAliq>', $xml);
        $this->assertStringContainsString('<vPIS>1.98</vPIS>', $xml);
        $this->assertStringContainsString('<COFINSAliq>', $xml);
        $this->assertStringContainsString('<vCOFINS>9.12</vCOFINS>', $xml);
        $this->assertStringContainsString('<vPIS>1.98</vPIS>', $xml);
        $this->assertSame(14.4, $built['valorIcms']);
    }

    public function test_icmssn900_nao_emite_campos_icms_parciais(): void
    {
        $builder = new NfeXmlBuilder();
        $request = $this->makeSimpleNfeRequest(new ItemImpostoDto(
            origem: 0,
            csosn: '102',
            vBc: 0,
            vIcms: 0,
            pIcms: 12,
            crt: 1,
            cstPis: '07',
            cstCofins: '07',
        ));

        $built = $builder->build($request);
        $xml = $built['dom']->saveXML() ?: '';

        $this->assertMatchesRegularExpression(
            '/<ICMSSN900><orig>0<\/orig><CSOSN>900<\/CSOSN><\/ICMSSN900>/',
            $xml,
        );
        $this->assertStringNotContainsString('<modBC>', $xml);
        $this->assertStringNotContainsString('<pICMS>', $xml);
    }

    public function test_icmssn102_com_base_sem_icms_nao_soma_vbc_no_total(): void
    {
        $builder = new NfeXmlBuilder();
        $request = $this->makeSimpleNfeRequest(new ItemImpostoDto(
            origem: 0,
            csosn: '102',
            vBc: 45.5,
            vIcms: 0,
            pIcms: 0,
            crt: 1,
            cstPis: '07',
            cstCofins: '07',
        ));

        $built = $builder->build($request);
        $xml = $built['dom']->saveXML() ?: '';

        $this->assertStringContainsString('<ICMSSN900>', $xml);
        $this->assertStringNotContainsString('<modBC>', $xml);
        $this->assertMatchesRegularExpression(
            '/<ICMSTot>.*?<vBC>0\.00<\/vBC>.*?<\/ICMSTot>/s',
            $xml,
        );
        $this->assertSame(0.0, $built['valorIcms']);
    }

    public function test_icms20_emite_p_red_bc_antes_de_vbc(): void
    {
        $builder = new NfeXmlBuilder();
        $request = $this->makeSimpleNfeRequest(new ItemImpostoDto(
            origem: 0,
            csosn: '102',
            vBc: 70.59,
            vIcms: 12.00,
            pIcms: 17,
            cstIcms: '20',
            crt: 3,
            pRedBc: 29.412,
            modBc: '3',
            cstPis: '07',
            cstCofins: '07',
        ));

        $built = $builder->build($request);
        $xml = $built['dom']->saveXML() ?: '';

        $this->assertStringContainsString('<ICMS20>', $xml);
        $this->assertMatchesRegularExpression(
            '/<ICMS20>.*?<modBC>3<\/modBC><pRedBC>29\.4120<\/pRedBC><vBC>70\.59<\/vBC><pICMS>17\.0000<\/pICMS><vICMS>12\.00<\/vICMS>.*?<\/ICMS20>/s',
            $xml,
        );
    }

    public function test_icmssn500_sem_st_retida_omite_sequencia_vicmsstret(): void
    {
        $builder = new NfeXmlBuilder();
        $request = $this->makeSimpleNfeRequest(new ItemImpostoDto(
            origem: 0,
            csosn: '500',
            crt: 1,
            cstPis: '07',
            cstCofins: '07',
        ));

        $xml = $builder->build($request)['dom']->saveXML() ?: '';

        $this->assertMatchesRegularExpression(
            '/<ICMSSN500><orig>0<\/orig><CSOSN>500<\/CSOSN><\/ICMSSN500>/',
            $xml,
        );
        $this->assertStringNotContainsString('<vBCSTRet>', $xml);
        $this->assertStringNotContainsString('<pST>', $xml);
        $this->assertStringNotContainsString('<vICMSSTRet>', $xml);
    }

    public function test_icmssn500_com_st_retida_emite_pst_antes_de_vicmsstret(): void
    {
        $builder = new NfeXmlBuilder();
        $request = $this->makeSimpleNfeRequest(new ItemImpostoDto(
            origem: 0,
            csosn: '500',
            crt: 1,
            cstPis: '07',
            cstCofins: '07',
            vBcStRet: 1400.00,
            pStRet: 20.0,
            vIcmsSubstituto: 120.00,
            vIcmsStRet: 132.00,
        ));

        $xml = $builder->build($request)['dom']->saveXML() ?: '';

        $this->assertMatchesRegularExpression(
            '/<ICMSSN500><orig>0<\/orig><CSOSN>500<\/CSOSN>'
            .'<vBCSTRet>1400\.00<\/vBCSTRet><pST>20\.0000<\/pST>'
            .'<vICMSSubstituto>120\.00<\/vICMSSubstituto><vICMSSTRet>132\.00<\/vICMSSTRet>'
            .'<\/ICMSSN500>/',
            $xml,
        );
    }

    public function test_icms60_com_st_retida_sem_pst_ainda_emite_pst_obrigatorio(): void
    {
        $builder = new NfeXmlBuilder();
        $request = $this->makeSimpleNfeRequest(new ItemImpostoDto(
            origem: 0,
            csosn: '102',
            cstIcms: '60',
            crt: 3,
            cstPis: '07',
            cstCofins: '07',
            vBcStRet: 100.00,
            pStRet: 0.0,
            vIcmsStRet: 18.00,
        ));

        $xml = $builder->build($request)['dom']->saveXML() ?: '';

        $this->assertMatchesRegularExpression(
            '/<ICMS60><orig>0<\/orig><CST>60<\/CST>'
            .'<vBCSTRet>100\.00<\/vBCSTRet><pST>0\.0000<\/pST><vICMSSTRet>18\.00<\/vICMSSTRet>'
            .'<\/ICMS60>/',
            $xml,
        );
    }

    public function test_icmssn900_emite_p_red_bc_depois_de_vbc(): void
    {
        $builder = new NfeXmlBuilder();
        $request = $this->makeSimpleNfeRequest(new ItemImpostoDto(
            origem: 4,
            csosn: '900',
            vBc: 245.94,
            vIcms: 41.81,
            pIcms: 17,
            crt: 4,
            pRedBc: 29.412,
            modBc: '3',
            cstPis: '07',
            cstCofins: '07',
        ));

        $built = $builder->build($request);
        $xml = $built['dom']->saveXML() ?: '';

        $this->assertStringContainsString('<ICMSSN900>', $xml);
        $this->assertMatchesRegularExpression(
            '/<ICMSSN900><orig>4<\/orig><CSOSN>900<\/CSOSN><modBC>3<\/modBC><vBC>245\.94<\/vBC><pRedBC>29\.4120<\/pRedBC><pICMS>17\.0000<\/pICMS><vICMS>41\.81<\/vICMS><\/ICMSSN900>/s',
            $xml,
        );
    }

    public function test_csosn900_ipi_zerado_cst_53_nao_gera_ipitrib(): void
    {
        $builder = new NfeXmlBuilder();
        $request = $this->makeSimpleNfeRequest(new ItemImpostoDto(
            origem: 0,
            csosn: '900',
            crt: 1,
            cstPis: '07',
            cstCofins: '07',
            cstIpi: '53',
            vBcIpi: 120,
            pIpi: 0,
            vIpi: 0,
        ));

        $xml = $builder->build($request)['dom']->saveXML() ?: '';

        $this->assertStringContainsString('<ICMSSN900>', $xml);
        $this->assertStringNotContainsString('<IPITrib>', $xml);
        $this->assertStringNotContainsString('<impostoDevol>', $xml);
        $this->assertMatchesRegularExpression(
            '/<IPI><cEnq>999<\/cEnq><IPINT><CST>53<\/CST><\/IPINT><\/IPI>/',
            $xml,
        );
        $this->assertMatchesRegularExpression('/<vIPI>0\.00<\/vIPI>/', $xml);
        $this->assertMatchesRegularExpression('/<vIPIDevol>0\.00<\/vIPIDevol>/', $xml);
    }

    public function test_cst_ipi_53_com_valor_nao_usa_ipitrib(): void
    {
        $builder = new NfeXmlBuilder();
        $request = $this->makeSimpleNfeRequest(new ItemImpostoDto(
            origem: 0,
            csosn: '900',
            crt: 1,
            cstPis: '07',
            cstCofins: '07',
            cstIpi: '053',
            vIpi: 5,
            pIpi: 5,
            vBcIpi: 100,
        ));

        $xml = $builder->build($request)['dom']->saveXML() ?: '';

        $this->assertStringNotContainsString('<IPITrib>', $xml);
        $this->assertStringNotContainsString('<impostoDevol>', $xml);
        $this->assertMatchesRegularExpression(
            '/<IPI><cEnq>999<\/cEnq><IPINT><CST>53<\/CST><\/IPINT><\/IPI>/',
            $xml,
        );
        $this->assertMatchesRegularExpression('/<vIPI>5\.00<\/vIPI>/', $xml);
        $this->assertMatchesRegularExpression('/<vIPIDevol>0\.00<\/vIPIDevol>/', $xml);
    }

    public function test_cst_ipi_53_com_enq_do_produto_gera_ipint(): void
    {
        $builder = new NfeXmlBuilder();
        $request = $this->makeSimpleNfeRequest(new ItemImpostoDto(
            origem: 0,
            csosn: '900',
            crt: 1,
            cstPis: '07',
            cstCofins: '07',
            cstIpi: '53',
            cEnqIpi: '301',
            vIpi: 0,
            pIpi: 5,
            vBcIpi: 0,
        ));

        $xml = $builder->build($request)['dom']->saveXML() ?: '';

        $this->assertStringNotContainsString('<IPITrib>', $xml);
        $this->assertMatchesRegularExpression(
            '/<IPI><cEnq>301<\/cEnq><IPINT><CST>53<\/CST><\/IPINT><\/IPI>/',
            $xml,
        );
    }

    public function test_ipi_tributado_zerado_no_xml_inclui_cenq_e_campos(): void
    {
        $builder = new NfeXmlBuilder();
        $request = $this->makeSimpleNfeRequest(new ItemImpostoDto(
            origem: 0,
            csosn: '900',
            crt: 1,
            cstPis: '07',
            cstCofins: '07',
            cstIpi: '99',
            cEnqIpi: '999',
            vBcIpi: 80,
            pIpi: 0,
            vIpi: 1.5,
        ));

        $xml = $builder->build($request)['dom']->saveXML() ?: '';

        $this->assertMatchesRegularExpression(
            '/<IPI><cEnq>999<\/cEnq><IPITrib><CST>99<\/CST><vBC>80\.00<\/vBC><pIPI>0\.00<\/pIPI><vIPI>1\.50<\/vIPI><\/IPITrib><\/IPI>/',
            $xml,
        );
        $this->assertStringNotContainsString('<impostoDevol>', $xml);
    }

    public function test_cst_53_zerado_com_cenq_999_gera_ipint(): void
    {
        $builder = new NfeXmlBuilder();
        $request = $this->makeSimpleNfeRequest(new ItemImpostoDto(
            origem: 0,
            csosn: '900',
            crt: 1,
            cstPis: '07',
            cstCofins: '07',
            cstIpi: '53',
            cEnqIpi: '999',
            vBcIpi: 0,
            pIpi: 0,
            vIpi: 0,
        ));

        $xml = $builder->build($request)['dom']->saveXML() ?: '';

        $this->assertStringNotContainsString('<IPITrib>', $xml);
        $this->assertMatchesRegularExpression(
            '/<IPI><cEnq>999<\/cEnq><IPINT><CST>53<\/CST><\/IPINT><\/IPI>/',
            $xml,
        );
    }

    public function test_cst_99_zerado_mantem_ipitrib_da_operacao(): void
    {
        $builder = new NfeXmlBuilder();
        $request = $this->makeSimpleNfeRequest(new ItemImpostoDto(
            origem: 0,
            csosn: '900',
            crt: 1,
            cstPis: '07',
            cstCofins: '07',
            cstIpi: '99',
            vBcIpi: 0,
            pIpi: 0,
            vIpi: 0,
        ));

        $xml = $builder->build($request)['dom']->saveXML() ?: '';

        $this->assertMatchesRegularExpression(
            '/<IPI><cEnq>999<\/cEnq><IPITrib><CST>99<\/CST><vBC>0\.00<\/vBC><pIPI>0\.00<\/pIPI><vIPI>0\.00<\/vIPI><\/IPITrib><\/IPI>/',
            $xml,
        );
    }

    public function test_sem_cst_ipi_e_sem_valor_nao_gera_grupo(): void
    {
        $builder = new NfeXmlBuilder();
        $request = $this->makeSimpleNfeRequest(new ItemImpostoDto(
            origem: 0,
            csosn: '900',
            crt: 1,
            cstPis: '07',
            cstCofins: '07',
        ));

        $xml = $builder->build($request)['dom']->saveXML() ?: '';

        $this->assertStringNotContainsString('<IPI>', $xml);
        $this->assertStringNotContainsString('<impostoDevol>', $xml);
    }

    public function test_devolucao_cst_53_leva_ipi_para_imposto_devol_sem_duplicar(): void
    {
        $builder = new NfeXmlBuilder();
        $request = $this->makeSimpleNfeRequest(
            new ItemImpostoDto(
                origem: 0,
                csosn: '900',
                crt: 1,
                cstPis: '07',
                cstCofins: '07',
                cstIpi: '53',
                vIpi: 0,
                pIpi: 0,
                vBcIpi: 0,
                vIpiDevol: 22.49,
                pDevol: 100,
            ),
            finNFe: 4,
            valorUnitario: 540.64,
            desconto: 108.13,
            valorNota: 455.00,
        );

        $xml = $builder->build($request)['dom']->saveXML() ?: '';

        $this->assertMatchesRegularExpression(
            '/<IPI><cEnq>999<\/cEnq><IPINT><CST>53<\/CST><\/IPINT><\/IPI>/',
            $xml,
        );
        $this->assertStringNotContainsString('<IPITrib>', $xml);
        $this->assertStringNotContainsString('<vIPI>22.49</vIPI>', $xml);
        $this->assertMatchesRegularExpression(
            '/<impostoDevol><pDevol>100\.00<\/pDevol><IPI><vIPIDevol>22\.49<\/vIPIDevol><\/IPI><\/impostoDevol>/',
            $xml,
        );
        $this->assertSame(2, preg_match_all('/<vIPIDevol>22\.49<\/vIPIDevol>/', $xml));
        $this->assertMatchesRegularExpression('/<vIPI>0\.00<\/vIPI>/', $xml);
        $this->assertMatchesRegularExpression('/<vNF>455\.00<\/vNF>/', $xml);
    }

    public function test_devolucao_cst_99_preserva_cst_e_nao_soma_ipi_duas_vezes(): void
    {
        $builder = new NfeXmlBuilder();
        $request = $this->makeSimpleNfeRequest(
            new ItemImpostoDto(
                origem: 0,
                csosn: '900',
                crt: 1,
                cstPis: '07',
                cstCofins: '07',
                cstIpi: '99',
                vIpi: 0,
                pIpi: 0,
                vBcIpi: 0,
                vIpiDevol: 22.49,
                pDevol: 20,
            ),
            finNFe: 4,
            valorUnitario: 540.64,
            desconto: 108.13,
            valorNota: 455.00,
        );

        $xml = $builder->build($request)['dom']->saveXML() ?: '';

        $this->assertMatchesRegularExpression(
            '/<IPITrib><CST>99<\/CST><vBC>0\.00<\/vBC><pIPI>0\.00<\/pIPI><vIPI>0\.00<\/vIPI><\/IPITrib>/',
            $xml,
        );
        $this->assertStringNotContainsString('<vIPI>22.49</vIPI>', $xml);
        $this->assertMatchesRegularExpression(
            '/<impostoDevol><pDevol>20\.00<\/pDevol><IPI><vIPIDevol>22\.49<\/vIPIDevol><\/IPI><\/impostoDevol>/',
            $xml,
        );
        $this->assertMatchesRegularExpression('/<vIPIDevol>22\.49<\/vIPIDevol>/', $xml);
        $this->assertMatchesRegularExpression('/<vNF>455\.00<\/vNF>/', $xml);
        $this->assertStringNotContainsString('<vNF>477.49</vNF>', $xml);
    }

    /**
     * @param  list<ItemDto>|ItemImpostoDto  $itensOrImposto
     */
    private function makeSimpleNfeRequest(
        ItemImpostoDto|array $itensOrImposto,
        int $finNFe = 1,
        float $valorUnitario = 120.0,
        float $desconto = 0.0,
        ?float $valorNota = null,
    ): EmitirNfeRequest {
        $imposto = $itensOrImposto instanceof ItemImpostoDto
            ? $itensOrImposto
            : $itensOrImposto[0]->imposto;

        $valorProdutos = round($valorUnitario, 2);
        $valorNota ??= round($valorProdutos - $desconto, 2);

        return new EmitirNfeRequest(
            certificate: new Certificate('key', 'cert', '22469772000100'),
            emitente: new EmitenteDto(
                cnpj: '22469772000100',
                razaoSocial: 'EMPRESA TESTE LTDA',
                nomeFantasia: 'EMPRESA TESTE',
                ie: '255000000',
                crt: 1,
                logradouro: 'RUA TESTE',
                numero: '100',
                bairro: 'CENTRO',
                codigoMunicipio: '4205407',
                municipio: 'FLORIANOPOLIS',
                uf: 'SC',
                cep: '88000000',
            ),
            ide: new IdeDto(
                serie: 1,
                numero: 3,
                cNf: 12345680,
                tpAmb: 2,
                tpEmis: 1,
                natOp: 'VENDA',
                codigoMunicipioFg: '4205407',
                dataEmissao: new \DateTimeImmutable('2026-07-12T10:00:00-03:00'),
            ),
            destinatario: new NfeDestinatarioDto(
                cpf: '12345678909',
                cnpj: null,
                nome: 'CLIENTE TESTE',
                logradouro: 'RUA A',
                numero: '10',
                bairro: 'CENTRO',
                codigoMunicipio: '4205407',
                municipio: 'FLORIANOPOLIS',
                uf: 'SC',
                cep: '88000000',
                indIeDest: 9,
            ),
            itens: [
                new ItemDto(
                    numero: 1,
                    codigo: '1',
                    descricao: 'PRODUTO IMPOSTOS',
                    ncm: '84713012',
                    cfop: '5102',
                    unidade: 'UN',
                    quantidade: 1,
                    valorUnitario: $valorUnitario,
                    valorTotal: $valorProdutos,
                    imposto: $imposto,
                    desconto: $desconto,
                ),
            ],
            valorProdutos: $valorProdutos,
            valorNota: $valorNota,
            valorDesconto: $desconto,
            idDest: 1,
            indFinal: 1,
            finNFe: $finNFe,
            modFrete: 9,
            pagamentos: [new PagamentoDto('01', $valorNota)],
            homologacao: true,
        );
    }
}
