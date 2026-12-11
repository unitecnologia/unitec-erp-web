<?php

namespace Tests\Unit;

use App\Support\Fiscal\Icmssn500XmlSanitizer;
use DOMDocument;
use PHPUnit\Framework\TestCase;

class Icmssn500XmlSanitizerTest extends TestCase
{
    public function test_remove_vicmsstret_zerado_sem_pst(): void
    {
        $dom = $this->domWithIcmssn500(<<<'XML'
<ICMSSN500 xmlns="http://www.portalfiscal.inf.br/nfe">
  <orig>0</orig>
  <CSOSN>500</CSOSN>
  <vBCSTRet>0.00</vBCSTRet>
  <vICMSSTRet>0.00</vICMSSTRet>
</ICMSSN500>
XML);

        $this->assertTrue(Icmssn500XmlSanitizer::sanitizeDom($dom));
        $xml = $dom->saveXML() ?: '';
        $this->assertStringContainsString('<CSOSN>500</CSOSN>', $xml);
        $this->assertStringNotContainsString('<vBCSTRet>', $xml);
        $this->assertStringNotContainsString('<vICMSSTRet>', $xml);
        $this->assertStringNotContainsString('<pST>', $xml);
    }

    public function test_insere_pst_quando_st_retida_real_sem_pst(): void
    {
        $dom = $this->domWithIcmssn500(<<<'XML'
<ICMSSN500 xmlns="http://www.portalfiscal.inf.br/nfe">
  <orig>0</orig>
  <CSOSN>500</CSOSN>
  <vBCSTRet>1400.00</vBCSTRet>
  <vICMSSubstituto>120.00</vICMSSubstituto>
  <vICMSSTRet>132.00</vICMSSTRet>
</ICMSSN500>
XML);

        $this->assertTrue(Icmssn500XmlSanitizer::sanitizeDom($dom));
        $xml = $dom->saveXML() ?: '';
        // pST obrigatório no schema; sem alíquota fiscal no XML não inventa (fica 0.0000).
        $this->assertMatchesRegularExpression(
            '/<vBCSTRet>1400\.00<\/vBCSTRet><pST>0\.0000<\/pST><vICMSSubstituto>120\.00<\/vICMSSubstituto><vICMSSTRet>132\.00<\/vICMSSTRet>/',
            preg_replace('/\s+/', '', $xml) ?? '',
        );
    }

    public function test_detecta_xml_assinado_com_defeito_de_schema(): void
    {
        $xml = '<?xml version="1.0"?><NFe xmlns="http://www.portalfiscal.inf.br/nfe"><infNFe>'
            .'<det><imposto><ICMS><ICMSSN500><orig>0</orig><CSOSN>500</CSOSN>'
            .'<vBCSTRet>0.00</vBCSTRet><vICMSSTRet>0.00</vICMSSTRet>'
            .'</ICMSSN500></ICMS></imposto></det></infNFe></NFe>';

        $this->assertTrue(Icmssn500XmlSanitizer::xmlTemStRetidaSemPst($xml));
    }

    public function test_nao_altera_sequencia_completa(): void
    {
        $dom = $this->domWithIcmssn500(<<<'XML'
<ICMSSN500 xmlns="http://www.portalfiscal.inf.br/nfe">
  <orig>0</orig>
  <CSOSN>500</CSOSN>
  <vBCSTRet>100.00</vBCSTRet>
  <pST>18.0000</pST>
  <vICMSSTRet>18.00</vICMSSTRet>
</ICMSSN500>
XML);

        $this->assertFalse(Icmssn500XmlSanitizer::sanitizeDom($dom));
        $xml = $dom->saveXML() ?: '';
        $this->assertStringContainsString('<pST>18.0000</pST>', $xml);
    }

    private function domWithIcmssn500(string $fragment): DOMDocument
    {
        $dom = new DOMDocument('1.0', 'UTF-8');
        $dom->loadXML(
            '<?xml version="1.0" encoding="UTF-8"?>'
            .'<NFe xmlns="http://www.portalfiscal.inf.br/nfe"><infNFe><det><imposto><ICMS>'
            .$fragment
            .'</ICMS></imposto></det></infNFe></NFe>'
        );

        return $dom;
    }
}
