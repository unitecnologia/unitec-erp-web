<?php

namespace App\Support\Erp\Nfe;

use App\Models\Cfop;
use App\Models\CompraItem;
use App\Models\DevolucaoCompra;
use App\Models\Empresa;
use App\Models\Nfe;
use App\Models\OperacaoFiscal;
use App\Models\Person;
use App\Support\Erp\NotaFornecedor\NotaFornecedorDevolucaoFiscalService;
use DomainException;
use Illuminate\Database\QueryException;
use RuntimeException;

class NfeDevolucaoCompraService
{
    public function __construct(
        private readonly NotaFornecedorDevolucaoFiscalService $fiscalDevolucao = new NotaFornecedorDevolucaoFiscalService(),
    ) {}

    public function validar(DevolucaoCompra $devolucao): void
    {
        $devolucao->loadMissing(['itens.compraItem.notaFornecedorItem', 'compra', 'fornecedor', 'empresa']);

        if ($devolucao->situacao !== DevolucaoCompra::SITUACAO_FINALIZADA) {
            throw new RuntimeException('Somente devolução de compra finalizada pode gerar NF-e.');
        }

        if ((int) ($devolucao->fornecedor_id ?? 0) <= 0) {
            throw new RuntimeException('A devolução não possui fornecedor vinculado.');
        }

        if ($devolucao->itens->isEmpty()) {
            throw new RuntimeException('A devolução não possui itens para emitir NF-e.');
        }

        $chave = $this->normalizeChave($devolucao->compra?->chave_nfe);

        if ($chave === null) {
            throw new RuntimeException('A compra original não possui chave NF-e. Informe a chave no lançamento da compra antes de emitir a devolução.');
        }

        $empresa = $this->resolveEmpresa($devolucao);

        if ($empresa === null) {
            throw new RuntimeException('Empresa não identificada para a devolução.');
        }

        $this->resolveCfop($empresa, $devolucao->fornecedor, $devolucao->isTrocaEmGarantia());

        if ($this->temNfeImpeditiva($devolucao)) {
            throw new RuntimeException('Esta devolução de compra já possui NF-e vinculada.');
        }

        $this->validarItens($devolucao);
    }

    /**
     * Todos os itens da devolução entram na NF-e: nenhum é ignorado em silêncio.
     *
     * @throws RuntimeException
     */
    public function validarItens(DevolucaoCompra $devolucao): void
    {
        $devolucao->loadMissing(['itens.compraItem.notaFornecedorItem']);

        $jaDevolvidas = $this->fiscalDevolucao->quantidadesJaDevolvidas(
            $devolucao->itens->pluck('compraItem')->filter(),
            (int) $devolucao->id,
        );

        foreach ($devolucao->itens as $item) {
            $descricao = (string) ($item->produto_descricao ?: ('item #'.$item->item));

            // Nenhum item pode ficar de fora da NF-e sem aviso.
            if ((int) ($item->product_id ?? 0) <= 0) {
                throw new RuntimeException(
                    "O item \"{$descricao}\" não possui produto vinculado e não pode ser incluído na NF-e de devolução."
                );
            }

            if (round((float) $item->qtd, 3) <= 0) {
                throw new RuntimeException("O item \"{$descricao}\" está com quantidade inválida para a NF-e de devolução.");
            }

            $compraItem = $item->compraItem;

            // Os impostos da NF-e vêm da operação original (item da compra/nota de entrada).
            if (! $compraItem instanceof CompraItem) {
                throw new RuntimeException(
                    "O item \"{$descricao}\" não possui vínculo com a compra de origem; os impostos da operação original não podem ser aplicados na NF-e."
                );
            }

            try {
                $this->fiscalDevolucao->assertQuantidadePermitida(
                    $compraItem,
                    (float) $item->qtd,
                    (int) $devolucao->id,
                    $jaDevolvidas[(int) $compraItem->id] ?? 0.0,
                );
            } catch (DomainException $e) {
                throw new RuntimeException($e->getMessage(), 0, $e);
            }
        }
    }

