<?php

namespace App\Support\Erp\Nfce;

use App\Models\PdvVenda;
use App\Models\PdvVendaNfce;
use App\Support\Erp\Pdv\PdvDavCupomLayout;
use DOMDocument;
use DOMElement;

/**
 * Totais impressos do DANFE NFC-e a partir do XML já gravado.
 * Não lê itens, não recalcula tributo e não estima valor ausente.
 */
final class NfceDanfeXmlRtcTotais
{
    public const TITULO = 'TRIBUTOS MERAMENTE INFORMATIVOS';

    public const SUBTITULO = '(Já incluídos no valor a pagar)';

    /**
     * @return array{
     *     tem_reforma: bool,
     *     v_nf: float|null,
     *     v_nf_tot: float|null,
     *     v_prod: float|null,
     *     v_desc: float|null,
     *     v_frete: float|null,
     *     v_seg: float|null,
     *     v_outro: float|null,
     *     v_troco: float|null,
     *     itens: list<array{rotulo: string, valor: float}>,
     *     linhas: list<string>
     * }
     */
    public static function vazio(): array
    {
        return [
            'tem_reforma' => false,
            'v_nf' => null,
            'v_nf_tot' => null,
            'v_prod' => null,
            'v_desc' => null,
            'v_frete' => null,
            'v_seg' => null,
            'v_outro' => null,
            'v_troco' => null,
            'itens' => [],
            'linhas' => [],
        ];
    }

    /**
     * @return array{
     *     tem_reforma: bool,
     *     v_nf: float|null,
     *     v_nf_tot: float|null,
     *     v_prod: float|null,
     *     v_desc: float|null,
     *     v_frete: float|null,
     *     v_seg: float|null,
     *     v_outro: float|null,
     *     v_troco: float|null,
     *     itens: list<array{rotulo: string, valor: float}>,
     *     linhas: list<string>
     * }
     */
    public static function fromDocumento(?PdvVendaNfce $documento, ?int $charsPerLine = null): array
    {
        if ($documento === null || $documento->simulada) {
            return self::vazio();
        }

        return self::fromXml((string) ($documento->xml ?? ''), $charsPerLine);
    }

    /**
     * @return array{
     *     tem_reforma: bool,
     *     v_nf: float|null,
     *     v_nf_tot: float|null,
     *     v_prod: float|null,
     *     v_desc: float|null,
     *     v_frete: float|null,
     *     v_seg: float|null,
     *     v_outro: float|null,
     *     v_troco: float|null,
     *     itens: list<array{rotulo: string, valor: float}>,
     *     linhas: list<string>
     * }
     */
    public static function fromXml(?string $xml, ?int $charsPerLine = null): array
    {
        $xml = trim((string) $xml);
        if ($xml === '') {
            return self::vazio();
        }

        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return self::vazio();
        }

        $infNFe = $dom->getElementsByTagName('infNFe')->item(0);
        if (! $infNFe instanceof DOMElement) {
            return self::vazio();
        }

        $total = self::firstChild($infNFe, 'total');
        if (! $total instanceof DOMElement) {
            return self::vazio();
        }

        $icmsTot = self::firstChild($total, 'ICMSTot');
        $ibscbsTot = self::firstChild($total, 'IBSCBSTot');
        $isTot = self::firstChild($total, 'ISTot');
        $pag = self::firstChild($infNFe, 'pag');

        $itens = self::itensInformados($ibscbsTot, $isTot);
        $w = PdvDavCupomLayout::width($charsPerLine);

