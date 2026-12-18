<?php

namespace App\Support\Fiscal;

use App\Models\ClienteCreditoMovimentacao;
use App\Models\Empresa;
use App\Models\PdvVenda;
use App\Models\Product;
use App\Models\VendasParametro;
use App\Support\Erp\ErpTimezone;
use App\Support\Erp\Nfce\NfceConsumidorIdentificado;
use App\Support\Erp\Nfe\NfeFiscalConfig;
use App\Support\Erp\Pdv\PdvFinalizarOperacao;
use Unitec\FiscalEngine\Certificate\CertificateLoader;
use Unitec\FiscalEngine\Dto\DestinatarioDto;
use Unitec\FiscalEngine\Dto\EmitenteDto;
use Unitec\FiscalEngine\Dto\EmitirNfceRequest;
use Unitec\FiscalEngine\Dto\IdeDto;
use Unitec\FiscalEngine\Dto\ItemDto;
use Unitec\FiscalEngine\Dto\ItemImpostoDto;
use Unitec\FiscalEngine\Dto\PagamentoDto;
use Unitec\FiscalEngine\Exception\FiscalEngineException;
use Unitec\FiscalEngine\Util\XmlHelper;

final class PdvNfceFiscalPayloadBuilder
{
    public function build(
        PdvVenda $venda,
        Empresa $empresa,
        VendasParametro $parametros,
        string $operacao,
        int $numeroNfce,
        ?int $cNfFixo = null,
        ?string $justificativaContingencia = null,
        ?\DateTimeInterface $dataContingencia = null,
        ?int $serieNfce = null,
        ?\Carbon\CarbonInterface $dataEmissao = null,
        bool $preservarDataEmissao = false,
    ): EmitirNfceRequest {
        Icmssn500XmlHotfixPatch::applyIfNeeded();
        $this->validarPreRequisitos($empresa, $parametros, $operacao);
        $ufEmitente = FiscalEmitenteUf::resolve($empresa, $parametros);

        $certPath = NfeFiscalConfig::certificadoAbsolutePath($parametros);
        $senha = $parametros->safeSenhaCertificado();

        if ($certPath === null || $senha === null) {
            throw new FiscalEngineException('Certificado digital ou senha não configurados.');
        }

        $certificate = CertificateLoader::fromPkcs12File($certPath, $senha, (string) $empresa->cnpj);
        $tpAmb = $this->mapTpAmb((int) $parametros->ambiente);
        $tpEmis = $operacao === PdvFinalizarOperacao::NFCE_CONTINGENCIA ? 9 : 1;
        $cNf = $cNfFixo ?? random_int(1, 99999999);
        // O banco conserva o instante em UTC; o XML fiscal exige data/hora local
        // e offset do estabelecimento para dhEmi/chave de acesso.
        $emissao = ErpTimezone::toLocal($dataEmissao ?? $venda->fechado_em ?? now());
        // Emissão normal: SEFAZ rejeita cStat 704 se dhEmi atrasar além da tolerância
        // (ex.: PR ≈ 5 min). Contingência (tpEmis=9) preserva o horário do fechamento.
        // Remontagem 537: preservar dhEmi original da venda (não avançar o relógio).
        if ($tpEmis === 1 && ! $preservarDataEmissao) {
            $limiteAtraso = ErpTimezone::nowLocal()->subMinutes(4);
            if ($emissao->lt($limiteAtraso)) {
                $emissao = ErpTimezone::nowLocal();
            }
            $limiteFuturo = ErpTimezone::nowLocal()->addMinute();
            if ($emissao->greaterThan($limiteFuturo)) {
                $emissao = ErpTimezone::nowLocal();
            }
        } elseif ($tpEmis === 1 && $preservarDataEmissao) {
            $limiteFuturo = ErpTimezone::nowLocal()->addMinute();
            if ($emissao->greaterThan($limiteFuturo)) {
                $emissao = ErpTimezone::nowLocal();
            }
        }
        $justificativa = $tpEmis === 9
            ? NfceContingenciaJustificativa::normalize($justificativaContingencia)
            : null;
        $dhContingencia = $tpEmis === 9
            ? ErpTimezone::toLocal($dataContingencia ?? $emissao)
            : null;

        $venda->loadMissing(['itens.product', 'pagamentos', 'person']);

        $crt = RegimeCrtMapper::toCrt($empresa->regime_tributario ?? 'simples');
        $itens = [];
        $ibptRows = [];
        $ibptLookup = app(\App\Support\Erp\Fiscal\IbptLookupService::class);
        $linhasBrutas = [];

        foreach ($venda->itens as $index => $item) {
            $product = $item->product;
            if (RegimeCrtMapper::isRegimeNormal($crt)) {
                $this->assertProdutoFiscalRegimeNormal($product, $item->descricao ?? $product?->descricao, $crt, $emissao);
            } else {
                if ($crt === 2) {
                    $this->assertProdutoFiscalCrt2Icms($product, $item->descricao ?? $product?->descricao);
                }
                // CRT 1/2/4: PIS/COFINS do cadastro — não inventa CST 07 por ser Simples.
                $this->assertProdutoFiscalPisCofinsInformado(
                    $product,
                    $item->descricao ?? $product?->descricao,
                    $crt,
                );
            }
            $quantidade = (float) $item->quantidade;
            $precoLiquido = (float) $item->preco_unitario;
            // No PDV, desconto/acréscimo de item são unitários e já embutidos no preço líquido.
            $descontoUnit = max(0.0, (float) ($item->desconto ?? 0));
            $acrescimoUnit = max(0.0, (float) ($item->acrescimo ?? 0));
            $precoBruto = round($precoLiquido + $descontoUnit - $acrescimoUnit, 4);
            if ($precoBruto < 0) {
                $precoBruto = 0.0;
            }

            $valorBruto = round($quantidade * $precoBruto, 2);
            $descontoItem = round($descontoUnit * $quantidade, 2);
            $acrescimoItem = round($acrescimoUnit * $quantidade, 2);
            $totalLiquido = round((float) $item->total, 2);

            $linhasBrutas[] = [
                'index' => $index,
                'item' => $item,
                'product' => $product,
                'quantidade' => $quantidade,
                'preco_bruto' => $precoBruto,
                'valor_bruto' => $valorBruto,
                'desconto_item' => $descontoItem,
                'acrescimo_item' => $acrescimoItem,
                'liquido' => $totalLiquido,
            ];
        }

        $rateio = NfceDescontoCabecalhoRateio::aplicar(
            array_map(static fn (array $linha): array => [
                'valor_bruto' => $linha['valor_bruto'],
                'desconto_item' => $linha['desconto_item'],
                'acrescimo_item' => $linha['acrescimo_item'],
                'liquido' => $linha['liquido'],
            ], $linhasBrutas),
            (float) $venda->desconto,
            (float) $venda->acrescimo,
            (float) $venda->total,
        );

        foreach ($linhasBrutas as $i => $linha) {
            $fiscal = $rateio['linhas'][$i];
            $product = $linha['product'];
            $item = $linha['item'];
            $liquidoFiscal = (float) $fiscal['liquido_xml'];

            $ibpt = $ibptLookup->calcularParaProduto($product, $liquidoFiscal);
            $ibptRows[] = [
                'trib_fed' => $ibpt['trib_fed'],
                'trib_est' => $ibpt['trib_est'],
                'trib_mun' => $ibpt['trib_mun'],
                'trib_imp' => $ibpt['trib_imp'],
                'ibpt_fonte' => $ibpt['fonte'],
                'ibpt_chave' => $ibpt['chave'],
                'ibpt_versao' => $ibpt['versao'],
            ];
            $imposto = $this->buildItemImposto(
                $product,
                $liquidoFiscal,
                (float) $ibpt['v_tot_trib'],
                $crt,
                $emissao,
            );

            $cfop = (string) ($product?->cfop_interno ?: '5102');
            if (MeiFiscalNormalizer::isMeiCrt($crt)) {
                $cfop = MeiFiscalNormalizer::normalizeItem(
                    (string) ($imposto->csosn ?: '102'),
                    $cfop,
                    MeiFiscalNormalizer::MODELO_NFCE,
                )['cfop'];
            }

            $descricao = (string) $item->descricao;
            $combustivel = ProdutoCombustivelFiscal::fromProduct(
                $product,
                $ufEmitente,
                $descricao,
            );

            $itens[] = new ItemDto(
                numero: $linha['index'] + 1,
                codigo: (string) ($item->codigo ?: $item->product_id ?: ($linha['index'] + 1)),
                descricao: $descricao,
                ncm: (string) ($product?->ncm ?: '00000000'),
                cfop: $cfop,
                unidade: (string) ($item->unidade ?: 'UN'),
                quantidade: $linha['quantidade'],
                valorUnitario: $linha['preco_bruto'],
                valorTotal: $linha['valor_bruto'],
                imposto: $imposto,
                desconto: (float) $fiscal['desconto_xml'],
                acrescimo: (float) $fiscal['acrescimo_xml'],
                combustivel: $combustivel,
                cest: CestCodigo::normalizar(
                    $product?->cest !== null ? (string) $product->cest : null,
                    'produto "'.$descricao.'"',
                ),
            );
        }

        $ibptTotais = $ibptLookup->agregarItens($ibptRows);
        $textoIbpt = $ibptLookup->formatarTextoLei12741($ibptTotais);
        $obsVenda = trim((string) ($venda->observacoes ?? ''));
        $textoCanhoto = $this->formatCanhotoInformacoes($venda);
        $mensagensLegais = app(\App\Support\Erp\Fiscal\FiscalMensagensLegais::class);
        $informacoesComplementares = $mensagensLegais->comporInfCpl(
            $this->mergeInformacoes($obsVenda, $textoCanhoto),
            $mensagensLegais->mensagens([
                'modelo' => \App\Support\Erp\Fiscal\FiscalMensagensLegais::MODELO_NFCE,
                'crt' => $crt,
            ]),
            $textoIbpt,
        );

        $pagamentos = [];
        $superTefPorPagamento = $this->mapearIntencoesSuperTefPorPagamento($venda);

        foreach ($venda->pagamentos as $pagamento) {
            $valor = (float) $pagamento->valor;

            if ($valor <= 0) {
                continue;
            }

            $forma = trim((string) $pagamento->forma);
            $tipo = $this->mapTipoPagamento($forma);
            $isCartao = FormaPagamentoNfceTPagMap::isCartao($tipo);
            // SuperTEF continua integrado na cobrança (API/NSU/autorização), mas no XML fiscal
            // usa tpIntegra=2 como POS não integrado: sem CNPJ de adquirente (emulador não fornece).
            $isSuperTef = $isCartao && $this->isPagamentoCartaoSuperTef($forma, (string) ($pagamento->cartao_maquininha ?? ''));

            $cAut = $isCartao && filled($pagamento->cartao_autorizacao)
                ? (string) $pagamento->cartao_autorizacao
                : null;
            if ($isSuperTef && $cAut === null) {
                $intencao = $superTefPorPagamento[(int) $pagamento->id]
                    ?? $superTefPorPagamento[0]
                    ?? null;
                if ($intencao instanceof \App\Models\TefIntencao && filled($intencao->autorizacao)) {
                    $cAut = (string) $intencao->autorizacao;
                }
            }

            $pagamentos[] = new PagamentoDto(
                tipo: $tipo,
                valor: $valor,
                tpIntegra: $isCartao ? '2' : null,
                tBand: $isCartao ? $pagamento->tBandFiscal() : null,
                cAut: $cAut,
                cnpjCredenciadora: null,
                descricao: $tipo === '99' ? mb_substr($forma !== '' ? $forma : 'Outros', 0, 60, 'UTF-8') : null,
            );
        }

        if ($pagamentos === []) {
            $pagamentos[] = new PagamentoDto('01', (float) $venda->total);
        }

        $destinatario = $this->buildDestinatario($venda);
        $respTecnico = NfeFiscalConfig::respTecnicoFromParametros($parametros);

        $valorDesconto = $rateio['valor_desconto'];
        $valorAcrescimo = $rateio['valor_acrescimo'];
        $valorProdutos = $rateio['valor_produtos'];
        $valorNota = $rateio['valor_nota'];
        $somaPagamentos = round(array_sum(array_map(
            static fn (PagamentoDto $pagamento): float => $pagamento->valor,
            $pagamentos,
        )), 2);
        $valorTroco = NfceDescontoCabecalhoRateio::valorTrocoXml(
            $somaPagamentos,
            $valorNota,
            (float) ($venda->troco ?? 0),
        );

        return new EmitirNfceRequest(
            certificate: $certificate,
            emitente: $this->buildEmitente($empresa, $ufEmitente),
            ide: new IdeDto(
                serie: $serieNfce ?? NfceNumeracao::serieInt(trim((string) ($parametros->serie ?? '')) === '' ? '1' : $parametros->serie),
                numero: $numeroNfce,
                cNf: $cNf,
                tpAmb: $tpAmb,
                tpEmis: $tpEmis,
                natOp: 'VENDA',
                codigoMunicipioFg: (string) ($empresa->cidade_codigo ?: ''),
                dataEmissao: $emissao,
                justificativaContingencia: $justificativa,
                dataContingencia: $dhContingencia,
            ),
            itens: $itens,
            pagamentos: $pagamentos,
            valorProdutos: round($valorProdutos, 2),
            valorNota: $valorNota,
            valorDesconto: $valorDesconto,
            valorAcrescimo: $valorAcrescimo,
            valorTotTrib: (float) ($ibptTotais['v_tot_trib'] ?? 0),
            valorTroco: $valorTroco,
            destinatario: $destinatario,
            idToken: trim((string) ($parametros->id_token ?? '')),
            csc: trim((string) ($parametros->token ?? '')),
            versaoQrcode: (int) ($parametros->versao_qrcode ?: 2),
            informacoesComplementares: $informacoesComplementares,
            homologacao: $tpAmb === 2,
            respTecnico: $respTecnico,
        );
    }

