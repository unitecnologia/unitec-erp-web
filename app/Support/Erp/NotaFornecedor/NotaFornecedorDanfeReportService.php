<?php

namespace App\Support\Erp\NotaFornecedor;

use App\Models\ContadorCloudSyncLog;
use App\Models\Empresa;
use App\Models\NotaFornecedor;
use App\Support\Erp\Compra\CompraDanfeReportService;
use App\Support\Erp\Fiscal\CfopEntradaResolver;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Facades\Auth;
use Unitec\FiscalEngine\Util\ChaveAcesso;

class NotaFornecedorDanfeReportService
{
    public function __construct(
        private readonly CompraDanfeReportService $danfe = new CompraDanfeReportService(),
    ) {}

    public function resolveEmpresa(?int $empresaId = null): ?Empresa
    {
        $empresaId ??= session('erp_empresa_id', Auth::user()?->empresa_id);

        return $empresaId ? Empresa::query()->find($empresaId) : Auth::user()?->empresa;
    }

    /**
     * @return array<string, mixed>
     */
    public function buildViewData(NotaFornecedor $nota, ?Empresa $empresa = null): array
    {
        $empresa ??= $nota->empresa ?? $this->resolveEmpresa($nota->empresa_id);
        $xml = $this->resolveXml($nota);
        $fromXml = $xml !== null ? $this->parseXml($xml) : null;

        if ($fromXml !== null) {
            $emitente = $fromXml['emitente'];
            $destinatario = $fromXml['destinatario'] ?? $this->buildDestinatarioFromEmpresa($empresa);
            $itens = $fromXml['itens'];
            $totais = $fromXml['totais'];
            $natureza = $fromXml['natureza_operacao'];
            $protocolo = $fromXml['protocolo'];
            $serie = $fromXml['serie'];
            $tipoOperacao = $fromXml['tipo_operacao'];
            $tipoOperacaoLabel = $fromXml['tipo_operacao_label'];
            $numeroNota = $this->danfe->formatNumeroNota($fromXml['numero'] ?: $nota->numero);
            $dataEmissao = $fromXml['data_emissao'] ?: ($nota->data_emissao?->format('d/m/Y') ?? '');
            $dataEntrada = $fromXml['data_entrada'] ?: ($nota->data_entrada?->format('d/m/Y') ?? '');
            $horaEntrada = (string) ($fromXml['hora_entrada'] ?? '');
            $informacoes = $fromXml['informacoes_complementares'];
            $informacoesFisco = (string) ($fromXml['informacoes_fisco'] ?? '');
            $transportador = $fromXml['transportador'] ?? $this->emptyTransportador();
            $volumes = $fromXml['volumes'] ?? $this->emptyVolumes();
            $duplicatas = $fromXml['duplicatas'] ?? [];
            $fatura = $fromXml['fatura'] ?? $this->emptyFatura();
            $chaveXml = preg_replace('/\D/', '', (string) ($fromXml['chave'] ?? '')) ?? '';
        } else {
            $emitente = $this->buildEmitenteFromNota($nota);
            $destinatario = $this->buildDestinatarioFromEmpresa($empresa);
            $total = (float) $nota->total;
            $itens = [[
                'item' => '1',
                'codigo' => '—',
                'descricao' => 'ITENS CONFORME XML DA NF-e (resumo DF-e — detalhamento indisponível)',
                'ncm' => '',
                'cst' => '',
                'cfop' => '',
                'un' => 'UN',
                'quant' => '1,0000',
                'valor_unit' => number_format($total, 4, ',', '.'),
                'valor_total' => number_format($total, 2, ',', '.'),
                'desconto' => '0,00',
                'base_icms' => '0,00',
                'valor_icms' => '0,00',
                'valor_ipi' => '0,00',
                'aliq_icms' => '0,00',
                'aliq_ipi' => '0,00',
            ]];
            $totais = $this->emptyTotais($total);
            $natureza = 'ENTRADA DE MERCADORIAS';
            $protocolo = '';
            $keyParts = $this->danfe->extractNfeKeyParts($nota->chave);
            $serie = str_pad($keyParts['serie'], 3, '0', STR_PAD_LEFT);
            $tipoOperacao = '1';
            $tipoOperacaoLabel = 'SAÍDA';
            $numeroNota = $this->danfe->formatNumeroNota($nota->numero);
            $dataEmissao = $nota->data_emissao?->format('d/m/Y') ?? '';
            $dataEntrada = $nota->data_entrada?->format('d/m/Y') ?? '';
            $horaEntrada = '';
            $informacoes = implode("\n", array_filter([
                filled($nota->chave) ? 'CHAVE NF-e: ' . preg_replace('/\D/', '', (string) $nota->chave) : null,
                'Documento gerado a partir do resumo DF-e. Itens detalhados exigem o XML completo (procNFe).',
            ]));
            $informacoesFisco = '';
            $transportador = $this->emptyTransportador();
            $volumes = $this->emptyVolumes();
            $duplicatas = [];
            $fatura = $this->emptyFatura();
            $chaveXml = '';
        }

        $chave = strlen($chaveXml) === 44
            ? $chaveXml
            : (preg_replace('/\D/', '', (string) $nota->chave) ?? '');

        return [
            'nota' => $nota,
            'empresa' => $empresa,
            'emitente' => $emitente,
            'destinatario' => $destinatario,
            'chave' => $chave,
            'chaveFormatada' => $this->danfe->formatChave($chave),
            'barcodeDataUri' => $this->danfe->barcodeDataUri($chave),
            'numeroNota' => $numeroNota,
            'serie' => $serie,
            'modelo' => '55',
            'tipoOperacao' => $tipoOperacao,
            'tipoOperacaoLabel' => $tipoOperacaoLabel,
            'naturezaOperacao' => $natureza,
            'protocolo' => $protocolo,
            'dataEmissao' => $dataEmissao,
            'dataEntrada' => $dataEntrada,
            'horaEntrada' => $horaEntrada,
            'itens' => $itens,
            'totais' => $totais,
            'transportador' => $transportador,
            'volumes' => $volumes,
            'duplicatas' => $duplicatas,
            'fatura' => $fatura,
            'informacoesComplementares' => $informacoes,
            'informacoesFisco' => $informacoesFisco,
            'printedAt' => now(),
            'espelho' => false,
        ];
    }