    /**
     * @return array{
     *     devolucao_compra_id: int,
     *     cliente_id: int,
     *     finalidade: string,
     *     movimento: string,
     *     data_emissao: string,
     *     data_saida: string,
     *     numero_pedido: string,
     *     natureza_operacao: string,
     *     obs_contribuinte: string,
     *     referencias: list<array{referencia: string}>,
     *     troca_em_garantia: bool,
     *     rows: list<array<string, mixed>>
     * }
     */
    public function montarPayload(DevolucaoCompra $devolucao): array
    {
        $this->validar($devolucao);

        $devolucao->loadMissing(['itens.product', 'itens.compraItem.notaFornecedorItem', 'compra', 'fornecedor', 'empresa']);

        $empresa = $this->resolveEmpresa($devolucao);
        $fornecedor = $devolucao->fornecedor;
        $trocaEmGarantia = $devolucao->isTrocaEmGarantia();
        $cfop = $this->resolveCfop($empresa, $fornecedor, $trocaEmGarantia);
        $natureza = $this->formatNaturezaOperacao($cfop);
        $chave = $this->normalizeChave($devolucao->compra?->chave_nfe);
        $data = $devolucao->data?->format('Y-m-d') ?? now()->format('Y-m-d');
        $numeroDevolucao = ltrim((string) $devolucao->numero, '0') ?: (string) $devolucao->numero;
        $numeroCompra = ltrim((string) ($devolucao->compra_numero ?? $devolucao->compra?->numero ?? ''), '0');

        $rows = [];

        foreach ($devolucao->itens as $item) {
            $productId = (int) ($item->product_id ?? 0);

            if ($productId <= 0) {
                throw new RuntimeException(
                    'O item "'.($item->produto_descricao ?: ('item #'.$item->item)).'" não possui produto vinculado e não pode ser incluído na NF-e de devolução.'
                );
            }

            $qtd = (float) $item->qtd;
            $row = [
                'product_id' => $productId,
                'quantidade' => $qtd,
                'valor_unitario' => (float) $item->preco,
                'descricao' => (string) ($item->produto_descricao ?: ($item->product?->descricao ?? '')),
                'cfop' => (string) $cfop,
            ];

            $notaItem = $item->compraItem
                ? $this->fiscalDevolucao->resolveNotaItem($item->compraItem)
                : null;

            if ($notaItem) {
                // Mantém rateio fiscal da entrada; não inventa isenção.
                $overrides = $this->fiscalDevolucao->montarOverridesNfe($notaItem, $qtd, $empresa);

                // Valores comerciais da nota de entrada (mercadoria, desconto, frete...), proporcionais à
                // quantidade. O preço da devolução é o custo da compra e pode já ter IPI/ST/desconto
                // embutidos; usá-lo na linha somaria o IPI/ST uma segunda vez.
                // Sem snapshot fiscal (nota antiga) segue o comportamento anterior: preço da devolução.
                $valores = $overrides === []
                    ? []
                    : $this->fiscalDevolucao->valoresOperacaoOriginal($notaItem, $qtd, $empresa, $overrides);

                if ($valores === null) {
                    throw new RuntimeException(
                        'Não foi possível obter, na NF-e de entrada, os valores do item "'
                        .($item->produto_descricao ?: ('item #'.$item->item))
                        .'" (mercadoria, desconto e impostos). Reimporte a nota de entrada antes de emitir a devolução.'
                    );
                }

                $row = [
                    ...$row,
                    ...$overrides,
                    ...($valores === [] ? [] : [
                        'valor_unitario' => $valores['valor_unitario'],
                        'desconto' => $valores['desconto'],
                        'frete' => $valores['frete'],
                        'seguro' => $valores['seguro'],
                        'outros' => $valores['outros'],
                    ]),
                    'cfop' => (string) $cfop,
                ];
            }

            $rows[] = $row;
        }

        if ($rows === []) {
            throw new RuntimeException('Nenhum item da devolução possui produto vinculado para NF-e.');
        }

        if (count($rows) !== $devolucao->itens->count()) {
            throw new RuntimeException('Nem todos os itens da devolução puderam ser incluídos na NF-e. Verifique os itens antes de emitir.');
        }

        $obsDevolucao = trim((string) ($devolucao->observacoes ?? ''));
        $origem = $this->montarObsOrigem(
            numeroDevolucao: $numeroDevolucao,
            numeroCompra: $numeroCompra,
            numeroNotaOrigem: $this->resolveNumeroNotaOrigem($devolucao),
            chaveReferenciada: $chave,
            trocaEmGarantia: $trocaEmGarantia,
        );

        return [
            'devolucao_compra_id' => (int) $devolucao->id,
            'cliente_id' => (int) $devolucao->fornecedor_id,
            // Troca em garantia: finNFe=1 + CFOP Outras saídas (evita rejeição 327 com 5949).
            'finalidade' => $trocaEmGarantia ? 'normal' : 'devolucao',
            'movimento' => 'saida',
            'data_emissao' => $data,
            'data_saida' => $data,
            'numero_pedido' => $numeroDevolucao,
            'natureza_operacao' => $natureza,
            'obs_contribuinte' => trim($obsDevolucao === '' ? $origem : $origem.' '.$obsDevolucao),
            'referencias' => $chave !== null ? [['referencia' => $chave]] : [],
            'troca_em_garantia' => $trocaEmGarantia,
            'rows' => $rows,
        ];
    }