    public function podeEmitirReal(VendasParametro $parametros, Empresa $empresa, string $operacao): bool
    {
        return $this->motivosBloqueioEmissaoReal($parametros, $empresa, $operacao) === [];
    }

    /**
     * @return list<string>
     */
    public function motivosBloqueioEmissaoReal(VendasParametro $parametros, Empresa $empresa, string $operacao): array
    {
        $motivos = [];

        if (! in_array($operacao, [
            PdvFinalizarOperacao::NFCE_TRANSMITIR,
            PdvFinalizarOperacao::FINALIZAR,
            PdvFinalizarOperacao::NFCE_CONTINGENCIA,
        ], true)) {
            $motivos[] = 'Operação não é de emissão fiscal.';
        }

        foreach ($this->motivosBloqueioUfAmbiente($parametros, $empresa) as $motivoUf) {
            $motivos[] = $motivoUf;
        }

        if (NfeFiscalConfig::certificadoAbsolutePath($parametros) === null) {
            $motivos[] = 'Certificado digital não configurado.';
        }

        if (! $parametros->hasStoredSenhaCertificado()) {
            $motivos[] = 'Senha do certificado não informada.';
        }

        if (blank($parametros->id_token) || blank($parametros->token)) {
            $motivos[] = 'CSC / ID Token da NFC-e não configurados.';
        }

        if (! NfeFiscalConfig::respTecnicoConfigurado($parametros)) {
            $motivos[] = 'Responsável técnico incompleto (Configurações » Técnico Responsável).';
        }

        if (blank($empresa->cidade_codigo)) {
            $motivos[] = 'Código IBGE do município da empresa não informado.';
        }

        return $motivos;
    }