    public function resolveXml(NotaFornecedor $nota): ?string
    {
        if (filled($nota->xml) && $this->isProcNfeXml((string) $nota->xml)) {
            return (string) $nota->xml;
        }

        if (filled($nota->xml) && str_contains((string) $nota->xml, '<NFe')) {
            return (string) $nota->xml;
        }

        $fromLog = $this->xmlFromSyncLog($nota);

        if ($fromLog !== null && ($this->isProcNfeXml($fromLog) || str_contains($fromLog, '<NFe'))) {
            if (blank($nota->xml) || ! $this->isProcNfeXml((string) $nota->xml)) {
                $nota->forceFill(['xml' => $fromLog])->saveQuietly();
            }

            return $fromLog;
        }

        return filled($nota->xml) ? (string) $nota->xml : $fromLog;
    }

    private function xmlFromSyncLog(NotaFornecedor $nota): ?string
    {
        if (blank($nota->chave)) {
            return null;
        }

        $log = ContadorCloudSyncLog::query()
            ->where('empresa_id', $nota->empresa_id)
            ->where('chave', $nota->chave)
            ->where('referencia_type', 'nota_fornecedor')
            ->orderByDesc('id')
            ->first();

        if (! $log || blank($log->payload_json)) {
            return null;
        }

        $payload = json_decode((string) $log->payload_json, true);

        if (! is_array($payload) || blank($payload['xml_base64'] ?? null)) {
            return null;
        }

        $xml = base64_decode((string) $payload['xml_base64'], true);

        return is_string($xml) && $xml !== '' ? $xml : null;
    }

    private function isProcNfeXml(string $xml): bool
    {
        return str_contains($xml, '<nfeProc') || str_contains($xml, '<infNFe');
    }

    /**
     * Recusa NF-e cancelada, denegada ou com protocolo incompatível com uso.
     * XML sem infProt (resumo) não é recusado aqui.
     */
    public function motivoRecusaImportacao(string $xml): ?string
    {
        if (preg_match('/<tpEvento>\s*110111\s*<\/tpEvento>/', $xml) === 1) {
            return 'NF-e cancelada (evento 110111). A importação foi recusada.';
        }

        // Resumo da Distribuição DF-e (resNFe): cSitNFe 3 = cancelada.
        if (preg_match('/<cSitNFe>\s*3\s*<\/cSitNFe>/', $xml) === 1) {
            return 'NF-e cancelada (situação 3). A operação foi recusada.';
        }

        $dom = new DOMDocument();
        if (! @$dom->loadXML($xml)) {
            return null;
        }

        $prot = $dom->getElementsByTagName('infProt')->item(0);
        if (! $prot instanceof DOMElement) {
            return null;
        }

        $cStat = trim($this->child($prot, 'cStat'));
        if ($cStat === '' || $cStat === '100' || $cStat === '150') {
            return null;
        }

        return match ($cStat) {
            '101', '151' => 'NF-e cancelada (cStat '.$cStat.'). A importação foi recusada.',
            '110', '301', '302', '303' => 'NF-e denegada (cStat '.$cStat.'). A importação foi recusada.',
            default => 'NF-e com situação fiscal incompatível (cStat '.$cStat.'). A importação foi recusada.',
        };
    }

    /**
     * Valida a chave de acesso do XML antes de vincular a uma nota: 44 dígitos, modelo 55, dígito
     * verificador, protocolo com a mesma chave e CNPJ do emitente e número conferindo com a chave.
     *
     * @param  array<string, mixed>  $parsed  retorno de {@see self::parseXml()}
     */
    public function motivoChaveInvalida(string $xml, array $parsed): ?string
    {
        $chave = preg_replace('/\D/', '', (string) ($parsed['chave'] ?? '')) ?? '';

        if (strlen($chave) !== 44) {
            return 'O XML não traz uma chave de acesso válida (44 dígitos).';
        }

        if (substr($chave, 20, 2) !== '55') {
            return 'A chave de acesso do XML não é de NF-e (modelo 55).';
        }

        if ((int) $chave[43] !== ChaveAcesso::digitoVerificador(substr($chave, 0, 43))) {
            return 'Dígito verificador da chave de acesso do XML inválido.';
        }

        if (preg_match('/<infProt\b[^>]*>[\s\S]*?<chNFe>\s*(\d{44})\s*<\/chNFe>/', $xml, $m) === 1 && $m[1] !== $chave) {
            return 'A chave do protocolo de autorização é diferente da chave da NF-e do XML.';
        }

        $docEmit = preg_replace('/\D/', '', (string) ($parsed['emitente']['cnpj'] ?? '')) ?? '';

        if ($docEmit !== '' && substr($chave, 6, 14) !== str_pad($docEmit, 14, '0', STR_PAD_LEFT)) {
            return 'O CNPJ do emitente não confere com a chave de acesso do XML.';
        }

        $numero = preg_replace('/\D/', '', (string) ($parsed['numero'] ?? '')) ?? '';

        if ($numero !== '' && (int) substr($chave, 25, 9) !== (int) $numero) {
            return 'O número da NF-e não confere com a chave de acesso do XML.';
        }

        return null;
    }

