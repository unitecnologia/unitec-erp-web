<?php

namespace App\Support\Erp\Nfe;

use DOMDocument;
use DOMElement;

/**
 * Lê do XML autorizado da NF-e os campos do DANFE da NT 2026.010.
 * Não recalcula tributo: só devolve o que está no XML.
 */
final class NfeDanfeXmlRtcExtractor
{
    /**
     * @return array{
     *     tem_ibscbs: bool,
     *     crt: string,
     *     ie_st: string,
     *     v_nf_tot: float|null,
     *     icms: array<string, float>,
     *     rtc: array<string, float|bool>,
     *     itens: array<int, array<string, mixed>>
     * }|null
     */
    public function extract(string $xml): ?array
    {
        $xml = trim($xml);
        if ($xml === '') {
            return null;
        }

        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (! $loaded) {
            return null;
        }

        $infNFe = $dom->getElementsByTagName('infNFe')->item(0);
        if (! $infNFe instanceof DOMElement) {
            return null;
        }

        $emit = $this->firstChild($infNFe, 'emit');
        $total = $this->firstChild($infNFe, 'total');
        $icmsTot = $total instanceof DOMElement ? $this->firstChild($total, 'ICMSTot') : null;
        $ibscbsTot = $total instanceof DOMElement ? $this->firstChild($total, 'IBSCBSTot') : null;
        $isTot = $total instanceof DOMElement ? $this->firstChild($total, 'ISTot') : null;

        $itens = [];
        $temItemIbscbs = false;
        $somaIsItens = 0.0;
        $temItemIs = false;

        foreach ($infNFe->getElementsByTagName('det') as $det) {
            if (! $det instanceof DOMElement) {
                continue;
            }

            $nItem = (int) ($det->getAttribute('nItem') ?: (count($itens) + 1));
            $item = $this->extractItem($det);
            $itens[$nItem] = $item;
            if ($item['tem_ibscbs'] || $item['tem_is'] || $item['tem_mono']) {
                $temItemIbscbs = true;
            }
            if ($item['tem_is']) {
                $temItemIs = true;
                $somaIsItens += (float) $item['valor_is'];
            }
        }

        $vNfTotRaw = $total instanceof DOMElement ? $this->directChildText($total, 'vNFTot') : '';
        $rtc = $this->extractRtcTot($ibscbsTot, $isTot);
        if (! $rtc['tem_is'] && $temItemIs) {
            $rtc['tem_is'] = true;
            $rtc['v_is'] = round($somaIsItens, 2);
            $rtc['inf_is'] = true;
        }

        return [
            'tem_ibscbs' => $ibscbsTot instanceof DOMElement
                || $isTot instanceof DOMElement
                || $temItemIbscbs,
            'crt' => $emit instanceof DOMElement ? $this->childText($emit, 'CRT') : '',
            'ie_st' => $emit instanceof DOMElement ? $this->childText($emit, 'IEST') : '',
            'v_nf_tot' => $vNfTotRaw !== '' ? $this->money($vNfTotRaw) : null,
            'icms' => $this->extractIcmsTot($icmsTot),
            'rtc' => $rtc,
            'itens' => $itens,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function extractItem(DOMElement $det): array
    {
        $prod = $this->firstChild($det, 'prod');
        $imposto = $this->firstChild($det, 'imposto');
        $icms = $this->extractIcmsItem($imposto);
        $ipi = $this->extractIpiItem($imposto);
        $ibscbs = $this->extractIbscbsItem($imposto);
        $is = $this->extractIsItem($imposto);
        $vUnRaw = $prod instanceof DOMElement ? $this->childText($prod, 'vUnCom') : '';
        $qComRaw = $prod instanceof DOMElement ? $this->childText($prod, 'qCom') : '';
        $vItemRaw = $this->directChildText($det, 'vItem');
        $composicao = $this->extractComposicaoItem($det, $prod, $imposto);

        return [
            'ncm' => $prod instanceof DOMElement ? $this->childText($prod, 'NCM') : '',
            'cfop' => $prod instanceof DOMElement ? $this->childText($prod, 'CFOP') : '',
            'un' => $prod instanceof DOMElement ? $this->childText($prod, 'uCom') : '',
            'q_com' => $qComRaw !== '' ? $this->decimal($qComRaw, 4) : null,
            'v_un_com' => $vUnRaw !== '' ? $this->decimal($vUnRaw, 10) : null,
            'v_prod' => $prod instanceof DOMElement ? $this->money($this->childText($prod, 'vProd')) : null,
            'v_desc' => $prod instanceof DOMElement ? $this->money($this->childText($prod, 'vDesc')) : null,
            'v_item' => $vItemRaw !== '' ? $this->money($vItemRaw) : null,
            'v_frete' => $composicao['v_frete'],
            'v_seg' => $composicao['v_seg'],
            'v_outro' => $composicao['v_outro'],
            'v_icms_deson' => $composicao['v_icms_deson'],
            'ind_deduz_deson' => $composicao['ind_deduz_deson'],
            'v_icms_st' => $composicao['v_icms_st'],
            'v_fcp_st' => $composicao['v_fcp_st'],
            'v_icms_mono_reten' => $composicao['v_icms_mono_reten'],
            'v_ii' => $composicao['v_ii'],
            'v_ipi_devol' => $composicao['v_ipi_devol'],
            'v_serv' => $composicao['v_serv'],
            'v_pis_st' => $composicao['v_pis_st'],
            'v_cofins_st' => $composicao['v_cofins_st'],
            'ind_soma_pis_st' => $composicao['ind_soma_pis_st'],
            'ind_soma_cofins_st' => $composicao['ind_soma_cofins_st'],
            'inf_ad_prod' => $this->directChildText($det, 'infAdProd'),
            'cst' => $icms['cst'],
            'base_icms' => $icms['v_bc'],
            'aliq_icms' => $icms['p_icms'],
            'valor_icms' => $icms['v_icms'],
            'inf_base_icms' => $icms['inf_bc'],
            'inf_aliq_icms' => $icms['inf_aliq'],
            'inf_valor_icms' => $icms['inf_valor'],
            'base_ipi' => $ipi['v_bc'],
            'aliq_ipi' => $ipi['p_ipi'],
            'valor_ipi' => $ipi['v_ipi'],
            'inf_base_ipi' => $ipi['inf_bc'],
            'inf_aliq_ipi' => $ipi['inf_aliq'],
            'inf_valor_ipi' => $ipi['inf_valor'],
            'tem_ibscbs' => $ibscbs['tem'],
            'cst_ibs_cbs' => $ibscbs['cst'],
            'c_class_trib' => $ibscbs['c_class_trib'],
            'base_ibs_cbs' => $ibscbs['v_bc'],
            'aliq_ibs_uf' => $ibscbs['p_ibs_uf'],
            'valor_ibs_uf' => $ibscbs['v_ibs_uf'],
            'aliq_ibs_mun' => $ibscbs['p_ibs_mun'],
            'valor_ibs_mun' => $ibscbs['v_ibs_mun'],
            'aliq_cbs' => $ibscbs['p_cbs'],
            'valor_cbs' => $ibscbs['v_cbs'],
            'inf_base_ibs_cbs' => $ibscbs['inf_bc'],
            'inf_aliq_ibs_uf' => $ibscbs['inf_aliq_uf'],
            'inf_valor_ibs_uf' => $ibscbs['inf_valor_uf'],
            'inf_aliq_ibs_mun' => $ibscbs['inf_aliq_mun'],
            'inf_valor_ibs_mun' => $ibscbs['inf_valor_mun'],
            'inf_aliq_cbs' => $ibscbs['inf_aliq_cbs'],
            'inf_valor_cbs' => $ibscbs['inf_valor_cbs'],
            'aliq_ibs_uf_efetiva' => $ibscbs['p_ibs_uf_efetiva'],
            'aliq_ibs_mun_efetiva' => $ibscbs['p_ibs_mun_efetiva'],
            'aliq_cbs_efetiva' => $ibscbs['p_cbs_efetiva'],
            'tem_is' => $is['tem'],
            'base_is' => $is['v_bc'],
            'aliq_is' => $is['p_is'],
            'aliq_is_espec' => $is['ad_rem'],
            'u_trib_is' => $is['u_trib'],
            'q_trib_is' => $is['q_trib'],
            'valor_is' => $is['v_is'],
            'inf_base_is' => $is['inf_bc'],
            'inf_aliq_is' => $is['inf_aliq'],
            'inf_aliq_is_espec' => $is['inf_ad_rem'],
            'inf_valor_is' => $is['inf_valor'],
            'tem_mono' => $ibscbs['tem_mono'],
            'mono' => $ibscbs['mono'],
        ];
    }

    /**
     * Campos do XML usados só para recompor o valor comercial do produto a partir de vItem.
     *
     * @return array<string, float|string>
     */
    private function extractComposicaoItem(DOMElement $det, ?DOMElement $prod, ?DOMElement $imposto): array
    {
        $out = [
            'v_frete' => $prod instanceof DOMElement ? $this->money($this->childText($prod, 'vFrete')) : 0.0,
            'v_seg' => $prod instanceof DOMElement ? $this->money($this->childText($prod, 'vSeg')) : 0.0,
            'v_outro' => $prod instanceof DOMElement ? $this->money($this->childText($prod, 'vOutro')) : 0.0,
            'v_icms_deson' => $prod instanceof DOMElement ? $this->money($this->childText($prod, 'vICMSDeson')) : 0.0,
            'ind_deduz_deson' => $prod instanceof DOMElement ? $this->childText($prod, 'indDeduzDeson') : '',
            'v_icms_st' => 0.0,
            'v_fcp_st' => 0.0,
            'v_icms_mono_reten' => 0.0,
            'v_ii' => 0.0,
            'v_ipi_devol' => 0.0,
            'v_serv' => 0.0,
            'v_pis_st' => 0.0,
            'v_cofins_st' => 0.0,
            'ind_soma_pis_st' => '',
            'ind_soma_cofins_st' => '',
        ];

        if ($imposto instanceof DOMElement) {
            $icms = $this->firstChild($imposto, 'ICMS');
            if ($icms instanceof DOMElement) {
                foreach ($icms->childNodes as $child) {
                    if (! $child instanceof DOMElement) {
                        continue;
                    }
                    $out['v_icms_st'] = $this->money($this->childText($child, 'vICMSST'));
                    $out['v_fcp_st'] = $this->money($this->childText($child, 'vFCPST'));
                    $out['v_icms_mono_reten'] = $this->money($this->childText($child, 'vICMSMonoReten'));
                    break;
                }
            }

            $ii = $this->firstChild($imposto, 'II');
            if ($ii instanceof DOMElement) {
                $out['v_ii'] = $this->money($this->childText($ii, 'vII'));
            }

            $issqn = $this->firstChild($imposto, 'ISSQN');
            if ($issqn instanceof DOMElement) {
                $out['v_serv'] = $this->money($this->childText($issqn, 'vISSQN'));
            }

            $pisSt = $this->firstChild($imposto, 'PISST');
            if ($pisSt instanceof DOMElement) {
                $out['v_pis_st'] = $this->money($this->childText($pisSt, 'vPIS'));
                $out['ind_soma_pis_st'] = $this->childText($pisSt, 'indSomaPISST');
            }

            $cofinsSt = $this->firstChild($imposto, 'COFINSST');
            if ($cofinsSt instanceof DOMElement) {
                $out['v_cofins_st'] = $this->money($this->childText($cofinsSt, 'vCOFINS'));
                $out['ind_soma_cofins_st'] = $this->childText($cofinsSt, 'indSomaCOFINSST');
            }
        }

        $devol = $this->firstChild($det, 'impostoDevol');
        if ($devol instanceof DOMElement) {
            $ipiDevol = $this->firstChild($devol, 'IPI');
            $out['v_ipi_devol'] = $this->money(
                $this->childText($ipiDevol instanceof DOMElement ? $ipiDevol : $devol, 'vIPIDevol')
            );
        }

        return $out;
    }

    /**
     * @return array{cst: string, v_bc: float, p_icms: float, v_icms: float, inf_bc: bool, inf_aliq: bool, inf_valor: bool}
     */
    private function extractIcmsItem(?DOMElement $imposto): array
    {
        $empty = [
            'cst' => '',
            'v_bc' => 0.0,
            'p_icms' => 0.0,
            'v_icms' => 0.0,
            'inf_bc' => false,
            'inf_aliq' => false,
            'inf_valor' => false,
        ];
        if (! $imposto) {
            return $empty;
        }

        $icms = $this->firstChild($imposto, 'ICMS');
        if (! $icms instanceof DOMElement) {
            return $empty;
        }

        foreach ($icms->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            $orig = $this->childText($child, 'orig');
            $cst = $this->childText($child, 'CST') ?: $this->childText($child, 'CSOSN');
            $vBc = $this->childText($child, 'vBC');
            $pIcms = $this->childText($child, 'pICMS');
            $vIcms = $this->childText($child, 'vICMS');

            return [
                'cst' => $orig !== '' ? $orig.$cst : $cst,
                'v_bc' => $this->money($vBc),
                'p_icms' => $this->decimal($pIcms, 4),
                'v_icms' => $this->money($vIcms),
                'inf_bc' => $vBc !== '',
                'inf_aliq' => $pIcms !== '',
                'inf_valor' => $vIcms !== '',
            ];
        }

        return $empty;
    }

    /**
     * @return array{v_bc: float, p_ipi: float, v_ipi: float, inf_bc: bool, inf_aliq: bool, inf_valor: bool}
     */
    private function extractIpiItem(?DOMElement $imposto): array
    {
        $empty = [
            'v_bc' => 0.0,
            'p_ipi' => 0.0,
            'v_ipi' => 0.0,
            'inf_bc' => false,
            'inf_aliq' => false,
            'inf_valor' => false,
        ];
        if (! $imposto) {
            return $empty;
        }

        $ipi = $this->firstChild($imposto, 'IPI');
        if (! $ipi instanceof DOMElement) {
            return $empty;
        }

        $trib = $this->firstChild($ipi, 'IPITrib') ?? $ipi;
        $vBc = $this->childText($trib, 'vBC');
        $pIpi = $this->childText($trib, 'pIPI');
        $vIpi = $this->childText($trib, 'vIPI');

        return [
            'v_bc' => $this->money($vBc),
            'p_ipi' => $this->decimal($pIpi, 4),
            'v_ipi' => $this->money($vIpi),
            'inf_bc' => $vBc !== '',
            'inf_aliq' => $pIpi !== '',
            'inf_valor' => $vIpi !== '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function extractIbscbsItem(?DOMElement $imposto): array
    {
        $empty = [
            'tem' => false,
            'cst' => '',
            'c_class_trib' => '',
            'v_bc' => 0.0,
            'p_ibs_uf' => 0.0,
            'v_ibs_uf' => 0.0,
            'p_ibs_mun' => 0.0,
            'v_ibs_mun' => 0.0,
            'p_cbs' => 0.0,
            'v_cbs' => 0.0,
            'p_ibs_uf_efetiva' => false,
            'p_ibs_mun_efetiva' => false,
            'p_cbs_efetiva' => false,
            'inf_bc' => false,
            'inf_aliq_uf' => false,
            'inf_valor_uf' => false,
            'inf_aliq_mun' => false,
            'inf_valor_mun' => false,
            'inf_aliq_cbs' => false,
            'inf_valor_cbs' => false,
            'tem_mono' => false,
            'mono' => $this->emptyMono(),
        ];

        if (! $imposto) {
            return $empty;
        }

        $ibscbs = $this->firstChild($imposto, 'IBSCBS');
        if (! $ibscbs instanceof DOMElement) {
            return $empty;
        }

        $g = $this->firstChild($ibscbs, 'gIBSCBS');
        $root = $g instanceof DOMElement ? $g : $ibscbs;
        $gIbsUf = $this->firstChild($root, 'gIBSUF');
        $gIbsMun = $this->firstChild($root, 'gIBSMun');
        $gCbs = $this->firstChild($root, 'gCBS');
        $mono = $this->extractMono($this->firstChild($ibscbs, 'gIBSCBSMono'));

        $aliqUf = $this->aliquotaImpressao($gIbsUf, 'pIBSUF');
        $aliqMun = $this->aliquotaImpressao($gIbsMun, 'pIBSMun');
        $aliqCbs = $this->aliquotaImpressao($gCbs, 'pCBS');
        $vBc = $this->childText($root, 'vBC') ?: $this->childText($root, 'vBCIBSCBS');
        $vIbsUf = $gIbsUf instanceof DOMElement ? $this->childText($gIbsUf, 'vIBSUF') : '';
        $vIbsMun = $gIbsMun instanceof DOMElement ? $this->childText($gIbsMun, 'vIBSMun') : '';
        $vCbs = $gCbs instanceof DOMElement ? $this->childText($gCbs, 'vCBS') : '';

        return [
            'tem' => true,
            'cst' => $this->childText($ibscbs, 'CST'),
            'c_class_trib' => $this->childText($ibscbs, 'cClassTrib'),
            'v_bc' => $this->money($vBc),
            'p_ibs_uf' => $aliqUf['valor'],
            'v_ibs_uf' => $this->money($vIbsUf),
            'p_ibs_mun' => $aliqMun['valor'],
            'v_ibs_mun' => $this->money($vIbsMun),
            'p_cbs' => $aliqCbs['valor'],
            'v_cbs' => $this->money($vCbs),
            'p_ibs_uf_efetiva' => $aliqUf['efetiva'],
            'p_ibs_mun_efetiva' => $aliqMun['efetiva'],
            'p_cbs_efetiva' => $aliqCbs['efetiva'],
            'inf_bc' => $vBc !== '',
            'inf_aliq_uf' => $aliqUf['informado'],
            'inf_valor_uf' => $vIbsUf !== '',
            'inf_aliq_mun' => $aliqMun['informado'],
            'inf_valor_mun' => $vIbsMun !== '',
            'inf_aliq_cbs' => $aliqCbs['informado'],
            'inf_valor_cbs' => $vCbs !== '',
            'tem_mono' => $mono['tem'],
            'mono' => $mono,
        ];
    }

    /**
     * NT 2026.010: com gRed, imprimir pAliqEfet; senão, a alíquota vigente.
     *
     * @return array{valor: float, efetiva: bool, informado: bool}
     */
    private function aliquotaImpressao(?DOMElement $grupo, string $tagVigente): array
    {
        if (! $grupo instanceof DOMElement) {
            return ['valor' => 0.0, 'efetiva' => false, 'informado' => false];
        }

        $gRed = $this->firstChild($grupo, 'gRed');
        if ($gRed instanceof DOMElement) {
            $efetiva = $this->childText($gRed, 'pAliqEfet');
            if ($efetiva !== '') {
                return ['valor' => $this->decimal($efetiva, 4), 'efetiva' => true, 'informado' => true];
            }
        }

        $vigente = $this->childText($grupo, $tagVigente);

        return [
            'valor' => $this->decimal($vigente, 4),
            'efetiva' => false,
            'informado' => $vigente !== '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function extractIsItem(?DOMElement $imposto): array
    {
        $empty = [
            'tem' => false,
            'v_bc' => 0.0,
            'p_is' => 0.0,
            'ad_rem' => 0.0,
            'u_trib' => '',
            'q_trib' => 0.0,
            'v_is' => 0.0,
            'inf_bc' => false,
            'inf_aliq' => false,
            'inf_ad_rem' => false,
            'inf_valor' => false,
        ];

        if (! $imposto) {
            return $empty;
        }

        $is = $this->firstChild($imposto, 'IS');
        if (! $is instanceof DOMElement) {
            return $empty;
        }

        $vBc = $this->childText($is, 'vBCIS');
        $pIs = $this->childText($is, 'pIS');
        $adRem = $this->childText($is, 'adRemIS') ?: $this->childText($is, 'pISEspec');
        $vIs = $this->childText($is, 'vIS');

        return [
            'tem' => true,
            'v_bc' => $this->money($vBc),
            'p_is' => $this->decimal($pIs, 4),
            'ad_rem' => $this->decimal($adRem, 4),
            'u_trib' => $this->childText($is, 'uTrib'),
            'q_trib' => $this->decimal($this->childText($is, 'qTrib'), 4),
            'v_is' => $this->money($vIs),
            'inf_bc' => $vBc !== '',
            'inf_aliq' => $pIs !== '',
            'inf_ad_rem' => $adRem !== '',
            'inf_valor' => $vIs !== '',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function extractMono(?DOMElement $mono): array
    {
        $empty = $this->emptyMono();
        if (! $mono instanceof DOMElement) {
            return $empty;
        }

        $adRemIbs = $this->firstDescendant($mono, 'gIBSMonoAdRem');
        $adValIbs = $this->firstDescendant($mono, 'gIBSMonoAdValorem');
        $adRemCbs = $this->firstDescendant($mono, 'gCBSMonoAdRem');
        $adValCbs = $this->firstDescendant($mono, 'gCBSMonoAdValorem');

        $padraoAdRem = $adRemIbs instanceof DOMElement ? $this->firstChild($adRemIbs, 'gMonoPadrao') : null;
        $padraoAdVal = $adValIbs instanceof DOMElement ? $this->firstChild($adValIbs, 'gMonoPadrao') : null;
        $cbsAdRem = $adRemCbs instanceof DOMElement ? $this->firstChild($adRemCbs, 'gMonoPadrao') : null;
        $cbsAdVal = $adValCbs instanceof DOMElement ? $this->firstChild($adValCbs, 'gMonoPadrao') : null;

        $out = $empty;
        $out['tem'] = true;

        if ($padraoAdRem instanceof DOMElement) {
            $out['ad_rem'] = true;
            $out['q_bc'] = $this->decimal($this->childText($padraoAdRem, 'qBCMono'), 4);
            $out['ad_rem_ibs'] = $this->decimal($this->childText($padraoAdRem, 'adRemIBS'), 4);
            $out['v_ibs'] = $this->money($this->childText($padraoAdRem, 'vIBSMono'));
        } elseif ($padraoAdVal instanceof DOMElement) {
            $out['v_bc'] = $this->money($this->childText($padraoAdVal, 'vBCMono'));
            $out['p_ibs_uf'] = $this->decimal($this->childText($padraoAdVal, 'pAliqMonoUF') ?: $this->childText($padraoAdVal, 'pIBSMono'), 4);
            $out['p_ibs_mun'] = $this->decimal($this->childText($padraoAdVal, 'pAliqMonoMun'), 4);
            $out['v_ibs'] = $this->money(
                $this->childText($padraoAdVal, 'vIBSMono')
                ?: (string) ($this->money($this->childText($padraoAdVal, 'vIBSMonoUF')) + $this->money($this->childText($padraoAdVal, 'vIBSMonoMun')))
            );
        }

        if ($cbsAdRem instanceof DOMElement) {
            $out['ad_rem'] = true;
            $out['ad_rem_cbs'] = $this->decimal($this->childText($cbsAdRem, 'adRemCBS'), 4);
            $out['v_cbs'] = $this->money($this->childText($cbsAdRem, 'vCBSMono'));
            if ($out['q_bc'] <= 0) {
                $out['q_bc'] = $this->decimal($this->childText($cbsAdRem, 'qBCMono'), 4);
            }
        } elseif ($cbsAdVal instanceof DOMElement) {
            $out['p_cbs'] = $this->decimal($this->childText($cbsAdVal, 'pAliqMonoCBS') ?: $this->childText($cbsAdVal, 'pCBSMono'), 4);
            $out['v_cbs'] = $this->money($this->childText($cbsAdVal, 'vCBSMono'));
            if ($out['v_bc'] <= 0) {
                $out['v_bc'] = $this->money($this->childText($cbsAdVal, 'vBCMono'));
            }
        }

        $retenIbs = $this->firstDescendant($mono, 'gMonoReten');
        if ($retenIbs instanceof DOMElement) {
            $out['v_ibs_reten'] = $this->money($this->childText($retenIbs, 'vIBSMonoReten'));
            $out['v_cbs_reten'] = $this->money($this->childText($retenIbs, 'vCBSMonoReten'));
        }

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyMono(): array
    {
        return [
            'tem' => false,
            'ad_rem' => false,
            'q_bc' => 0.0,
            'v_bc' => 0.0,
            'p_ibs_uf' => 0.0,
            'p_ibs_mun' => 0.0,
            'p_cbs' => 0.0,
            'ad_rem_ibs' => 0.0,
            'ad_rem_cbs' => 0.0,
            'v_ibs' => 0.0,
            'v_cbs' => 0.0,
            'v_ibs_reten' => 0.0,
            'v_cbs_reten' => 0.0,
        ];
    }

    /**
     * @return array<string, float>
     */
    private function extractIcmsTot(?DOMElement $icmsTot): array
    {
        $tags = [
            'v_bc' => 'vBC',
            'v_icms' => 'vICMS',
            'v_bc_st' => 'vBCST',
            'v_st' => 'vST',
            'v_ipi' => 'vIPI',
            'v_fcp' => 'vFCP',
            'v_fcp_st' => 'vFCPST',
            'v_icms_uf_dest' => 'vICMSUFDest',
            'v_fcp_uf_dest' => 'vFCPUFDest',
            'v_icms_uf_remet' => 'vICMSUFRemet',
            'q_bc_mono' => 'qBCMono',
            'v_icms_mono' => 'vICMSMono',
            'q_bc_mono_reten' => 'qBCMonoReten',
            'v_icms_mono_reten' => 'vICMSMonoReten',
        ];

        $out = [];
        foreach ($tags as $key => $tag) {
            $raw = $icmsTot instanceof DOMElement ? $this->childText($icmsTot, $tag) : '';
            $out[$key] = str_starts_with($key, 'q_') ? $this->decimal($raw, 4) : $this->money($raw);
            $out['inf_'.$key] = $raw !== '';
        }

        return $out;
    }

    /**
     * @return array<string, float|bool>
     */
    private function extractRtcTot(?DOMElement $ibscbsTot, ?DOMElement $isTot): array
    {
        $gIbs = $ibscbsTot instanceof DOMElement ? $this->firstChild($ibscbsTot, 'gIBS') : null;
        $gIbsUf = $gIbs instanceof DOMElement ? $this->firstChild($gIbs, 'gIBSUF') : null;
        $gIbsMun = $gIbs instanceof DOMElement ? $this->firstChild($gIbs, 'gIBSMun') : null;
        $gCbs = $ibscbsTot instanceof DOMElement ? $this->firstChild($ibscbsTot, 'gCBS') : null;
        $gMono = $ibscbsTot instanceof DOMElement ? $this->firstChild($ibscbsTot, 'gMono') : null;

        $rawIbsUf = $gIbsUf instanceof DOMElement ? $this->childText($gIbsUf, 'vIBSUF') : '';
        $rawIbsMun = $gIbsMun instanceof DOMElement ? $this->childText($gIbsMun, 'vIBSMun') : '';
        $rawCbs = $gCbs instanceof DOMElement ? $this->childText($gCbs, 'vCBS') : '';
        $rawIs = $isTot instanceof DOMElement ? $this->childText($isTot, 'vIS') : '';
        $rawIbsMono = $gMono instanceof DOMElement ? $this->childText($gMono, 'vIBSMono') : '';
        $rawCbsMono = $gMono instanceof DOMElement ? $this->childText($gMono, 'vCBSMono') : '';
        $rawIbsMonoReten = $gMono instanceof DOMElement ? $this->childText($gMono, 'vIBSMonoReten') : '';
        $rawCbsMonoReten = $gMono instanceof DOMElement ? $this->childText($gMono, 'vCBSMonoReten') : '';

        return [
            'v_cbs' => $this->money($rawCbs),
            'v_ibs_uf' => $this->money($rawIbsUf),
            'v_ibs_mun' => $this->money($rawIbsMun),
            'v_is' => $this->money($rawIs),
            'v_ibs_mono' => $this->money($rawIbsMono),
            'v_cbs_mono' => $this->money($rawCbsMono),
            'v_ibs_mono_reten' => $this->money($rawIbsMonoReten),
            'v_cbs_mono_reten' => $this->money($rawCbsMonoReten),
            'inf_cbs' => $rawCbs !== '',
            'inf_ibs_uf' => $rawIbsUf !== '',
            'inf_ibs_mun' => $rawIbsMun !== '',
            'inf_is' => $rawIs !== '',
            'inf_ibs_mono' => $rawIbsMono !== '',
            'inf_cbs_mono' => $rawCbsMono !== '',
            'inf_ibs_mono_reten' => $rawIbsMonoReten !== '',
            'inf_cbs_mono_reten' => $rawCbsMonoReten !== '',
            'tem_mono' => $gMono instanceof DOMElement,
            'tem_is' => $isTot instanceof DOMElement,
        ];
    }

    private function firstChild(DOMElement $parent, string $tag): ?DOMElement
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->tagName === $tag) {
                return $child;
            }
        }

        return $this->firstDescendant($parent, $tag);
    }

    private function firstDescendant(DOMElement $parent, string $tag): ?DOMElement
    {
        $node = $parent->getElementsByTagName($tag)->item(0);

        return $node instanceof DOMElement ? $node : null;
    }

    private function childText(DOMElement $parent, string $tag): string
    {
        $direto = $this->directChildText($parent, $tag);
        if ($direto !== '') {
            return $direto;
        }

        $node = $parent->getElementsByTagName($tag)->item(0);

        return $node ? trim((string) $node->textContent) : '';
    }

    private function directChildText(DOMElement $parent, string $tag): string
    {
        foreach ($parent->childNodes as $child) {
            if ($child instanceof DOMElement && $child->tagName === $tag) {
                return trim((string) $child->textContent);
            }
        }

        return '';
    }

    private function money(string $value): float
    {
        return round((float) str_replace(',', '.', $value !== '' ? $value : '0'), 2);
    }

    private function decimal(string $value, int $scale): float
    {
        return round((float) str_replace(',', '.', $value !== '' ? $value : '0'), $scale);
    }
}