    public function podeOperarReal(VendasParametro $parametros, Empresa $empresa): bool
    {
        return $this->podeCancelarReal($parametros, $empresa);
    }

    public function podeCancelarReal(VendasParametro $parametros, Empresa $empresa): bool
    {
        if ($this->motivosBloqueioUfAmbiente($parametros, $empresa) !== []) {
            return false;
        }

        if (NfeFiscalConfig::certificadoAbsolutePath($parametros) === null) {
            return false;
        }

        if (! $parametros->hasStoredSenhaCertificado()) {
            return false;
        }

        return filled($empresa->cnpj);
    }

    /**
     * SC e PR: produção e homologação (endpoints conforme tpAmb). Demais UFs: bloqueadas.
     *
     * @return list<string>
     */
    private function motivosBloqueioUfAmbiente(VendasParametro $parametros, Empresa $empresa): array
    {
        $uf = strtoupper(trim((string) ($parametros->uf ?: $empresa->uf)));

        if (in_array($uf, ['SC', 'PR'], true)) {
            return [];
        }

        return ['Emissão real de NFC-e disponível apenas para UF SC e PR.'];
    }

    private function validarPreRequisitos(Empresa $empresa, VendasParametro $parametros, string $operacao): void
    {
        FiscalEmitenteUf::resolve($empresa, $parametros);

        if (! $this->podeEmitirReal($parametros, $empresa, $operacao)) {
            throw new FiscalEngineException('Emissão real de NFC-e não está configurada para esta empresa/UF.');
        }

        if (blank($empresa->ie)) {
            throw new FiscalEngineException('Inscrição estadual da empresa não informada.');
        }

        if (! NfeFiscalConfig::respTecnicoConfigurado($parametros)) {
            throw new FiscalEngineException(
                'Responsável técnico não configurado. Preencha em Configurações » Técnico Responsável.',
            );
        }
    }