    public function parseXml(string $xml): ?array
    {
        if (! $this->isProcNfeXml($xml) && ! str_contains($xml, '<NFe')) {
            return null;
        }

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;

        if (! @$dom->loadXML($xml)) {
            return null;
        }

        $infNfe = $dom->getElementsByTagName('infNFe')->item(0);

        if (! $infNfe instanceof DOMElement) {
            return null;
        }

        $ide = $infNfe->getElementsByTagName('ide')->item(0);
        $emit = $infNfe->getElementsByTagName('emit')->item(0);
        $dest = $infNfe->getElementsByTagName('dest')->item(0);
        $totalNode = $infNfe->getElementsByTagName('total')->item(0);
        $transp = $infNfe->getElementsByTagName('transp')->item(0);
        $cobr = $infNfe->getElementsByTagName('cobr')->item(0);
        $prot = $dom->getElementsByTagName('infProt')->item(0);

        $itens = [];
        $somaBasePis = 0.0;
        $somaBaseCofins = 0.0;
        $somaBaseIpi = 0.0;

        $parsedItens = (new NotaFornecedorFiscalSnapshotParser())->parseItens($xml) ?? [];

        foreach ($parsedItens as $parsedItem) {
            $danfe = $parsedItem['danfe'];
            $icmsVals = $danfe['icms'];
            $ipiVals = $danfe['ipi'];
            $pisVals = $danfe['pis'];
            $cofinsVals = $danfe['cofins'];
            $ibscbsItem = $danfe['ibscbs'];
            $qCom = (float) $danfe['quant_num'];
            $vUnCom = (float) $danfe['valor_unit_num'];
            $vProd = (float) $danfe['valor_total_num'];
            $vDesc = (float) $danfe['desconto_num'];

            $somaBasePis += (float) ($pisVals['v_bc'] ?? 0);
            $somaBaseCofins += (float) ($cofinsVals['v_bc'] ?? 0);
            $somaBaseIpi += (float) ($ipiVals['v_bc'] ?? 0);

            $itens[] = [
                'item' => (string) $danfe['item'],
                'codigo' => (string) $danfe['codigo'],
                'ean' => (string) $danfe['ean'],
                'descricao' => (string) $danfe['descricao'],
                'info_adicionais' => (string) $danfe['info_adicionais'],
                'ncm' => (string) $danfe['ncm'],
                'cest' => (string) $danfe['cest'],
                'cst' => (string) $danfe['cst'],
                'cfop' => (string) $danfe['cfop'],
                'un' => (string) $danfe['un'],
                'quant' => number_format($qCom, 4, ',', '.'),
                'quant_num' => $qCom,
                'valor_unit' => number_format($vUnCom, 4, ',', '.'),
                'valor_unit_num' => $vUnCom,
                'valor_total_num' => $vProd,
                'valor_total' => number_format($vProd, 2, ',', '.'),
                'desconto' => number_format($vDesc, 2, ',', '.'),
                'base_icms' => number_format((float) ($icmsVals['v_bc'] ?? 0), 2, ',', '.'),
                'valor_icms' => number_format((float) ($icmsVals['v_icms'] ?? 0), 2, ',', '.'),
                'base_icms_st' => number_format((float) ($icmsVals['v_bc_st'] ?? 0), 2, ',', '.'),
                'valor_icms_st' => number_format((float) ($icmsVals['v_icms_st'] ?? 0), 2, ',', '.'),
                'valor_ipi' => number_format((float) ($ipiVals['v_ipi'] ?? 0), 2, ',', '.'),
                'valor_pis' => number_format((float) ($pisVals['v_pis'] ?? 0), 2, ',', '.'),
                'valor_cofins' => number_format((float) ($cofinsVals['v_cofins'] ?? 0), 2, ',', '.'),
                'aliq_icms' => number_format((float) ($icmsVals['p_icms'] ?? 0), 2, ',', '.'),
                'aliq_ipi' => number_format((float) ($ipiVals['p_ipi'] ?? 0), 2, ',', '.'),
                'tem_st' => (bool) $danfe['tem_st'],
                'tipo_icms' => (string) $danfe['tipo_icms'],
                'base_ibs_cbs' => number_format((float) ($ibscbsItem['v_bc'] ?? 0), 2, ',', '.'),
                'valor_ibs' => number_format((float) ($ibscbsItem['v_ibs'] ?? 0), 2, ',', '.'),
                'valor_cbs' => number_format((float) ($ibscbsItem['v_cbs'] ?? 0), 2, ',', '.'),
                'aliq_ibs' => number_format((float) ($ibscbsItem['p_ibs'] ?? 0), 4, ',', '.'),
                'aliq_cbs' => number_format((float) ($ibscbsItem['p_cbs'] ?? 0), 4, ',', '.'),
                'lotes' => $danfe['lotes'],
            ];
        }

        if ($itens === []) {
            return null;
        }

        $icmsTot = $totalNode instanceof DOMElement
            ? $totalNode->getElementsByTagName('ICMSTot')->item(0)
            : null;

        $ibscbsTot = $this->extractIbscbsTotais($totalNode instanceof DOMElement ? $totalNode : null);

        $totais = [
            'subtotal' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vProd') : '0'),
            'frete' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vFrete') : '0'),
            'despesas' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vOutro') : '0'),
            'seguro' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vSeg') : '0'),
            'desconto' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vDesc') : '0'),
            'total' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vNF') : '0'),
            'base_icms' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vBC') : '0'),
            'total_icms' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vICMS') : '0'),
            'base_pis' => number_format(
                $somaBasePis > 0
                    ? $somaBasePis
                    : (float) str_replace(',', '.', $icmsTot instanceof DOMElement ? ($this->child($icmsTot, 'vProd') ?: '0') : '0'),
                2,
                ',',
                '.',
            ),
            'total_pis' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vPIS') : '0'),
            'base_cofins' => number_format(
                $somaBaseCofins > 0
                    ? $somaBaseCofins
                    : (float) str_replace(',', '.', $icmsTot instanceof DOMElement ? ($this->child($icmsTot, 'vProd') ?: '0') : '0'),
                2,
                ',',
                '.',
            ),
            'total_cofins' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vCOFINS') : '0'),
            'base_ipi' => number_format($somaBaseIpi, 2, ',', '.'),
            'total_ipi' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vIPI') : '0'),
            'base_st' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vBCST') : '0'),
            'total_st' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vST') : '0'),
            // aliases usados no DANFE
            'valor_icms' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vICMS') : '0'),
            'base_icms_st' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vBCST') : '0'),
            'valor_icms_st' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vST') : '0'),
            'total_produtos' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vProd') : '0'),
            'outras' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vOutro') : '0'),
            'total_nota' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vNF') : '0'),
            'base_ibs_cbs' => number_format($ibscbsTot['v_bc'], 2, ',', '.'),
            'valor_ibs' => number_format($ibscbsTot['v_ibs'], 2, ',', '.'),
            'valor_cbs' => number_format($ibscbsTot['v_cbs'], 2, ',', '.'),
            // Demais componentes do vNF (leiaute 4.00 / NT 2023.004).
            'fcp_st' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vFCPST') : '0'),
            'icms_desonerado' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vICMSDeson') : '0'),
            'icms_desonerado_deduzido' => number_format($this->icmsDesoneradoDeduzidoDoVnf($infNfe, $icmsTot instanceof DOMElement ? $icmsTot : null), 2, ',', '.'),
            'ii' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vII') : '0'),
            'ipi_devolvido' => $this->money($icmsTot instanceof DOMElement ? $this->child($icmsTot, 'vIPIDevol') : '0'),
            'servicos' => $this->money($this->issqnServicos($totalNode instanceof DOMElement ? $totalNode : null)),
        ];

        $serie = $ide instanceof DOMElement ? ($this->child($ide, 'serie') ?: '1') : '1';
        $numero = $ide instanceof DOMElement ? $this->child($ide, 'nNF') : '';
        $natOp = $ide instanceof DOMElement ? $this->child($ide, 'natOp') : 'VENDA';
        $tpNF = $ide instanceof DOMElement ? $this->child($ide, 'tpNF') : '1';
        $dhEmi = $ide instanceof DOMElement ? $this->child($ide, 'dhEmi') : '';
        $dhSaiEnt = $ide instanceof DOMElement ? $this->child($ide, 'dhSaiEnt') : '';
        $nProt = $prot instanceof DOMElement ? $this->child($prot, 'nProt') : '';
        $dhRecbto = $prot instanceof DOMElement ? $this->child($prot, 'dhRecbto') : '';

        $infAdic = $infNfe->getElementsByTagName('infAdic')->item(0);
        $infCpl = $infAdic instanceof DOMElement ? $this->child($infAdic, 'infCpl') : '';
        $infAdFisco = $infAdic instanceof DOMElement ? $this->child($infAdic, 'infAdFisco') : '';

        $chave = '';
        $idAttr = $infNfe->getAttribute('Id');
        if (is_string($idAttr) && preg_match('/(\d{44})/', $idAttr, $mId)) {
            $chave = $mId[1];
        }
        if ($chave === '' && $prot instanceof DOMElement) {
            $chProt = preg_replace('/\D/', '', $this->child($prot, 'chNFe')) ?? '';
            if (strlen($chProt) === 44) {
                $chave = $chProt;
            }
        }

        $emitente = $this->buildPartyFromXml($emit instanceof DOMElement ? $emit : null, 'enderEmit');
        if ($emit instanceof DOMElement) {
            $emitente['ie_st'] = $this->child($emit, 'IEST');
            $emitente['crt'] = $this->child($emit, 'CRT');
        }

        return [
            'chave' => $chave,
            'emitente' => $emitente,
            'destinatario' => $this->buildPartyFromXml($dest instanceof DOMElement ? $dest : null, 'enderDest'),
            'itens' => $itens,
            'totais' => $totais,
            'transportador' => $this->extractTransportador($transp instanceof DOMElement ? $transp : null),
            'volumes' => $this->extractVolumes($transp instanceof DOMElement ? $transp : null),
            'duplicatas' => $this->extractDuplicatas($cobr instanceof DOMElement ? $cobr : null),
            'fatura' => $this->extractFatura($cobr instanceof DOMElement ? $cobr : null),
            'natureza_operacao' => mb_strtoupper($natOp !== '' ? $natOp : 'VENDA', 'UTF-8'),
            'protocolo' => trim($nProt.($dhRecbto !== '' ? ' '.$this->formatDateTime($dhRecbto) : '')),
            'serie' => str_pad(ltrim($serie, '0') ?: '0', 3, '0', STR_PAD_LEFT),
            'numero' => $numero,
            'tipo_operacao' => $tpNF === '0' ? '0' : '1',
            'tipo_operacao_label' => $tpNF === '0' ? 'ENTRADA' : 'SAÍDA',
            'data_emissao' => $this->formatDate($dhEmi),
            'data_entrada' => $this->formatDate($dhSaiEnt !== '' ? $dhSaiEnt : $dhRecbto),
            'hora_entrada' => $this->formatTime($dhSaiEnt !== '' ? $dhSaiEnt : $dhRecbto),
            'informacoes_complementares' => $infCpl !== ''
                ? $infCpl
                : 'DOCUMENTO AUXILIAR GERADO PELO UNITECH ERP WEB A PARTIR DO XML DA NF-e.',
            'informacoes_fisco' => $infAdFisco,
        ];
    }

