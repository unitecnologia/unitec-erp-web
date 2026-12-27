<?php

namespace App\Support\Fiscal;

use App\Models\DevolucaoCompraItem;
use App\Models\Empresa;
use App\Models\Nfe;
use App\Models\NfeItem;
use App\Models\Person;
use App\Models\Transportadora;
use App\Models\VendasParametro;
use App\Support\Erp\ErpTimezone;
use App\Support\Erp\Nfe\NfeFiscalConfig;
use Unitec\FiscalEngine\Certificate\CertificateLoader;
use Unitec\FiscalEngine\Dto\EmitenteDto;
use Unitec\FiscalEngine\Dto\EmitirNfeRequest;
use Unitec\FiscalEngine\Dto\FaturaParcelaDto;
use Unitec\FiscalEngine\Dto\IdeDto;
use Unitec\FiscalEngine\Dto\ItemDto;
use Unitec\FiscalEngine\Dto\NfeDestinatarioDto;
use Unitec\FiscalEngine\Dto\NfeTransporteDto;
use Unitec\FiscalEngine\Dto\PagamentoDto;
use Unitec\FiscalEngine\Exception\FiscalEngineException;
use Unitec\FiscalEngine\Util\XmlHelper;

final class NfeFiscalPayloadBuilder
{
    /** @var array<int, array<string, float>> */
    private array $percentualDevolucaoPorChave = [];