    private function buildEmitente(Empresa $empresa, string $ufEmitente): EmitenteDto
    {
        $razao = XmlHelper::sanitizeTString(
            (string) ($empresa->razao_social ?: $empresa->nome),
            60,
        );
        $fantasia = XmlHelper::sanitizeTString(
            (string) ($empresa->fantasia ?: $empresa->nome),
            60,
        );

        if (mb_strlen($razao, 'UTF-8') < 2) {
            throw new FiscalEngineException(
                'Razão social da empresa inválida para o XML fiscal (emit/xNome). '
                .'Corrija o cadastro da empresa (sem caracteres inválidos) e tente novamente.',
            );
        }

        return new EmitenteDto(
            cnpj: (string) $empresa->cnpj,
            razaoSocial: $razao,
            nomeFantasia: $fantasia !== '' ? $fantasia : $razao,
            ie: (string) $empresa->ie,
            crt: RegimeCrtMapper::toCrt($empresa->regime_tributario ?? 'simples'),
            logradouro: (string) ($empresa->endereco ?? 'NAO INFORMADO'),
            numero: (string) ($empresa->numero ?: 'S/N'),
            bairro: (string) ($empresa->bairro ?? 'CENTRO'),
            codigoMunicipio: (string) $empresa->cidade_codigo,
            municipio: (string) ($empresa->cidade ?? ''),
            uf: $ufEmitente,
            cep: (string) ($empresa->cep ?? '00000000'),
            telefone: (string) ($empresa->telefone ?? ''),
        );
    }