    /**
     * @return array{cst: string, cst_puro: string, v_bc: float, p_icms: float, v_icms: float, v_bc_st: float, v_icms_st: float, p_mva_st: float}
     */
    private function extractIcms(?DOMElement $imposto): array
    {
        $empty = [
            'cst' => '',
            'cst_puro' => '',
            'v_bc' => 0.0,
            'p_icms' => 0.0,
            'v_icms' => 0.0,
            'v_bc_st' => 0.0,
            'v_icms_st' => 0.0,
            'p_mva_st' => 0.0,
        ];

        if (! $imposto) {
            return $empty;
        }

        $icms = $imposto->getElementsByTagName('ICMS')->item(0);

        if (! $icms instanceof DOMElement) {
            return $empty;
        }

        foreach ($icms->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            $cst = $this->child($child, 'CST') ?: $this->child($child, 'CSOSN');
            $orig = $this->child($child, 'orig');

            return [
                'cst' => $orig !== '' ? $orig.$cst : $cst,
                'cst_puro' => $cst,
                'v_bc' => (float) str_replace(',', '.', $this->child($child, 'vBC') ?: '0'),
                'p_icms' => (float) str_replace(',', '.', $this->child($child, 'pICMS') ?: '0'),
                'v_icms' => (float) str_replace(',', '.', $this->child($child, 'vICMS') ?: '0'),
                'v_bc_st' => (float) str_replace(',', '.', $this->child($child, 'vBCST') ?: '0'),
                'v_icms_st' => (float) str_replace(',', '.', $this->child($child, 'vICMSST') ?: '0'),
                'p_mva_st' => (float) str_replace(',', '.', $this->child($child, 'pMVAST') ?: '0'),
            ];
        }

        return $empty;
    }