    public function build(Nfe $nfe, Empresa $empresa, VendasParametro $parametros): EmitirNfeRequest
    {
        $this->validarPreRequisitos($empresa, $parametros);

        $certPath = NfeFiscalConfig::certificadoAbsolutePath($parametros);
        $senha = $parametros->safeSenhaCertificado();

        if ($certPath === null || $senha === null) {
            throw new FiscalEngineException('Certificado digital ou senha não configurados.');
        }

        $certificate = CertificateLoader::fromPkcs12File($certPath, $senha, (string) $empresa->cnpj);
        $tpAmb = $this->mapTpAmb((int) $parametros->ambiente);
        $cNf = filled($nfe->cnf)
            ? (int) ltrim((string) $nfe->cnf, '0')
            : random_int(1, 99999999);

        $nfe->loadMissing(['itens.product', 'faturas', 'cliente', 'transportadora', 'referencias']);
        $cliente = $nfe->cliente;

        if (! $cliente instanceof Person) {
            throw new FiscalEngineException('Cliente da NF-e não informado.');
        }

        if ($nfe->itens->isEmpty()) {
            throw new FiscalEngineException('NF-e sem itens para transmissão.');
        }

        NfeOperacoesNaoSuportadas::assertParaEmissaoNfe55($nfe);

        $finNFe = $this->mapFinNFe((string) ($nfe->finalidade ?? 'normal'));
        $chavesReferenciadas = $this->resolveChavesReferenciadas($nfe);

        if ($finNFe === 4 && $chavesReferenciadas === []) {
            throw new FiscalEngineException(
                'NF-e de devolução exige documento fiscal referenciado. Informe a chave da NF-e original na aba Referência.'
            );
        }

        $empresaUf = FiscalEmitenteUf::resolve($empresa, $parametros);
        $clienteUf = strtoupper(trim((string) ($cliente->uf ?? ''))) ?: $empresaUf;
        $idDest = $this->resolveIdDest($empresaUf, $clienteUf);
        $indFinal = $this->resolveIndFinal($nfe, $cliente);
        [$indIeDest] = $this->resolveIndIeDest($cliente);

        if (! $nfe->data_emissao) {
            throw new FiscalEngineException('Data de emissão da NF-e não informada.');
        }

        // Na 1ª transmissão, NfeTransmissaoDatasService já persiste data/hora atuais.
        // Aqui montamos dhEmi a partir dos campos persistidos (fuso do estabelecimento).
        $emissao = \Carbon\Carbon::parse(
            $nfe->data_emissao->format('Y-m-d'),
            ErpTimezone::DEFAULT,
        )->startOfDay();

        $horaEmissao = trim((string) ($nfe->hora_emissao ?? ''));
        if ($horaEmissao !== '') {
            $emissao = $emissao->setTimeFromTimeString($horaEmissao);
        } else {
            // Sem hora no formulário: usar agora (Brasil). Meia-noite gera cStat 703
            // quando a data ainda é “amanhã” ou o horário fica no futuro vs SEFAZ.
            $agora = ErpTimezone::nowLocal();
            if ($emissao->toDateString() === $agora->toDateString()) {
                $emissao = $agora->copy();
            } else {
                // Data diferente de hoje: meio-dia local (evita 00:00 e 23:59 extremos).
                $emissao = $emissao->setTime(12, 0, 0);
            }
        }

        // Nunca enviar dhEmi no futuro (margem 1 min) — SEFAZ rejeita cStat 703.
        $limite = ErpTimezone::nowLocal()->addMinute();
        if ($emissao->greaterThan($limite)) {
            $emissao = ErpTimezone::nowLocal();
        }

        // dhSaiEnt: date cast sem hora vira 00:00; com dhEmi às 12:00 no mesmo dia → cStat 506.
        $dataSaida = null;
        if ($nfe->data_saida) {
            $dataSaida = \Carbon\Carbon::parse(
                $nfe->data_saida->format('Y-m-d'),
                ErpTimezone::DEFAULT,
            )->startOfDay();

            $horaSaida = trim((string) ($nfe->hora_saida ?? ''));
            if ($horaSaida !== '') {
                $dataSaida = $dataSaida->setTimeFromTimeString($horaSaida);
            } elseif ($dataSaida->toDateString() === $emissao->toDateString()) {
                $dataSaida = $emissao->copy();
            } else {
                $dataSaida = $dataSaida->setTime(12, 0, 0);
            }

            if ($dataSaida->lt($emissao)) {
                $dataSaida = $emissao->copy();
            }
        }

        $crt = RegimeCrtMapper::toCrt($empresa->regime_tributario ?? 'simples');

        // DIFAL / ICMSUFDest: valida, calcula (CRT 3) e persiste só em NF-e aberta (não altera vNF).
        $difal = IcmsUfDest::calcularParaEmissao(
            $nfe,
            $empresa,
            $cliente,
            $idDest,
            $indFinal,
            $indIeDest,
            $crt,
            $empresaUf,
        );
        IcmsUfDest::persistir($nfe, $difal);
        $nfe->load(['itens.product']);

        $itens = $nfe->itens
            ->sortBy('item')
            ->values()
            ->map(fn (NfeItem $item, int $index): ItemDto => $this->mapItem(
                $item,
                $index + 1,
                $crt,
                $emissao,
                $clienteUf,
                $difal['por_item'][(int) $item->id] ?? null,
                $finNFe,
                $nfe,
            ))
            ->all();

        $valorProdutos = round(array_sum(array_map(
            static fn (ItemDto $item): float => $item->valorTotal,
            $itens,
        )), 2);
        $valorDesconto = round(array_sum(array_map(
            static fn (ItemDto $item): float => $item->desconto,
            $itens,
        )), 2);

        $parcelas = [];
        if (strtolower((string) ($nfe->forma_pgto ?? 'a_vista')) !== 'a_vista') {
            $parcelas = $nfe->faturas
                ->sortBy('numero')
                ->values()
                ->map(function ($fatura): FaturaParcelaDto {
                    if (! $fatura->data_vencimento) {
                        throw new FiscalEngineException(
                            'Parcela '.$fatura->numero.' sem data de vencimento.'
                        );
                    }

                    return new FaturaParcelaDto(
                        numero: (string) $fatura->numero,
                        vencimento: $fatura->data_vencimento,
                        valor: round((float) $fatura->valor, 2),
                    );
                })
                ->all();

            // Fecha centavos: soma(vDup) deve bater com o total da nota / vLiq (cStat 851).
            $parcelas = $this->alinharParcelasAoTotal($parcelas, round((float) $nfe->total, 2));
        }

        $informacoesContribuinte = trim((string) ($nfe->obs_contribuinte ?? ''));
        $informacoesFisco = trim((string) ($nfe->obs_fisco ?? ''));
        $ibptLookup = app(\App\Support\Erp\Fiscal\IbptLookupService::class);
        $valorTotTrib = round(
            (float) ($nfe->trib_fed ?? 0) + (float) ($nfe->trib_est ?? 0) + (float) ($nfe->trib_mun ?? 0),
            2,
        );
        $ibptAgg = $ibptLookup->agregarItens(
            $nfe->itens->map(static fn (NfeItem $item): array => [
                'trib_fed' => (float) ($item->trib_fed ?? 0),
                'trib_est' => (float) ($item->trib_est ?? 0),
                'trib_mun' => (float) ($item->trib_mun ?? 0),
                'trib_imp' => (float) ($item->trib_imp ?? 0),
            ])->all()
        );

        if ($valorTotTrib <= 0) {
            $valorTotTrib = (float) $ibptAgg['v_tot_trib'];
        } else {
            $ibptAgg['trib_fed'] = (float) ($nfe->trib_fed ?? 0);
            $ibptAgg['trib_est'] = (float) ($nfe->trib_est ?? 0);
            $ibptAgg['trib_mun'] = (float) ($nfe->trib_mun ?? 0);
            $ibptAgg['v_tot_trib'] = $valorTotTrib;
        }

        $textoIbpt = $ibptLookup->formatarTextoLei12741($ibptAgg);

        $mensagensLegais = app(\App\Support\Erp\Fiscal\FiscalMensagensLegais::class);
        $creditoSn = $mensagensLegais->resumirCreditoSnDosItens($nfe->itens);
        $msgsLegais = $mensagensLegais->mensagens([
            'modelo' => \App\Support\Erp\Fiscal\FiscalMensagensLegais::MODELO_NFE,
            'crt' => $crt,
            'p_cred_sn' => $creditoSn['p_cred_sn'],
            'v_cred_icms_sn' => $creditoSn['v_cred_icms_sn'],
        ]);
        // Destacar DIFAL na infCpl quando parametrizado (valores já calculados; não altera vNF).
        if (filter_var($empresa->param_difal_destacar_nfe ?? false, FILTER_VALIDATE_BOOLEAN)
            && (($difal['totais']['vicms_uf_dest'] ?? 0) > 0 || ($difal['totais']['vfcp_uf_dest'] ?? 0) > 0)) {
            $msgsLegais[] = sprintf(
                'DIFAL/ICMS UF DESTINO: R$ %s%s',
                number_format((float) $difal['totais']['vicms_uf_dest'], 2, ',', '.'),
                ($difal['totais']['vfcp_uf_dest'] ?? 0) > 0
                    ? ' | FCP UF DESTINO: R$ '.number_format((float) $difal['totais']['vfcp_uf_dest'], 2, ',', '.')
                    : '',
            );
        }
        $informacoesContribuinte = $mensagensLegais->comporInfCpl(
            $informacoesContribuinte,
            $msgsLegais,
            $textoIbpt,
        );

        return new EmitirNfeRequest(
            certificate: $certificate,
            emitente: $this->buildEmitente($empresa, $empresaUf),
            ide: new IdeDto(
                serie: (int) ltrim((string) ($nfe->serie ?: '1'), '0') ?: 1,
                numero: (int) ltrim((string) $nfe->numero, '0'),
                cNf: $cNf,
                tpAmb: $tpAmb,
                tpEmis: (int) ltrim((string) ($nfe->tipo_emissao ?: '1'), '0') ?: 1,
                natOp: $this->resolveNatOp($nfe, $finNFe),
                codigoMunicipioFg: (string) ($empresa->cidade_codigo ?: ''),
                dataEmissao: $emissao,
            ),
            destinatario: $this->buildDestinatario($cliente, $empresaUf),
            itens: $itens,
            valorProdutos: $valorProdutos,
            valorNota: round((float) $nfe->total, 2),
            idDest: $idDest,
            indFinal: $indFinal,
            finNFe: $finNFe,
            modFrete: $this->resolveModFrete($nfe),
            valorDesconto: $valorDesconto,
            valorFrete: $this->resolveTotalExtra($nfe, 'frete'),
            valorSeguro: $this->resolveTotalExtra($nfe, 'seguro'),
            valorOutros: $this->resolveTotalExtra($nfe, 'outros'),
            valorTotTrib: $valorTotTrib,
            dataSaida: $dataSaida,
            parcelas: ($this->exigeSemPagamento($finNFe, $nfe)) ? [] : $parcelas,
            informacoesComplementares: $informacoesContribuinte,
            informacoesFisco: $informacoesFisco,
            pagamentos: $this->mapPagamentos($nfe, $finNFe),
            homologacao: $tpAmb === 2,
            respTecnico: NfeFiscalConfig::respTecnicoFromParametros($parametros),
            transporte: $this->buildTransporte($nfe),
            chavesReferenciadas: $chavesReferenciadas,
            tpNF: $this->mapTpNf($nfe),
        );
    }