    private function buildDestinatario(PdvVenda $venda): ?DestinatarioDto
    {
        $cpf = NfceConsumidorIdentificado::cpfDigitsDaVenda($venda);

        if ($cpf === '') {
            return null;
        }

        $person = NfceConsumidorIdentificado::resolvePerson($venda);
        $nome = NfceConsumidorIdentificado::nomeDaVenda($venda, $person);

        if ($person === null || NfceConsumidorIdentificado::nome($person) === null) {
            return new DestinatarioDto(
                cpf: $cpf,
                nome: $nome ?? 'CONSUMIDOR',
            );
        }

        $telefone = (string) ($person->fone1 ?: $person->celular1 ?: '');

        return new DestinatarioDto(
            cpf: $cpf,
            nome: $nome,
            logradouro: filled($person->endereco) ? (string) $person->endereco : null,
            numero: (string) ($person->numero ?: 'S/N'),
            bairro: filled($person->bairro) ? (string) $person->bairro : null,
            codigoMunicipio: filled($person->cidade_codigo) ? (string) $person->cidade_codigo : null,
            municipio: filled($person->cidade_nome) ? (string) $person->cidade_nome : null,
            uf: filled($person->uf) ? strtoupper((string) $person->uf) : null,
            cep: filled($person->cep) ? (string) $person->cep : null,
            telefone: $telefone !== '' ? $telefone : null,
            email: filled($person->email) ? (string) $person->email : null,
        );
    }

