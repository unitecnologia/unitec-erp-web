<?php

namespace App\Support\Fiscal;

use DOMDocument;
use DOMElement;
use DOMXPath;

/**
 * Corrige ICMSSN500/ICMS60 gerados com vBCSTRet/vICMSSTRet sem pST (falha de schema SEFAZ).
 * Independente do patch em packages/: roda no DOM antes da assinatura.
 */
final class Icmssn500XmlSanitizer
{
    /**
     * @return bool true se o DOM foi alterado
     */
    public static function sanitizeDom(DOMDocument $dom): bool
    {
        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('n', 'http://www.portalfiscal.inf.br/nfe');

        $alterado = false;
        foreach (['ICMSSN500', 'ICMS60'] as $tag) {
            $grupos = $xpath->query('//n:'.$tag);
            if ($grupos === false) {
                continue;
            }
            foreach ($grupos as $grupo) {
                if ($grupo instanceof DOMElement) {
                    $alterado = self::sanitizeGrupoStRetida($grupo) || $alterado;
                    $alterado = self::sanitizeGrupoFcpStRetida($grupo) || $alterado;
                }
            }
        }

        return $alterado;
    }

    /**
     * XML já assinado/gravado ainda tem o defeito de schema? (força remontagem no F5)
     */
    public static function xmlTemStRetidaSemPst(?string $xml): bool
    {
        $nfe = NfceXmlProtocolo::nfe($xml);
        if ($nfe === null || $nfe === '') {
            return false;
        }

        $dom = new DOMDocument;
        if (@$dom->loadXML($nfe) !== true) {
            return false;
        }

        $xpath = new DOMXPath($dom);
        $xpath->registerNamespace('n', 'http://www.portalfiscal.inf.br/nfe');

        foreach (['ICMSSN500', 'ICMS60'] as $tag) {
            $grupos = $xpath->query('//n:'.$tag) ?: [];
            foreach ($grupos as $grupo) {
                if (! $grupo instanceof DOMElement) {
                    continue;
                }
                $vBc = self::child($grupo, 'vBCSTRet');
                $vSt = self::child($grupo, 'vICMSSTRet');
                $pSt = self::child($grupo, 'pST');
                if (($vBc !== null || $vSt !== null) && $pSt === null) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function sanitizeGrupoStRetida(DOMElement $grupo): bool
    {
        $vBc = self::child($grupo, 'vBCSTRet');
        $pSt = self::child($grupo, 'pST');
        $vSub = self::child($grupo, 'vICMSSubstituto');
        $vSt = self::child($grupo, 'vICMSSTRet');

        if ($vBc === null && $vSt === null && $vSub === null) {
            return false;
        }

        if ($pSt !== null) {
            return false;
        }

        $vBcVal = self::money($vBc);
        $vStVal = self::money($vSt);
        $vSubVal = self::money($vSub);

        // Sequência “vazia” (0.00 sem pST): remove — schema PL_010f trata o bloco como opcional.
        if ($vBcVal <= 0.0 && $vStVal <= 0.0 && $vSubVal <= 0.0) {
            foreach ([$vBc, $vSub, $vSt] as $node) {
                if ($node instanceof DOMElement) {
                    $grupo->removeChild($node);
                }
            }

            return true;
        }

        // Há ST retida real sem pST: pST é obrigatório na sequência.
        // Não inventa alíquota (vICMSSTRet/vBCSTRet); 0.0000 = valor fiscal ausente no XML.
        $pStEl = $grupo->ownerDocument?->createElementNS(
            $grupo->namespaceURI ?: 'http://www.portalfiscal.inf.br/nfe',
            'pST',
        );
        if (! $pStEl instanceof DOMElement) {
            return false;
        }
        $pStEl->nodeValue = '0.0000';
        $ref = $vSub ?? $vSt;
        if ($ref instanceof DOMElement) {
            $grupo->insertBefore($pStEl, $ref);
        } else {
            $grupo->appendChild($pStEl);
        }

        return true;
    }

    private static function sanitizeGrupoFcpStRetida(DOMElement $grupo): bool
    {
        $vBc = self::child($grupo, 'vBCFCPSTRet');
        $p = self::child($grupo, 'pFCPSTRet');
        $v = self::child($grupo, 'vFCPSTRet');

        if ($v === null && $vBc === null && $p === null) {
            return false;
        }

        $vBcVal = self::money($vBc);
        $pVal = self::money($p);
        $vVal = self::money($v);

        // Bloco incompleto só com zeros: remove.
        if ($vVal <= 0.0 && $vBcVal <= 0.0 && $pVal <= 0.0) {
            $changed = false;
            foreach ([$vBc, $p, $v] as $node) {
                if ($node instanceof DOMElement) {
                    $grupo->removeChild($node);
                    $changed = true;
                }
            }

            return $changed;
        }

        // Sequência presente: garante os três campos na ordem do XSD.
        $ns = $grupo->namespaceURI ?: 'http://www.portalfiscal.inf.br/nfe';
        $doc = $grupo->ownerDocument;
        if ($doc === null) {
            return false;
        }

        $changed = false;
        if ($vBc === null) {
            $el = $doc->createElementNS($ns, 'vBCFCPSTRet');
            $el->nodeValue = number_format(max(0, $vBcVal), 2, '.', '');
            $ref = $p ?? $v;
            if ($ref instanceof DOMElement) {
                $grupo->insertBefore($el, $ref);
            } else {
                $grupo->appendChild($el);
            }
            $changed = true;
        }
        if ($p === null) {
            $el = $doc->createElementNS($ns, 'pFCPSTRet');
            $el->nodeValue = number_format(max(0, $pVal), 4, '.', '');
            $ref = self::child($grupo, 'vFCPSTRet');
            if ($ref instanceof DOMElement) {
                $grupo->insertBefore($el, $ref);
            } else {
                $grupo->appendChild($el);
            }
            $changed = true;
        }
        if ($v === null) {
            $el = $doc->createElementNS($ns, 'vFCPSTRet');
            $el->nodeValue = number_format(max(0, $vVal), 2, '.', '');
            $grupo->appendChild($el);
            $changed = true;
        }

        return $changed;
    }

    private static function child(DOMElement $parent, string $localName): ?DOMElement
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->localName === $localName) {
                return $child;
            }
        }

        return null;
    }

    private static function money(?DOMElement $el): float
    {
        if ($el === null) {
            return 0.0;
        }

        return round((float) str_replace(',', '.', trim($el->textContent)), 2);
    }

}