        return [
            'tem_reforma' => $itens !== [],
            'v_nf' => $icmsTot instanceof DOMElement ? self::moneyOrNull(self::childText($icmsTot, 'vNF')) : null,
            'v_nf_tot' => self::moneyOrNull(self::childText($total, 'vNFTot')),
            'v_prod' => $icmsTot instanceof DOMElement ? self::moneyOrNull(self::childText($icmsTot, 'vProd')) : null,
            'v_desc' => $icmsTot instanceof DOMElement ? self::moneyOrNull(self::childText($icmsTot, 'vDesc')) : null,
            'v_frete' => $icmsTot instanceof DOMElement ? self::moneyOrNull(self::childText($icmsTot, 'vFrete')) : null,
            'v_seg' => $icmsTot instanceof DOMElement ? self::moneyOrNull(self::childText($icmsTot, 'vSeg')) : null,
            'v_outro' => $icmsTot instanceof DOMElement ? self::moneyOrNull(self::childText($icmsTot, 'vOutro')) : null,
            'v_troco' => $pag instanceof DOMElement ? self::moneyOrNull(self::childText($pag, 'vTroco')) : null,
            'itens' => $itens,
            'linhas' => self::linhasBobina($itens, $w),
        ];
    }

    /**
     * Origem única da impressão: XML quando o campo existe (inclusive zero); senão a venda.
     * Valor a pagar: vNFTot, depois vNF, depois o total cobrado. IBS/CBS/IS não entram de novo.
     *
     * @return array{
     *     subtotal: float,
     *     desconto: float,
     *     acrescimo: float,
     *     valor_pagar: float,
     *     troco: float,
     *     origem_pagar: string,
     *     divergencias: list<string>
     * }
     */
    public static function totaisImpressao(array $rtc, PdvVenda $venda): array
    {
        $subtotalVenda = round((float) $venda->subtotal, 2);
        $descontoVenda = round((float) $venda->desconto, 2);
        $acrescimoVenda = round((float) $venda->acrescimo, 2);
        $totalVenda = round((float) $venda->total, 2);
        $trocoVenda = round((float) $venda->troco, 2);

        $acrescimoXml = self::acrescimoXml($rtc);
        $subtotal = $rtc['v_prod'] ?? $subtotalVenda;
        $desconto = $rtc['v_desc'] ?? $descontoVenda;
        $acrescimo = $acrescimoXml ?? $acrescimoVenda;
        $troco = $rtc['v_troco'] ?? $trocoVenda;

        $origemPagar = 'venda';
        $valorPagar = $totalVenda;
        if (($rtc['v_nf_tot'] ?? null) !== null) {
            $valorPagar = round((float) $rtc['v_nf_tot'], 2);
            $origemPagar = 'vNFTot';
        } elseif (($rtc['v_nf'] ?? null) !== null) {
            $valorPagar = round((float) $rtc['v_nf'], 2);
            $origemPagar = 'vNF';
        }

        $divergencias = [];
        self::divergir($divergencias, 'subtotal', $rtc['v_prod'] ?? null, $subtotalVenda);
        self::divergir($divergencias, 'desconto', $rtc['v_desc'] ?? null, $descontoVenda);
        self::divergir($divergencias, 'acréscimo', $acrescimoXml, $acrescimoVenda);
        self::divergir($divergencias, 'troco', $rtc['v_troco'] ?? null, $trocoVenda);
        self::divergir($divergencias, 'valor cobrado', $valorPagar, $totalVenda, $origemPagar !== 'venda');

        if (($rtc['v_nf_tot'] ?? null) !== null && ($rtc['v_nf'] ?? null) !== null
            && abs((float) $rtc['v_nf_tot'] - (float) $rtc['v_nf']) >= 0.005) {
            $divergencias[] = 'vNFTot ('.self::formatMoney((float) $rtc['v_nf_tot'])
                .') difere de vNF ('.self::formatMoney((float) $rtc['v_nf']).').';
        }

        return [
            'subtotal' => round((float) $subtotal, 2),
            'desconto' => round((float) $desconto, 2),
            'acrescimo' => round((float) $acrescimo, 2),
            'valor_pagar' => round((float) $valorPagar, 2),
            'troco' => round((float) $troco, 2),
            'origem_pagar' => $origemPagar,
            'divergencias' => $divergencias,
        ];
    }

    /**
     * Valor a pagar do DANFE: vNFTot, depois vNF, depois o fallback.
     * Zero informado permanece zero. IBS/CBS/IS nunca são somados de novo.
     */
    public static function valorPagar(array $rtc, float $fallback): float
    {
        if (($rtc['v_nf_tot'] ?? null) !== null) {
            return round((float) $rtc['v_nf_tot'], 2);
        }

        if (($rtc['v_nf'] ?? null) !== null) {
            return round((float) $rtc['v_nf'], 2);
        }

        return round($fallback, 2);
    }

    /**
     * @param  list<array{rotulo: string, valor: float}>  $itens
     * @return list<string>
     */
    public static function linhasBobina(array $itens, int $charsPerLine): array
    {
        if ($itens === []) {
            return [];
        }

        $w = PdvDavCupomLayout::width($charsPerLine);
        $linhas = [
            self::TITULO,
            self::SUBTITULO,
        ];

        $celulas = [];
        foreach ($itens as $item) {
            $celulas[] = $item['rotulo'].' R$ '.self::formatMoney((float) $item['valor']);
        }

        $i = 0;
        $n = count($celulas);
        while ($i < $n) {
            $esquerda = $celulas[$i];
            $direita = $celulas[$i + 1] ?? '';
            if ($direita !== '') {
                $par = self::pair($esquerda, $direita, $w);
                if (count($par) === 1) {
                    $linhas[] = $par[0];
                    $i += 2;

                    continue;
                }
            }

            $linhas[] = $esquerda;
            $i++;
        }

        return $linhas;
    }

    /**
     * @return list<array{rotulo: string, valor: float}>
     */
    private static function itensInformados(?DOMElement $ibscbsTot, ?DOMElement $isTot): array
    {
        $itens = [];

        if ($ibscbsTot instanceof DOMElement) {
            $gIbs = self::firstChild($ibscbsTot, 'gIBS');
            $gIbsUf = $gIbs instanceof DOMElement ? self::firstChild($gIbs, 'gIBSUF') : null;
            $gIbsMun = $gIbs instanceof DOMElement ? self::firstChild($gIbs, 'gIBSMun') : null;
            $gCbs = self::firstChild($ibscbsTot, 'gCBS');

            self::pushSeInformado($itens, 'CBS', $gCbs, 'vCBS');
            self::pushSeInformado($itens, 'IBS UF', $gIbsUf, 'vIBSUF');
            self::pushSeInformado($itens, 'IBS Mun', $gIbsMun, 'vIBSMun');
        }

        self::pushSeInformado($itens, 'IS', $isTot, 'vIS');

        if ($ibscbsTot instanceof DOMElement) {
            $gMono = self::firstChild($ibscbsTot, 'gMono');
            if ($gMono instanceof DOMElement) {
                self::pushSeInformado($itens, 'CBS Monof.', $gMono, 'vCBSMono');

                $ufMono = self::childText($gMono, 'vIBSMonoUF');
                $munMono = self::childText($gMono, 'vIBSMonoMun');
                if ($ufMono !== '' || $munMono !== '') {
                    self::pushValor($itens, 'IBS UF Monof.', $ufMono);
                    self::pushValor($itens, 'IBS Mun Monof.', $munMono);
                } else {
                    self::pushSeInformado($itens, 'IBS Monof.', $gMono, 'vIBSMono');
                }
            }
        }

        return $itens;
    }

    /**
     * @param  list<array{rotulo: string, valor: float}>  $itens
     */
    private static function pushSeInformado(array &$itens, string $rotulo, ?DOMElement $node, string $tag): void
    {
        if (! $node instanceof DOMElement) {
            return;
        }

        self::pushValor($itens, $rotulo, self::childText($node, $tag));
    }

    /**
     * Tag ausente: não imprime. Tag com 0.00: imprime zero.
     *
     * @param  list<array{rotulo: string, valor: float}>  $itens
     */
    private static function pushValor(array &$itens, string $rotulo, string $raw): void
    {
        if ($raw === '') {
            return;
        }

        $itens[] = [
            'rotulo' => $rotulo,
            'valor' => self::money($raw),
        ];
    }

    private static function acrescimoXml(array $rtc): ?float
    {
        if (($rtc['v_frete'] ?? null) === null
            && ($rtc['v_seg'] ?? null) === null
            && ($rtc['v_outro'] ?? null) === null) {
            return null;
        }

        return round(
            (float) ($rtc['v_frete'] ?? 0)
            + (float) ($rtc['v_seg'] ?? 0)
            + (float) ($rtc['v_outro'] ?? 0),
            2
        );
    }

    /**
     * @param  list<string>  $divergencias
     */
    private static function divergir(
        array &$divergencias,
        string $campo,
        ?float $xml,
        float $venda,
        bool $comparar = true,
    ): void {
        if (! $comparar || $xml === null) {
            return;
        }

        if (abs($xml - $venda) < 0.005) {
            return;
        }

        $divergencias[] = ucfirst($campo).' do XML ('.self::formatMoney($xml)
            .') difere do valor cobrado na venda ('.self::formatMoney($venda).').';
    }

    private static function firstChild(DOMElement $parent, string $localName): ?DOMElement
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && self::local($child) === $localName) {
                return $child;
            }
        }

        return null;
    }

    private static function childText(DOMElement $parent, string $localName): string
    {
        $direto = self::firstChild($parent, $localName);
        if ($direto instanceof DOMElement) {
            return trim((string) $direto->textContent);
        }

        foreach ($parent->getElementsByTagName($localName) as $node) {
            if ($node instanceof DOMElement) {
                return trim((string) $node->textContent);
            }
        }

        return '';
    }

    private static function local(DOMElement $el): string
    {
        return $el->localName !== '' ? $el->localName : $el->tagName;
    }

    private static function moneyOrNull(string $value): ?float
    {
        if ($value === '') {
            return null;
        }

        return self::money($value);
    }

    private static function money(string $value): float
    {
        return round((float) str_replace(',', '.', $value !== '' ? $value : '0'), 2);
    }

    private static function formatMoney(float $valor): string
    {
        return number_format($valor, 2, ',', '.');
    }

    /**
     * @return list<string>
     */
    private static function pair(string $left, string $right, int $w): array
    {
        foreach (['  ', ' '] as $gap) {
            $combined = $left.$gap.$right;
            if (mb_strlen($combined) <= $w) {
                $pad = $w - mb_strlen($left) - mb_strlen($right);

                return [$left.str_repeat(' ', max(1, $pad)).$right];
            }
        }

        return [$left, $right];
    }
}