    /**
     * tpNF SEFAZ a partir de nfes.movimento.
     * Banco/UI: '0' = entrada; '1' (e legado 'S'/saida/null) = saída.
     * Aceita int 0 e string "entrada" defensivamente; demais valores = saída.
     */
    private function mapTpNf(Nfe $nfe): int
    {
        $movimento = strtolower(trim((string) ($nfe->movimento ?? '1')));

        if ($movimento === '0' || $movimento === 'entrada') {
            return 0;
        }

        return 1;
    }

    public function podeEmitirReal(VendasParametro $parametros, Empresa $empresa): bool
    {
        $uf = strtoupper(trim((string) ($parametros->uf ?: $empresa->uf)));

        // SC (SVRS) e PR (SEFAZ-PR própria) — demais UFs ainda não roteadas no motor.
        if (! in_array($uf, ['SC', 'PR'], true)) {
            return false;
        }

        if (NfeFiscalConfig::certificadoAbsolutePath($parametros) === null) {
            return false;
        }

        if (! $parametros->hasStoredSenhaCertificado()) {
            return false;
        }

        if (! NfeFiscalConfig::respTecnicoConfigurado($parametros)) {
            return false;
        }

        return filled($empresa->cidade_codigo) && filled($empresa->cnpj) && filled($empresa->ie);
    }