    private function montarObsOrigem(
        string $numeroDevolucao,
        string $numeroCompra,
        ?string $numeroNotaOrigem,
        ?string $chaveReferenciada,
        bool $trocaEmGarantia = false,
    ): string {
        $partes = [
            $trocaEmGarantia
                ? 'NF-e de troca em garantia (devolução de compra nº '.$numeroDevolucao.').'
                : 'NF-e de devolução de compra nº '.$numeroDevolucao.'.',
        ];

        if ($numeroCompra !== '') {
            $partes[] = 'Compra nº '.$numeroCompra.'.';
        }

        if ($numeroNotaOrigem !== null && $numeroNotaOrigem !== '') {
            $partes[] = 'NF-e de origem: '.$numeroNotaOrigem.'.';
        }

        if ($chaveReferenciada !== null && $chaveReferenciada !== '') {
            $partes[] = 'Chave NF-e referenciada: '.$chaveReferenciada.'.';
        }

        return implode(' ', $partes);
    }

    private function resolveNumeroNotaOrigem(DevolucaoCompra $devolucao): ?string
    {
        $compra = $devolucao->compra;
        if ($compra === null) {
            return null;
        }

        $numeroNota = trim((string) ($compra->numero_nota ?? ''));
        if ($numeroNota === '') {
            return null;
        }

        return ltrim($numeroNota, '0') ?: $numeroNota;
    }

    public function temNfeAtiva(DevolucaoCompra $devolucao): bool
    {
        return Nfe::query()
            ->where('devolucao_compra_id', $devolucao->id)
            ->where('status', '!=', Nfe::STATUS_CANCELADA)
            ->exists();
    }

    /**
     * NF-e que impede nova emissão (transmitida, denegada, etc.).
     * Cancelada libera reemissão; aberta deve ser reutilizada, não bloqueada.
     */
    public function temNfeImpeditiva(DevolucaoCompra $devolucao): bool
    {
        return Nfe::query()
            ->where('devolucao_compra_id', $devolucao->id)
            ->whereNotIn('status', [
                Nfe::STATUS_CANCELADA,
                Nfe::STATUS_ABERTA,
            ])
            ->exists();
    }

    /**
     * Reabrir a devolução só é impedido por NF-e já emitida/transmitida (qualquer status
     * diferente de aberta/cancelada). Rascunho (aberta) não impede: a reabertura mantém o
     * rascunho vinculado, e a transmissão fica bloqueada enquanto a devolução não for
     * finalizada de novo (ver {@see motivoBloqueioTransmissao()}).
     */
    public function temNfeImpeditivaParaReabrir(DevolucaoCompra $devolucao): bool
    {
        // Inutilizada = rascunho descartado (número inutilizado, itens zerados): não existe documento fiscal.
        return Nfe::query()
            ->where('devolucao_compra_id', $devolucao->id)
            ->whereNotIn('status', [
                Nfe::STATUS_CANCELADA,
                Nfe::STATUS_ABERTA,
                Nfe::STATUS_INUTILIZADA,
            ])
            ->exists();
    }