    private function buildItemImposto(
        ?Product $product,
        float $base,
        float $vTotTrib = 0.0,
        int $crt = 1,
        ?\DateTimeInterface $dataEmissao = null,
    ): ItemImpostoDto {
        return IbscbsImpostoFactory::fromProduct(
            $product,
            $base,
            $vTotTrib,
            $crt,
            $dataEmissao,
        );
    }

    private function mergeInformacoesComIbpt(string $obs, string $ibptTexto): string
    {
        $obs = trim($obs);
        $ibptTexto = trim($ibptTexto);

        if ($ibptTexto === '') {
            return $obs;
        }

        if ($obs === '') {
            return $ibptTexto;
        }

        if (str_contains($obs, 'Lei 12.741') || str_contains($obs, 'Trib. aprox.')) {
            return $obs;
        }

        return rtrim($obs, " .\n").'. '.$ibptTexto;
    }

    private function mergeInformacoes(string $base, string $extra): string
    {
        $base = trim($base);
        $extra = trim($extra);

        if ($extra === '') {
            return $base;
        }

        if ($base === '') {
            return $extra;
        }

        if (str_contains($base, $extra)) {
            return $base;
        }

        return rtrim($base, " .\n").'. '.$extra;
    }

    private function formatCanhotoInformacoes(PdvVenda $venda): string
    {
        $venda->loadMissing('pagamentos');

        $partes = $venda->pagamentos
            ->filter(fn ($pagamento): bool => $pagamento->temCanhotoCartao())
            ->map(fn ($pagamento): string => $pagamento->descricaoComCanhoto())
            ->filter()
            ->values()
            ->all();

        return $partes === [] ? '' : 'Cartão: '.implode(' / ', $partes);
    }

    /**
     * CRT 2 (Simples excesso sublimite): ICMS com CST — nunca CSOSN.
     * PIS/COFINS seguem tratamento Simples (não valida alíquotas de Presumido).
     */
    private function assertProdutoFiscalCrt2Icms(?Product $product, mixed $descricaoItem): void
    {
        $rotulo = trim((string) ($descricaoItem ?: $product?->descricao ?: $product?->codigo ?: 'item'));
        $prefixo = 'Produto "'.$rotulo.'": ';

        if ($product === null) {
            throw new FiscalEngineException(
                $prefixo.'sem cadastro vinculado. NFC-e CRT 2 exige produto com CST de ICMS.',
            );
        }

        $cstIcms = preg_replace('/\D/', '', (string) ($product->cst_icms ?? '')) ?: '';
        if ($cstIcms === '') {
            throw new FiscalEngineException(
                $prefixo.'informe o CST de ICMS no cadastro. '
                .'CRT 2 (Simples excesso de sublimite) emite ICMS com CST, não CSOSN.',
            );
        }
    }