    private function validarPreRequisitos(Empresa $empresa, VendasParametro $parametros): void
    {
        FiscalEmitenteUf::resolve($empresa, $parametros);

        if (! $this->podeEmitirReal($parametros, $empresa)) {
            throw new FiscalEngineException('Transmissão real de NF-e não está configurada para esta empresa/UF.');
        }

        if (blank($empresa->ie)) {
            throw new FiscalEngineException('Inscrição estadual da empresa não informada.');
        }
    }

    /** NCM para o motor: item → produto → 00000000 (igual NFC-e). SEFAZ rejeita se inválido. */
    private function resolveNcmItem(NfeItem $item): string
    {
        $ncm = preg_replace('/\D+/', '', (string) ($item->ncm ?? '')) ?? '';

        if ($ncm === '') {
            $ncm = preg_replace('/\D+/', '', (string) ($item->product?->ncm ?? '')) ?? '';
        }

        return $ncm !== '' ? $ncm : '00000000';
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

    private function buildDestinatario(Person $cliente, string $ufEmitente): NfeDestinatarioDto
    {
        $digits = preg_replace('/\D/', '', (string) ($cliente->cpf_cnpj ?? '')) ?? '';
        $cpf = strlen($digits) === 11 ? $digits : null;
        $cnpj = strlen($digits) === 14 ? $digits : null;
        [$indIeDest, $ie] = $this->resolveIndIeDest($cliente);
        $ufDest = strtoupper(trim((string) ($cliente->uf ?: ''))) ?: $ufEmitente;

        return new NfeDestinatarioDto(
            cpf: $cpf,
            cnpj: $cnpj,
            nome: (string) ($cliente->nome_razao ?: $cliente->apelido_fantasia ?: 'DESTINATARIO'),
            logradouro: (string) ($cliente->endereco ?: 'NAO INFORMADO'),
            numero: (string) ($cliente->numero ?: 'S/N'),
            bairro: (string) ($cliente->bairro ?: 'CENTRO'),
            codigoMunicipio: (string) ($cliente->cidade_codigo ?: '0000000'),
            municipio: (string) ($cliente->cidade_nome ?: 'NAO INFORMADO'),
            uf: $ufDest,
            cep: (string) ($cliente->cep ?: '00000000'),
            indIeDest: $indIeDest,
            ie: $ie,
            email: (string) ($cliente->email ?? ''),
            telefone: (string) ($cliente->fone1 ?: $cliente->celular1 ?: ''),
        );
    }

    /**
     * @return array{0: int, 1: ?string}
     */
    private function resolveIndIeDest(Person $cliente): array
    {
        if ($cliente->isPessoaFisica()) {
            $tipoPf = strtolower((string) ($cliente->tipo_contribuinte ?? 'nao_contribuinte'));
            $iePf = preg_replace('/\D/', '', (string) ($cliente->rg_ie ?? '')) ?: null;

            return match ($tipoPf) {
                'isento' => [2, null],
                'contribuinte' => $iePf !== null ? [1, $iePf] : [9, null],
                default => [9, null],
            };
        }

        $tipo = strtolower((string) ($cliente->tipo_contribuinte ?? 'nao_contribuinte'));
        $ie = preg_replace('/\D/', '', (string) ($cliente->rg_ie ?? '')) ?: null;

        return match ($tipo) {
            'contribuinte' => [1, $ie],
            'isento' => [2, null],
            default => [9, null],
        };
    }

    private function resolveIndFinal(Nfe $nfe, Person $cliente): int
    {
        if ($cliente->isConsumidorFinalPadrao()) {
            return 1;
        }

        return (int) ($nfe->consumidor_final === '1' ? 1 : 0);
    }

    /**
     * @param  array<string, float>|null  $difalCalc
     */
    private function mapItem(
        NfeItem $item,
        int $numero,
        int $crt = 1,
        ?\DateTimeInterface $dataEmissao = null,
        string $ufCons = 'SC',
        ?array $difalCalc = null,
        int $finNFe = 1,
        ?Nfe $nfe = null,
    ): ItemDto {
        $origem = $item->origem !== null
            ? (int) $item->origem
            : (int) ($item->product?->origem ?? 0);
        $ncm = $this->resolveNcmItem($item);
        $vTotTrib = round(
            (float) ($item->trib_fed ?? 0) + (float) ($item->trib_est ?? 0) + (float) ($item->trib_mun ?? 0),
            2,
        );

        if ($vTotTrib <= 0 && $ncm !== '' && $ncm !== '00000000') {
            $ibpt = app(\App\Support\Erp\Fiscal\IbptLookupService::class)->calcularParaBase(
                $ncm,
                (float) $item->total,
                $origem,
            );
            $vTotTrib = (float) $ibpt['v_tot_trib'];
        }

        $descricao = (string) $item->descricao;
        $prefixoItem = 'Item '.$numero.' ('.$descricao.'): ';
        $cstPisEmissao = filled($item->cst_pis)
            ? (string) $item->cst_pis
            : (string) ($item->product?->cst_saida ?? '');
        $cstCofinsEmissao = filled($item->cst_cofins)
            ? (string) $item->cst_cofins
            : (string) ($item->product?->cst_cofins ?: $item->product?->cst_saida ?? '');

        // CRT × CST/CSOSN × PIS/COFINS — bloqueia emissão inválida; não altera cadastros.
        ImpostoPadraoCompatibilidade::assertItemParaEmissao(
            $crt,
            $item->cst !== null ? (string) $item->cst : null,
            $item->csosn !== null ? (string) $item->csosn : null,
            $cstPisEmissao,
            $cstCofinsEmissao,
            $prefixoItem,
        );

        $csosn = trim((string) ($item->csosn ?? ''));
        if ($csosn === '' && ! RegimeCrtMapper::usaIcmsCsosn($crt) && filled($item->cst)) {
            // CRT 2/3: CSOSN no DTO pode espelhar CST só para campos legados do motor; ICMS usa CST.
            $csosn = trim((string) $item->cst);
        }

        $cfop = (string) ($item->cfop ?: '5102');
        // Fallback CSOSN 102 apenas para CRT 1/4 (Simples/MEI) — não inventar para CRT 2/3.
        if ($csosn === '' && RegimeCrtMapper::usaIcmsCsosn($crt)) {
            $csosn = '102';
        }

        // NT 2024.001 / cStat 782: CSOSN 500 etc. inválidos para MEI na transmissão.
        if (MeiFiscalNormalizer::isMeiCrt($crt)) {
            $mei = MeiFiscalNormalizer::normalizeItem(
                $csosn,
                $cfop,
                MeiFiscalNormalizer::MODELO_NFE,
            );
            $csosn = $mei['csosn'];
            $cfop = $mei['cfop'];
        }

        [$valorUnitario, $valorBruto, $desconto] = $this->valoresComerciaisItem($item);

        $combustivel = ProdutoCombustivelFiscal::fromProduct(
            $item->product,
            $ufCons,
            $descricao,
        );

        $cestRaw = filled($item->cest)
            ? (string) $item->cest
            : ($item->product?->cest !== null ? (string) $item->product->cest : null);

        $valorIpi = round((float) ($item->valor_ipi ?? 0), 2);
        $ipiDevolvido = $finNFe === 4 && $valorIpi > 0;

        $imposto = IbscbsImpostoFactory::fromNfeItem(
            item: $item,
            origem: $origem,
            csosn: $csosn,
            vIcms: (float) ($item->valor_icms ?? 0),
            vTotTrib: $vTotTrib,
            crt: $crt,
            dataEmissao: $dataEmissao,
            ipiDevolvido: $ipiDevolvido,
            pDevol: $ipiDevolvido && $nfe !== null
                ? $this->percentualMercadoriaDevolvida($nfe, $item)
                : null,
        );

        if (is_array($difalCalc) && $difalCalc !== []) {
            $imposto = IcmsUfDest::comCalculo($imposto, $difalCalc);
        }

        $modoSt = IcmsStFcp::modo(
            $crt,
            $imposto->cstIcms,
            $imposto->csosn,
            $imposto->hasStCobrada(),
        );
        IcmsStFcp::assertParaEmissao($modoSt, $imposto->cstIcms, $imposto->csosn, [
            'v_bc_st' => $imposto->vBcSt,
            'p_icms_st' => $imposto->pIcmsSt,
            'v_icms_st' => $imposto->vIcmsSt,
            'v_bc_st_ret' => $imposto->vBcStRet,
            'v_icms_st_ret' => $imposto->vIcmsStRet,
            'v_fcp' => $imposto->vFcp,
            'p_fcp' => $imposto->pFcp,
            'v_bc_fcp' => $imposto->vBcFcp,
            'v_fcp_st' => $imposto->vFcpSt,
            'p_fcp_st' => $imposto->pFcpSt,
            'v_bc_fcp_st' => $imposto->vBcFcpSt,
            'v_fcp_st_ret' => $imposto->vFcpStRet,
            'p_fcp_st_ret' => $imposto->pFcpStRet,
            'v_bc_fcp_st_ret' => $imposto->vBcFcpStRet,
        ], $prefixoItem);

        return new ItemDto(
            numero: $numero,
            codigo: (string) ($item->cod_barra ?: $item->product_id ?: $numero),
            descricao: $descricao,
            ncm: $ncm,
            cfop: $cfop,
            unidade: (string) ($item->unidade ?: 'UN'),
            quantidade: (float) $item->quantidade,
            valorUnitario: $valorUnitario,
            valorTotal: $valorBruto,
            imposto: $imposto,
            desconto: $desconto,
            frete: (float) ($item->frete ?? 0),
            seguro: (float) ($item->seguro ?? 0),
            acrescimo: (float) ($item->outros ?? 0),
            infoAdicionais: filled($item->info_adicionais) ? (string) $item->info_adicionais : null,
            combustivel: $combustivel,
            cest: CestCodigo::normalizar($cestRaw, 'item '.$numero.' ('.$descricao.')'),
        );
    }

    /**
     * SEFAZ: vProd = qCom × vUnCom (bruto). vDesc não pode ser maior que vProd (cStat 483).
     * Na grade, `total` é o líquido (bruto − desconto + outros).
     *
     * @return array{0: float, 1: float, 2: float} [valorUnitario, valorBruto, desconto]
     */
    private function valoresComerciaisItem(NfeItem $item): array
    {
        $quantidade = (float) $item->quantidade;
        $valorUnitario = (float) $item->valor_unitario;
        $desconto = round(max(0.0, (float) ($item->desconto ?? 0)), 2);
        $valorBruto = round($quantidade * $valorUnitario, 2);

        if ($valorBruto <= 0) {
            $valorBruto = round(max(0.0, (float) $item->total + $desconto), 2);
        }

        if ($desconto > $valorBruto) {
            $desconto = $valorBruto;
        }

        return [$valorUnitario, $valorBruto, $desconto];
    }

    private function sumItensCampo(Nfe $nfe, string $campo): float
    {
        return round(
            (float) $nfe->itens->sum(static fn (NfeItem $item): float => (float) ($item->{$campo} ?? 0)),
            2,
        );
    }

    /** Preferência: soma dos itens; se zerada, usa o cabeçalho (rateio pendente). */
    private function resolveTotalExtra(Nfe $nfe, string $campo): float
    {
        $itens = $this->sumItensCampo($nfe, $campo);

        if ($itens > 0) {
            return $itens;
        }

        return round((float) ($nfe->{$campo} ?? 0), 2);
    }

    private function resolveIdDest(string $empresaUf, string $clienteUf): int
    {
        if ($clienteUf === '' || $clienteUf === 'EX') {
            return 3;
        }

        return $empresaUf === $clienteUf ? 1 : 2;
    }

    /**
     * pDevol da mercadoria devolvida. Sem a quantidade original, a linha da NF-e
     * é a própria mercadoria devolvida (100,00).
     */
    private function percentualMercadoriaDevolvida(Nfe $nfe, NfeItem $item): float
    {
        $id = (int) ($nfe->devolucao_compra_id ?? 0);
        if ($id <= 0) {
            return 100.0;
        }

        if (! isset($this->percentualDevolucaoPorChave[$id])) {
            $this->percentualDevolucaoPorChave[$id] = $this->carregarPercentuaisDevolucao($id);
        }

        $mapa = $this->percentualDevolucaoPorChave[$id];
        $produto = (int) ($item->product_id ?? 0);
        $exata = $produto.'|'.number_format((float) $item->quantidade, 4, '.', '');
        if (isset($mapa[$exata])) {
            return $mapa[$exata];
        }

        $doProduto = [];
        $prefixo = $produto.'|';
        foreach ($mapa as $chave => $percentual) {
            if (str_starts_with((string) $chave, $prefixo)) {
                $doProduto[] = $percentual;
            }
        }

        return count($doProduto) === 1 ? $doProduto[0] : 100.0;
    }

    /**
     * @return array<string, float>
     */
    private function carregarPercentuaisDevolucao(int $devolucaoId): array
    {
        $mapa = [];
        $linhas = DevolucaoCompraItem::query()
            ->where('devolucao_compra_id', $devolucaoId)
            ->get(['product_id', 'qtd', 'qtd_comprada']);

        foreach ($linhas as $linha) {
            $chave = (int) $linha->product_id.'|'.number_format((float) $linha->qtd, 4, '.', '');
            $mapa[$chave] = self::percentualDevolvido((float) $linha->qtd, (float) $linha->qtd_comprada);
        }

        return $mapa;
    }

    private static function percentualDevolvido(float $qtdDevolvida, float $qtdOriginal): float
    {
        if ($qtdOriginal <= 0 || $qtdDevolvida <= 0) {
            return 100.0;
        }

        $p = round(min(100.0, $qtdDevolvida / $qtdOriginal * 100), 2);

        return $p < 0.01 ? 0.01 : $p;
    }

    private function mapFinNFe(string $finalidade): int
    {
        return match ($finalidade) {
            'complementar', '2' => 2,
            'ajuste', '3' => 3,
            'devolucao', '4' => 4,
            default => 1,
        };
    }

    private function isTrocaEmGarantia(Nfe $nfe): bool
    {
        if ((int) ($nfe->devolucao_compra_id ?? 0) <= 0) {
            return false;
        }

        $nfe->loadMissing('devolucaoCompra');

        return (bool) ($nfe->devolucaoCompra?->troca_em_garantia ?? false);
    }

    private function resolveNatOp(Nfe $nfe, int $finNFe): string
    {
        $stored = trim((string) ($nfe->natureza_operacao ?? ''));

        // Preferir a natureza gravada no lançamento (entrada ou saída).
        // Formato típico: "1102 - COMPRA PARA COMERCIALIZAÇÃO" → só o texto (natOp SEFAZ ≤ 60).
        if ($stored !== '') {
            if (preg_match('/^\d{4}\b\s*[-–]\s*(.+)$/u', $stored, $matches)) {
                return mb_substr(mb_strtoupper(trim((string) $matches[1]), 'UTF-8'), 0, 60);
            }

            return mb_substr(mb_strtoupper($stored, 'UTF-8'), 0, 60);
        }

        if ($finNFe === 4) {
            return 'DEVOLUCAO DE MERCADORIA';
        }

        if ($this->isTrocaEmGarantia($nfe)) {
            return 'TROCA EM GARANTIA';
        }

        return 'VENDA';
    }

    /**
     * @return list<string>
     */
    private function resolveChavesReferenciadas(Nfe $nfe): array
    {
        $nfe->loadMissing(['referencias', 'devolucaoCompra.compra']);
        $chaves = [];

        foreach ($nfe->referencias as $referencia) {
            $digits = preg_replace('/\D/', '', (string) ($referencia->referencia ?? '')) ?? '';

            if (strlen($digits) === 44) {
                $chaves[$digits] = $digits;
            }
        }

        if (filled($nfe->chave_nfe_referenciada)) {
            $digits = preg_replace('/\D/', '', (string) $nfe->chave_nfe_referenciada) ?? '';

            if (strlen($digits) === 44) {
                $chaves[$digits] = $digits;
            }
        }

        if ($chaves === [] && filled($nfe->devolucao_compra_id)) {
            $compraChave = preg_replace('/\D/', '', (string) ($nfe->devolucaoCompra?->compra?->chave_nfe ?? '')) ?? '';

            if (strlen($compraChave) === 44) {
                $chaves[$compraChave] = $compraChave;
            }
        }

        return array_values($chaves);
    }

    /**
     * Ajusta a última parcela para que a soma feche exatamente o total (cStat 851).
     *
     * @param  list<FaturaParcelaDto>  $parcelas
     * @return list<FaturaParcelaDto>
     */
    private function alinharParcelasAoTotal(array $parcelas, float $totalNota): array
    {
        if ($parcelas === [] || $totalNota <= 0) {
            return $parcelas;
        }

        $soma = round(array_sum(array_map(
            static fn (FaturaParcelaDto $p): float => $p->valor,
            $parcelas,
        )), 2);

        $diferenca = round($totalNota - $soma, 2);

        if (abs($diferenca) < 0.005) {
            return $parcelas;
        }

        $ultima = $parcelas[array_key_last($parcelas)];
        $novoValor = round($ultima->valor + $diferenca, 2);

        if ($novoValor <= 0) {
            return $parcelas;
        }

        $parcelas[array_key_last($parcelas)] = new FaturaParcelaDto(
            numero: $ultima->numero,
            vencimento: $ultima->vencimento,
            valor: $novoValor,
        );

        return $parcelas;
    }

    private function mapTpAmb(int $ambienteParametro): int
    {
        return $ambienteParametro === VendasParametro::AMBIENTE_PRODUCAO ? 1 : 2;
    }

    /**
     * AJUSTE (3), DEVOLUÇÃO (4) e troca em garantia: SEFAZ exige tPag=90 / vPag=0 (rejeição 871).
     */
    private function exigeSemPagamento(int $finNFe, Nfe $nfe): bool
    {
        return in_array($finNFe, [3, 4], true) || $this->isTrocaEmGarantia($nfe);
    }

    /**
     * @return list<PagamentoDto>
     */
    private function mapPagamentos(Nfe $nfe, int $finNFe = 1): array
    {
        if ($this->exigeSemPagamento($finNFe, $nfe)) {
            return [new PagamentoDto(tipo: '90', valor: 0.0)];
        }

        $valor = round((float) $nfe->total, 2);

        if ($valor <= 0) {
            return [];
        }

        return [new PagamentoDto(
            tipo: FormaPagamentoTPagMap::fromMeioPgto((string) ($nfe->meio_pgto ?? 'dinheiro')),
            valor: $valor,
        )];
    }

    /**
     * modFrete SEFAZ: 0–4 e 9. Legado Delphi usava 5 = “sem frete” (inválido no XSD → cStat 225).
     */
    private function resolveModFrete(Nfe $nfe): int
    {
        $raw = trim((string) ($nfe->tipo_frete ?? ''));
        if ($raw === '') {
            return 9;
        }

        // Não usar ltrim(..., '0'): apagaria o código 0 (frete por conta do emitente).
        $mod = (int) $raw;

        return in_array($mod, [0, 1, 2, 3, 4, 9], true) ? $mod : 9;
    }

    private function buildTransporte(Nfe $nfe): ?NfeTransporteDto
    {
        $modFrete = $this->resolveModFrete($nfe);

        $transportadora = $modFrete === 9 ? null : $nfe->transportadora;
        $doc = null;
        $nome = null;
        $ie = null;
        $endereco = null;
        $municipio = null;
        $uf = null;

        if ($transportadora instanceof Transportadora) {
            $doc = trim((string) ($transportadora->cnpj_cpf ?? '')) ?: null;
            $nome = trim((string) ($transportadora->proprietario ?: $transportadora->apelido ?: '')) ?: null;
            $ie = trim((string) ($transportadora->rg_ie ?? '')) ?: null;
            $endereco = trim(implode(', ', array_filter([
                trim((string) ($transportadora->endereco ?? '')),
                trim((string) ($transportadora->numero ?? '')),
            ]))) ?: null;
            $municipio = trim((string) ($transportadora->cidade ?? '')) ?: null;
            $uf = strtoupper(trim((string) ($transportadora->uf ?? ''))) ?: null;
        }

        $placa = $modFrete === 9 ? null : (strtoupper(trim((string) ($nfe->placa ?? ''))) ?: null);
        $ufPlaca = $modFrete === 9 ? null : (strtoupper(trim((string) ($nfe->uf_placa ?? ''))) ?: null);
        $esp = $this->normalizeVolumeTexto((string) ($nfe->especie ?? ''), 'ESPECIE');
        $marca = $this->normalizeVolumeTexto((string) ($nfe->marca ?? ''), 'MARCA');
        $nVol = trim((string) ($nfe->nvol ?? '')) ?: null;
        $qVol = max(0, (int) ($nfe->qvol ?? 0));
        $pesoL = round((float) ($nfe->peso_l ?? 0), 3);
        $pesoB = round((float) ($nfe->peso_b ?? 0), 3);

        $dto = new NfeTransporteDto(
            transportadoraDocumento: $doc,
            transportadoraNome: $nome,
            transportadoraIe: $ie,
            transportadoraEndereco: $endereco,
            transportadoraMunicipio: $municipio,
            transportadoraUf: $uf,
            placa: $placa,
            ufPlaca: $ufPlaca,
            qVol: $qVol > 0 ? $qVol : null,
            esp: $esp,
            marca: $marca,
            nVol: $nVol,
            pesoL: $pesoL > 0 ? $pesoL : null,
            pesoB: $pesoB > 0 ? $pesoB : null,
        );

        if (! $dto->hasTransportadora() && ! $dto->hasVeiculo() && ! $dto->hasVolume()) {
            return null;
        }

        return $dto;
    }

    private function normalizeVolumeTexto(string $value, string $placeholder): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        if (mb_strtoupper($value, 'UTF-8') === mb_strtoupper($placeholder, 'UTF-8')) {
            return null;
        }

        return mb_strtoupper($value, 'UTF-8');
    }
}