    /**
     * Rascunhos (NF-e aberta) vinculados à devolução: número fiscal já reservado.
     *
     * @return list<array{id: int, numero: string}>
     */
    public function rascunhos(DevolucaoCompra $devolucao): array
    {
        return Nfe::query()
            ->where('devolucao_compra_id', $devolucao->id)
            ->where('status', Nfe::STATUS_ABERTA)
            ->orderBy('id')
            ->get(['id', 'numero'])
            ->map(fn (Nfe $n): array => ['id' => (int) $n->id, 'numero' => (string) $n->numero])
            ->all();
    }

    /**
     * Motivo pelo qual a NF-e vinculada a uma devolução NÃO pode ser transmitida agora
     * (devolução reaberta/cancelada: estoque e financeiro não refletem mais a nota).
     */
    public function motivoBloqueioTransmissao(Nfe $nfe): ?string
    {
        if ((int) ($nfe->devolucao_compra_id ?? 0) <= 0) {
            return null;
        }

        // Só o rascunho é validado aqui; NF-e em outro status é tratada pelo emissor.
        if ($nfe->status !== Nfe::STATUS_ABERTA) {
            return null;
        }

        $devolucao = DevolucaoCompra::query()->with('itens')->find($nfe->devolucao_compra_id);

        if (! $devolucao || $devolucao->situacao !== DevolucaoCompra::SITUACAO_FINALIZADA) {
            return 'A devolução de compra vinculada a esta NF-e não está finalizada (foi reaberta ou cancelada). '
                .'Finalize a devolução novamente antes de transmitir, ou inutilize este rascunho.';
        }

        return $this->motivoDesatualizado($nfe, $devolucao);
    }

    /**
     * O rascunho ainda corresponde à devolução finalizada? Confere, nesta ordem (da mais barata
     * para a mais cara): tipo/finalidade, itens (produto, quantidade, preço, valor), e por fim
     * CFOP e impostos recalculados como a própria NF-e os calcula.
     */
    public function motivoDesatualizado(Nfe $nfe, DevolucaoCompra $devolucao): ?string
    {
        $mensagem = 'Os dados deste rascunho estão desatualizados em relação à devolução de compra (itens, quantidades, valores, impostos ou tipo). '
            .'Abra a NF-e pela devolução (F7 em Devolução de Compra) para refazer os itens antes de transmitir.';

        if (! $this->rascunhoConfere($nfe, $devolucao)) {
            return $mensagem;
        }

        try {
            return $this->impostosDivergem($nfe, $devolucao) ? $mensagem : null;
        } catch (RuntimeException|DomainException $e) {
            // Regra/cadastro que impede remontar a NF-e (ex.: chave da compra ausente).
            if ($e instanceof QueryException) {
                report($e);

                return $this->mensagemSemConferencia('falha técnica ao consultar os dados');
            }

            return $this->mensagemSemConferencia($e->getMessage());
        } catch (\Throwable $e) {
            // Sem conseguir validar a consistência fiscal, a NF-e de devolução não é transmitida.
            report($e);

            return $this->mensagemSemConferencia('falha técnica ao validar os impostos.');
        }
    }

    private function mensagemSemConferencia(string $detalhe): string
    {
        return 'Não foi possível validar a consistência fiscal deste rascunho com a devolução de compra ('.rtrim($detalhe, '. ').'). '
            .'A NF-e não será transmitida até que a validação seja concluída; tente novamente ou refaça os itens pelo F7 em Devolução de Compra.';
    }