    /**
     * CRT 1/2/4: exige CST PIS/COFINS no produto. Não assume isenção (07) por ser Simples.
     */
    private function assertProdutoFiscalPisCofinsInformado(
        ?Product $product,
        mixed $descricaoItem,
        int $crt,
    ): void {
        $rotulo = trim((string) ($descricaoItem ?: $product?->descricao ?: $product?->codigo ?: 'item'));
        $prefixo = 'Produto "'.$rotulo.'": ';

        if ($product === null) {
            throw new FiscalEngineException(
                $prefixo.'sem cadastro vinculado. NFC-e CRT '.$crt.' exige CST de PIS/COFINS no produto.',
            );
        }

        PisCofinsCst::assertInformados(
            (string) ($product->cst_saida ?? ''),
            (string) ($product->cst_cofins ?? $product->cst_saida ?? ''),
            $prefixo,
        );
    }

    /**
     * CRT 3 (Presumido/Real/Normal): exige CST ICMS e PIS/COFINS do produto.
     * CST 49/99 é válido (PISOutr/COFINSOutr). Não inventa alíquotas.
     */
    private function assertProdutoFiscalRegimeNormal(
        ?Product $product,
        mixed $descricaoItem,
        int $crt,
        \DateTimeInterface $dataEmissao,
    ): void {
        $rotulo = trim((string) ($descricaoItem ?: $product?->descricao ?: $product?->codigo ?: 'item'));
        $prefixo = 'Produto "'.$rotulo.'": ';

        if ($product === null) {
            throw new FiscalEngineException(
                $prefixo.'sem cadastro vinculado. NFC-e em regime normal (CRT '.$crt.') exige produto com tributação fiscal.',
            );
        }

        $cstIcms = preg_replace('/\D/', '', (string) ($product->cst_icms ?? '')) ?: '';
        if ($cstIcms === '') {
            throw new FiscalEngineException(
                $prefixo.'informe o CST de ICMS no cadastro (CRT '.$crt.' emite ICMS com CST).',
            );
        }

        [$cstPis2, $cstCofins2] = PisCofinsCst::assertInformados(
            (string) ($product->cst_saida ?? ''),
            (string) ($product->cst_cofins ?? $product->cst_saida ?? ''),
            $prefixo,
        );

        if (PisCofinsCst::isAliq($cstPis2) && (float) ($product->aliq_pis ?? 0) < 0) {
            throw new FiscalEngineException($prefixo.'alíquota de PIS inválida para CST '.$cstPis2.'.');
        }

        if (PisCofinsCst::isAliq($cstCofins2) && (float) ($product->aliq_cofins ?? 0) < 0) {
            throw new FiscalEngineException($prefixo.'alíquota de COFINS inválida para CST '.$cstCofins2.'.');
        }

        if (! IbscbsApplicabilityResolver::deveEmitir($crt, $dataEmissao)) {
            return;
        }

        $cstIbs = preg_replace('/\D/', '', (string) ($product->iva_cst ?? '')) ?: '';
        $cClass = preg_replace('/\D/', '', (string) ($product->cclass_trib ?? '')) ?: '';
        if ($cstIbs === '' || $cClass === '') {
            throw new FiscalEngineException(
                $prefixo.'informe CST IBS/CBS e cClassTrib no cadastro (obrigatório para CRT '.$crt.' em 2026).',
            );
        }
    }

    private function mapTpAmb(int $ambienteParametro): int
    {
        return $ambienteParametro === VendasParametro::AMBIENTE_PRODUCAO ? 1 : 2;
    }

    /**
     * Política fiscal atual: SuperTEF no XML usa tpIntegra=2 (sem CNPJ de adquirente).
     * Integração de cobrança permanece; não há bloqueio de transmissão por acquirer_cnpj.
     */
    public function impedimentoTransmissaoCartaoSuperTef(PdvVenda $venda): ?string
    {
        return null;
    }

