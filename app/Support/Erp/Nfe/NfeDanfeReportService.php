<?php

namespace App\Support\Erp\Nfe;

use App\Models\Cfop;
use App\Models\Empresa;
use App\Models\Nfe;
use App\Models\NfeFatura;
use App\Models\NfeItem;
use App\Models\Person;
use App\Models\Transportadora;
use App\Support\Erp\ErpTimezone;
use App\Support\Erp\Compra\CompraDanfeReportService;
use Barryvdh\DomPDF\Facade\Pdf;
use DOMDocument;
use DOMElement;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;

class NfeDanfeReportService
{
    public function __construct(
        private readonly CompraDanfeReportService $danfe = new CompraDanfeReportService(),
        private readonly NfeDanfeXmlRtcExtractor $xmlRtc = new NfeDanfeXmlRtcExtractor(),
        private readonly NfeChaveBarcode $chaveBarcode = new NfeChaveBarcode(),
        private readonly NfeDanfePageLayout $pageLayout = new NfeDanfePageLayout(),
    ) {}

    public function loadNfe(Nfe $nfe): Nfe
    {
        return $nfe->load([
            'cliente',
            'empresa',
            'transportadora',
            'faturas' => fn ($query) => $query->orderBy('numero'),
            'itens' => fn ($query) => $query->orderBy('item')->with('product'),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function buildViewData(Nfe $nfe, ?Empresa $empresa = null): array
    {
        $nfe = $this->loadNfe($nfe);
        $empresa ??= $nfe->empresa ?? $this->danfe->resolveEmpresa($nfe->empresa_id);
        $cliente = $nfe->cliente;
        $keyParts = $this->danfe->extractNfeKeyParts($nfe->chave);

        // Preferência: valores oficiais do XML autorizado (ICMSTot / det/prod). Sem recalcular.
        $xmlBruto = (string) ($nfe->xml ?? '');
        $xmlMoney = $this->extractAuthorizedXmlMoney($xmlBruto);
        $xmlRtc = $this->xmlRtc->extract($xmlBruto);
        // NF-e autorizada: complementar e fisco vêm do XML, sem reaplicar IBPT/mensagens legais.
        $xmlInfAdic = $this->extractAuthorizedXmlInfAdic($xmlBruto);
        // NT 2026.010: leiaute novo em toda NF-e 55, inclusive reimpressão antiga e Simples Nacional.
        $danfeRtc = true;

        $subtotalProdutos = $xmlMoney['v_prod']
            ?? (float) ($nfe->subtotal > 0 ? $nfe->subtotal : $nfe->itens->sum(fn (NfeItem $item): float => $this->itemVProd($item)));
        $totalNota = $xmlMoney['v_nf']
            ?? (float) ($nfe->total > 0 ? $nfe->total : $subtotalProdutos);
        // vNFTot, quando existir, é o total comercial. Sem a tag, permanece vNF — sem somar IBS/CBS.
        if (($xmlRtc['v_nf_tot'] ?? null) !== null) {
            $totalNota = (float) $xmlRtc['v_nf_tot'];
        }
        $descontoXml = $xmlMoney['v_desc'] ?? null;
        // DIFAL do XML autorizado (quando houver) — não recalcular nem somar em vNF.
        $movimento = (string) ($nfe->movimento ?? '1');
        $isSaida = $movimento !== '0';
        $logoDataUri = $this->logoDataUriDanfe($empresa);
        $itens = $this->buildItens($nfe, $xmlMoney['itens'] ?? null);
        $totais = $this->buildTotais($nfe, $subtotalProdutos, $totalNota, $descontoXml, $xmlMoney);
        $emitente = $this->buildEmpresaBlock($empresa);
        $crt = '';
        $crtLabel = '';
        $danfeRtcAvisos = [];

        $itens = $this->aplicarRtcNosItens($nfe, $itens, $xmlRtc);
        $conciliacao = $this->conciliarValoresComerciaisRtc(
            $itens,
            $totais,
            $xmlRtc,
            $xmlMoney,
            $totalNota,
        );
        $itens = $conciliacao['itens'];
        $totais = $conciliacao['totais'];
        $totalNota = $conciliacao['total_nota'];
        $danfeRtcAvisos = $conciliacao['avisos'];
        $totais = $this->aplicarRtcNosTotais($totais, $xmlRtc, $nfe, $totalNota);
        $crt = trim((string) ($xmlRtc['crt'] ?? ''));
        if ($crt === '') {
            $crt = (string) \App\Support\Fiscal\RegimeCrtMapper::toCrt(
                $empresa?->regime_tributario ?? 'simples',
                strict: false,
            );
        }
        $crtLabel = $this->crtLabel($crt);
        if (filled($xmlRtc['ie_st'] ?? null)) {
            $emitente['ie_st'] = (string) $xmlRtc['ie_st'];
        }

        $payload = [
            'nfe' => $nfe,
            'empresa' => $empresa,
            'cliente' => $cliente,
            'emitente' => $emitente,
            'destinatario' => $this->buildPersonBlock($cliente),
            'chave' => $this->onlyDigits($nfe->chave),
            'chaveFormatada' => $this->danfe->formatChave($nfe->chave),
            'barcodeDataUri' => $this->chaveBarcode->dataUri($nfe->chave),
            'numeroNota' => $this->danfe->formatNumeroNota($nfe->numero),
            'serie' => str_pad(ltrim((string) ($nfe->serie ?: $keyParts['serie']), '0') ?: '0', 3, '0', STR_PAD_LEFT),
            'modelo' => str_pad((string) ($nfe->modelo ?: $keyParts['modelo'] ?: '55'), 2, '0', STR_PAD_LEFT),
            'tipoOperacao' => $isSaida ? '1' : '0',
            'tipoOperacaoLabel' => $isSaida ? 'SAÍDA' : 'ENTRADA',
            'naturezaOperacao' => mb_strtoupper($this->resolveNaturezaOperacao($nfe), 'UTF-8'),
            'protocolo' => trim((string) ($nfe->protocolo ?? '')),
            'dataEmissao' => $nfe->data_emissao?->format('d/m/Y') ?? '',
            'dataEntrada' => $nfe->data_saida?->format('d/m/Y') ?? ($nfe->data_emissao?->format('d/m/Y') ?? ''),
            'horaEntrada' => filled($nfe->hora_saida) ? substr((string) $nfe->hora_saida, 0, 5) : '',
            'itens' => $itens,
            'totais' => $totais,
            'transportador' => $this->buildTransportador($nfe),
            'volumes' => $this->buildVolumes($nfe, $xmlMoney),
            'duplicatas' => $this->buildDuplicatas($nfe),
            'fatura' => $this->buildFatura($nfe, $totalNota),
            'informacoesComplementares' => $xmlInfAdic['infCpl'] ?? $this->buildInformacoesComplementares($nfe, $empresa),
            'informacoesFisco' => $xmlInfAdic['infAdFisco'] ?? (filled($nfe->obs_fisco) ? trim((string) $nfe->obs_fisco) : ''),
            'logoDataUri' => $logoDataUri,
            'logoUrl' => null,
            'printedAt' => ErpTimezone::toLocal(),
            'printedBy' => trim((string) (Auth::user()?->name ?? '')),
            'danfeRtc' => $danfeRtc,
            'danfeRtcAvisos' => $danfeRtcAvisos,
            'crt' => $crt,
            'crtLabel' => $crtLabel,
        ];
        $payload['danfePages'] = $this->pageLayout->paginate($payload);

        return $payload;
    }

    /**
     * @return array{path: string, name: string, display: string}
     */
    public function storePdfAttachment(Nfe $nfe, ?Empresa $empresa = null): array
    {
        $data = $this->buildViewData($nfe, $empresa);
        $directory = storage_path('app/temp/nfe');

        File::ensureDirectoryExists($directory);

        $path = $directory . DIRECTORY_SEPARATOR . 'nfe-' . $nfe->id . '-' . uniqid('', true) . '.pdf';
        $numeroDigits = preg_replace('/\D/', '', (string) $nfe->numero) ?: (string) $nfe->id;
        $name = 'DANFE-NFE-' . $numeroDigits . '.PDF';

        $this->saveDanfePdf('reports.nfe-danfe-pdf', $data, $path);

        return [
            'path' => $path,
            'name' => $name,
            'display' => $name,
        ];
    }

    /**
     * @return array{path: string, name: string, display: string}|null
     */
    public function storeXmlAttachment(Nfe $nfe): ?array
    {
        $xml = trim((string) ($nfe->xml ?? ''));

        if ($xml === '') {
            return null;
        }

        $chave = preg_replace('/\D/', '', (string) ($nfe->chave ?? '')) ?? '';

        if ($chave === '') {
            return null;
        }

        $directory = storage_path('app/temp/nfe-xml');
        File::ensureDirectoryExists($directory);

        $name = $chave.'.xml';
        $path = $directory.DIRECTORY_SEPARATOR.$name.'-'.uniqid('', true);

        file_put_contents($path, $xml);

        return [
            'path' => $path,
            'name' => $name,
            'display' => $name,
        ];
    }

    /**
     * @return list<array{id: string, name: string, path: string, display: string}>
     */
    public function buildDispatchAttachments(Nfe $nfe, ?Empresa $empresa = null): array
    {
        $pdf = $this->storePdfAttachment($nfe, $empresa);

        $attachments = [[
            'id' => 'danfe',
            'name' => $pdf['name'],
            'path' => $pdf['path'],
            'display' => $pdf['display'],
        ]];

        $xml = $this->storeXmlAttachment($nfe);

        if ($xml) {
            $attachments[] = [
                'id' => 'xml',
                'name' => $xml['name'],
                'path' => $xml['path'],
                'display' => $xml['display'],
            ];
        }

        return $attachments;
    }

    public function defaultWhatsAppMessage(Nfe $nfe): string
    {
        $nfe = $this->loadNfe($nfe);
        $numero = ltrim((string) $nfe->numero, '0') ?: (string) $nfe->numero;
        $chave = $this->danfe->formatChave($nfe->chave);
        $total = number_format($this->valorComercialNota($nfe), 2, ',', '.');

        $lines = array_filter([
            'Olá! Segue a NF-e emitida:',
            "Nota: {$numero} | Série: {$nfe->serie}",
            filled($nfe->protocolo) ? "Protocolo: {$nfe->protocolo}" : null,
            filled($chave) ? "Chave: {$chave}" : null,
            "Valor total: R$ {$total}",
        ]);

        return implode("\n", $lines);
    }

    public function defaultEmailSubject(Nfe $nfe): string
    {
        $numero = ltrim((string) $nfe->numero, '0') ?: (string) $nfe->numero;

        return 'NF-e nº ' . $numero . ' — DANFE';
    }

    public function defaultEmailMessage(Nfe $nfe, string $destinatarioNome = ''): string
    {
        $nfe = $this->loadNfe($nfe);
        $numero = ltrim((string) $nfe->numero, '0') ?: (string) $nfe->numero;
        $total = number_format($this->valorComercialNota($nfe), 2, ',', '.');
        $saudacao = filled($destinatarioNome)
            ? 'Olá, ' . $destinatarioNome . '!'
            : 'Olá!';

        $lines = array_filter([
            $saudacao,
            '',
            'Segue em anexo a DANFE e o XML da NF-e emitida.',
            "Nota: {$numero} | Série: {$nfe->serie}",
            filled($nfe->protocolo) ? "Protocolo: {$nfe->protocolo}" : null,
            "Valor total: R$ {$total}",
            '',
            'Atenciosamente.',
        ], static fn (?string $line): bool => $line !== null);

        return implode("\n", $lines);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function streamDanfePdf(array $data, string $view, string $filename): \Symfony\Component\HttpFoundation\Response
    {
        $data['danfeRtc'] = true;
        $data['danfePdf'] = true;
        $pdf = Pdf::loadView($view, $data)->setPaper('a4', 'portrait');
        $dompdf = $pdf->getDomPDF();
        $dompdf->render();

        return response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="'.$filename.'"',
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function saveDanfePdf(string $view, array $data, string $path): void
    {
        $data['danfeRtc'] = true;
        $data['danfePdf'] = true;
        $pdf = Pdf::loadView($view, $data)->setPaper('a4', 'portrait');
        $dompdf = $pdf->getDomPDF();
        $dompdf->render();
        file_put_contents($path, $dompdf->output());
    }

    /**
     * @return array<string, string>
     */
    protected function buildEmpresaBlock(?Empresa $empresa): array
    {
        if (! $empresa) {
            return $this->emptyPartyBlock();
        }

        return [
            'nome' => mb_strtoupper((string) ($empresa->razao_social ?: $empresa->nome ?: $empresa->fantasia), 'UTF-8'),
            'fantasia' => mb_strtoupper(trim((string) ($empresa->fantasia ?: '')), 'UTF-8'),
            'endereco' => $this->formatEndereco($empresa->endereco, $empresa->numero, $empresa->bairro, $empresa->cep),
            'municipio' => mb_strtoupper((string) ($empresa->cidade ?? ''), 'UTF-8'),
            'uf' => (string) ($empresa->uf ?? ''),
            'telefone' => (string) ($empresa->telefone ?? ''),
            'ie' => (string) ($empresa->ie ?? ''),
            'im' => (string) ($empresa->im ?? ''),
            'cnpj' => $this->danfe->formatCpfCnpj($empresa->cnpj),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function buildPersonBlock(?Person $person): array
    {
        if (! $person) {
            return $this->emptyPartyBlock();
        }

        return [
            'nome' => mb_strtoupper((string) $person->nome_razao, 'UTF-8'),
            'endereco' => $this->formatEndereco($person->endereco, $person->numero, $person->bairro, $person->cep),
            'municipio' => mb_strtoupper((string) ($person->cidade_nome ?? ''), 'UTF-8'),
            'uf' => (string) ($person->uf ?? ''),
            'telefone' => (string) ($person->fone1 ?: $person->celular1 ?: ''),
            'ie' => (string) ($person->rg_ie ?? ''),
            'im' => '',
            'cnpj' => $this->danfe->formatCpfCnpj($person->cpf_cnpj),
        ];
    }

    /**
     * @return array<string, string>
     */
    protected function emptyPartyBlock(): array
    {
        return [
            'nome' => '',
            'fantasia' => '',
            'endereco' => '',
            'municipio' => '',
            'uf' => '',
            'telefone' => '',
            'ie' => '',
            'im' => '',
            'cnpj' => '',
        ];
    }

    /**
     * @param  array<int, array{v_prod: float, v_desc: float, v_un_com: float|null}>|null  $xmlItens
     * @return array<int, array<string, string>>
     */
    protected function buildItens(Nfe $nfe, ?array $xmlItens = null): array
    {
        $rows = [];

        foreach ($nfe->itens as $index => $item) {
            $nItem = (int) ($item->item ?? ($index + 1));
            $xmlItem = $xmlItens[$nItem] ?? $xmlItens[$index + 1] ?? null;
            $rows[] = $this->buildItemRow($item, $xmlItem);
        }

        return $rows;
    }

    /**
     * @param  array{v_prod: float, v_desc: float, v_un_com: float|null}|null  $xmlItem
     * @return array<string, string>
     */
    protected function buildItemRow(NfeItem $item, ?array $xmlItem = null): array
    {
        $product = $item->product;
        $codigo = $product?->codigo ?? $item->cod_barra ?? '';
        $codigoFormatado = '—';

        if ($codigo !== null && $codigo !== '') {
            $trimmed = ltrim((string) $codigo, '0');
            $codigoFormatado = $trimmed !== '' ? $trimmed : '0';
        }

        $quantidade = (float) $item->quantidade;
        $valorUnitario = $xmlItem['v_un_com'] ?? (float) $item->valor_unitario;
        // DANFE: Valor Total = det/prod/vProd (bruto). NÃO usar item.total (líquido após desconto).
        $vProd = $xmlItem['v_prod'] ?? $this->itemVProd($item);
        $vDesc = $xmlItem['v_desc'] ?? (float) ($item->desconto ?? 0);
        $baseIcms = (float) ($item->base_icms > 0 ? $item->base_icms : $vProd);
        $aliqIcms = (float) ($item->aliq_icms ?? 0);
        $valorIcms = (float) ($item->valor_icms > 0 ? $item->valor_icms : ($aliqIcms > 0 ? round($baseIcms * ($aliqIcms / 100), 2) : 0));

        $infoAdicionais = trim((string) ($item->info_adicionais ?? ''));

        return [
            'item' => (string) ($item->item ?? ''),
            'codigo' => $codigoFormatado,
            'descricao' => $item->descricao ?: ($product?->descricao ?? '—'),
            // det/infAdProd — impresso sob a descrição no quadro de produtos (não em Inf. Complementares).
            'info_adicionais' => $infoAdicionais,
            'ncm' => (string) ($item->ncm ?? $product?->ncm ?? ''),
            'cst' => (string) ($item->cst ?? $item->csosn ?? $product?->cst_icms ?? ''),
            'cfop' => (string) ($item->cfop ?? ''),
            'un' => (string) ($item->unidade ?: 'UN'),
            'quant' => number_format($quantidade, 4, ',', '.'),
            'valor_unit' => number_format($valorUnitario, 4, ',', '.'),
            'valor_total' => number_format($vProd, 2, ',', '.'),
            'desconto' => number_format($vDesc, 2, ',', '.'),
            'base_icms' => number_format($baseIcms, 2, ',', '.'),
            'valor_icms' => number_format($valorIcms, 2, ',', '.'),
            'valor_ipi' => number_format((float) ($item->valor_ipi ?? 0), 2, ',', '.'),
            'aliq_icms' => number_format($aliqIcms, 2, ',', '.'),
            'aliq_ipi' => number_format((float) ($item->aliq_ipi ?? 0), 2, ',', '.'),
        ];
    }

    /**
     * @param  array<string, mixed>|null  $xmlMoney
     * @return array<string, mixed>
     */
    protected function buildTotais(Nfe $nfe, float $subtotalProdutos, float $totalNota, ?float $descontoXml = null, ?array $xmlMoney = null): array
    {
        $xmlMoney ??= [];

        // Cabeçalho: ICMSTot (XML autorizado) ou valores persistidos — nunca reconstruir.
        $desconto = $descontoXml ?? (float) ($nfe->desconto ?? 0);
        $frete = (float) ($xmlMoney['v_frete'] ?? $nfe->frete ?? 0);
        $seguro = (float) ($xmlMoney['v_seg'] ?? $nfe->seguro ?? 0);
        $outros = (float) ($xmlMoney['v_outro'] ?? $nfe->outros ?? 0);
        $baseIcms = (float) ($nfe->base_icms ?: $subtotalProdutos);
        $valorIcms = (float) ($nfe->total_icms ?? 0);
        $baseSt = (float) ($nfe->base_icms_st ?? 0);
        $valorSt = (float) ($nfe->valor_icms_st ?? 0);
        $totalIpi = (float) ($nfe->total_ipi ?? 0);
        $totalPis = (float) ($nfe->total_icms_pis ?? 0);
        $totalCofins = (float) ($nfe->total_icms_cofins ?? 0);
        $vicmsUfDest = (float) ($xmlMoney['v_icms_uf_dest'] ?? $nfe->vicms_uf_dest ?? 0);
        $vfcpUfDest = (float) ($xmlMoney['v_fcp_uf_dest'] ?? $nfe->vfcp_uf_dest ?? 0);
        $vicmsUfRemet = (float) ($xmlMoney['v_icms_uf_remet'] ?? $nfe->vicms_uf_remet ?? 0);

        if ($nfe->itens->isNotEmpty()) {
            if ($frete <= 0) {
                $frete = (float) $nfe->itens->sum(fn (NfeItem $item): float => (float) ($item->frete ?? 0));
            }

            if ($seguro <= 0) {
                $seguro = (float) $nfe->itens->sum(fn (NfeItem $item): float => (float) ($item->seguro ?? 0));
            }

            if ($outros <= 0) {
                $outros = (float) $nfe->itens->sum(fn (NfeItem $item): float => (float) ($item->outros ?? 0));
            }

            if ($valorIcms <= 0) {
                $valorIcms = (float) $nfe->itens->sum(fn (NfeItem $item): float => (float) ($item->valor_icms ?? 0));
            }

            if ($totalIpi <= 0) {
                $totalIpi = (float) $nfe->itens->sum(fn (NfeItem $item): float => (float) ($item->valor_ipi ?? 0));
            }

            if ($totalPis <= 0) {
                $totalPis = (float) $nfe->itens->sum(fn (NfeItem $item): float => (float) ($item->valor_pis_icms ?? 0));
            }

            if ($totalCofins <= 0) {
                $totalCofins = (float) $nfe->itens->sum(fn (NfeItem $item): float => (float) ($item->valor_cofins_icms ?? 0));
            }

            if ($baseSt <= 0) {
                $baseSt = (float) $nfe->itens->sum(fn (NfeItem $item): float => (float) ($item->base_icms_st ?? 0));
            }

            if ($valorSt <= 0) {
                $valorSt = (float) $nfe->itens->sum(fn (NfeItem $item): float => (float) ($item->valor_icms_st ?? 0));
            }

            if ($vicmsUfDest <= 0) {
                $vicmsUfDest = (float) $nfe->itens->sum(fn (NfeItem $item): float => (float) ($item->vicmsufdest ?? 0));
            }

            if ($vicmsUfRemet <= 0) {
                $vicmsUfRemet = (float) $nfe->itens->sum(fn (NfeItem $item): float => (float) ($item->vicmsufremet ?? 0));
            }
        }

        // Cabeçalho Valor Total dos Produtos = ICMSTot/vProd (já em $subtotalProdutos).
        // NUNCA somar desconto (bug antigo: 45 + 22,10 = 67,10).
        // DIFAL (ICMSUFDest) é informativo — não soma em total_nota / vNF.
        return [
            'base_icms' => number_format($baseIcms, 2, ',', '.'),
            'valor_icms' => number_format($valorIcms, 2, ',', '.'),
            'base_icms_st' => number_format($baseSt, 2, ',', '.'),
            'valor_icms_st' => number_format($valorSt, 2, ',', '.'),
            'total_produtos' => number_format($subtotalProdutos, 2, ',', '.'),
            'frete' => number_format($frete, 2, ',', '.'),
            'seguro' => number_format($seguro, 2, ',', '.'),
            'desconto' => number_format($desconto, 2, ',', '.'),
            'outras' => number_format($outros, 2, ',', '.'),
            'total_ipi' => number_format($totalIpi, 2, ',', '.'),
            'total_pis' => number_format($totalPis, 2, ',', '.'),
            'total_cofins' => number_format($totalCofins, 2, ',', '.'),
            'vicms_uf_dest' => number_format($vicmsUfDest, 2, ',', '.'),
            'vfcp_uf_dest' => number_format($vfcpUfDest, 2, ',', '.'),
            'vicms_uf_remet' => number_format($vicmsUfRemet, 2, ',', '.'),
            'tem_difal' => ($vicmsUfDest > 0 || $vfcpUfDest > 0 || $vicmsUfRemet > 0),
            'total_nota' => number_format($totalNota, 2, ',', '.'),
        ];
    }

    /**
     * @param  array<int, array<string, mixed>>  $itens
     * @param  array<string, mixed>|null  $xmlRtc
     * @return array<int, array<string, mixed>>
     */
    protected function aplicarRtcNosItens(Nfe $nfe, array $itens, ?array $xmlRtc): array
    {
        $xmlItens = is_array($xmlRtc['itens'] ?? null) ? $xmlRtc['itens'] : [];
        $rowIndex = 0;

        foreach ($nfe->itens as $index => $item) {
            $nItem = (int) ($item->item ?? ($index + 1));
            if (! isset($itens[$rowIndex])) {
                $rowIndex++;
                continue;
            }

            $xmlItem = $xmlItens[$nItem] ?? null;
            $itens[$rowIndex] = array_merge(
                $itens[$rowIndex],
                $xmlItem !== null
                    ? $this->rtcItemFromXml($xmlItem)
                    : $this->rtcItemFromNfeItem($item),
            );
            $rowIndex++;
        }

        return $itens;
    }

    /**
     * @param  array<string, mixed>  $xmlItem
     * @return array<string, mixed>
     */
    protected function rtcItemFromXml(array $xmlItem): array
    {
        $qCom = (float) ($xmlItem['q_com'] ?? 0);
        $vUn = $xmlItem['v_un_com'];
        $vProd = $xmlItem['v_prod'];
        $mono = is_array($xmlItem['mono'] ?? null) ? $xmlItem['mono'] : [];

        $row = [
            'ncm' => (string) ($xmlItem['ncm'] ?? ''),
            'cfop' => (string) ($xmlItem['cfop'] ?? ''),
            'un' => (string) (($xmlItem['un'] ?? '') !== '' ? $xmlItem['un'] : 'UN'),
            'cst' => (string) ($xmlItem['cst'] ?? ''),
            'c_class_trib' => (string) ($xmlItem['c_class_trib'] ?? ''),
            'cst_ibs_cbs' => (string) ($xmlItem['cst_ibs_cbs'] ?? ''),
            'base_icms' => $this->fmtMoedaSeInformado($xmlItem['base_icms'] ?? null, (bool) ($xmlItem['inf_base_icms'] ?? false)),
            'aliq_icms' => $this->fmtAliqSeInformado($xmlItem['aliq_icms'] ?? null, 2, (bool) ($xmlItem['inf_aliq_icms'] ?? false)),
            'valor_icms' => $this->fmtMoedaSeInformado($xmlItem['valor_icms'] ?? null, (bool) ($xmlItem['inf_valor_icms'] ?? false)),
            'base_ipi' => $this->fmtMoedaSeInformado($xmlItem['base_ipi'] ?? null, (bool) ($xmlItem['inf_base_ipi'] ?? false)),
            'aliq_ipi' => $this->fmtAliqSeInformado($xmlItem['aliq_ipi'] ?? null, 2, (bool) ($xmlItem['inf_aliq_ipi'] ?? false)),
            'valor_ipi' => $this->fmtMoedaSeInformado($xmlItem['valor_ipi'] ?? null, (bool) ($xmlItem['inf_valor_ipi'] ?? false)),
            'base_ibs_cbs' => $this->fmtMoedaSeInformado($xmlItem['base_ibs_cbs'] ?? null, (bool) ($xmlItem['inf_base_ibs_cbs'] ?? false)),
            'aliq_ibs_uf' => $this->fmtAliqSeInformado($xmlItem['aliq_ibs_uf'] ?? null, 4, (bool) ($xmlItem['inf_aliq_ibs_uf'] ?? false)),
            'valor_ibs_uf' => $this->fmtMoedaSeInformado($xmlItem['valor_ibs_uf'] ?? null, (bool) ($xmlItem['inf_valor_ibs_uf'] ?? false)),
            'aliq_ibs_mun' => $this->fmtAliqSeInformado($xmlItem['aliq_ibs_mun'] ?? null, 4, (bool) ($xmlItem['inf_aliq_ibs_mun'] ?? false)),
            'valor_ibs_mun' => $this->fmtMoedaSeInformado($xmlItem['valor_ibs_mun'] ?? null, (bool) ($xmlItem['inf_valor_ibs_mun'] ?? false)),
            'aliq_cbs' => $this->fmtAliqSeInformado($xmlItem['aliq_cbs'] ?? null, 4, (bool) ($xmlItem['inf_aliq_cbs'] ?? false)),
            'valor_cbs' => $this->fmtMoedaSeInformado($xmlItem['valor_cbs'] ?? null, (bool) ($xmlItem['inf_valor_cbs'] ?? false)),
            'tem_ibscbs' => (bool) ($xmlItem['tem_ibscbs'] ?? false),
            'tem_is' => (bool) ($xmlItem['tem_is'] ?? false),
            'base_is' => $this->fmtMoedaSeInformado($xmlItem['base_is'] ?? null, (bool) ($xmlItem['inf_base_is'] ?? false)),
            'aliq_is' => $this->fmtAliqSeInformado($xmlItem['aliq_is'] ?? null, 4, (bool) ($xmlItem['inf_aliq_is'] ?? false)),
            'aliq_is_espec' => $this->fmtAliqSeInformado($xmlItem['aliq_is_espec'] ?? null, 4, (bool) ($xmlItem['inf_aliq_is_espec'] ?? false)),
            'u_trib_is' => (string) ($xmlItem['u_trib_is'] ?? ''),
            'q_trib_is' => $this->fmtQtd((float) ($xmlItem['q_trib_is'] ?? 0)),
            'valor_is' => $this->fmtMoedaSeInformado($xmlItem['valor_is'] ?? null, (bool) ($xmlItem['inf_valor_is'] ?? false)),
            'tem_mono' => (bool) ($xmlItem['tem_mono'] ?? false),
            'mono_ad_rem' => (bool) ($mono['ad_rem'] ?? false),
            'mono_base' => ! empty($mono['ad_rem'])
                ? $this->fmtQtd((float) ($mono['q_bc'] ?? 0))
                : $this->fmtMoeda((float) ($mono['v_bc'] ?? 0)),
            'mono_aliq_ibs' => ! empty($mono['ad_rem'])
                ? $this->fmtAliq((float) ($mono['ad_rem_ibs'] ?? 0), 4)
                : $this->fmtAliq((float) ($mono['p_ibs_uf'] ?? 0), 4),
            'mono_aliq_cbs' => ! empty($mono['ad_rem'])
                ? $this->fmtAliq((float) ($mono['ad_rem_cbs'] ?? 0), 4)
                : $this->fmtAliq((float) ($mono['p_cbs'] ?? 0), 4),
            'mono_valor_ibs' => $this->fmtMoeda((float) ($mono['v_ibs'] ?? 0)),
            'mono_valor_cbs' => $this->fmtMoeda((float) ($mono['v_cbs'] ?? 0)),
        ];

        if ($qCom > 0) {
            $row['quant'] = $this->fmtQtd($qCom);
        }
        if ($vUn !== null) {
            $row['valor_unit'] = number_format((float) $vUn, 4, ',', '.');
        }
        if ($vProd !== null) {
            $row['valor_total'] = $this->fmtMoeda((float) $vProd);
            $row['valor_total_num'] = (float) $vProd;
        }
        if (($xmlItem['v_desc'] ?? null) !== null) {
            $row['desconto'] = $this->fmtMoeda((float) $xmlItem['v_desc']);
        }
        if (trim((string) ($xmlItem['inf_ad_prod'] ?? '')) !== '') {
            $row['info_adicionais'] = trim((string) $xmlItem['inf_ad_prod']);
        }

        return $row;
    }

    /**
     * Espelho sem XML: usa os campos já gravados no item, sem recalcular o preço.
     *
     * @return array<string, mixed>
     */
    protected function rtcItemFromNfeItem(NfeItem $item): array
    {
        $pRedIbs = (float) ($item->p_red_ibs ?? 0);
        $pRedCbs = (float) ($item->p_red_cbs ?? 0);
        $pIbsUf = (float) ($item->alq_ibs_uf ?? 0);
        $pIbsMun = (float) ($item->alq_ibs_mun ?? 0);
        $pCbs = (float) ($item->alq_cbs ?? 0);

        if ($pRedIbs > 0) {
            $pIbsUf = round($pIbsUf * (1 - ($pRedIbs / 100)), 4);
            $pIbsMun = round($pIbsMun * (1 - ($pRedIbs / 100)), 4);
        }
        if ($pRedCbs > 0) {
            $pCbs = round($pCbs * (1 - ($pRedCbs / 100)), 4);
        }

        $origem = (string) ($item->origem ?? '');
        $cst = (string) ($item->cst ?: $item->csosn ?: '');
        $temIbscbs = filled($item->cst_ibs_cbs) || filled($item->class_trib);

        return [
            'c_class_trib' => (string) ($item->class_trib ?? ''),
            'cst_ibs_cbs' => (string) ($item->cst_ibs_cbs ?? ''),
            'cst' => $origem !== '' ? $origem.$cst : $cst,
            'base_icms' => $this->fmtMoedaSeInformado($item->base_icms, $item->base_icms !== null),
            'aliq_icms' => $this->fmtAliqSeInformado($item->aliq_icms, 2, $item->aliq_icms !== null),
            'valor_icms' => $this->fmtMoedaSeInformado($item->valor_icms, $item->valor_icms !== null),
            'base_ipi' => $this->fmtMoedaSeInformado($item->base_ipi, $item->base_ipi !== null && (float) $item->base_ipi > 0),
            'aliq_ipi' => $this->fmtAliqSeInformado($item->aliq_ipi, 2, $item->aliq_ipi !== null && (float) $item->aliq_ipi > 0),
            'valor_ipi' => $this->fmtMoedaSeInformado($item->valor_ipi, $item->valor_ipi !== null && (float) $item->valor_ipi > 0),
            'base_ibs_cbs' => $temIbscbs ? $this->fmtMoeda((float) ($item->bc_ibs ?? 0)) : '',
            'aliq_ibs_uf' => $temIbscbs ? $this->fmtAliq($pIbsUf, 4) : '',
            'valor_ibs_uf' => $temIbscbs ? $this->fmtMoeda((float) ($item->v_ibs_uf ?? 0)) : '',
            'aliq_ibs_mun' => $temIbscbs ? $this->fmtAliq($pIbsMun, 4) : '',
            'valor_ibs_mun' => $temIbscbs ? $this->fmtMoeda((float) ($item->v_ibs_mun ?? 0)) : '',
            'aliq_cbs' => $temIbscbs ? $this->fmtAliq($pCbs, 4) : '',
            'valor_cbs' => $temIbscbs ? $this->fmtMoeda((float) ($item->v_cbs ?? 0)) : '',
            'tem_ibscbs' => $temIbscbs,
            'tem_is' => false,
            'base_is' => '',
            'aliq_is' => '',
            'aliq_is_espec' => '',
            'u_trib_is' => '',
            'q_trib_is' => '',
            'valor_is' => '',
            'tem_mono' => false,
            'mono_ad_rem' => false,
            'mono_base' => '',
            'mono_aliq_ibs' => '',
            'mono_aliq_cbs' => '',
            'mono_valor_ibs' => '',
            'mono_valor_cbs' => '',
            'valor_total_num' => $this->itemVProd($item),
        ];
    }

    /**
     * @param  array<string, mixed>  $totais
     * @param  array<string, mixed>|null  $xmlRtc
     * @return array<string, mixed>
     */
    protected function aplicarRtcNosTotais(array $totais, ?array $xmlRtc, Nfe $nfe, float $totalNota): array
    {
        $icms = is_array($xmlRtc['icms'] ?? null) ? $xmlRtc['icms'] : [];
        $rtc = is_array($xmlRtc['rtc'] ?? null) ? $xmlRtc['rtc'] : [];

        if ($icms !== []) {
            $totais['base_icms'] = $this->fmtMoedaSeInformado($icms['v_bc'] ?? null, (bool) ($icms['inf_v_bc'] ?? false));
            $totais['valor_icms'] = $this->fmtMoedaSeInformado($icms['v_icms'] ?? null, (bool) ($icms['inf_v_icms'] ?? false));
            $totais['base_icms_st'] = $this->fmtMoedaSeInformado($icms['v_bc_st'] ?? null, (bool) ($icms['inf_v_bc_st'] ?? false));
            $totais['valor_icms_st'] = $this->fmtMoedaSeInformado($icms['v_st'] ?? null, (bool) ($icms['inf_v_st'] ?? false));
            $totais['total_ipi'] = $this->fmtMoedaSeInformado($icms['v_ipi'] ?? null, (bool) ($icms['inf_v_ipi'] ?? false));
            $totais['v_fcp'] = $this->fmtMoedaSeInformado($icms['v_fcp'] ?? null, (bool) ($icms['inf_v_fcp'] ?? false));
            $totais['v_fcp_st'] = $this->fmtMoedaSeInformado($icms['v_fcp_st'] ?? null, (bool) ($icms['inf_v_fcp_st'] ?? false));
            $totais['vicms_uf_dest'] = $this->fmtMoedaSeInformado($icms['v_icms_uf_dest'] ?? null, (bool) ($icms['inf_v_icms_uf_dest'] ?? false));
            $totais['vfcp_uf_dest'] = $this->fmtMoedaSeInformado($icms['v_fcp_uf_dest'] ?? null, (bool) ($icms['inf_v_fcp_uf_dest'] ?? false));
            $totais['vicms_uf_remet'] = $this->fmtMoedaSeInformado($icms['v_icms_uf_remet'] ?? null, (bool) ($icms['inf_v_icms_uf_remet'] ?? false));
            $totais['q_bc_mono'] = ! empty($icms['inf_q_bc_mono']) ? $this->fmtQtd((float) ($icms['q_bc_mono'] ?? 0)) : '';
            $totais['v_icms_mono'] = $this->fmtMoedaSeInformado($icms['v_icms_mono'] ?? null, (bool) ($icms['inf_v_icms_mono'] ?? false));
            $totais['q_bc_mono_reten'] = ! empty($icms['inf_q_bc_mono_reten']) ? $this->fmtQtd((float) ($icms['q_bc_mono_reten'] ?? 0)) : '';
            $totais['v_icms_mono_reten'] = $this->fmtMoedaSeInformado($icms['v_icms_mono_reten'] ?? null, (bool) ($icms['inf_v_icms_mono_reten'] ?? false));
            $totais['tem_fcp'] = ! empty($icms['inf_v_fcp']) || ! empty($icms['inf_v_fcp_st']);
            $totais['tem_difal'] = ! empty($icms['inf_v_icms_uf_dest'])
                || ! empty($icms['inf_v_fcp_uf_dest'])
                || ! empty($icms['inf_v_icms_uf_remet']);
            $totais['tem_icms_mono'] = ! empty($icms['inf_v_icms_mono'])
                || ! empty($icms['inf_v_icms_mono_reten'])
                || ! empty($icms['inf_q_bc_mono'])
                || ! empty($icms['inf_q_bc_mono_reten']);
        } else {
            $totais['v_fcp'] = '';
            $totais['v_fcp_st'] = '';
            $totais['q_bc_mono'] = '';
            $totais['v_icms_mono'] = '';
            $totais['q_bc_mono_reten'] = '';
            $totais['v_icms_mono_reten'] = '';
            $totais['tem_fcp'] = false;
            $totais['tem_icms_mono'] = false;
        }

        if ($rtc === []) {
            $rtc = $this->rtcTotaisFromItens($nfe);
        }

        $totais['v_cbs'] = $this->fmtMoedaSeInformado($rtc['v_cbs'] ?? null, (bool) ($rtc['inf_cbs'] ?? false));
        $totais['v_ibs_uf'] = $this->fmtMoedaSeInformado($rtc['v_ibs_uf'] ?? null, (bool) ($rtc['inf_ibs_uf'] ?? false));
        $totais['v_ibs_mun'] = $this->fmtMoedaSeInformado($rtc['v_ibs_mun'] ?? null, (bool) ($rtc['inf_ibs_mun'] ?? false));
        $totais['v_is'] = $this->fmtMoedaSeInformado($rtc['v_is'] ?? null, (bool) ($rtc['inf_is'] ?? false));
        $totais['v_ibs_mono'] = $this->fmtMoedaSeInformado($rtc['v_ibs_mono'] ?? null, (bool) ($rtc['inf_ibs_mono'] ?? false));
        $totais['v_cbs_mono'] = $this->fmtMoedaSeInformado($rtc['v_cbs_mono'] ?? null, (bool) ($rtc['inf_cbs_mono'] ?? false));
        $totais['v_ibs_mono_reten'] = $this->fmtMoedaSeInformado($rtc['v_ibs_mono_reten'] ?? null, (bool) ($rtc['inf_ibs_mono_reten'] ?? false));
        $totais['v_cbs_mono_reten'] = $this->fmtMoedaSeInformado($rtc['v_cbs_mono_reten'] ?? null, (bool) ($rtc['inf_cbs_mono_reten'] ?? false));
        $totais['tem_rtc_mono'] = (bool) ($rtc['tem_mono'] ?? false);
        $totais['tem_is'] = (bool) ($rtc['tem_is'] ?? false) || ! empty($rtc['inf_is']);
        $totais['total_nota'] = $this->fmtMoeda($totalNota);

        return $totais;
    }

    /**
     * @return array<string, float|bool>
     */
    protected function rtcTotaisFromItens(Nfe $nfe): array
    {
        $temIbscbs = $this->itensTemIbscbs($nfe);

        return [
            'v_cbs' => (float) $nfe->itens->sum(fn (NfeItem $item): float => (float) ($item->v_cbs ?? 0)),
            'v_ibs_uf' => (float) $nfe->itens->sum(fn (NfeItem $item): float => (float) ($item->v_ibs_uf ?? 0)),
            'v_ibs_mun' => (float) $nfe->itens->sum(fn (NfeItem $item): float => (float) ($item->v_ibs_mun ?? 0)),
            'v_is' => 0.0,
            'v_ibs_mono' => 0.0,
            'v_cbs_mono' => 0.0,
            'v_ibs_mono_reten' => 0.0,
            'v_cbs_mono_reten' => 0.0,
            'inf_cbs' => $temIbscbs,
            'inf_ibs_uf' => $temIbscbs,
            'inf_ibs_mun' => $temIbscbs,
            'inf_is' => false,
            'inf_ibs_mono' => false,
            'inf_cbs_mono' => false,
            'inf_ibs_mono_reten' => false,
            'inf_cbs_mono_reten' => false,
            'tem_mono' => false,
            'tem_is' => false,
        ];
    }

    protected function itensTemIbscbs(Nfe $nfe): bool
    {
        foreach ($nfe->itens as $item) {
            if (filled($item->cst_ibs_cbs) || filled($item->class_trib)) {
                return true;
            }

            // Espelho sem XML: só ativa IS se o item gravado tiver dado de Imposto Seletivo.
            foreach (['cst_is', 'class_trib_is', 'bc_is', 'alq_is', 'v_is'] as $campoIs) {
                if (! array_key_exists($campoIs, $item->getAttributes())) {
                    continue;
                }
                $valor = $item->getAttribute($campoIs);
                if (filled($valor) && (! is_numeric($valor) || (float) $valor > 0)) {
                    return true;
                }
            }
        }

        return false;
    }

    protected function valorComercialNota(Nfe $nfe): float
    {
        $xmlRtc = $this->xmlRtc->extract((string) ($nfe->xml ?? ''));
        if (($xmlRtc['v_nf_tot'] ?? null) !== null) {
            return (float) $xmlRtc['v_nf_tot'];
        }

        $xmlMoney = $this->extractAuthorizedXmlMoney((string) ($nfe->xml ?? ''));
        if ($xmlMoney !== null) {
            return (float) $xmlMoney['v_nf'];
        }

        return (float) ($nfe->total ?? 0);
    }

    protected function crtLabel(string $crt): string
    {
        return match ($crt) {
            '1' => '1 - SIMPLES NACIONAL',
            '2' => '2 - SIMPLES NACIONAL - EXCESSO DE SUBLIMITE',
            '3' => '3 - REGIME NORMAL',
            '4' => '4 - MEI',
            default => $crt,
        };
    }

    /**
     * @param  array<int, array<string, mixed>>  $itens
     * @param  array<string, mixed>  $totais
     * @param  array<string, mixed>|null  $xmlRtc
     * @param  array<string, mixed>|null  $xmlMoney
     * @return array{itens: array<int, array<string, mixed>>, totais: array<string, mixed>, total_nota: float, avisos: list<string>}
     */
    protected function conciliarValoresComerciaisRtc(
        array $itens,
        array $totais,
        ?array $xmlRtc,
        ?array $xmlMoney,
        float $totalNota,
    ): array {
        $avisos = [];
        $vNfTot = $xmlRtc['v_nf_tot'] ?? null;
        if ($vNfTot === null) {
            return [
                'itens' => $itens,
                'totais' => $totais,
                'total_nota' => $totalNota,
                'avisos' => $avisos,
            ];
        }

        $totalNota = round((float) $vNfTot, 2);
        $xmlItens = is_array($xmlRtc['itens'] ?? null) ? $xmlRtc['itens'] : [];
        $faltamVItem = [];

        foreach ($xmlItens as $nItem => $xmlItem) {
            if (($xmlItem['v_item'] ?? null) === null) {
                $faltamVItem[] = (int) $nItem;
            }
        }

        if ($xmlItens === [] || $faltamVItem !== []) {
            $vNf = isset($xmlMoney['v_nf']) ? round((float) $xmlMoney['v_nf'], 2) : null;
            if ($vNf === null || abs($totalNota - $vNf) >= 0.005) {
                $avisos[] = $xmlItens === []
                    ? 'vNFTot informado sem itens no XML; os valores unitários e totais dos produtos permanecem os do XML fiscal.'
                    : 'vNFTot informado sem vItem em todos os itens (faltam nItem '.implode(', ', $faltamVItem).'); não há base no XML para redistribuir o valor comercial dos produtos.';
            }

            $totais['total_nota'] = $this->fmtMoeda($totalNota);

            return [
                'itens' => $itens,
                'totais' => $totais,
                'total_nota' => $totalNota,
                'avisos' => $avisos,
            ];
        }

        $somaProdutos = 0.0;
        $indicePorNItem = [];
        foreach ($itens as $idx => $row) {
            $indicePorNItem[(int) ($row['item'] ?? ($idx + 1))] = $idx;
        }

        foreach ($xmlItens as $nItem => $xmlItem) {
            $idx = $indicePorNItem[(int) $nItem] ?? null;
            if ($idx === null || ! isset($itens[$idx])) {
                continue;
            }

            $comercial = $this->valorComercialProdutoDoXmlItem($xmlItem);
            $qCom = (float) ($xmlItem['q_com'] ?? 0);
            $vProd = (float) ($xmlItem['v_prod'] ?? 0);
            $vUn = $xmlItem['v_un_com'] ?? null;

            $itens[$idx]['valor_total'] = $this->fmtMoeda($comercial);
            $itens[$idx]['valor_total_num'] = $comercial;

            if (abs($comercial - $vProd) < 0.005 && $vUn !== null) {
                $itens[$idx]['valor_unit'] = number_format((float) $vUn, 4, ',', '.');
            } elseif ($qCom > 0) {
                $itens[$idx]['valor_unit'] = number_format($comercial / $qCom, 4, ',', '.');
            }

            $somaProdutos += $comercial;
        }

        $somaProdutos = round($somaProdutos, 2);
        $totais['total_produtos'] = $this->fmtMoeda($somaProdutos);
        $totais['total_nota'] = $this->fmtMoeda($totalNota);

        $fechamento = $this->fechamentoComercialVnfTot($somaProdutos, $xmlItens, $xmlRtc, $xmlMoney);
        if (abs($fechamento - $totalNota) >= 0.02) {
            $avisos[] = 'Com vNFTot e vItem, o total da nota foi mantido em vNFTot, mas frete, seguro, desconto e outras despesas comerciais não estão discriminados no leiaute atual do XML; os acréscimos impressos continuam os campos fiscais, sem rateio inventado.';
        }

        return [
            'itens' => $itens,
            'totais' => $totais,
            'total_nota' => $totalNota,
            'avisos' => $avisos,
        ];
    }

    /**
     * Recompõe o VLR TOTAL comercial do produto a partir de vItem e dos acréscimos/descontos do XML.
     * Sem vItem, devolve vProd. Não soma IBS/CBS/IS de novo.
     *
     * @param  array<string, mixed>  $xmlItem
     */
    protected function valorComercialProdutoDoXmlItem(array $xmlItem): float
    {
        $vProd = round((float) ($xmlItem['v_prod'] ?? 0), 2);
        if (($xmlItem['v_item'] ?? null) === null) {
            return $vProd;
        }

        $recon = (float) $xmlItem['v_item'];
        $recon += (float) ($xmlItem['v_desc'] ?? 0);
        if ((string) ($xmlItem['ind_deduz_deson'] ?? '') === '1') {
            $recon += (float) ($xmlItem['v_icms_deson'] ?? 0);
        }
        $recon -= (float) ($xmlItem['v_icms_st'] ?? 0);
        $recon -= (float) ($xmlItem['v_icms_mono_reten'] ?? 0);
        $recon -= (float) ($xmlItem['v_fcp_st'] ?? 0);
        $recon -= (float) ($xmlItem['v_frete'] ?? 0);
        $recon -= (float) ($xmlItem['v_seg'] ?? 0);
        $recon -= (float) ($xmlItem['v_outro'] ?? 0);
        $recon -= (float) ($xmlItem['v_ii'] ?? 0);
        $recon -= (float) ($xmlItem['valor_ipi'] ?? 0);
        $recon -= (float) ($xmlItem['v_ipi_devol'] ?? 0);
        $recon -= (float) ($xmlItem['v_serv'] ?? 0);
        if ((string) ($xmlItem['ind_soma_pis_st'] ?? '') === '1') {
            $recon -= (float) ($xmlItem['v_pis_st'] ?? 0);
        }
        if ((string) ($xmlItem['ind_soma_cofins_st'] ?? '') === '1') {
            $recon -= (float) ($xmlItem['v_cofins_st'] ?? 0);
        }

        $recon = round($recon, 2);
        if ($recon <= 0) {
            return $vProd;
        }

        return $recon;
    }

    /**
     * @param  array<int, array<string, mixed>>  $xmlItens
     * @param  array<string, mixed>|null  $xmlRtc
     * @param  array<string, mixed>|null  $xmlMoney
     */
    protected function fechamentoComercialVnfTot(
        float $somaProdutos,
        array $xmlItens,
        ?array $xmlRtc,
        ?array $xmlMoney,
    ): float {
        $xmlMoney ??= [];
        $icms = is_array($xmlRtc['icms'] ?? null) ? $xmlRtc['icms'] : [];
        $desc = 0.0;
        $frete = 0.0;
        $seg = 0.0;
        $outro = 0.0;
        $deson = 0.0;
        $ipiDevol = 0.0;
        $serv = 0.0;
        $pisSt = 0.0;
        $cofinsSt = 0.0;
        $ii = 0.0;

        foreach ($xmlItens as $xmlItem) {
            $desc += (float) ($xmlItem['v_desc'] ?? 0);
            $frete += (float) ($xmlItem['v_frete'] ?? 0);
            $seg += (float) ($xmlItem['v_seg'] ?? 0);
            $outro += (float) ($xmlItem['v_outro'] ?? 0);
            if ((string) ($xmlItem['ind_deduz_deson'] ?? '') === '1') {
                $deson += (float) ($xmlItem['v_icms_deson'] ?? 0);
            }
            $ipiDevol += (float) ($xmlItem['v_ipi_devol'] ?? 0);
            $ii += (float) ($xmlItem['v_ii'] ?? 0);
            $serv += (float) ($xmlItem['v_serv'] ?? 0);
            if ((string) ($xmlItem['ind_soma_pis_st'] ?? '') === '1') {
                $pisSt += (float) ($xmlItem['v_pis_st'] ?? 0);
            }
            if ((string) ($xmlItem['ind_soma_cofins_st'] ?? '') === '1') {
                $cofinsSt += (float) ($xmlItem['v_cofins_st'] ?? 0);
            }
        }

        if ($desc <= 0) {
            $desc = (float) ($xmlMoney['v_desc'] ?? 0);
        }
        if ($frete <= 0) {
            $frete = (float) ($xmlMoney['v_frete'] ?? 0);
        }
        if ($seg <= 0) {
            $seg = (float) ($xmlMoney['v_seg'] ?? 0);
        }
        if ($outro <= 0) {
            $outro = (float) ($xmlMoney['v_outro'] ?? 0);
        }

        return round(
            $somaProdutos
            - $desc
            - $deson
            + (float) ($icms['v_st'] ?? 0)
            + (float) ($icms['v_icms_mono_reten'] ?? 0)
            + (float) ($icms['v_fcp_st'] ?? 0)
            + $frete
            + $seg
            + $outro
            + $ii
            + (float) ($icms['v_ipi'] ?? 0)
            + $ipiDevol
            + $serv
            + $pisSt
            + $cofinsSt,
            2,
        );
    }

    /**
     * Mesma origem do gerador anterior: logo_path da empresa.
     * Lê o arquivo em disco para o PDF não depender de GD nem de URL HTTP.
     */
    protected function logoDataUriDanfe(?Empresa $empresa): ?string
    {
        if (! $empresa || blank($empresa->logo_path)) {
            return null;
        }

        $path = ltrim(str_replace('\\', '/', (string) $empresa->logo_path), '/');
        if ($path === '' || str_contains($path, '..')) {
            return null;
        }

        $candidates = [
            Storage::disk('public')->path($path),
            storage_path('app/public/'.$path),
            public_path('storage/'.$path),
        ];

        foreach ($candidates as $absolute) {
            if (! is_string($absolute) || $absolute === '' || ! is_file($absolute)) {
                continue;
            }

            $contents = @file_get_contents($absolute);
            if ($contents === false || $contents === '') {
                continue;
            }

            $mime = mime_content_type($absolute) ?: null;
            if (! is_string($mime) || ! str_starts_with($mime, 'image/')) {
                $ext = strtolower((string) pathinfo($absolute, PATHINFO_EXTENSION));
                $mime = match ($ext) {
                    'jpg', 'jpeg' => 'image/jpeg',
                    'gif' => 'image/gif',
                    'webp' => 'image/webp',
                    default => 'image/png',
                };
            }

            return 'data:'.$mime.';base64,'.base64_encode($contents);
        }

        return null;
    }

    /**
     * Folha X/Y no canto superior, dentro da margem, sem cobrir canhoto nem cabeçalho.
     *
     * @param  array<string, mixed>  $data
     */
    protected function stampFolha(\Dompdf\Dompdf $dompdf, array $data = []): void
    {
        $canvas = $dompdf->getCanvas();
        $font = $dompdf->getFontMetrics()->getFont('Helvetica');
        $canvas->page_text(
            $canvas->get_width() - 78,
            12,
            'Folha {PAGE_NUM}/{PAGE_COUNT}',
            $font,
            7,
            [0, 0, 0],
        );
    }

    protected function fmtMoeda(float $valor): string
    {
        return number_format($valor, 2, ',', '.');
    }

    protected function fmtMoedaSeInformado(mixed $valor, bool $informado): string
    {
        return $informado ? $this->fmtMoeda((float) $valor) : '';
    }

    protected function fmtAliq(float $valor, int $casas): string
    {
        return number_format($valor, $casas, ',', '.');
    }

    protected function fmtAliqSeInformado(mixed $valor, int $casas, bool $informado): string
    {
        return $informado ? $this->fmtAliq((float) $valor, $casas) : '';
    }

    protected function fmtQtd(float $valor): string
    {
        return number_format($valor, 4, ',', '.');
    }

    /**
     * Lê apenas campos monetários do XML autorizado para o DANFE.
     *
    /**
     * @return array{
     *     v_prod: float,
     *     v_desc: float,
     *     v_nf: float,
     *     v_frete: float,
     *     v_seg: float,
     *     v_outro: float,
     *     peso_b: float,
     *     peso_l: float,
     *     v_icms_uf_dest?: float,
     *     v_fcp_uf_dest?: float,
     *     v_icms_uf_remet?: float,
     *     itens: array<int, array{v_prod: float, v_desc: float, v_un_com: float|null}>
     * }|null
     */
    protected function extractAuthorizedXmlMoney(string $xml): ?array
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

        $icmsTot = $dom->getElementsByTagName('ICMSTot')->item(0);
        if (! $icmsTot instanceof DOMElement) {
            return null;
        }

        $itens = [];
        foreach ($dom->getElementsByTagName('det') as $det) {
            if (! $det instanceof DOMElement) {
                continue;
            }

            $prod = $det->getElementsByTagName('prod')->item(0);
            if (! $prod instanceof DOMElement) {
                continue;
            }

            $nItem = (int) ($det->getAttribute('nItem') ?: (count($itens) + 1));
            $vUnRaw = $this->xmlChildText($prod, 'vUnCom');
            $itens[$nItem] = [
                'v_prod' => $this->xmlMoney($this->xmlChildText($prod, 'vProd')),
                'v_desc' => $this->xmlMoney($this->xmlChildText($prod, 'vDesc')),
                'v_un_com' => $vUnRaw !== '' ? $this->xmlMoney($vUnRaw) : null,
            ];
        }

        $pesoB = 0.0;
        $pesoL = 0.0;
        foreach ($dom->getElementsByTagName('vol') as $vol) {
            if (! $vol instanceof DOMElement) {
                continue;
            }

            $pesoB += $this->xmlDecimal($this->xmlChildText($vol, 'pesoB'), 3);
            $pesoL += $this->xmlDecimal($this->xmlChildText($vol, 'pesoL'), 3);
        }

        return [
            'v_prod' => $this->xmlMoney($this->xmlChildText($icmsTot, 'vProd')),
            'v_desc' => $this->xmlMoney($this->xmlChildText($icmsTot, 'vDesc')),
            'v_nf' => $this->xmlMoney($this->xmlChildText($icmsTot, 'vNF')),
            'v_frete' => $this->xmlMoney($this->xmlChildText($icmsTot, 'vFrete')),
            'v_seg' => $this->xmlMoney($this->xmlChildText($icmsTot, 'vSeg')),
            'v_outro' => $this->xmlMoney($this->xmlChildText($icmsTot, 'vOutro')),
            'peso_b' => round($pesoB, 3),
            'peso_l' => round($pesoL, 3),
            'v_icms_uf_dest' => $this->xmlMoney($this->xmlChildText($icmsTot, 'vICMSUFDest')),
            'v_fcp_uf_dest' => $this->xmlMoney($this->xmlChildText($icmsTot, 'vFCPUFDest')),
            'v_icms_uf_remet' => $this->xmlMoney($this->xmlChildText($icmsTot, 'vICMSUFRemet')),
            'itens' => $itens,
        ];
    }

    /** SEFAZ: vProd = qCom × vUnCom (bruto). Não usar total líquido do item. */
    protected function itemVProd(NfeItem $item): float
    {
        return round((float) $item->quantidade * (float) $item->valor_unitario, 2);
    }

    protected function xmlChildText(DOMElement $parent, string $tag): string
    {
        $node = $parent->getElementsByTagName($tag)->item(0);

        return $node ? trim((string) $node->textContent) : '';
    }

    protected function xmlMoney(string $value): float
    {
        return round((float) str_replace(',', '.', $value !== '' ? $value : '0'), 2);
    }

    protected function xmlDecimal(string $value, int $scale = 3): float
    {
        return round((float) str_replace(',', '.', $value !== '' ? $value : '0'), $scale);
    }

    /**
     * @return array<string, string>
     */
    protected function buildTransportador(Nfe $nfe): array
    {
        $transportadora = $nfe->transportadora;
        // Não usar ?: aqui — em PHP a string '0' (emitente) é falsy e virava 9 (Sem Frete) no DANFE.
        $modFrete = trim((string) ($nfe->tipo_frete ?? ''));
        if ($modFrete === '' || ! in_array($modFrete, ['0', '1', '2', '3', '4', '9'], true)) {
            $modFrete = '9';
        }

        $block = [
            'nome' => '',
            'cnpj' => '',
            'ie' => '',
            'endereco' => '',
            'municipio' => '',
            'uf' => '',
            'placa' => mb_strtoupper(trim((string) ($nfe->placa ?? '')), 'UTF-8'),
            'placa_uf' => mb_strtoupper(trim((string) ($nfe->uf_placa ?? '')), 'UTF-8'),
            'antt' => trim((string) ($nfe->rntc ?? '')),
            'mod_frete' => $modFrete,
            'mod_frete_label' => $this->modFreteLabel($modFrete),
        ];

        if (! $transportadora instanceof Transportadora) {
            return $block;
        }

        $block['nome'] = mb_strtoupper(
            trim((string) ($transportadora->proprietario ?: $transportadora->apelido ?: '')),
            'UTF-8',
        );
        $block['cnpj'] = $this->danfe->formatCpfCnpj($transportadora->cnpj_cpf);
        $block['ie'] = trim((string) ($transportadora->rg_ie ?? ''));
        $block['endereco'] = $this->formatEndereco(
            $transportadora->endereco,
            $transportadora->numero,
            $transportadora->bairro,
            $transportadora->cep,
        );
        $block['municipio'] = mb_strtoupper(trim((string) ($transportadora->cidade ?? '')), 'UTF-8');
        $block['uf'] = mb_strtoupper(trim((string) ($transportadora->uf ?? '')), 'UTF-8');

        return $block;
    }

    /**
     * @param  array<string, mixed>|null  $xmlMoney
     * @return array<string, string>
     */
    protected function buildVolumes(Nfe $nfe, ?array $xmlMoney = null): array
    {
        $xmlMoney ??= [];
        $qvol = (int) ($nfe->qvol ?? 0);
        $pesoB = (float) ($xmlMoney['peso_b'] ?? 0);
        $pesoL = (float) ($xmlMoney['peso_l'] ?? 0);

        if ($pesoB <= 0) {
            $pesoB = (float) ($nfe->peso_b ?? 0);
        }

        if ($pesoL <= 0) {
            $pesoL = (float) ($nfe->peso_l ?? 0);
        }

        $especie = mb_strtoupper(trim((string) ($nfe->especie ?? '')), 'UTF-8');
        $marca = mb_strtoupper(trim((string) ($nfe->marca ?? '')), 'UTF-8');
        $numeracao = trim((string) ($nfe->nvol ?? ''));

        return [
            'quantidade' => $qvol > 0 ? (string) $qvol : '',
            'especie' => $especie,
            'marca' => $marca,
            'numeracao' => $numeracao,
            'peso_bruto' => $pesoB > 0 ? number_format($pesoB, 3, ',', '.') : '',
            'peso_liquido' => $pesoL > 0 ? number_format($pesoL, 3, ',', '.') : '',
        ];
    }

    /**
     * @return list<array{numero: string, vencimento: string, valor: string}>
     */
    protected function buildDuplicatas(Nfe $nfe): array
    {
        return $nfe->faturas
            ->map(fn (NfeFatura $fatura): array => [
                'numero' => trim((string) ($fatura->numero ?? '')),
                'vencimento' => $fatura->data_vencimento?->format('d/m/Y') ?? '',
                'valor' => number_format((float) $fatura->valor, 2, ',', '.'),
            ])
            ->filter(static fn (array $dup): bool => filled($dup['numero']) || filled($dup['valor']))
            ->values()
            ->all();
    }

    /**
     * @return array{numero: string, valor_original: string, valor_desconto: string, valor_liquido: string}
     */
    protected function buildFatura(Nfe $nfe, float $totalNota): array
    {
        $empty = [
            'numero' => '',
            'valor_original' => '',
            'valor_desconto' => '',
            'valor_liquido' => '',
        ];

        if ($nfe->faturas->isEmpty()) {
            return $empty;
        }

        $valorOriginal = (float) $nfe->faturas->sum(fn (NfeFatura $fatura): float => (float) $fatura->valor);
        $desconto = (float) ($nfe->desconto ?? 0);
        $numero = ltrim((string) $nfe->numero, '0') ?: (string) $nfe->numero;

        return [
            'numero' => $numero,
            'valor_original' => number_format($valorOriginal, 2, ',', '.'),
            'valor_desconto' => number_format($desconto, 2, ',', '.'),
            'valor_liquido' => number_format($totalNota > 0 ? $totalNota : $valorOriginal, 2, ',', '.'),
        ];
    }

    protected function modFreteLabel(string $modFrete): string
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

    protected function buildInformacoesComplementares(Nfe $nfe, ?Empresa $empresa): string
    {
        $obs = filled($nfe->obs_contribuinte) ? trim((string) $nfe->obs_contribuinte) : '';
        $totais = [
            'trib_fed' => (float) ($nfe->trib_fed ?? 0),
            'trib_est' => (float) ($nfe->trib_est ?? 0),
            'trib_mun' => (float) ($nfe->trib_mun ?? 0),
            'v_tot_trib' => round(
                (float) ($nfe->trib_fed ?? 0) + (float) ($nfe->trib_est ?? 0) + (float) ($nfe->trib_mun ?? 0),
                2,
            ),
            'fonte' => 'IBPT',
        ];
        $textoIbpt = app(\App\Support\Erp\Fiscal\IbptLookupService::class)->formatarTextoLei12741($totais);

        $crt = \App\Support\Fiscal\RegimeCrtMapper::toCrt(
            $empresa?->regime_tributario ?? 'simples',
            strict: false,
        );

        $mensagensLegais = app(\App\Support\Erp\Fiscal\FiscalMensagensLegais::class);
        $creditoSn = $mensagensLegais->resumirCreditoSnDosItens($nfe->itens ?? []);

        // Espelho/rascunho: observação manual + mensagens automáticas uma vez.
        return $mensagensLegais->comporInfCpl(
            $obs,
            $mensagensLegais->mensagens([
                'modelo' => \App\Support\Erp\Fiscal\FiscalMensagensLegais::MODELO_NFE,
                'crt' => $crt,
                'p_cred_sn' => $creditoSn['p_cred_sn'],
                'v_cred_icms_sn' => $creditoSn['v_cred_icms_sn'],
            ]),
            $textoIbpt,
        );
    }

    /**
     * @return array{infCpl: string, infAdFisco: string}|null
     */
    protected function extractAuthorizedXmlInfAdic(string $xml): ?array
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

        $infAdic = null;
        foreach ($infNFe->childNodes as $child) {
            if ($child instanceof DOMElement && $child->tagName === 'infAdic') {
                $infAdic = $child;
                break;
            }
        }

        if (! $infAdic instanceof DOMElement) {
            return [
                'infCpl' => '',
                'infAdFisco' => '',
            ];
        }

        return [
            'infCpl' => $this->xmlChildText($infAdic, 'infCpl'),
            'infAdFisco' => $this->xmlChildText($infAdic, 'infAdFisco'),
        ];
    }

    protected function resolveNaturezaOperacao(Nfe $nfe): string
    {
        $stored = trim((string) ($nfe->natureza_operacao ?? ''));

        if ($stored !== '') {
            if (preg_match('/^\d{4}\b\s*[-–]\s*(.+)$/u', $stored, $matches)) {
                return trim((string) $matches[1]);
            }

            return $stored;
        }

        $cfop = (int) ($nfe->cfop ?? 0);

        if ($cfop > 0) {
            $descricao = Cfop::query()
                ->where('codigo', $cfop)
                ->value('descricao');

            if (filled($descricao)) {
                return mb_strtoupper(trim((string) $descricao), 'UTF-8');
            }
        }

        return 'VENDA DE MERCADORIA';
    }

    protected function formatEndereco(?string $endereco, ?string $numero, ?string $bairro, ?string $cep): string
    {
        $partes = array_filter([
            filled($endereco) ? mb_strtoupper(trim($endereco), 'UTF-8') : null,
            filled($numero) ? 'Nº ' . trim((string) $numero) : null,
            filled($bairro) ? mb_strtoupper(trim($bairro), 'UTF-8') : null,
            filled($cep) ? 'CEP ' . $this->formatCep($cep) : null,
        ]);

        return implode(' - ', $partes);
    }

    protected function formatCep(?string $cep): string
    {
        $digits = preg_replace('/\D/', '', (string) $cep) ?? '';

        if (strlen($digits) !== 8) {
            return (string) $cep;
        }

        return substr($digits, 0, 5) . '-' . substr($digits, 5);
    }

    protected function isDevolucao(Nfe $nfe): bool
    {
        $finalidade = strtolower(trim((string) ($nfe->finalidade ?? '')));

        return in_array($finalidade, ['devolucao', '4'], true);
    }

    protected function onlyDigits(?string $value): string
    {
        return preg_replace('/\D/', '', (string) $value) ?? '';
    }
}