    /**
     * @param  array{cst?: string, cst_puro?: string, v_bc_st?: float, v_icms_st?: float}  $icmsVals
     */
    private function itemTemSt(array $icmsVals, string $cfopXml): bool
    {
        if (((float) ($icmsVals['v_icms_st'] ?? 0)) > 0.0 || ((float) ($icmsVals['v_bc_st'] ?? 0)) > 0.0) {
            return true;
        }

        $cstPuro = preg_replace('/\D/', '', (string) ($icmsVals['cst_puro'] ?? '')) ?? '';

        if ($cstPuro === '') {
            $cstFull = preg_replace('/\D/', '', (string) ($icmsVals['cst'] ?? '')) ?? '';
            if (strlen($cstFull) >= 3 && in_array(substr($cstFull, -3), ['201', '202', '203', '500'], true)) {
                $cstPuro = substr($cstFull, -3);
            } elseif (strlen($cstFull) >= 2) {
                $cstPuro = substr($cstFull, -2);
            } else {
                $cstPuro = $cstFull;
            }
        }

        if (in_array($cstPuro, ['10', '30', '60', '70', '201', '202', '203', '500'], true)) {
            return true;
        }

        return CfopEntradaResolver::isCfopSaidaSt($cfopXml);
    }

    /**
     * @param  array{cst?: string, cst_puro?: string}  $icmsVals
     */
    private function resolveTipoIcms(array $icmsVals, bool $temSt): string
    {
        if ($temSt) {
            return 'st';
        }

        $cstPuro = preg_replace('/\D/', '', (string) ($icmsVals['cst_puro'] ?? '')) ?? '';

        if ($cstPuro === '') {
            $cstFull = preg_replace('/\D/', '', (string) ($icmsVals['cst'] ?? '')) ?? '';
            $cstPuro = strlen($cstFull) >= 2 ? substr($cstFull, -2) : $cstFull;
        }

        if (in_array($cstPuro, ['40', '41', '50'], true)) {
            return 'isento';
        }

        // CSOSN isentos / sem destaque comum
        if (in_array($cstPuro, ['300', '400'], true) || in_array(substr($cstPuro, -3), ['300', '400'], true)) {
            return 'isento';
        }

        return 'normal';
    }

    /**
     * @return array{v_bc: float, v_ibs: float, v_cbs: float, p_ibs: float, p_cbs: float}
     */
    private function extractIbscbsItem(?DOMElement $imposto): array
    {
        $empty = ['v_bc' => 0.0, 'v_ibs' => 0.0, 'v_cbs' => 0.0, 'p_ibs' => 0.0, 'p_cbs' => 0.0];

        if (! $imposto) {
            return $empty;
        }

        $ibscbs = $imposto->getElementsByTagName('IBSCBS')->item(0);

        if (! $ibscbs instanceof DOMElement) {
            return $empty;
        }

        $g = $ibscbs->getElementsByTagName('gIBSCBS')->item(0);
        $root = $g instanceof DOMElement ? $g : $ibscbs;

        $gIbsUf = $root->getElementsByTagName('gIBSUF')->item(0);
        $gIbsMun = $root->getElementsByTagName('gIBSMun')->item(0);
        $gCbs = $root->getElementsByTagName('gCBS')->item(0);

        $pIbsUf = $gIbsUf instanceof DOMElement
            ? (float) str_replace(',', '.', $this->child($gIbsUf, 'pIBSUF') ?: '0')
            : 0.0;
        $pIbsMun = $gIbsMun instanceof DOMElement
            ? (float) str_replace(',', '.', $this->child($gIbsMun, 'pIBSMun') ?: '0')
            : 0.0;
        $pCbs = $gCbs instanceof DOMElement
            ? (float) str_replace(',', '.', $this->child($gCbs, 'pCBS') ?: '0')
            : 0.0;

        $vIbs = (float) str_replace(',', '.', $this->child($root, 'vIBS') ?: '0');
        if ($vIbs <= 0.0) {
            $vUf = $gIbsUf instanceof DOMElement
                ? (float) str_replace(',', '.', $this->child($gIbsUf, 'vIBSUF') ?: '0')
                : 0.0;
            $vMun = $gIbsMun instanceof DOMElement
                ? (float) str_replace(',', '.', $this->child($gIbsMun, 'vIBSMun') ?: '0')
                : 0.0;
            $vIbs = $vUf + $vMun;
        }

        $vCbs = $gCbs instanceof DOMElement
            ? (float) str_replace(',', '.', $this->child($gCbs, 'vCBS') ?: '0')
            : 0.0;

        return [
            'v_bc' => (float) str_replace(',', '.', $this->child($root, 'vBC') ?: $this->child($root, 'vBCIBSCBS') ?: '0'),
            'v_ibs' => $vIbs,
            'v_cbs' => $vCbs,
            'p_ibs' => $pIbsUf + $pIbsMun,
            'p_cbs' => $pCbs,
        ];
    }

    /**
     * @return array{v_bc: float, v_ibs: float, v_cbs: float}
     */
    private function extractIbscbsTotais(?DOMElement $totalNode): array
    {
        $empty = ['v_bc' => 0.0, 'v_ibs' => 0.0, 'v_cbs' => 0.0];

        if (! $totalNode) {
            return $empty;
        }

        $ibscbsTot = $totalNode->getElementsByTagName('IBSCBSTot')->item(0);

        if (! $ibscbsTot instanceof DOMElement) {
            return $empty;
        }

        $gIbs = $ibscbsTot->getElementsByTagName('gIBS')->item(0);
        $vIbs = 0.0;
        if ($gIbs instanceof DOMElement) {
            $vIbs = (float) str_replace(',', '.', $this->child($gIbs, 'vIBS') ?: '0');
            if ($vIbs <= 0.0) {
                $gUf = $gIbs->getElementsByTagName('gIBSUF')->item(0);
                $gMun = $gIbs->getElementsByTagName('gIBSMun')->item(0);
                $vIbs = ($gUf instanceof DOMElement ? (float) str_replace(',', '.', $this->child($gUf, 'vIBSUF') ?: '0') : 0.0)
                    + ($gMun instanceof DOMElement ? (float) str_replace(',', '.', $this->child($gMun, 'vIBSMun') ?: '0') : 0.0);
            }
        }

        $gCbs = $ibscbsTot->getElementsByTagName('gCBS')->item(0);
        $vCbs = $gCbs instanceof DOMElement
            ? (float) str_replace(',', '.', $this->child($gCbs, 'vCBS') ?: '0')
            : 0.0;

        return [
            'v_bc' => (float) str_replace(',', '.', $this->child($ibscbsTot, 'vBCIBSCBS') ?: '0'),
            'v_ibs' => $vIbs,
            'v_cbs' => $vCbs,
        ];
    }