    /**
     * O rascunho ainda representa a devolução? Compara, com os itens atuais da devolução:
     * produto → quantidade (3 casas), e o tipo (troca em garantia muda finalidade/CFOP).
     * Os itens da NF-e são relidos do banco (sem relação em cache).
     */
    public function rascunhoConfere(Nfe $nfe, DevolucaoCompra $devolucao): bool
    {
        $devolucao->loadMissing('itens');

        $esperada = $devolucao->isTrocaEmGarantia() ? 'normal' : 'devolucao';
        $atual = mb_strtolower(trim((string) $nfe->finalidade), 'UTF-8');
        $atual = ['1' => 'normal', '4' => 'devolucao'][$atual] ?? $atual;

        if ($atual !== '' && $atual !== $esperada) {
            return false;
        }

        // Só produto e quantidade: o preço da NF-e vem da nota de entrada (mercadoria, desconto,
        // impostos), não do custo da devolução; valores são conferidos em impostosDivergem().
        $esperados = $devolucao->itens->map(fn ($item): array => [
            'product_id' => (int) $item->product_id,
            'quantidade' => (float) $item->qtd,
        ])->all();

        $reais = $nfe->itens()->get(['product_id', 'quantidade']);

        return ! $this->itensDivergem($esperados, $reais, [], false);
    }

    /**
     * CFOP e impostos do rascunho × os que a NF-e teria hoje para a devolução: monta o payload
     * (mesmas regras e rateio da operação original) e passa pelo mesmo cálculo da NF-e.
     *
     * @throws RuntimeException|DomainException quando a NF-e não pode ser remontada
     */
    protected function impostosDivergem(Nfe $nfe, DevolucaoCompra $devolucao): bool
    {
        $devolucao->loadMissing(['fornecedor']);
        $payload = $this->montarPayload($devolucao);
        $uf = strtoupper(trim((string) ($devolucao->fornecedor?->uf ?? ''))) ?: null;

        $calculo = (new NfeCalculoService())->calcular($payload['rows'], $this->resolveEmpresa($devolucao), $uf);

        return $this->itensDivergem(
            $calculo['rows'],
            $nfe->itens()->get(),
            ['valor_icms', 'valor_icms_st', 'valor_ipi', 'valor_pis_icms', 'valor_cofins_icms', 'desconto', 'frete', 'seguro', 'outros'],
        );
    }