    /**
     * Mantido por compatibilidade com testes/chamadas antigas — não bloqueia mais.
     */
    public function assertCartaoIntegradoSuperTefCompleto(PdvVenda $venda): void
    {
        // no-op: fiscal SuperTEF = tpIntegra=2; cobrança continua integrada.
    }

    /**
     * Há pagamento SuperTEF (cartão 03/04) na venda? Usado para forçar remontagem no F5
     * (XML antigo sem CNPJ não deve ser reenviado quando a API passar a devolver acquirer_cnpj).
     */
    public function vendaTemPagamentoCartaoSuperTef(PdvVenda $venda): bool
    {
        $venda->loadMissing('pagamentos');

        foreach ($venda->pagamentos as $pagamento) {
            if ((float) $pagamento->valor <= 0) {
                continue;
            }
            $forma = trim((string) $pagamento->forma);
            $tipo = $this->mapTipoPagamento($forma);
            if (! FormaPagamentoNfceTPagMap::isCartao($tipo)) {
                continue;
            }
            if ($this->isPagamentoCartaoSuperTef($forma, (string) ($pagamento->cartao_maquininha ?? ''))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Cartão SuperTEF integrado (API) × POS manual não integrado.
     * Critério: forma ou maquininha identificam SUPERTEF — nunca usa CNPJ do emitente.
     */
    private function isPagamentoCartaoSuperTef(string $forma, string $maquininha): bool
    {
        $formaUp = mb_strtoupper(trim($forma), 'UTF-8');
        $maqUp = mb_strtoupper(trim($maquininha), 'UTF-8');

        return str_starts_with($maqUp, 'SUPERTEF')
            || str_contains($formaUp, 'SUPERTEF')
            || str_contains($formaUp, 'SUPER TEF');
    }

    /**
     * Intenções SuperTEF da venda, indexadas por pdv_venda_pagamento_id (0 = fallback da venda).
     *
     * @return array<int, \App\Models\TefIntencao>
     */
    private function mapearIntencoesSuperTefPorPagamento(PdvVenda $venda): array
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('tef_intencoes')) {
            return [];
        }

        $cols = [
            'id',
            'pdv_venda_pagamento_id',
            'autorizacao',
            'bandeira',
            'nsu',
            'raw_last',
            'payment_uniqueid',
            'pos_id',
        ];
        if (\Illuminate\Support\Facades\Schema::hasColumn('tef_intencoes', 'acquirer_cnpj')) {
            $cols[] = 'acquirer_cnpj';
        }

        $rows = \App\Models\TefIntencao::query()
            ->where('pdv_venda_id', (int) $venda->id)
            ->where('status', \App\Models\TefIntencao::STATUS_PAGA)
            ->orderByDesc('id')
            ->get($cols);

        $map = [];
        foreach ($rows as $row) {
            $pagId = (int) ($row->pdv_venda_pagamento_id ?? 0);
            if ($pagId > 0 && ! isset($map[$pagId])) {
                $map[$pagId] = $row;
            }
            if (! isset($map[0])) {
                $map[0] = $row;
            }
        }

        return $map;
    }

    private function mapTipoPagamento(string $forma): string
    {
        $creditoCliente = ClienteCreditoMovimentacao::isFormaPdv($forma)
            || $this->formaCadastradaComoCreditoCliente($forma);

        return FormaPagamentoNfceTPagMap::fromDescricao($forma, $creditoCliente);
    }

    private function formaCadastradaComoCreditoCliente(string $forma): bool
    {
        if ($forma === '') {
            return false;
        }

        return \App\Models\FormaPagamento::query()
            ->whereRaw('UPPER(TRIM(descricao)) = ?', [$forma])
            ->where('tipo_movimento', 'credito_cliente')
            ->exists();
    }
}