    /**
     * @return array{p_ipi: float, v_ipi: float, v_bc: float}
     */
    private function extractIpi(?DOMElement $imposto): array
    {
        $empty = ['p_ipi' => 0.0, 'v_ipi' => 0.0, 'v_bc' => 0.0];

        if (! $imposto) {
            return $empty;
        }

        $ipi = $imposto->getElementsByTagName('IPI')->item(0);

        if (! $ipi instanceof DOMElement) {
            return $empty;
        }

        $ipiTrib = $ipi->getElementsByTagName('IPITrib')->item(0);

        if (! $ipiTrib instanceof DOMElement) {
            return $empty;
        }

        return [
            'p_ipi' => (float) str_replace(',', '.', $this->child($ipiTrib, 'pIPI') ?: '0'),
            'v_ipi' => (float) str_replace(',', '.', $this->child($ipiTrib, 'vIPI') ?: '0'),
            'v_bc' => (float) str_replace(',', '.', $this->child($ipiTrib, 'vBC') ?: '0'),
        ];
    }

    /**
     * @return array{v_bc: float, v_pis: float}
     */
    private function extractPis(?DOMElement $imposto): array
    {
        $empty = ['v_bc' => 0.0, 'v_pis' => 0.0];

        if (! $imposto) {
            return $empty;
        }

        $pis = $imposto->getElementsByTagName('PIS')->item(0);

        if (! $pis instanceof DOMElement) {
            return $empty;
        }

        foreach ($pis->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            return [
                'v_bc' => (float) str_replace(',', '.', $this->child($child, 'vBC') ?: '0'),
                'v_pis' => (float) str_replace(',', '.', $this->child($child, 'vPIS') ?: '0'),
            ];
        }

        return $empty;
    }

    /**
     * @return array{v_bc: float, v_cofins: float}
     */
    private function extractCofins(?DOMElement $imposto): array
    {
        $empty = ['v_bc' => 0.0, 'v_cofins' => 0.0];

        if (! $imposto) {
            return $empty;
        }

        $cofins = $imposto->getElementsByTagName('COFINS')->item(0);

        if (! $cofins instanceof DOMElement) {
            return $empty;
        }

        foreach ($cofins->childNodes as $child) {
            if (! $child instanceof DOMElement) {
                continue;
            }

            return [
                'v_bc' => (float) str_replace(',', '.', $this->child($child, 'vBC') ?: '0'),
                'v_cofins' => (float) str_replace(',', '.', $this->child($child, 'vCOFINS') ?: '0'),
            ];
        }

        return $empty;
    }