    /**
     * Compara as linhas esperadas com as da NF-e, casando por produto e, dentro dele, por
     * preço/quantidade (um mesmo produto pode vir de itens de compra distintos). Tolerâncias
     * absorvem o arredondamento da grade (preço com 3 casas, totais e impostos com 2), mas
     * não diferenças reais de quantidade, valor, imposto ou CFOP.
     *
     * @param  array<int, array<string, mixed>>  $esperados
     * @param  iterable<mixed>  $reais  linhas da NF-e (modelo ou array)
     * @param  list<string>  $camposImposto  campos monetários de imposto a conferir (e o CFOP, se informado)
     * @param  bool  $conferirValores  false = só produto, quantidade e número de linhas
     */
    public function itensDivergem(array $esperados, iterable $reais, array $camposImposto = [], bool $conferirValores = true): bool
    {
        $campo = static fn (mixed $linha, string $nome): mixed => is_array($linha) ? ($linha[$nome] ?? null) : ($linha->{$nome} ?? null);

        $agrupar = static function (iterable $linhas) use ($campo, $conferirValores): array {
            $grupos = [];

            foreach ($linhas as $linha) {
                $grupos[(int) $campo($linha, 'product_id')][] = $linha;
            }

            foreach ($grupos as &$grupo) {
                usort($grupo, fn ($a, $b): int => [
                    $conferirValores ? round((float) $campo($a, 'valor_unitario'), 2) : 0.0, round((float) $campo($a, 'quantidade'), 3),
                ] <=> [
                    $conferirValores ? round((float) $campo($b, 'valor_unitario'), 2) : 0.0, round((float) $campo($b, 'quantidade'), 3),
                ]);
            }
            unset($grupo);

            ksort($grupos);

            return $grupos;
        };

        $gEsperados = $agrupar($esperados);
        $gReais = $agrupar($reais);

        if (array_keys($gEsperados) !== array_keys($gReais)) {
            return true;
        }

        foreach ($gEsperados as $produtoId => $linhas) {
            if (count($linhas) !== count($gReais[$produtoId])) {
                return true;
            }

            foreach ($linhas as $i => $esperado) {
                $real = $gReais[$produtoId][$i];
                $qtd = (float) $campo($esperado, 'quantidade');

                if (abs($qtd - (float) $campo($real, 'quantidade')) > 0.0005) {
                    return true;
                }

                if (! $conferirValores) {
                    continue;
                }

                if (abs((float) $campo($esperado, 'valor_unitario') - (float) $campo($real, 'valor_unitario')) > 0.0006) {
                    return true;
                }

                // Preço com 3 casas na grade: até 0,0006 por unidade, mais o centavo de arredondamento.
                if (round(abs((float) $campo($esperado, 'total') - (float) $campo($real, 'total')), 4) > 0.01 + $qtd * 0.0006) {
                    return true;
                }

                if ($camposImposto === []) {
                    continue;
                }

                foreach ($camposImposto as $nome) {
                    // Imposto é arredondado a centavo: só 1 centavo de diferença é arredondamento
                    // legítimo (mais a folga do preço de 3 casas sobre a base, no máximo 40% de alíquota).
                    $diferenca = round(abs((float) $campo($esperado, $nome) - (float) $campo($real, $nome)), 4);

                    if ($diferenca > 0.01 + $qtd * 0.0006 * 0.4) {
                        return true;
                    }
                }

                $cfopEsperado = preg_replace('/\D/', '', (string) $campo($esperado, 'cfop'));
                $cfopReal = preg_replace('/\D/', '', (string) $campo($real, 'cfop'));

                if ($cfopEsperado !== '' && $cfopReal !== '' && $cfopEsperado !== $cfopReal) {
                    return true;
                }
            }
        }

        return false;
    }

    public function nfeAberta(DevolucaoCompra $devolucao): ?Nfe
    {
        return Nfe::query()
            ->where('devolucao_compra_id', $devolucao->id)
            ->where('status', Nfe::STATUS_ABERTA)
            ->orderByDesc('id')
            ->first();
    }

    protected function resolveEmpresa(DevolucaoCompra $devolucao): ?Empresa
    {
        if ($devolucao->relationLoaded('empresa') && $devolucao->empresa) {
            return $devolucao->empresa;
        }

        $empresaId = (int) ($devolucao->empresa_id ?? 0);

        return $empresaId > 0 ? Empresa::query()->find($empresaId) : null;
    }

    protected function resolveCfop(Empresa $empresa, ?Person $fornecedor, bool $trocaEmGarantia = false): int
    {
        $empresaUf = strtoupper(trim((string) ($empresa->uf ?? '')));
        $fornecedorUf = strtoupper(trim((string) ($fornecedor?->uf ?? '')));
        $interestadual = $fornecedorUf !== ''
            && $empresaUf !== ''
            && $fornecedorUf !== $empresaUf;

        $ops = OperacaoFiscal::forEmpresa((int) $empresa->id);
        $cfop = $trocaEmGarantia
            ? $ops->cfopOutrasSaidas($interestadual)
            : $ops->cfopDevolucaoCompras($interestadual);

        if ($cfop === null) {
            $label = $interestadual ? 'interestadual' : 'estadual';
            $operacao = $trocaEmGarantia
                ? 'Outras saídas de estoque'
                : 'Devolução de Compras';

            throw new RuntimeException(
                'Configure o CFOP de '.$operacao.' ('.$label.') em Operações Fiscais antes de emitir a NF-e.'
            );
        }

        return $cfop;
    }

    protected function formatNaturezaOperacao(int $cfop): string
    {
        return Cfop::formatNaturezaLabel($cfop);
    }

    protected function normalizeChave(?string $chave): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $chave) ?? '';

        return strlen($digits) === 44 ? $digits : null;
    }
}