    /**
     * @return array<string, string>
     */
    private function buildPartyFromXml(?DOMElement $party, string $enderTag): array
    {
        if (! $party) {
            return [
                'nome' => '',
                'fantasia' => '',
                'endereco' => '',
                'logradouro' => '',
                'numero' => '',
                'complemento' => '',
                'bairro' => '',
                'cep' => '',
                'municipio' => '',
                'municipio_codigo' => '',
                'uf' => '',
                'telefone' => '',
                'ie' => '',
                'im' => '',
                'cnpj' => '',
            ];
        }

        $ender = $party->getElementsByTagName($enderTag)->item(0);
        $cnpj = $this->child($party, 'CNPJ') ?: $this->child($party, 'CPF');

        $logradouro = $ender instanceof DOMElement ? mb_strtoupper($this->child($ender, 'xLgr'), 'UTF-8') : '';
        $numero = $ender instanceof DOMElement ? $this->child($ender, 'nro') : '';
        $complemento = $ender instanceof DOMElement ? mb_strtoupper($this->child($ender, 'xCpl'), 'UTF-8') : '';
        $bairro = $ender instanceof DOMElement ? mb_strtoupper($this->child($ender, 'xBairro'), 'UTF-8') : '';
        $cep = $ender instanceof DOMElement ? $this->child($ender, 'CEP') : '';
        $municipio = $ender instanceof DOMElement ? mb_strtoupper($this->child($ender, 'xMun'), 'UTF-8') : '';
        $municipioCodigo = $ender instanceof DOMElement ? $this->child($ender, 'cMun') : '';
        $uf = $ender instanceof DOMElement ? $this->child($ender, 'UF') : '';
        $telefone = $ender instanceof DOMElement ? $this->child($ender, 'fone') : '';

        $endereco = implode(', ', array_filter([
            $logradouro !== '' ? $logradouro : null,
            filled($numero) ? $numero : null,
            $complemento !== '' ? $complemento : null,
        ]));

        return [
            'nome' => mb_strtoupper($this->child($party, 'xNome'), 'UTF-8'),
            'fantasia' => mb_strtoupper($this->child($party, 'xFant'), 'UTF-8'),
            'endereco' => $endereco,
            'logradouro' => $logradouro,
            'numero' => $numero,
            'complemento' => $complemento,
            'bairro' => $bairro,
            'cep' => $cep !== '' ? $this->formatCep($cep) : '',
            'municipio' => $municipio,
            'municipio_codigo' => $municipioCodigo,
            'uf' => $uf,
            'telefone' => $telefone,
            'ie' => $this->child($party, 'IE'),
            'ie_st' => $this->child($party, 'IEST'),
            'im' => $this->child($party, 'IM'),
            'cnpj' => $this->danfe->formatCpfCnpj($cnpj),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function extractTransportador(?DOMElement $transp): array
    {
        $empty = $this->emptyTransportador();

        if (! $transp) {
            return $empty;
        }

        $modFrete = $this->child($transp, 'modFrete');
        $transporta = $transp->getElementsByTagName('transporta')->item(0);
        $veiculo = $transp->getElementsByTagName('veicTransp')->item(0);

        $nome = '';
        $cnpj = '';
        $ie = '';
        $endereco = '';
        $municipio = '';
        $uf = '';

        if ($transporta instanceof DOMElement) {
            $nome = mb_strtoupper($this->child($transporta, 'xNome'), 'UTF-8');
            $cnpj = $this->danfe->formatCpfCnpj(
                $this->child($transporta, 'CNPJ') ?: $this->child($transporta, 'CPF')
            );
            $ie = $this->child($transporta, 'IE');
            $endereco = mb_strtoupper($this->child($transporta, 'xEnder'), 'UTF-8');
            $municipio = mb_strtoupper($this->child($transporta, 'xMun'), 'UTF-8');
            $uf = $this->child($transporta, 'UF');
        }

        $placa = '';
        $placaUf = '';
        $antt = '';

        if ($veiculo instanceof DOMElement) {
            $placa = mb_strtoupper($this->child($veiculo, 'placa'), 'UTF-8');
            $placaUf = $this->child($veiculo, 'UF');
            $antt = $this->child($veiculo, 'RNTC');
        }

        return [
            'nome' => $nome,
            'cnpj' => $cnpj,
            'ie' => $ie,
            'endereco' => $endereco,
            'municipio' => $municipio,
            'uf' => $uf,
            'placa' => $placa,
            'placa_uf' => $placaUf,
            'antt' => $antt,
            'mod_frete' => $modFrete,
            'mod_frete_label' => $this->modFreteLabel($modFrete),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function extractVolumes(?DOMElement $transp): array
    {
        $empty = $this->emptyVolumes();

        if (! $transp) {
            return $empty;
        }

        $qtde = 0.0;
        $especie = [];
        $marca = [];
        $numeracao = [];
        $pesoBruto = 0.0;
        $pesoLiquido = 0.0;

        foreach ($transp->getElementsByTagName('vol') as $vol) {
            if (! $vol instanceof DOMElement) {
                continue;
            }

            $qtde += (float) str_replace(',', '.', $this->child($vol, 'qVol') ?: '0');
            $esp = trim($this->child($vol, 'esp'));
            if ($esp !== '') {
                $especie[] = mb_strtoupper($esp, 'UTF-8');
            }
            $mar = trim($this->child($vol, 'marca'));
            if ($mar !== '') {
                $marca[] = mb_strtoupper($mar, 'UTF-8');
            }
            $nVol = trim($this->child($vol, 'nVol'));
            if ($nVol !== '') {
                $numeracao[] = $nVol;
            }
            $pesoBruto += (float) str_replace(',', '.', $this->child($vol, 'pesoB') ?: '0');
            $pesoLiquido += (float) str_replace(',', '.', $this->child($vol, 'pesoL') ?: '0');
        }

        return [
            'quantidade' => $qtde > 0 ? rtrim(rtrim(number_format($qtde, 3, ',', '.'), '0'), ',') : '',
            'especie' => implode(' / ', array_unique($especie)),
            'marca' => implode(' / ', array_unique($marca)),
            'numeracao' => implode(' / ', array_unique($numeracao)),
            'peso_bruto' => $pesoBruto > 0 ? number_format($pesoBruto, 3, ',', '.') : '',
            'peso_liquido' => $pesoLiquido > 0 ? number_format($pesoLiquido, 3, ',', '.') : '',
        ];
    }

    /**
     * @return list<array{numero: string, vencimento: string, valor: string}>
     */
    private function extractDuplicatas(?DOMElement $cobr): array
    {
        if (! $cobr) {
            return [];
        }

        $out = [];

        foreach ($cobr->getElementsByTagName('dup') as $dup) {
            if (! $dup instanceof DOMElement) {
                continue;
            }

            $out[] = [
                'numero' => $this->child($dup, 'nDup'),
                'vencimento' => $this->formatDate($this->child($dup, 'dVenc')),
                'valor' => $this->money($this->child($dup, 'vDup') ?: '0'),
            ];
        }

        return $out;
    }

    /**
     * @return array{numero: string, valor_original: string, valor_desconto: string, valor_liquido: string}
     */
    private function extractFatura(?DOMElement $cobr): array
    {
        $empty = $this->emptyFatura();

        if (! $cobr) {
            return $empty;
        }

        $fat = $cobr->getElementsByTagName('fat')->item(0);

        if (! $fat instanceof DOMElement) {
            return $empty;
        }

        return [
            'numero' => $this->child($fat, 'nFat'),
            'valor_original' => $this->money($this->child($fat, 'vOrig') ?: '0'),
            'valor_desconto' => $this->money($this->child($fat, 'vDesc') ?: '0'),
            'valor_liquido' => $this->money($this->child($fat, 'vLiq') ?: '0'),
        ];
    }

    private function modFreteLabel(string $modFrete): string
    {
        return match ($modFrete) {
            '0' => '0 - Por conta do Remetente',
            '1' => '1 - Por conta do Destinatário',
            '2' => '2 - Por conta de Terceiros',
            '3' => '3 - Próprio Remetente',
            '4' => '4 - Próprio Destinatário',
            '9' => '9 - Sem Frete',
            default => $modFrete !== '' ? $modFrete : '',
        };
    }

    /**
     * @return array<string, string>
     */
    private function emptyTransportador(): array
    {
        return [
            'nome' => '',
            'cnpj' => '',
            'ie' => '',
            'endereco' => '',
            'municipio' => '',
            'uf' => '',
            'placa' => '',
            'placa_uf' => '',
            'antt' => '',
            'mod_frete' => '',
            'mod_frete_label' => '',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function emptyVolumes(): array
    {
        return [
            'quantidade' => '',
            'especie' => '',
            'marca' => '',
            'numeracao' => '',
            'peso_bruto' => '',
            'peso_liquido' => '',
        ];
    }

    /**
     * @return array{numero: string, valor_original: string, valor_desconto: string, valor_liquido: string}
     */
    private function emptyFatura(): array
    {
        return [
            'numero' => '',
            'valor_original' => '',
            'valor_desconto' => '',
            'valor_liquido' => '',
        ];
    }

    /**
     * @return array<string, string>
     */
    private function buildEmitenteFromNota(NotaFornecedor $nota): array
    {
        return [
            'nome' => mb_strtoupper((string) $nota->nome, 'UTF-8'),
            'fantasia' => '',
            'endereco' => '',
            'logradouro' => '',
            'numero' => '',
            'complemento' => '',
            'bairro' => '',
            'cep' => '',
            'municipio' => '',
            'municipio_codigo' => '',
            'uf' => '',
            'telefone' => '',
            'ie' => '',
            'ie_st' => '',
            'im' => '',
            'cnpj' => $this->danfe->formatCpfCnpj($nota->cnpj),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function buildDestinatarioFromEmpresa(?Empresa $empresa): array
    {
        if (! $empresa) {
            return [
                'nome' => '',
                'endereco' => '',
                'logradouro' => '',
                'numero' => '',
                'complemento' => '',
                'bairro' => '',
                'cep' => '',
                'municipio' => '',
                'municipio_codigo' => '',
                'uf' => '',
                'telefone' => '',
                'ie' => '',
                'ie_st' => '',
                'im' => '',
                'cnpj' => '',
            ];
        }

        $logradouro = filled($empresa->endereco) ? mb_strtoupper(trim((string) $empresa->endereco), 'UTF-8') : '';
        $numero = filled($empresa->numero) ? trim((string) $empresa->numero) : '';
        $bairro = filled($empresa->bairro) ? mb_strtoupper(trim((string) $empresa->bairro), 'UTF-8') : '';
        $cep = filled($empresa->cep) ? $this->formatCep((string) $empresa->cep) : '';

        return [
            'nome' => mb_strtoupper((string) ($empresa->razao_social ?: $empresa->nome ?: $empresa->fantasia), 'UTF-8'),
            'endereco' => implode(', ', array_filter([
                $logradouro !== '' ? $logradouro : null,
                $numero !== '' ? $numero : null,
            ])),
            'logradouro' => $logradouro,
            'numero' => $numero,
            'complemento' => '',
            'bairro' => $bairro,
            'cep' => $cep,
            'municipio' => mb_strtoupper((string) ($empresa->cidade ?? ''), 'UTF-8'),
            'municipio_codigo' => '',
            'uf' => (string) ($empresa->uf ?? ''),
            'telefone' => (string) ($empresa->telefone ?? ''),
            'ie' => (string) ($empresa->ie ?? ''),
            'ie_st' => '',
            'im' => (string) ($empresa->im ?? ''),
            'cnpj' => $this->danfe->formatCpfCnpj($empresa->cnpj),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function emptyTotais(float $totalNota): array
    {
        $zero = '0,00';

        return [
            'subtotal' => number_format($totalNota, 2, ',', '.'),
            'frete' => $zero,
            'despesas' => $zero,
            'seguro' => $zero,
            'desconto' => $zero,
            'total' => number_format($totalNota, 2, ',', '.'),
            'base_icms' => $zero,
            'total_icms' => $zero,
            'base_pis' => $zero,
            'total_pis' => $zero,
            'base_cofins' => $zero,
            'total_cofins' => $zero,
            'base_ipi' => $zero,
            'total_ipi' => $zero,
            'base_st' => $zero,
            'total_st' => $zero,
            'base_ibs_cbs' => $zero,
            'valor_ibs' => $zero,
            'valor_cbs' => $zero,
            'valor_icms' => $zero,
            'base_icms_st' => $zero,
            'valor_icms_st' => $zero,
            'total_produtos' => number_format($totalNota, 2, ',', '.'),
            'outras' => $zero,
            'total_nota' => number_format($totalNota, 2, ',', '.'),
        ];
    }

    /**
     * @return list<array{lote: string, data_validade: string, quantidade: string}>
     */
    private function extractRastros(DOMElement $prod): array
    {
        $lotes = [];

        foreach ($prod->getElementsByTagName('rastro') as $rastro) {
            if (! $rastro instanceof DOMElement) {
                continue;
            }

            $nLote = trim($this->child($rastro, 'nLote'));
            $dVal = trim($this->child($rastro, 'dVal'));
            $qLoteRaw = trim($this->child($rastro, 'qLote'));
            $qLote = (float) str_replace(',', '.', $qLoteRaw !== '' ? $qLoteRaw : '0');

            if ($nLote === '' && $dVal === '' && $qLote <= 0) {
                continue;
            }

            $lotes[] = [
                'lote' => $nLote,
                'data_validade' => $this->formatDate($dVal),
                'quantidade' => number_format(max(0, $qLote), 3, ',', '.'),
            ];
        }

        return $lotes;
    }

    private function child(DOMElement $parent, string $tag): string
    {
        $node = $parent->getElementsByTagName($tag)->item(0);

        return $node ? trim((string) $node->textContent) : '';
    }

    /**
     * ICMS desonerado que reduz o vNF. Desde a NT 2023.004 só deduz o item com indDeduzDeson = 1;
     * XML anterior (sem a tag em nenhum item) deduz o vICMSDeson total, como no leiaute 4.00 original.
     */
    private function icmsDesoneradoDeduzidoDoVnf(DOMElement $infNfe, ?DOMElement $icmsTot): float
    {
        $total = $icmsTot instanceof DOMElement ? (float) ($this->child($icmsTot, 'vICMSDeson') ?: 0) : 0.0;

        if ($total <= 0) {
            return 0.0;
        }

        $temIndicador = false;
        $deduzido = 0.0;

        foreach ($infNfe->getElementsByTagName('ICMS') as $icms) {
            if (! $icms instanceof DOMElement) {
                continue;
            }

            $indicador = $this->child($icms, 'indDeduzDeson');

            if ($indicador === '') {
                continue;
            }

            $temIndicador = true;

            if ($indicador === '1') {
                $deduzido += (float) ($this->child($icms, 'vICMSDeson') ?: 0);
            }
        }

        return round($temIndicador ? $deduzido : $total, 2);
    }

    private function issqnServicos(?DOMElement $totalNode): string
    {
        $issqn = $totalNode?->getElementsByTagName('ISSQNtot')->item(0);

        return $issqn instanceof DOMElement ? $this->child($issqn, 'vServ') : '0';
    }

    private function money(string $value): string
    {
        return number_format((float) str_replace(',', '.', $value ?: '0'), 2, ',', '.');
    }

    private function formatCep(string $cep): string
    {
        $digits = preg_replace('/\D/', '', $cep) ?? '';

        if (strlen($digits) !== 8) {
            return $cep;
        }

        return substr($digits, 0, 5).'-'.substr($digits, 5);
    }

    private function formatDate(string $value): string
    {
        if ($value === '') {
            return '';
        }

        try {
            return (new \DateTimeImmutable($value))->format('d/m/Y');
        } catch (\Throwable) {
            return '';
        }
    }

    private function formatTime(string $value): string
    {
        if ($value === '') {
            return '';
        }

        try {
            return (new \DateTimeImmutable($value))->format('H:i:s');
        } catch (\Throwable) {
            return '';
        }
    }

    private function formatDateTime(string $value): string
    {
        if ($value === '') {
            return '';
        }

        try {
            return (new \DateTimeImmutable($value))->format('d/m/Y H:i:s');
        } catch (\Throwable) {
            return '';
        }
    }
}
