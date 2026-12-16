<?php

namespace App\Filament\Resources\OrcamentoResource\Pages\Concerns;

use App\Filament\Concerns\InteractsWithErpFormReturnUrl;
use App\Filament\Resources\OrdemServicoResource\Pages\Concerns\ManagesEquipamentoVeiculo;
use App\Filament\Resources\OrcamentoResource;
use App\Filament\Resources\PersonResource;
use App\Filament\Resources\ProductResource;
use App\Models\FormaPagamento;
use App\Models\Orcamento;
use App\Models\OrcamentoItem;
use App\Models\OsVeiculo;
use App\Models\Person;
use App\Models\Product;
use App\Models\ProductGrade;
use App\Models\PromocaoItem;
use App\Models\Vendedor;
use App\Support\Erp\CepLookupService;
use App\Support\Erp\DescontoReaisItemCalculator;
use App\Support\Erp\EmpresaModulos;
use App\Support\Erp\EmpresaParametros;
use App\Support\Erp\ErpContext;
use App\Support\Erp\ErpFormReturnUrl;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\ErpScreen;
use App\Support\Erp\ErpTimezone;
use App\Support\Erp\EstoqueReservaService;
use App\Support\Erp\MunicipioLookupService;
use App\Support\Erp\Orcamento\OrcamentoDescontoService;
use App\Support\Erp\Orcamento\OrcamentoItemDisplayNumbers;
use App\Support\Erp\Orcamento\OrcamentoPrecoService;
use App\Support\Erp\Orcamento\OrcamentoTotaisService;
use App\Support\Erp\ProductEstoqueSaldoService;
use App\Support\Erp\ProductTabelaPrecoService;
use App\Support\Erp\Promocao\ProdutoPromocaoIndicador;
use App\Support\VendasInternas\VendasInternasEdicaoLockService;
use Carbon\Carbon;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

trait ErpOrcamentoFormPage
{
    use InteractsWithErpFormReturnUrl;
    use ManagesEquipamentoVeiculo;
    use ManagesOrcamentoMargem;
    use ManagesOrcamentoPrecoDivergencia;
    use ManagesOrcamentoSeparadores;

    public ?int $osVeiculoId = null;

    public bool $equipamentoModalOpen = false;

    public string $activeFormTab = 'itens';

    public string $clienteSearch = '';

    public bool $clienteLookupOpen = false;

    public bool $orcamentoPersistindo = false;

    /** @var array<int, array<string, mixed>> */
    public array $clienteResults = [];

    public ?int $selectedClienteIndex = null;

    public ?int $clienteId = null;

    public bool $clienteAvulsoMode = false;

    public string $clienteCpfCnpj = '';

    public string $clienteEndereco = '';

    public string $clienteNumero = '';

    public string $clienteBairro = '';

    public string $clienteCep = '';

    public string $clienteCidade = '';

    public string $clienteUf = 'SC';

    /** @var list<array{codigo: string, nome: string, uf: string}> */
    public array $orcCidadeSugestoes = [];

    public bool $orcCidadeSugestoesOpen = false;

    public int $orcCidadeSugestaoIndex = -1;

    public string $clienteFone = '';

    public string $clienteWhatsapp = '';

    /** Código do cliente selecionado. Usado só para o destaque de observação (não grava). */
    public string $clienteCodigo = '';

    /** Observação cadastrada em people.observacoes. */
    public string $clienteObservacoes = '';

    public bool $observacaoOrcamentoModalOpen = false;

    public bool $observacaoClienteModalOpen = false;

    public ?int $vendedorId = null;

    public string $formaPagamento = '';

    public string $validadeDias = '0';

    public string $observacoes = '';

    public string $subtotalDisplay = '0,00';

    public string $percentualDescontoDisplay = '0,00';

    public string $descontoValorDisplay = '0,00';

    /** percentual = o % manda ao recalcular; valor = o R$ manda. */
    public string $descontoGeralBase = 'valor';

    public string $totalDisplay = '0,00';

    public string $barcodeInput = '';

    public string $itemCodigoInput = '';

    public string $itemProdutoSearch = '';

    public bool $produtoLookupOpen = false;

    /** @var array<int, array<string, mixed>> */
    public array $produtoResults = [];

    public ?int $selectedProdutoIndex = null;

    public ?int $itemPendingProductId = null;

    /** Índice do item da grade em edição na barra (null = lançamento novo). */
    public ?int $editingItemIndex = null;

    public string $itemQuantidadeInput = '1,000';

    public string $itemUnidadeDisplay = '';

    public string $itemPrecoDisplay = '';

    public string $itemPrecoInput = '0,00';

    public bool $itemPendingPrecoVariavel = false;

    public string $itemTotalEntryDisplay = '0,00';

    public string $itemPendingDesconto = '0,00';

    public string $itemPendingAcrescimo = '0,00';

    public ?string $produtoAtualFoto = null;

    public string $produtoAtualNome = '';

    public bool $descontoModalOpen = false;

    public ?string $itemAjusteAlvo = null;

    public string $itemAjusteTipo = 'desconto';

    public string $itemAjusteModo = 'percentual';

    public string $itemAjusteValor = '0,00';

    /** @var array<int, array<string, mixed>> */
    public array $itens = [];

    public ?int $selectedItemIndex = null;

    public bool $overlayProductOpen = false;

    public bool $overlayPersonOpen = false;

    public bool $postSavePromptOpen = false;

    public ?int $itemDeleteConfirmIndex = null;

    public bool $isConfirmingPendingItem = false;

    public function getHeading(): string | Htmlable | null
    {
        return null;
    }

    public function getSubheading(): string | Htmlable | null
    {
        return null;
    }

    /**
     * @return array<string, string>
     */
    public function getBreadcrumbs(): array
    {
        return [];
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getFormActions(): array
    {
        return [];
    }

    /**
     * @return array<string>
     */
    public function getPageClasses(): array
    {
        return [
            ...parent::getPageClasses(),
            'erp-form-page',
            'erp-orcamentos-form-page',
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->gap(false)
            ->components([
                View::make('filament.components.erp.orcamentos.form.window'),
                Form::make([EmbeddedSchema::make('form')])
                    ->id('form')
                    ->livewireSubmitHandler($this->getSubmitFormLivewireMethodName())
                    ->extraAttributes(['class' => 'erp-pcad__filament-hidden']),
            ]);
    }

    public function setActiveFormTab(string $tab): void
    {
        if (in_array($tab, ['itens', 'observacoes'], true)) {
            $this->activeFormTab = $tab;
        }
    }

    public function isEditingOrcamento(): bool
    {
        return $this instanceof EditRecord;
    }

    public function orcamentoNumeroDisplay(): string
    {
        if ($this->isEditingOrcamento()) {
            return (string) ($this->record?->numero ?? '');
        }

        return Orcamento::nextNumero();
    }

    public function orcamentoReadOnly(): bool
    {
        return $this->isEditingOrcamento() && ! ($this->record?->isEditable() ?? true);
    }

    /**
     * Vendedores para NOVAS seleções: ativos, efetua_venda, com RH e empresa atual.
     * Value = vendedores.id (orcamentos.vendedor_id). Label = código/nome do RH.
     * Orçamento antigo com vendedor legado: inclui só esse id nas opções desta tela.
     *
     * @return list<array{id: int, nome: string}>
     */
    public function vendedorOptions(): array
    {
        $empresaId = ErpContext::currentEmpresaId();
        $atualId = (int) ($this->vendedorId ?? 0);

        $query = Vendedor::query()
            ->where('ativo', true)
            ->where('efetua_venda', true)
            ->whereHas('rhFuncionario')
            ->with('rhFuncionario');

        if ($empresaId) {
            $query->whereHas(
                'empresas',
                fn ($q) => $q->where('empresas.id', (int) $empresaId)
            );
        }

        $opcoes = $query
            ->get(['id', 'codigo', 'nome'])
            ->sortBy(fn (Vendedor $v): int => (int) preg_replace('/\D/', '', (string) ($v->rhFuncionario?->codigo ?? '0')))
            ->values()
            ->map(fn (Vendedor $v): array => $this->mapVendedorOption($v))
            ->all();

        if ($atualId > 0 && ! collect($opcoes)->contains(fn (array $op): bool => (int) $op['id'] === $atualId)) {
            $atual = Vendedor::query()->with('rhFuncionario')->find($atualId);

            if ($atual) {
                array_unshift($opcoes, $this->mapVendedorOption($atual));
            }
        }

        return $opcoes;
    }

    /**
     * @return array{id: int, nome: string}
     */
    private function mapVendedorOption(Vendedor $vendedor): array
    {
        $rh = $vendedor->rhFuncionario;
        $codigo = trim((string) ($rh?->codigo ?? $vendedor->codigo ?? ''));
        $nome = trim((string) ($rh?->nome ?? $vendedor->nome ?? ''));
        $label = trim(($codigo !== '' ? $codigo.' - ' : '').$nome);

        return [
            'id' => (int) $vendedor->id,
            'nome' => mb_strtoupper($label !== '' ? $label : (string) ($vendedor->nome ?? ''), 'UTF-8'),
        ];
    }

    /**
     * @return array<int, array{id: int, descricao: string}>
     */
    public function formaPagamentoOptions(): array
    {
        $options = FormaPagamento::query()
            ->where('ativo', true)
            ->orderBy('codigo')
            ->orderBy('descricao')
            ->get(['id', 'descricao'])
            ->map(function (FormaPagamento $forma): array {
                $descricao = mb_strtoupper(trim((string) $forma->descricao), 'UTF-8');

                return [
                    'id' => (int) $forma->id,
                    'descricao' => $descricao,
                ];
            })
            ->filter(fn (array $row): bool => $row['descricao'] !== '')
            ->values()
            ->all();

        $atual = mb_strtoupper(trim($this->formaPagamento), 'UTF-8');

        if ($atual !== '' && ! collect($options)->contains(fn (array $row): bool => $row['descricao'] === $atual)) {
            array_unshift($options, [
                'id' => 0,
                'descricao' => $atual,
            ]);
        }

        return $options;
    }

    protected function initializeOrcamentoFormDefaults(): void
    {
        // Padrão: vendedor amarrado ao usuário logado (mesma fonte do PDV/App).
        $this->vendedorId = auth()->user()?->vendedor_id;
        $this->data = [
            'numero' => Orcamento::nextNumero(),
            'data' => now()->format('Y-m-d'),
            'status' => Orcamento::STATUS_ABERTO,
        ];
        $this->form->fill($this->data);
        $this->syncTotaisDisplay(0, 0, 0);
        $this->applyOrcamentoShortcutReturnContext();
    }

    /**
     * Prefill do formulário de criação a partir de um orçamento existente.
     * Não grava no banco: a numeração definitiva ocorre em persistOrcamento().
     * Não copia cliente, pagamentos, faturamento nem vínculos financeiros.
     */
    protected function aplicarDuplicacaoSeSolicitada(): void
    {
        if ($this->isEditingOrcamento()) {
            return;
        }

        $origemId = (int) request()->query('duplicar', 0);

        if ($origemId <= 0) {
            return;
        }

        $origem = Orcamento::query()
            ->with(['itens.product', 'itens.grade'])
            ->find($origemId);

        if (! $origem) {
            Notification::make()
                ->title('Orçamento de origem não encontrado para duplicar.')
                ->warning()
                ->send();

            return;
        }

        // Mantém defaults de criação: data atual, ABERTO, próximo número (só display) e vendedor logado.
        $this->data = [
            'numero' => Orcamento::nextNumero(),
            'data' => now()->format('Y-m-d'),
            'status' => Orcamento::STATUS_ABERTO,
        ];
        $this->form->fill($this->data);

        // Sem cliente — usuário escolhe outro.
        $this->clienteId = null;
        $this->clienteSearch = '';
        $this->clienteAvulsoMode = false;
        $this->applyClienteFields(null);

        // Sem forma de pagamento / observações / equipamento do original.
        $this->formaPagamento = '';
        $this->validadeDias = '0';
        $this->observacoes = '';
        $this->osVeiculoId = null;
        $this->numeroSerie = '';
        $this->descricao = '';
        $this->descricao2 = '';
        $this->modelo = '';
        $this->ano = '';
        $this->placa = '';
        $this->km = '';
        $this->corVeiculo = '';
        $this->chassiVeiculo = '';
        $this->placaLocalResolvida = '';
        $this->carregarExtrasVeiculoLocal();

        $this->itens = $origem->itens
            ->sortByDesc('item')
            ->values()
            ->map(function (OrcamentoItem $item): array {
                $row = $this->mapItemToRow($item);
                // IDs novos na gravação — não vincular ao orçamento original.
                $row['id'] = null;
                $row['key'] = ($row['is_separador'] ? 'sep-dup-' : 'item-dup-').(string) Str::uuid();

                return $row;
            })
            ->all();

        $this->marcarDivergenciaPrecoCadastro();

        $this->syncTotaisDisplay(
            (float) $origem->subtotal,
            (float) $origem->desconto_valor,
            (float) $origem->total,
            (float) $origem->percentual_desconto,
        );
    }

    protected function loadOrcamentoFormFromRecord(Orcamento $orcamento): void
    {
        $orcamento->load(['cliente', 'itens.product', 'itens.grade']);

        $this->data = [
            'numero' => $orcamento->numero,
            'data' => $orcamento->data?->format('Y-m-d') ?? now()->format('Y-m-d'),
            'status' => $orcamento->status,
        ];
        $this->form->fill($this->data);

        $cliente = $orcamento->cliente;
        $this->clienteId = $cliente?->id;

        $isCf = $cliente && (
            Person::isCodigoConsumidorFinal($cliente->codigo)
            || mb_strtoupper(trim((string) $cliente->nome_razao), 'UTF-8') === 'CONSUMIDOR FINAL'
        );
        $hasSnapshot = filled($orcamento->cliente_nome)
            || filled($orcamento->cliente_cpf_cnpj)
            || filled($orcamento->cliente_endereco)
            || filled($orcamento->cliente_fone)
            || filled($orcamento->cliente_whatsapp);

        if ($hasSnapshot) {
            $this->clienteAvulsoMode = true;
            $this->clienteSearch = mb_strtoupper((string) ($orcamento->cliente_nome ?: $cliente?->nome_razao), 'UTF-8');
            $this->clienteCpfCnpj = (string) ($orcamento->cliente_cpf_cnpj ?? '');
            $this->clienteEndereco = mb_strtoupper((string) ($orcamento->cliente_endereco ?? ''), 'UTF-8');
            $this->clienteNumero = (string) ($orcamento->cliente_numero ?? '');
            $this->clienteBairro = mb_strtoupper((string) ($orcamento->cliente_bairro ?? ''), 'UTF-8');
            $this->clienteCep = (string) ($orcamento->cliente_cep ?? '');
            $this->clienteCidade = mb_strtoupper((string) ($orcamento->cliente_cidade ?? ''), 'UTF-8');
            $this->clienteUf = mb_strtoupper((string) ($orcamento->cliente_uf ?: 'SC'), 'UTF-8');
            $this->clienteFone = (string) ($orcamento->cliente_fone ?? '');
            $this->clienteWhatsapp = (string) ($orcamento->cliente_whatsapp ?? '');
        } else {
            $this->clienteAvulsoMode = $isCf;
            $this->clienteSearch = mb_strtoupper($cliente?->nome_razao ?? '', 'UTF-8');
            $this->applyClienteFields($cliente, enterAvulso: $isCf);
        }

        $this->vendedorId = $orcamento->vendedor_id;
        $this->formaPagamento = mb_strtoupper((string) ($orcamento->forma_pagamento ?? ''), 'UTF-8');
        $this->validadeDias = (string) ($orcamento->validade_dias ?? 0);
        $this->observacoes = (string) ($orcamento->observacoes ?? '');
        $this->osVeiculoId = $orcamento->os_veiculo_id ? (int) $orcamento->os_veiculo_id : null;
        $this->numeroSerie = (string) ($orcamento->numero_serie ?? '');
        $this->descricao = mb_strtoupper((string) ($orcamento->descricao ?? ''), 'UTF-8');
        $this->descricao2 = mb_strtoupper((string) ($orcamento->descricao2 ?? ''), 'UTF-8');
        $this->modelo = mb_strtoupper((string) ($orcamento->modelo ?? ''), 'UTF-8');
        $this->ano = (string) ($orcamento->ano ?? '');
        $this->placa = mb_strtoupper((string) ($orcamento->placa ?? ''), 'UTF-8');
        $this->km = (string) ($orcamento->km ?? '');
        $this->corVeiculo = mb_strtoupper((string) ($orcamento->cor_veiculo ?? ''), 'UTF-8');
        $this->chassiVeiculo = mb_strtoupper((string) ($orcamento->chassi_veiculo ?? ''), 'UTF-8');
        $placaLocal = OsVeiculo::normalizarPlaca($this->placa);
        $this->placaLocalResolvida = OsVeiculo::placaValida($placaLocal) ? $placaLocal : '';
        $this->carregarExtrasVeiculoLocal();
        $this->syncClienteObservacoes($cliente);

        $this->itens = $orcamento->itens
            ->sortByDesc('item')
            ->values()
            ->map(fn (OrcamentoItem $item): array => $this->mapItemToRow($item))
            ->all();

        if ($orcamento->isEditable()) {
            $this->marcarDivergenciaPrecoCadastro();
        }

        $this->syncTotaisDisplay(
            (float) $orcamento->subtotal,
            (float) $orcamento->desconto_valor,
            (float) $orcamento->total,
            (float) $orcamento->percentual_desconto,
        );

        $this->applyOrcamentoShortcutReturnContext();
    }

    protected function orcamentoFormReturnUrl(): string
    {
        if ($this->isEditingOrcamento()) {
            return ErpFormReturnUrl::normalize(
                OrcamentoResource::getUrl('edit', ['record' => $this->record->getKey()]),
            );
        }

        return ErpFormReturnUrl::normalize(OrcamentoResource::getUrl('create'));
    }

    public function applyOrcamentoShortcutReturnContext(): void
    {
        $clienteId = session()->pull(ErpFormReturnUrl::SESSION_NEW_CLIENTE_ID);

        if ($clienteId) {
            $person = Person::query()->find((int) $clienteId);

            if ($person) {
                $this->clienteId = $person->id;
                $this->clienteSearch = mb_strtoupper($person->nome_razao, 'UTF-8');
                $this->applyClienteFields($person, enterAvulso: true);
            }
        }

        $produtoCodigo = session()->pull(ErpFormReturnUrl::SESSION_NEW_PRODUTO_CODIGO);

        if (filled($produtoCodigo)) {
            $this->itemCodigoInput = (string) $produtoCodigo;
            $this->dispatch('erp-orcamento-focus-item-codigo');

            return;
        }

        if ($clienteId) {
            $this->dispatch('erp-orcamento-focus-item-codigo');
        }
    }

    /**
     * @return array<string, mixed>
     */
    protected function mapItemToRow(OrcamentoItem $item): array
    {
        $qtd = (float) $item->quantidade;
        $preco = (float) $item->preco_unitario;
        $partes = app(OrcamentoDescontoService::class)->partesDaLinha($item);
        $desconto = $partes['desconto'];
        $acrescimo = $partes['acrescimo'];
        $total = $partes['total'];

        $isSeparador = $item->isSeparador();

        return [
            'id' => $item->id,
            'key' => ($isSeparador ? 'sep-' : 'item-') . $item->id,
            'item' => (int) $item->item,
            'is_separador' => $isSeparador,
            'product_id' => $isSeparador ? null : $item->product_id,
            'product_codigo' => $isSeparador ? '' : ($item->product?->codigo ?? ''),
            'descricao' => mb_strtoupper((string) ($item->descricao ?? $item->product?->descricao ?? ''), 'UTF-8'),
            'quantidade' => ErpMoney::formatBr($isSeparador ? 0 : $qtd, 3),
            'unidade' => $isSeparador ? '' : mb_strtoupper((string) ($item->product?->unidade ?? 'UN'), 'UTF-8'),
            'preco_unitario' => ErpMoney::formatBr($isSeparador ? 0 : $preco),
            'acrescimo' => ErpMoney::formatBr($isSeparador ? 0 : $acrescimo),
            'desconto' => ErpMoney::formatBr($isSeparador ? 0 : $desconto),
            'total' => ErpMoney::formatBr($isSeparador ? 0 : $total),
            'preco_variavel' => $isSeparador ? false : (bool) ($item->product?->preco_variavel ?? false),
            'product_grade_id' => $isSeparador ? null : $item->product_grade_id,
            'grade_descricao' => $isSeparador ? '' : mb_strtoupper((string) ($item->grade?->descricao ?? ''), 'UTF-8'),
            'foto' => $isSeparador ? null : $item->product?->fotoUrl(),
        ];
    }

    protected function syncTotaisDisplay(
        float $subtotal,
        float $desconto,
        float $total,
        ?float $percentual = null,
    ): void {
        $this->subtotalDisplay = ErpMoney::formatBr($subtotal);
        $this->descontoValorDisplay = ErpMoney::formatBr($desconto);
        $this->totalDisplay = ErpMoney::formatBr($total);

        if ($percentual === null) {
            $percentual = $subtotal > 0
                ? round(($desconto / $subtotal) * 100, 2)
                : 0.0;
        }

        $this->percentualDescontoDisplay = ErpMoney::formatBr($percentual, 2);
    }

    public function updatedClienteSearch(string $value): void
    {
        $upper = mb_strtoupper($value, 'UTF-8');

        if ($this->clienteSearch !== $upper) {
            $this->clienteSearch = $upper;
        }

        $term = trim($this->clienteSearch);

        if ($term === '') {
            $this->clienteAvulsoMode = false;
            $this->clienteId = null;
            $this->applyClienteFields(null);
            $this->clienteLookupOpen = true;
            $this->refreshClienteResults();

            return;
        }

        // Em modo avulso o campo é o nome digitado — não abrir lookup a cada tecla.
        if ($this->clienteAvulsoMode && $this->clienteId !== null) {
            $this->clienteLookupOpen = false;

            return;
        }

        $this->clienteLookupOpen = true;
        $this->refreshClienteResults();
    }

    public function openClienteLookup(): void
    {
        if ($this->orcamentoReadOnly()) {
            return;
        }

        // Modo avulso: não abrir lookup no foco — usuário preenche dados manuais.
        if ($this->clienteAvulsoMode && $this->clienteId !== null) {
            return;
        }

        $this->clienteLookupOpen = true;
        $this->refreshClienteResults();
    }

    public function refreshClienteResults(): void
    {
        $term = trim($this->clienteSearch);

        $query = Person::query()
            ->where('ativo', true)
            ->where('is_cliente', true);

        if ($term !== '') {
            $like = '%' . $term . '%';
            $digits = preg_replace('/\D/', '', $term) ?? '';

            $query->where(function ($sub) use ($like, $digits, $term): void {
                $sub->where('nome_razao', 'like', $like)
                    ->orWhere('apelido_fantasia', 'like', $like)
                    ->orWhere('cpf_cnpj', 'like', $like);

                if (strlen($digits) >= 2) {
                    $digitsLike = '%' . $digits . '%';
                    $sub->orWhereRaw(
                        "replace(replace(replace(replace(cpf_cnpj, '.', ''), '-', ''), '/', ''), ' ', '') like ?",
                        [$digitsLike]
                    );
                }

                if (ctype_digit($term)) {
                    $sub->orWhere('codigo', 'like', $like);
                }
            });
        }

        $this->clienteResults = $query
            ->orderBy('nome_razao')
            ->limit(50)
            ->get()
            ->map(fn (Person $person): array => [
                'id' => $person->id,
                'nome' => mb_strtoupper($person->nome_razao, 'UTF-8'),
                'fantasia' => mb_strtoupper((string) ($person->apelido_fantasia ?? ''), 'UTF-8'),
                'cpf_cnpj' => $person->cpf_cnpj ?? '',
            ])
            ->all();

        // Garante CONSUMIDOR FINAL nas sugestões quando a busca bate.
        $termUpper = mb_strtoupper($term, 'UTF-8');
        $cfHint = $term === ''
            || str_contains('CONSUMIDOR FINAL', $termUpper)
            || str_contains($termUpper, 'CONSUMIDOR')
            || in_array($termUpper, ['CF', '000001'], true);

        if ($cfHint) {
            $cf = Person::resolveConsumidorFinal();
            $already = collect($this->clienteResults)->contains(fn (array $row): bool => (int) $row['id'] === (int) $cf->id);

            if (! $already) {
                array_unshift($this->clienteResults, [
                    'id' => $cf->id,
                    'nome' => mb_strtoupper($cf->nome_razao, 'UTF-8'),
                    'fantasia' => '',
                    'cpf_cnpj' => $cf->cpf_cnpj ?? '',
                ]);
                $this->clienteResults = array_slice($this->clienteResults, 0, 50);
            }
        }

        $this->selectedClienteIndex = $this->clienteResults === [] ? null : 0;
    }

    public function selectClienteResult(int $index): void
    {
        if (! isset($this->clienteResults[$index])) {
            return;
        }

        $this->selectedClienteIndex = $index;
        $this->confirmClienteSelection();
    }

    public function confirmClienteSelection(): void
    {
        $index = $this->selectedClienteIndex;

        if ($index === null || ! isset($this->clienteResults[$index])) {
            $this->clienteLookupOpen = false;

            return;
        }

        $row = $this->clienteResults[$index];
        $person = Person::query()->find($row['id']);

        if (! $person) {
            return;
        }

        $this->applyRegisteredOrAvulsoCliente($person);
    }

    /**
     * Enter no nome do cliente:
     * - lista aberta → confirma a linha destacada (inclusive a primeira);
     * - lista fechada (Esc) ou sem resultados → cadastro exato ou modo avulso;
     * - já em modo avulso → Enter avança campo a campo.
     */
    public function handleClienteEnter(?string $typed = null): void
    {
        if ($this->orcamentoReadOnly()) {
            return;
        }

        if (is_string($typed)) {
            $this->clienteSearch = mb_strtoupper(trim($typed), 'UTF-8');
        }

        if ($this->clienteAvulsoMode) {
            $this->clienteLookupOpen = false;
            $this->focusNextClienteAvulsoField('orc-cliente');

            return;
        }

        $nome = mb_strtoupper(trim($this->clienteSearch), 'UTF-8');

        if ($nome === '') {
            $this->clienteLookupOpen = false;

            return;
        }

        if (
            $this->clienteLookupOpen
            && $this->clienteResults !== []
            && $this->selectedClienteIndex !== null
            && isset($this->clienteResults[$this->selectedClienteIndex])
        ) {
            $this->confirmClienteSelection();

            return;
        }

        $exact = $this->findExactClienteMatch($nome);

        if ($exact) {
            $this->applyRegisteredOrAvulsoCliente($exact);

            return;
        }

        $this->enterClienteAvulsoMode($nome);
    }

    public function focusNextClienteAvulsoField(string $fromId): void
    {
        if (! $this->clienteAvulsoMode || $this->orcamentoReadOnly()) {
            return;
        }

        $order = [
            'orc-cliente',
            'orc-cpf',
            'orc-fone',
            'orc-whatsapp',
            'orc-endereco',
            'orc-numero-end',
            'orc-bairro',
            'orc-cep',
            'orc-cidade',
            'orc-uf',
        ];

        $index = array_search($fromId, $order, true);

        if ($index === false) {
            return;
        }

        // Evita remount e perda de foco no Enter.
        $this->skipRender();

        if ($index >= count($order) - 1) {
            $this->dispatch('orc-focus-barcode');
            $this->dispatch('erp-orcamento-focus-item-codigo');

            return;
        }

        $this->dispatch('orc-focus-field', id: $order[$index + 1]);
    }

    /**
     * Cliente cadastrado (não CF) ou CF → modo avulso.
     */
    protected function applyRegisteredOrAvulsoCliente(Person $person): void
    {
        $this->clienteId = $person->id;
        $this->clienteLookupOpen = false;
        $this->clienteResults = [];
        $this->selectedClienteIndex = null;
        $this->dispatch('erp-orcamento-masks-refresh');

        if (Person::isCodigoConsumidorFinal($person->codigo)) {
            $nome = mb_strtoupper(trim($this->clienteSearch), 'UTF-8');
            if ($nome === '' || in_array($nome, ['CF', '000001', 'CONSUMIDOR FINAL'], true)) {
                $nome = 'CONSUMIDOR FINAL';
            }
            $this->enterClienteAvulsoMode($nome);

            return;
        }

        $this->clienteSearch = mb_strtoupper($person->nome_razao, 'UTF-8');
        $this->applyClienteFields($person, enterAvulso: false);
        $this->fecharOrcCidadeSugestoes();
        $this->dispatch('erp-orcamento-focus-item-codigo');
    }

    /**
     * Nome avulso: vincula CONSUMIDOR FINAL, libera campos e foca o CPF.
     */
    protected function enterClienteAvulsoMode(string $nome): void
    {
        $cf = Person::resolveConsumidorFinal();
        $this->clienteId = $cf->id;
        $this->clienteSearch = mb_strtoupper(trim($nome), 'UTF-8');
        $this->clienteAvulsoMode = true;
        $this->clienteCpfCnpj = '';
        $this->clienteEndereco = '';
        $this->clienteNumero = '';
        $this->clienteBairro = '';
        $this->clienteCep = '';
        $this->clienteCidade = '';
        $this->clienteUf = 'SC';
        $this->clienteFone = '';
        $this->clienteWhatsapp = '';
        $this->syncClienteObservacoes($cf);
        $this->clienteLookupOpen = false;
        $this->clienteResults = [];
        $this->selectedClienteIndex = null;
        $this->fecharOrcCidadeSugestoes();
        $this->dispatch('erp-orcamento-masks-refresh');
        $this->dispatch('orc-focus-field', id: 'orc-cpf');
    }

    protected function findExactClienteMatch(string $nome): ?Person
    {
        $nome = mb_strtoupper(trim($nome), 'UTF-8');

        if ($nome === '') {
            return null;
        }

        $base = Person::query()
            ->where('ativo', true)
            ->where('is_cliente', true);

        $byNome = (clone $base)
            ->whereRaw('UPPER(TRIM(nome_razao)) = ?', [$nome])
            ->orderBy('id')
            ->first();

        if ($byNome) {
            return $byNome;
        }

        $byFantasia = (clone $base)
            ->whereRaw('UPPER(TRIM(apelido_fantasia)) = ?', [$nome])
            ->orderBy('id')
            ->first();

        if ($byFantasia) {
            return $byFantasia;
        }

        $digits = preg_replace('/\D/', '', $nome) ?? '';

        if (strlen($digits) >= 11) {
            return (clone $base)
                ->whereRaw(
                    "replace(replace(replace(replace(cpf_cnpj, '.', ''), '-', ''), '/', ''), ' ', '') = ?",
                    [$digits]
                )
                ->orderBy('id')
                ->first();
        }

        if (in_array($nome, ['CF', '000001'], true) || ctype_digit($nome)) {
            $byCodigo = (clone $base)
                ->where('codigo', $nome)
                ->orderBy('id')
                ->first();

            if ($byCodigo) {
                return $byCodigo;
            }
        }

        return null;
    }

    protected function applyClienteFields(?Person $person, bool $enterAvulso = false): void
    {
        if (! $person) {
            $this->clienteAvulsoMode = false;
            $this->clienteCpfCnpj = '';
            $this->clienteEndereco = '';
            $this->clienteNumero = '';
            $this->clienteBairro = '';
            $this->clienteCep = '';
            $this->clienteCidade = '';
            $this->clienteUf = 'SC';
            $this->clienteFone = '';
            $this->clienteWhatsapp = '';
            $this->syncClienteObservacoes(null);

            return;
        }

        $isCf = Person::isCodigoConsumidorFinal($person->codigo);

        if ($isCf && $enterAvulso) {
            $this->clienteAvulsoMode = true;
            $this->clienteCpfCnpj = '';
            $this->clienteEndereco = '';
            $this->clienteNumero = '';
            $this->clienteBairro = '';
            $this->clienteCep = '';
            $this->clienteCidade = '';
            $this->clienteUf = 'SC';
            $this->clienteFone = '';
            $this->clienteWhatsapp = '';
            $this->syncClienteObservacoes($person);

            return;
        }

        $this->clienteAvulsoMode = false;
        $this->clienteCpfCnpj = $person->cpf_cnpj ?? '';
        $this->clienteEndereco = mb_strtoupper((string) ($person->endereco ?? ''), 'UTF-8');
        $this->clienteNumero = (string) ($person->numero ?? '');
        $this->clienteBairro = mb_strtoupper((string) ($person->bairro ?? ''), 'UTF-8');
        $this->clienteCep = $person->cep ?? '';
        $this->clienteCidade = mb_strtoupper((string) ($person->cidade_nome ?? ''), 'UTF-8');
        $this->clienteUf = mb_strtoupper((string) ($person->uf ?? 'SC'), 'UTF-8');
        $this->clienteFone = (string) ($person->fone1 ?? $person->fone2 ?? '');
        $this->clienteWhatsapp = (string) ($person->fone1 ?? $person->celular1 ?? '');

        if ($person->vendedor_loja_id) {
            $this->vendedorId = $person->vendedor_loja_id;
        }

        $this->syncClienteObservacoes($person);
    }

    protected function syncClienteObservacoes(?Person $person): void
    {
        $this->observacaoClienteModalOpen = false;

        if (! $person || Person::isCodigoConsumidorFinal($person->codigo !== null ? (string) $person->codigo : null)) {
            $this->clienteCodigo = $person?->codigo !== null ? (string) $person->codigo : '';
            $this->clienteObservacoes = '';

            return;
        }

        $this->clienteCodigo = (string) $person->codigo;
        $this->clienteObservacoes = trim((string) ($person->observacoes ?? ''));
    }

    public function orcamentoMostraEquipamento(): bool
    {
        return EmpresaModulos::empresaPrestadorServicos(ErpContext::currentEmpresa());
    }

    public function abrirEquipamentoOrcamento(): void
    {
        if (! $this->orcamentoMostraEquipamento()) {
            return;
        }

        $this->carregarExtrasVeiculoLocal();
        $this->equipamentoModalOpen = true;
        $this->dispatch('erp-orc-focus-equip');
    }

    public function fecharEquipamentoOrcamento(bool $forcar = false): void
    {
        if (! $forcar && $this->equipamentoLookupOpen) {
            $this->closeEquipamentoLookup();

            return;
        }

        $this->closeEquipamentoLookup();
        $this->equipamentoModalOpen = false;
    }

    /**
     * @return array<string, mixed>
     */
    protected function atributosEquipamentoOrcamento(): array
    {
        $veiculo = $this->salvarEquipamentoDaOs((int) (ErpContext::currentEmpresaId() ?? 0));
        $this->osVeiculoId = $veiculo?->getKey() !== null ? (int) $veiculo->getKey() : null;

        return [
            'os_veiculo_id' => $this->osVeiculoId,
            'numero_serie' => trim($this->numeroSerie) ?: null,
            'descricao' => mb_strtoupper(trim($this->descricao), 'UTF-8') ?: null,
            'descricao2' => mb_strtoupper(trim($this->descricao2), 'UTF-8') ?: null,
            'modelo' => mb_strtoupper(trim($this->modelo), 'UTF-8') ?: null,
            'ano' => trim($this->ano) ?: null,
            'placa' => mb_strtoupper(trim($this->placa), 'UTF-8') ?: null,
            'km' => trim($this->km) !== '' ? trim($this->km) : null,
            'cor_veiculo' => mb_strtoupper(trim($this->corVeiculo), 'UTF-8') ?: null,
            'chassi_veiculo' => mb_strtoupper(trim($this->chassiVeiculo), 'UTF-8') ?: null,
        ];
    }

    public function abrirObservacaoOrcamento(): void
    {
        if (! $this->orcamentoReadOnly()) {
            $this->observacoes = $this->observacaoOrcamentoCaixaAlta($this->observacoes);
        }

        $this->observacaoOrcamentoModalOpen = true;
        $this->dispatch('erp-orc-focus-obs');
    }

    public function fecharObservacaoOrcamento(?string $texto = null): void
    {
        if (! $this->orcamentoReadOnly()) {
            $this->observacoes = $this->observacaoOrcamentoCaixaAlta($texto ?? $this->observacoes);
        }

        $this->observacaoOrcamentoModalOpen = false;
    }

    private function observacaoOrcamentoCaixaAlta(?string $texto): string
    {
        return trim(mb_strtoupper((string) $texto, 'UTF-8'));
    }

    public function abrirObservacaoCliente(): void
    {
        if (trim($this->clienteObservacoes) === '' || Person::isCodigoConsumidorFinal($this->clienteCodigo !== '' ? $this->clienteCodigo : null)) {
            $this->observacaoClienteModalOpen = false;

            return;
        }

        $this->observacaoClienteModalOpen = true;
    }

    public function fecharObservacaoCliente(): void
    {
        $this->observacaoClienteModalOpen = false;
    }

    public function clienteCamposEditaveis(): bool
    {
        return $this->clienteAvulsoMode && ! $this->orcamentoReadOnly();
    }

    /**
     * @return array{cliente_nome: ?string, cliente_cpf_cnpj: ?string, cliente_endereco: ?string, cliente_numero: ?string, cliente_bairro: ?string, cliente_cep: ?string, cliente_cidade: ?string, cliente_uf: ?string, cliente_fone: ?string, cliente_whatsapp: ?string}
     */
    protected function clienteSnapshotAttributes(): array
    {
        if (! $this->clienteAvulsoMode) {
            return [
                'cliente_nome' => null,
                'cliente_cpf_cnpj' => null,
                'cliente_endereco' => null,
                'cliente_numero' => null,
                'cliente_bairro' => null,
                'cliente_cep' => null,
                'cliente_cidade' => null,
                'cliente_uf' => null,
                'cliente_fone' => null,
                'cliente_whatsapp' => null,
            ];
        }

        $nome = mb_strtoupper(trim($this->clienteSearch), 'UTF-8');

        return [
            'cliente_nome' => $nome !== '' ? $nome : null,
            'cliente_cpf_cnpj' => trim($this->clienteCpfCnpj) ?: null,
            'cliente_endereco' => mb_strtoupper(trim($this->clienteEndereco), 'UTF-8') ?: null,
            'cliente_numero' => trim($this->clienteNumero) ?: null,
            'cliente_bairro' => mb_strtoupper(trim($this->clienteBairro), 'UTF-8') ?: null,
            'cliente_cep' => trim($this->clienteCep) ?: null,
            'cliente_cidade' => mb_strtoupper(trim($this->clienteCidade), 'UTF-8') ?: null,
            'cliente_uf' => mb_strtoupper(trim($this->clienteUf), 'UTF-8') ?: null,
            'cliente_fone' => trim($this->clienteFone) ?: null,
            'cliente_whatsapp' => trim($this->clienteWhatsapp) ?: null,
        ];
    }

    public function closeClienteLookup(): void
    {
        $this->clienteLookupOpen = false;
    }

    public function updatedClienteCidade(?string $value): void
    {
        if (! $this->clienteAvulsoMode || $this->orcamentoReadOnly()) {
            $this->fecharOrcCidadeSugestoes();

            return;
        }

        $upper = mb_strtoupper((string) $value, 'UTF-8');

        if ($this->clienteCidade !== $upper) {
            $this->clienteCidade = $upper;
        }

        $this->buscarMunicipiosOrcamento($upper);
    }

    public function updatedClienteUf(?string $value): void
    {
        if (! $this->clienteAvulsoMode || $this->orcamentoReadOnly()) {
            return;
        }

        $uf = mb_strtoupper(trim((string) $value), 'UTF-8');
        $this->clienteUf = $uf;

        if (mb_strlen(trim($this->clienteCidade)) >= 2) {
            $this->buscarMunicipiosOrcamento($this->clienteCidade);

            return;
        }

        $this->fecharOrcCidadeSugestoes();
    }

    public function buscarMunicipiosOrcamento(?string $termo = null): void
    {
        $termo = trim((string) ($termo ?? $this->clienteCidade));
        $uf = strtoupper(trim($this->clienteUf));

        if (mb_strlen($termo) < 2) {
            $this->fecharOrcCidadeSugestoes();

            return;
        }

        try {
            $this->orcCidadeSugestoes = app(MunicipioLookupService::class)->search(
                $termo,
                strlen($uf) === 2 ? $uf : null,
                25,
            );
        } catch (RuntimeException $exception) {
            $this->fecharOrcCidadeSugestoes();
            Notification::make()
                ->title('Consulta de cidades')
                ->body($exception->getMessage())
                ->warning()
                ->send();

            return;
        }

        $this->orcCidadeSugestoesOpen = $this->orcCidadeSugestoes !== [];
        $this->orcCidadeSugestaoIndex = $this->orcCidadeSugestoes !== [] ? 0 : -1;
    }

    public function handleCidadeEnter(): void
    {
        if (! $this->clienteAvulsoMode || $this->orcamentoReadOnly()) {
            return;
        }

        if ($this->orcCidadeSugestoesOpen && $this->orcCidadeSugestoes !== []) {
            $this->confirmarOrcCidadeSugestao();

            return;
        }

        $termo = trim($this->clienteCidade);

        if (mb_strlen($termo) >= 2) {
            $this->buscarMunicipiosOrcamento($termo);

            if ($this->orcCidadeSugestoes !== []) {
                $this->confirmarOrcCidadeSugestao();

                return;
            }
        }

        $this->focusNextClienteAvulsoField('orc-cidade');
    }

    public function confirmarOrcCidadeSugestao(): void
    {
        if ($this->orcCidadeSugestoes === []) {
            $this->focusNextClienteAvulsoField('orc-cidade');

            return;
        }

        $index = $this->orcCidadeSugestaoIndex;

        if ($index < 0 || ! isset($this->orcCidadeSugestoes[$index])) {
            $index = 0;
        }

        $sug = $this->orcCidadeSugestoes[$index];
        $this->selecionarOrcCidade(
            (string) $sug['codigo'],
            (string) $sug['nome'],
            (string) ($sug['uf'] ?? ''),
        );
    }

    public function selecionarOrcCidade(string $codigo, string $nome, ?string $uf = null): void
    {
        $this->clienteCidade = mb_strtoupper(trim($nome), 'UTF-8');

        $uf = strtoupper(trim((string) $uf));

        if (strlen($uf) === 2) {
            $this->clienteUf = $uf;
        }

        $this->fecharOrcCidadeSugestoes();
        $this->dispatch('orc-focus-field', id: 'orc-uf');
    }

    public function moverOrcCidadeSugestao(int $delta): void
    {
        if (! $this->orcCidadeSugestoesOpen || $this->orcCidadeSugestoes === []) {
            return;
        }

        $count = count($this->orcCidadeSugestoes);
        $current = $this->orcCidadeSugestaoIndex < 0 ? 0 : $this->orcCidadeSugestaoIndex;
        $this->orcCidadeSugestaoIndex = ($current + $delta + $count) % $count;
        $this->dispatch('orc-cidade-scroll-selected');
    }

    public function fecharOrcCidadeSugestoes(): void
    {
        $this->orcCidadeSugestoes = [];
        $this->orcCidadeSugestoesOpen = false;
        $this->orcCidadeSugestaoIndex = -1;
    }

    public function buscarCepOrcamento(bool $silentIncompleteCep = false): void
    {
        if (! $this->clienteAvulsoMode || $this->orcamentoReadOnly()) {
            return;
        }

        $cep = (string) $this->clienteCep;

        if (strlen(preg_replace('/\D/', '', $cep) ?? '') !== 8) {
            if (! $silentIncompleteCep) {
                Notification::make()
                    ->title('Informe um CEP completo.')
                    ->warning()
                    ->send();
            }

            return;
        }

        try {
            $fields = app(CepLookupService::class)->lookup($cep);
        } catch (RuntimeException $exception) {
            Notification::make()
                ->title('Consulta de CEP')
                ->body($exception->getMessage())
                ->warning()
                ->send();

            return;
        }

        $this->clienteCep = $fields['cep'];

        if (filled($fields['endereco'])) {
            $this->clienteEndereco = $fields['endereco'];
        }

        if (filled($fields['bairro'])) {
            $this->clienteBairro = $fields['bairro'];
        }

        $this->clienteCidade = $fields['cidade_nome'];
        $this->clienteUf = $fields['uf'] !== '' ? $fields['uf'] : $this->clienteUf;
        $this->fecharOrcCidadeSugestoes();
        $this->dispatch('erp-orcamento-masks-refresh');

        Notification::make()
            ->title('Endereço preenchido pelo CEP.')
            ->body('Confira cidade e número, se necessário.')
            ->success()
            ->send();
    }

    public function handleCepEnter(): void
    {
        if (! $this->clienteAvulsoMode || $this->orcamentoReadOnly()) {
            return;
        }

        $this->buscarCepOrcamento(silentIncompleteCep: true);
        // Render completo para mostrar endereço/cidade; depois foca a cidade.
        $this->dispatch('orc-focus-field', id: 'orc-cidade');
    }

    public function applyDescontoFromPercentual(?string $valor = null): void
    {
        if ($this->orcamentoReadOnly()) {
            return;
        }

        if (is_string($valor)) {
            $this->percentualDescontoDisplay = $valor;
        }

        $this->descontoGeralBase = 'percentual';
        $this->recalcHeaderFromItens();
    }

    public function applyDescontoFromValor(?string $valor = null): void
    {
        if ($this->orcamentoReadOnly()) {
            return;
        }

        if (is_string($valor)) {
            $this->descontoValorDisplay = $valor;
        }

        $this->descontoGeralBase = 'valor';
        $this->recalcHeaderFromItens();
    }

    protected function recalcHeaderFromItens(): void
    {
        $subtotal = 0.0;

        foreach ($this->itens as $row) {
            if ($this->linhaEhSeparador($row)) {
                continue;
            }

            $subtotal += ErpMoney::parseBr($row['total'] ?? 0);
        }

        $subtotal = round($subtotal, 2);

        if ($this->descontoGeralBase === 'percentual') {
            $percentual = max(0, min(100, ErpMoney::parseBr($this->percentualDescontoDisplay)));
            $desconto = $subtotal > 0 ? round($subtotal * $percentual / 100, 2) : 0.0;
        } else {
            $desconto = max(0, ErpMoney::parseBr($this->descontoValorDisplay));
            $percentual = 0.0;
        }

        $desconto = round(min(max(0, $desconto), $subtotal), 2);

        if ($this->descontoGeralBase !== 'percentual') {
            $percentual = $subtotal > 0 ? round(($desconto / $subtotal) * 100, 2) : 0.0;
        }

        $total = round(max(0, $subtotal - $desconto), 2);

        $this->syncTotaisDisplay($subtotal, $desconto, $total, $percentual);
    }

    public function selectItemRow(int $index): void
    {
        $this->selectedItemIndex = $index;

        if (! isset($this->itens[$index])) {
            return;
        }

        $row = $this->itens[$index];
        $this->produtoAtualNome = (string) ($row['descricao'] ?? '');
        $this->produtoAtualFoto = $row['foto'] ?? null;

        if ($this->produtoAtualFoto === null && filled($row['product_id'] ?? null)) {
            $product = Product::query()->find((int) $row['product_id']);
            $this->produtoAtualFoto = $product?->fotoUrl();
            if ($product && isset($this->itens[$index])) {
                $itens = $this->itens;
                $itens[$index]['foto'] = $this->produtoAtualFoto;
                $this->itens = $itens;
            }
        }
    }

    /**
     * Duplo clique na linha: carrega o item (em memória) na barra para editar e relançar.
     * Não remove a linha; confirmação atualiza o mesmo índice.
     */
    public function startEditItem(int $index): void
    {
        if ($this->orcamentoReadOnly() || ! isset($this->itens[$index])) {
            return;
        }

        $row = $this->itens[$index];

        if ($this->linhaEhSeparador($row)) {
            $this->carregarSeparadorParaEdicao($index);

            return;
        }

        $productId = (int) ($row['product_id'] ?? 0);

        if ($productId <= 0) {
            return;
        }

        $this->editingItemIndex = $index;
        $this->selectedItemIndex = $index;
        $this->itemPendingProductId = $productId;
        $this->itemPendingPrecoVariavel = (bool) ($row['preco_variavel'] ?? false);
        $this->itemCodigoInput = (string) ($row['product_codigo'] ?? '');
        $this->itemProdutoSearch = (string) ($row['descricao'] ?? '');
        $this->itemQuantidadeInput = (string) ($row['quantidade'] ?? '1,000');
        $this->itemUnidadeDisplay = mb_strtoupper((string) ($row['unidade'] ?? 'UN'), 'UTF-8');
        $this->itemPrecoInput = (string) ($row['preco_unitario'] ?? '0,00');
        $this->itemPrecoDisplay = (string) ($row['preco_unitario'] ?? '0,00');
        $this->itemPendingAcrescimo = (string) ($row['acrescimo'] ?? '0,00');
        $this->itemPendingDesconto = (string) ($row['desconto'] ?? '0,00');
        $this->itemTotalEntryDisplay = (string) ($row['total'] ?? '0,00');
        $this->produtoAtualNome = (string) ($row['descricao'] ?? '');
        $this->produtoAtualFoto = $row['foto'] ?? null;
        $this->produtoLookupOpen = false;
        $this->produtoResults = [];
        $this->selectedProdutoIndex = null;

        $this->dispatch('orc-focus-qtd');
        $this->dispatch('erp-orcamento-focus-item-quantidade');
    }

    public function cancelItemEdit(): void
    {
        if ($this->editingItemIndex === null && $this->itemPendingProductId === null) {
            return;
        }

        $this->editingItemIndex = null;
        $this->clearItemEntryRow();
        $this->dispatch('erp-orcamento-focus-item-codigo');
    }

    public function updateItemField(int $index, string $field, string $value): void
    {
        if ($this->orcamentoReadOnly() || ! isset($this->itens[$index])) {
            return;
        }

        if ($this->linhaEhSeparador($this->itens[$index])) {
            if ($field !== 'descricao') {
                return;
            }
        }

        if (! in_array($field, ['quantidade', 'preco_unitario', 'descricao'], true)) {
            return;
        }

        if ($field === 'preco_unitario' && ! ($this->itens[$index]['preco_variavel'] ?? false)) {
            return;
        }

        $itens = $this->itens;
        $itens[$index][$field] = $field === 'descricao'
            ? mb_strtoupper(trim($value), 'UTF-8')
            : $value;

        if ($field !== 'descricao') {
            $itens[$index] = $this->recalcItemRowData($itens[$index]);
        }

        $this->itens = $itens;
        $this->recalcHeaderFromItens();
    }

    public function blurItemFieldByKey(string $key, string $field, string $value): void
    {
        $index = $this->findItemIndexByKey($key);

        if ($index === null) {
            return;
        }

        $this->updateItemField($index, $field, $value);
    }

    protected function findItemIndexByKey(string $key): ?int
    {
        foreach ($this->itens as $index => $row) {
            if (($row['key'] ?? '') === $key) {
                return (int) $index;
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    protected function recalcItemRowData(array $row): array
    {
        if ($this->linhaEhSeparador($row)) {
            $row['quantidade'] = ErpMoney::formatBr(0, 3);
            $row['preco_unitario'] = ErpMoney::formatBr(0);
            $row['acrescimo'] = ErpMoney::formatBr(0);
            $row['desconto'] = ErpMoney::formatBr(0);
            $row['total'] = ErpMoney::formatBr(0);
            $row['product_id'] = null;
            $row['product_codigo'] = '';
            $row['unidade'] = '';

            return $row;
        }

        $qtd = ErpMoney::parseBr($row['quantidade'] ?? 0, 3);
        $preco = ErpMoney::parseBr($row['preco_unitario'] ?? 0);
        $acrescimo = ErpMoney::parseBr($row['acrescimo'] ?? 0);
        $desconto = ErpMoney::parseBr($row['desconto'] ?? 0);

        if ($qtd < 0) {
            $qtd = 0;
        }

        if ($preco < 0) {
            $preco = 0;
        }

        if ($acrescimo < 0) {
            $acrescimo = 0;
        }

        if ($desconto < 0) {
            $desconto = 0;
        }

        $bruto = round($qtd * $preco, 2);
        $total = round(max(0, $bruto + $acrescimo - $desconto), 2);

        $row['quantidade'] = ErpMoney::formatBr($qtd, 3);
        $row['preco_unitario'] = ErpMoney::formatBr($preco);
        $row['acrescimo'] = ErpMoney::formatBr($acrescimo);
        $row['desconto'] = ErpMoney::formatBr($desconto);
        $row['total'] = ErpMoney::formatBr($total);

        return $row;
    }

    protected function recalcItemRow(int $index): void
    {
        if (! isset($this->itens[$index])) {
            return;
        }

        $itens = $this->itens;
        $itens[$index] = $this->recalcItemRowData($itens[$index]);
        $this->itens = $itens;
    }

    /**
     * Numeração da coluna # na grade: só produtos (1..N). Separadores = null.
     *
     * @return array<int, int|null>
     */
    public function resolveItemDisplayNumbers(): array
    {
        return OrcamentoItemDisplayNumbers::fromRows($this->itens);
    }

    public function resolveItemDisplayNumber(int $index, ?int $total = null): ?int
    {
        return $this->resolveItemDisplayNumbers()[$index] ?? null;
    }

    /**
     * Sequência interna de persistência/ordem (inclui separadores).
     * Não é a numeração visual da coluna #.
     *
     * @param  array<int, array<string, mixed>>  $itens
     * @return array<int, array<string, mixed>>
     */
    protected function renumberItens(array $itens): array
    {
        $total = count($itens);

        foreach (array_keys($itens) as $index) {
            $itens[$index]['item'] = max(1, $total - $index);
        }

        return $itens;
    }

    protected function recalcAllItens(): void
    {
        $itens = array_values($this->itens);

        foreach (array_keys($itens) as $index) {
            $itens[$index] = $this->recalcItemRowData($itens[$index]);
        }

        $this->itens = $this->renumberItens($itens);
    }

    public function deleteSelectedItem(): void
    {
        if ($this->orcamentoReadOnly()) {
            return;
        }

        if ($this->selectedItemIndex === null || ! isset($this->itens[$this->selectedItemIndex])) {
            Notification::make()
                ->title('Selecione um item para excluir.')
                ->warning()
                ->send();

            return;
        }

        $this->requestDeleteItem($this->selectedItemIndex);
    }

    public function requestDeleteItem(int $index): void
    {
        if ($this->orcamentoReadOnly() || ! isset($this->itens[$index])) {
            return;
        }

        $this->selectedItemIndex = $index;
        $this->itemDeleteConfirmIndex = $index;
        $this->dispatch('erp-orcamento-item-delete-opened');
    }

    public function confirmDeleteItem(): void
    {
        if ($this->itemDeleteConfirmIndex === null || ! isset($this->itens[$this->itemDeleteConfirmIndex])) {
            $this->itemDeleteConfirmIndex = null;

            return;
        }

        $index = $this->itemDeleteConfirmIndex;
        $this->itemDeleteConfirmIndex = null;

        $wasEditingDeleted = $this->editingItemIndex === $index;
        if ($this->editingItemIndex !== null && $this->editingItemIndex > $index) {
            $this->editingItemIndex--;
        }
        if ($wasEditingDeleted) {
            $this->editingItemIndex = null;
        }

        $itens = $this->itens;
        array_splice($itens, $index, 1);
        $this->itens = array_values($itens);
        $this->selectedItemIndex = null;
        $this->recalcAllItens();
        $this->recalcHeaderFromItens();

        if ($wasEditingDeleted) {
            $this->clearItemEntryRow();
        }

        $this->dispatch('erp-orcamento-focus-item-codigo');
    }

    public function cancelDeleteItem(): void
    {
        $this->itemDeleteConfirmIndex = null;
    }

    public function submitBarcodeItem(): void
    {
        if ($this->orcamentoReadOnly()) {
            return;
        }

        $raw = trim($this->barcodeInput);

        if ($raw === '') {
            return;
        }

        $qtd = 1.0;
        $term = $raw;

        if (str_contains($raw, '*')) {
            [$qtdPart, $codePart] = explode('*', $raw, 2);
            $qtd = max(0.001, ErpMoney::parseBr($qtdPart, 3));
            $term = trim($codePart);
        }

        $term = mb_strtoupper($term, 'UTF-8');
        $product = $this->findProductByTerm($term);

        if (! $product) {
            Notification::make()
                ->title('Produto não encontrado.')
                ->body('Verifique o código ou código de barras informado.')
                ->warning()
                ->send();

            return;
        }

        $this->appendProductItem($product, $qtd);
        $this->barcodeInput = '';
        $this->clearItemEntryRow();
        $this->dispatch('erp-orcamento-focus-item-codigo');
    }

    public function confirmarCodigoProdutoBar(?string $typed = null): void
    {
        if ($this->orcamentoReadOnly()) {
            return;
        }

        if (is_string($typed)) {
            $this->itemProdutoSearch = mb_strtoupper(trim($typed), 'UTF-8');
        }

        $term = mb_strtoupper(trim($this->itemProdutoSearch), 'UTF-8');

        if ($term === '') {
            return;
        }

        $navegouNaLista = $this->produtoLookupOpen
            && $this->produtoResults !== []
            && ($this->selectedProdutoIndex ?? 0) > 0;

        if ($navegouNaLista) {
            $this->selectProdutoResult((int) $this->selectedProdutoIndex);

            return;
        }

        $product = $this->findProductByCodigo($term);

        if ($product) {
            $this->stageProductForEntry($product);

            return;
        }

        if ($this->produtoLookupOpen && $this->produtoResults !== []) {
            $this->selectProdutoResult($this->selectedProdutoIndex ?? 0);

            return;
        }

        $product = $this->findProductByTerm($term);

        if ($product) {
            $this->stageProductForEntry($product);

            return;
        }

        $this->submitItemProdutoSearch($term);
    }

    public function updatedItemProdutoSearch(): void
    {
        if ($this->orcamentoReadOnly()) {
            return;
        }

        $upper = mb_strtoupper($this->itemProdutoSearch, 'UTF-8');

        if ($this->itemProdutoSearch !== $upper) {
            $this->itemProdutoSearch = $upper;
        }

        $term = trim($this->itemProdutoSearch);

        if ($term === '') {
            $this->produtoLookupOpen = false;
            $this->produtoResults = [];
            $this->selectedProdutoIndex = null;

            // Liberar staging para nova busca; não apaga itens nem cancela edição de linha.
            if ($this->editingItemIndex === null && $this->itemPendingProductId !== null) {
                $this->releasePendingProductForSearch();
            }

            return;
        }

        // Após selecionar um produto, a descrição fica no campo e o pending trava o autocomplete.
        // Se o texto ainda é a descrição staged, não reabre lista. Se o usuário alterou, libera.
        if ($this->itemPendingProductId !== null) {
            $stagedLabel = trim($this->produtoAtualNome);

            if ($stagedLabel !== '' && $term === $stagedLabel) {
                $this->produtoLookupOpen = false;

                return;
            }

            if ($this->editingItemIndex === null) {
                $this->releasePendingProductForSearch();
            }
        }

        $this->produtoLookupOpen = true;
        $this->refreshProdutoResults();
    }

    /**
     * Limpa só o produto staged na barra para permitir nova pesquisa.
     * Mantém itemProdutoSearch (texto digitado) e a grade de itens.
     */
    protected function releasePendingProductForSearch(): void
    {
        $this->itemPendingProductId = null;
        $this->itemPendingPrecoVariavel = false;
        $this->itemCodigoInput = '';
        $this->itemQuantidadeInput = '1,000';
        $this->itemUnidadeDisplay = '';
        $this->itemPrecoDisplay = '';
        $this->itemPrecoInput = '0,00';
        $this->itemTotalEntryDisplay = '0,00';
        $this->itemPendingDesconto = '0,00';
        $this->itemPendingAcrescimo = '0,00';
        $this->produtoAtualFoto = null;
        $this->produtoAtualNome = '';
    }

    public function handleItemCodigoEnter(): void
    {
        $this->confirmarCodigoProdutoBar();
    }

    public function updatedItemQuantidadeInput(): void
    {
        $this->recalcEntryRowFromPending();
    }

    public function updatedItemPrecoInput(): void
    {
        $this->recalcEntryRowFromPending();
    }

    /**
     * Aplica mínimo 1,000 e formata ao sair do campo (blur) ou Enter.
     * Não roda a cada tecla — vazio temporário é permitido em updated/recalc.
     */
    public function normalizeItemQuantidadeInput(): void
    {
        if ($this->orcamentoReadOnly() || $this->itemPendingProductId === null) {
            return;
        }

        $qtd = trim($this->itemQuantidadeInput) === ''
            ? 0.0
            : ErpMoney::parseBr($this->itemQuantidadeInput, 3);

        if ($qtd <= 0) {
            $qtd = 1;
        }

        $this->itemQuantidadeInput = ErpMoney::formatBr($qtd, 3);
        $this->recalcEntryRowFromPending();
    }

    public function focoPrecoAposQtd(): void
    {
        if ($this->orcamentoReadOnly() || $this->itemPendingProductId === null) {
            return;
        }

        $this->normalizeItemQuantidadeInput();
        $this->dispatch('orc-focus-preco');
        $this->dispatch('erp-orcamento-focus-item-preco');
    }

    public function handleItemQuantidadeEnter(): void
    {
        $this->focoPrecoAposQtd();
    }

    public function confirmPendingItemEntry(): void
    {
        if ($this->orcamentoReadOnly() || $this->isConfirmingPendingItem) {
            return;
        }

        if ($this->itemPendingProductId === null) {
            return;
        }

        $this->normalizeItemQuantidadeInput();
        $qtd = ErpMoney::parseBr($this->itemQuantidadeInput, 3);
        $preco = ErpMoney::parseBr($this->itemPrecoInput);

        if ($preco <= 0) {
            Notification::make()
                ->title('Informe o preço do item.')
                ->warning()
                ->send();
            $this->dispatch('orc-focus-preco');
            $this->dispatch('erp-orcamento-focus-item-preco');

            return;
        }

        $acrescimo = ErpMoney::parseBr($this->itemPendingAcrescimo);
        $desconto = ErpMoney::parseBr($this->itemPendingDesconto);

        $this->isConfirmingPendingItem = true;

        try {
            if ($this->editingItemIndex !== null) {
                $this->applyEditedItemFromBar($qtd, $preco, $acrescimo, $desconto);
                $this->clearItemEntryRow();
                $this->dispatch('orc-focus-barcode');
                $this->dispatch('erp-orcamento-focus-item-codigo');

                return;
            }

            $product = Product::query()->find($this->itemPendingProductId);

            if (! $product) {
                $this->clearItemEntryRow();

                return;
            }

            $this->itemPendingProductId = null;
            $this->itemPendingPrecoVariavel = false;
            $this->appendProductItem($product, $qtd, $preco, $acrescimo, $desconto);
            $this->clearItemEntryRow();
            $this->dispatch('orc-focus-barcode');
            $this->dispatch('erp-orcamento-focus-item-codigo');
        } finally {
            $this->isConfirmingPendingItem = false;
        }
    }

    /**
     * Atualiza a linha em edição com os dados da barra (sem nova consulta).
     */
    protected function applyEditedItemFromBar(
        float $qtd,
        float $preco,
        float $acrescimo,
        float $desconto,
    ): void {
        $index = $this->editingItemIndex;

        if ($index === null || ! isset($this->itens[$index])) {
            $this->editingItemIndex = null;

            return;
        }

        $itens = $this->itens;
        $row = $itens[$index];

        $row['product_id'] = $this->itemPendingProductId;
        $row['product_codigo'] = $this->itemCodigoInput !== ''
            ? $this->itemCodigoInput
            : (string) ($row['product_codigo'] ?? '');
        $row['descricao'] = $this->produtoAtualNome !== ''
            ? $this->produtoAtualNome
            : mb_strtoupper(trim($this->itemProdutoSearch), 'UTF-8');
        $row['quantidade'] = ErpMoney::formatBr($qtd, 3);
        $row['unidade'] = $this->itemUnidadeDisplay !== ''
            ? $this->itemUnidadeDisplay
            : (string) ($row['unidade'] ?? 'UN');
        $row['preco_unitario'] = ErpMoney::formatBr($preco);
        $row['acrescimo'] = ErpMoney::formatBr($acrescimo);
        $row['desconto'] = ErpMoney::formatBr($desconto);
        $row['preco_variavel'] = $this->itemPendingPrecoVariavel;
        if ($this->produtoAtualFoto !== null) {
            $row['foto'] = $this->produtoAtualFoto;
        }

        $itens[$index] = $this->recalcItemRowData($row);
        $this->itens = $itens;
        $this->selectedItemIndex = $index;
        $this->produtoAtualNome = (string) ($itens[$index]['descricao'] ?? '');
        $this->produtoAtualFoto = $itens[$index]['foto'] ?? null;
        $this->editingItemIndex = null;
        $this->recalcHeaderFromItens();
    }

    protected function stageProductForEntry(Product $product): void
    {
        $this->itemPendingProductId = $product->id;
        $this->itemPendingPrecoVariavel = (bool) $product->preco_variavel;
        $this->itemCodigoInput = (string) $product->codigo;
        $this->itemProdutoSearch = mb_strtoupper($product->descricao, 'UTF-8');

        if ($this->editingItemIndex === null) {
            $this->itemQuantidadeInput = ErpMoney::formatBr(1, 3);
            $this->itemPendingDesconto = '0,00';
            $this->itemPendingAcrescimo = '0,00';
            $this->itemPrecoInput = '0,00';
        }

        $this->produtoAtualNome = mb_strtoupper($product->descricao, 'UTF-8');
        $this->produtoAtualFoto = $product->fotoUrl();
        $this->recalcEntryRowFromPending();
        $this->produtoLookupOpen = false;
        $this->produtoResults = [];
        $this->selectedProdutoIndex = null;
        $this->dispatch('orc-focus-qtd');
        $this->dispatch('erp-orcamento-focus-item-quantidade');
    }

    protected function recalcEntryRowFromPending(): void
    {
        if ($this->itemPendingProductId === null) {
            return;
        }

        // Vazio durante a digitação: não forçar 1,000 nem reformatar.
        if (trim($this->itemQuantidadeInput) === '') {
            return;
        }

        $qtd = ErpMoney::parseBr($this->itemQuantidadeInput, 3);

        // Edição de linha: recalcula só com dados da barra (sem query).
        if ($this->editingItemIndex !== null) {
            $preco = ErpMoney::parseBr($this->itemPrecoInput);
            $acr = ErpMoney::parseBr($this->itemPendingAcrescimo);
            $desc = ErpMoney::parseBr($this->itemPendingDesconto);
            $total = round(max(0, (max(0.0, $qtd) * $preco) + $acr - $desc), 2);
            $this->itemPrecoDisplay = ErpMoney::formatBr($preco);
            $this->itemTotalEntryDisplay = ErpMoney::formatBr($total);

            return;
        }

        $product = Product::query()->find($this->itemPendingProductId);

        if (! $product) {
            $this->clearItemEntryRow();

            return;
        }

        $precoService = app(OrcamentoPrecoService::class);
        $precoSugerido = $precoService->resolvePreco($product, max(0.0, $qtd));

        if (ErpMoney::parseBr($this->itemPrecoInput) <= 0) {
            $this->itemPrecoInput = ErpMoney::formatBr($precoSugerido);
        }

        $preco = ErpMoney::parseBr($this->itemPrecoInput);
        $acr = ErpMoney::parseBr($this->itemPendingAcrescimo);
        $desc = ErpMoney::parseBr($this->itemPendingDesconto);
        $total = round(max(0, (max(0.0, $qtd) * $preco) + $acr - $desc), 2);

        $this->itemUnidadeDisplay = mb_strtoupper((string) ($product->unidade ?: 'UN'), 'UTF-8');
        $this->itemPrecoDisplay = ErpMoney::formatBr($preco);
        $this->itemTotalEntryDisplay = ErpMoney::formatBr($total);
    }

    protected function clearItemEntryRow(): void
    {
        $this->editingItemIndex = null;
        $this->itemPendingProductId = null;
        $this->itemPendingPrecoVariavel = false;
        $this->itemCodigoInput = '';
        $this->itemProdutoSearch = '';
        $this->itemQuantidadeInput = '1,000';
        $this->itemUnidadeDisplay = '';
        $this->itemPrecoDisplay = '';
        $this->itemPrecoInput = '0,00';
        $this->itemTotalEntryDisplay = '0,00';
        $this->itemPendingDesconto = '0,00';
        $this->itemPendingAcrescimo = '0,00';
        $this->produtoLookupOpen = false;
        $this->produtoResults = [];
        $this->selectedProdutoIndex = null;

        if ($this->selectedItemIndex !== null && isset($this->itens[$this->selectedItemIndex])) {
            $this->selectItemRow($this->selectedItemIndex);
        } else {
            $this->produtoAtualFoto = null;
            $this->produtoAtualNome = '';
        }
    }

    public function searchItemProduto(string $value): void
    {
        if ($this->orcamentoReadOnly()) {
            return;
        }

        $this->itemProdutoSearch = mb_strtoupper($value, 'UTF-8');
        $this->produtoLookupOpen = true;
        $this->refreshProdutoResults();
    }

    public function openProdutoLookup(): void
    {
        if ($this->orcamentoReadOnly()) {
            return;
        }

        $this->produtoLookupOpen = true;

        if (filled(trim($this->itemProdutoSearch))) {
            $this->refreshProdutoResults();
        }
    }

    public function refreshProdutoResults(): void
    {
        $term = trim($this->itemProdutoSearch);

        if ($term === '') {
            $this->produtoResults = [];
            $this->selectedProdutoIndex = null;

            return;
        }

        $like = '%' . $term . '%';
        $prefix = $term . '%';
        $empresaId = (int) (ErpContext::currentEmpresa()?->id ?? session('erp_empresa_id') ?? 0);
        $saldoService = app(ProductEstoqueSaldoService::class);
        $estoqueEmpresaId = $empresaId > 0 && $saldoService->suportaEstoquePorEmpresa($empresaId)
            ? $saldoService->estoqueIdParaEmpresa($empresaId)
            : null;
        $reservas = app(EstoqueReservaService::class)->totaisReservadosAtivos($estoqueEmpresaId);
        $precoService = app(OrcamentoPrecoService::class);

        $query = Product::query()
            ->select([
                'id',
                'codigo',
                'descricao',
                'estoque',
                'preco_venda',
                'preco_atacado',
                'qtd_atacado',
                'promo_preco_venda',
                'promo_data_inicio',
                'promo_data_fim',
                'usa_tab_preco',
            ])
            ->where('ativo', true)
            ->where(function ($query) use ($like, $term): void {
                $query->where('codigo', 'like', $like)
                    ->orWhere('descricao', 'like', $like)
                    ->orWhere('referencia', 'like', $like)
                    ->orWhere('codigo_barras', 'like', $like)
                    ->orWhere('codigo_barras_caixa', 'like', $like);

                if (ctype_digit($term)) {
                    $query->orWhere('codigo', $term)
                        ->orWhereRaw('CAST(codigo AS CHAR) = ?', [$term]);
                }
            })
            ->orderByRaw(
                'CASE WHEN codigo = ? OR CAST(codigo AS CHAR) = ? THEN 0 WHEN CAST(codigo AS CHAR) LIKE ? THEN 1 WHEN codigo_barras = ? OR codigo_barras_caixa = ? THEN 2 WHEN descricao LIKE ? THEN 3 ELSE 4 END',
                [$term, $term, $prefix, $term, $term, $prefix]
            )
            ->orderBy('descricao')
            ->limit(50);

        if ($empresaId > 0) {
            $saldoService->applyEstoqueEmpresaSelect($query, $empresaId);
        }

        $produtos = $query->get();

        if ($produtos->isNotEmpty()) {
            if ($empresaId > 0) {
                $produtos->load([
                    'empresaPrecos' => fn ($relation) => $relation->where('empresa_id', $empresaId),
                ]);
            }

            $this->hydrateOrcamentoProdutoLookupPromocoes($produtos, $empresaId);
            app(ProductTabelaPrecoService::class)->carregarItens($produtos);
        }

        $promoIndicador = app(ProdutoPromocaoIndicador::class);
        $this->produtoResults = $produtos
            ->map(function (Product $product) use ($reservas, $precoService, $promoIndicador): array {
                $atual = array_key_exists('estoque_empresa_atual', $product->getAttributes())
                    ? (float) $product->getAttribute('estoque_empresa_atual')
                    : (float) ($product->estoque ?? 0);
                $reservado = (float) ($reservas[$product->id] ?? $reservas[(string) $product->id] ?? 0);
                $disponivel = $atual - $reservado;
                $preco = $precoService->resolvePreco($product, 1.0);

                return [
                    'id' => (int) $product->id,
                    'codigo' => mb_strtoupper((string) $product->codigo, 'UTF-8'),
                    'descricao' => mb_strtoupper((string) $product->descricao, 'UTF-8'),
                    'atual' => ErpMoney::formatBr($atual, 3),
                    'reservado' => ErpMoney::formatBr($reservado, 3),
                    'disponivel' => ErpMoney::formatBr($disponivel, 3),
                    'preco' => ErpMoney::formatBr($preco, 2),
                    'em_promocao' => $promoIndicador->paraPrecoExibido($product, $preco),
                ];
            })
            ->all();

        $this->selectedProdutoIndex = $this->produtoResults === [] ? null : 0;
    }

    /**
     * Carrega promoções ativas da empresa em lote (evita N+1 na pesquisa).
     *
     * @param  \Illuminate\Support\Collection<int, Product>  $produtos
     */
    protected function hydrateOrcamentoProdutoLookupPromocoes($produtos, int $empresaId): void
    {
        if ($produtos->isEmpty()) {
            return;
        }

        $mins = collect();

        if ($empresaId > 0) {
            $hoje = Carbon::today()->toDateString();
            $mins = PromocaoItem::query()
                ->selectRaw('product_id, MIN(preco_promocao) as preco_promocao')
                ->whereIn('product_id', $produtos->modelKeys())
                ->whereHas('promocao', function ($query) use ($empresaId, $hoje): void {
                    $query->where('empresa_id', $empresaId)
                        ->where('ativa', true)
                        ->whereDate('data_inicio', '<=', $hoje)
                        ->whereDate('data_fim', '>=', $hoje);
                })
                ->groupBy('product_id')
                ->pluck('preco_promocao', 'product_id');
        }

        foreach ($produtos as $product) {
            $min = $mins->get($product->id) ?? $mins->get((string) $product->id);
            $product->setRelation('precoPromocaoLote', $min === null ? null : (float) $min);
        }
    }

    public function selectProdutoResult(int $index): void
    {
        if (! isset($this->produtoResults[$index])) {
            return;
        }

        $this->selectedProdutoIndex = $index;
        $this->confirmProdutoSelection();
    }

    public function confirmProdutoSelection(): void
    {
        $index = $this->selectedProdutoIndex;

        if ($index === null || ! isset($this->produtoResults[$index])) {
            return;
        }

        $row = $this->produtoResults[$index];
        $product = Product::query()->find($row['id']);

        if (! $product) {
            return;
        }

        $this->stageProductForEntry($product);
    }

    public function submitItemProdutoSearch(?string $term = null): void
    {
        if ($this->orcamentoReadOnly()) {
            return;
        }

        if ($term !== null) {
            $this->itemProdutoSearch = mb_strtoupper($term, 'UTF-8');
        }

        $term = trim($this->itemProdutoSearch);

        if ($term === '') {
            return;
        }

        $this->refreshProdutoResults();

        if ($this->produtoResults === []) {
            Notification::make()
                ->title('Produto não encontrado.')
                ->body('Verifique o código ou a descrição informada.')
                ->warning()
                ->send();
            $this->dispatch('erp-orcamento-focus-item-descricao');

            return;
        }

        if (count($this->produtoResults) === 1) {
            $this->selectProdutoResult(0);

            return;
        }

        if ($this->selectedProdutoIndex !== null && isset($this->produtoResults[$this->selectedProdutoIndex])) {
            $this->confirmProdutoSelection();

            return;
        }

        $this->produtoLookupOpen = true;
        $this->selectedProdutoIndex = 0;
        $this->dispatch('erp-orcamento-focus-item-descricao');
    }

    public function closeProdutoLookup(): void
    {
        $this->produtoLookupOpen = false;
    }

    public function abrirModalDescontoItem(): void
    {
        if ($this->orcamentoReadOnly()) {
            return;
        }

        if ($this->itemPendingProductId !== null && ErpMoney::parseBr($this->itemPrecoInput) > 0) {
            $this->itemAjusteAlvo = 'form';
        } elseif ($this->selectedItemIndex !== null && isset($this->itens[$this->selectedItemIndex])) {
            $this->itemAjusteAlvo = 'grid';
        } else {
            Notification::make()
                ->title('Informe o produto (ou selecione um item) para desconto/acréscimo.')
                ->warning()
                ->send();

            return;
        }

        $seed = $this->seedItemAjusteModal();
        $this->itemAjusteTipo = $seed['tipo'];
        $this->itemAjusteModo = 'percentual';
        $this->itemAjusteValor = $seed['pct'];
        $this->descontoModalOpen = true;
    }

    public function fecharModalDescontoItem(): void
    {
        $this->descontoModalOpen = false;
        $this->itemAjusteAlvo = null;
    }

    /**
     * @return array{descricao: string, baseRaw: float, qtdRaw: float, tipo: string, pct: string, reais: string, modoReais: string}
     */
    public function getItemAjusteModalProperty(): array
    {
        $ctx = $this->contextoItemAjuste();
        $seed = $this->seedItemAjusteModal();

        return [
            'descricao' => $ctx['descricao'] ?? '',
            'baseRaw' => (float) ($ctx['preco'] ?? 0),
            'qtdRaw' => (float) ($ctx['quantidade'] ?? 0),
            'tipo' => $seed['tipo'],
            'pct' => $seed['pct'],
            'reais' => $seed['reais'],
            'modoReais' => EmpresaParametros::descontoReaisItemModo(),
        ];
    }

    /**
     * @return array{tipo: string, pct: string, reais: string}
     */
    protected function seedItemAjusteModal(): array
    {
        $ctx = $this->contextoItemAjuste();
        $preco = (float) ($ctx['preco'] ?? 0);
        $qtd = (float) ($ctx['quantidade'] ?? 0);
        $bruto = max(0.0, round($preco * $qtd, 2));
        $ajuste = 0.0;
        $tipo = 'desconto';

        if ($this->itemAjusteAlvo === 'form') {
            $desc = ErpMoney::parseBr($this->itemPendingDesconto);
            $acr = ErpMoney::parseBr($this->itemPendingAcrescimo);
            if ($acr > 0.0001) {
                $tipo = 'acrescimo';
                $ajuste = $acr;
            } elseif ($desc > 0.0001) {
                $ajuste = $desc;
            }
        } elseif ($this->itemAjusteAlvo === 'grid' && $this->selectedItemIndex !== null && isset($this->itens[$this->selectedItemIndex])) {
            $item = $this->itens[$this->selectedItemIndex];
            $desc = ErpMoney::parseBr($item['desconto'] ?? 0);
            $acr = ErpMoney::parseBr($item['acrescimo'] ?? 0);
            if ($acr > 0.0001) {
                $tipo = 'acrescimo';
                $ajuste = $acr;
            } elseif ($desc > 0.0001) {
                $ajuste = $desc;
            }
        }

        $pct = $bruto > 0 && $ajuste > 0 ? round(($ajuste / $bruto) * 100, 2) : 0.0;

        return [
            'tipo' => $tipo,
            'pct' => ErpMoney::formatBr($pct),
            'reais' => ErpMoney::formatBr($ajuste),
        ];
    }

    public function confirmarItemAjuste(
        ?string $valorInformado = null,
        ?string $modoEntrada = null,
        ?string $tipoInformado = null,
    ): void {
        if ($tipoInformado !== null && $tipoInformado !== '') {
            $this->itemAjusteTipo = $tipoInformado === 'acrescimo' ? 'acrescimo' : 'desconto';
        }
        if ($modoEntrada !== null && $modoEntrada !== '') {
            $this->itemAjusteModo = $modoEntrada === 'valor' ? 'valor' : 'percentual';
        }
        if ($valorInformado !== null && trim($valorInformado) !== '') {
            $this->itemAjusteValor = ErpMoney::formatBr(ErpMoney::parseBr($valorInformado));
        }

        $ctx = $this->contextoItemAjuste();

        if ($ctx === null) {
            $this->fecharModalDescontoItem();

            return;
        }

        $calc = $this->calcularItemAjuste($ctx['preco'], $ctx['quantidade']);
        $ajusteLinha = round((float) $calc['ajusteLinha'], 2);

        if ($this->itemAjusteTipo === 'desconto' && $calc['novoPreco'] < 0) {
            Notification::make()->title('Desconto inválido.')->warning()->send();

            return;
        }

        $tipo = $this->itemAjusteTipo;
        $alvo = $this->itemAjusteAlvo;
        $this->descontoModalOpen = false;

        if ($alvo === 'form') {
            if ($tipo === 'desconto') {
                $this->itemPendingDesconto = ErpMoney::formatBr($ajusteLinha);
                $this->itemPendingAcrescimo = '0,00';
            } else {
                $this->itemPendingAcrescimo = ErpMoney::formatBr($ajusteLinha);
                $this->itemPendingDesconto = '0,00';
            }

            $this->recalcEntryRowFromPending();

            $pendingAntes = $this->itemPendingProductId;
            $this->itemAjusteAlvo = null;
            $this->confirmPendingItemEntry();

            if ($pendingAntes !== null && $this->itemPendingProductId === null) {
                Notification::make()
                    ->title($tipo === 'acrescimo' ? 'Acréscimo aplicado.' : 'Desconto aplicado.')
                    ->success()
                    ->send();
            }

            return;
        } else {
            $index = (int) $this->selectedItemIndex;
            $itens = $this->itens;
            $item = $itens[$index];

            if ($tipo === 'desconto') {
                $item['desconto'] = ErpMoney::formatBr($ajusteLinha);
                $item['acrescimo'] = ErpMoney::formatBr(0);
            } else {
                $item['acrescimo'] = ErpMoney::formatBr($ajusteLinha);
                $item['desconto'] = ErpMoney::formatBr(0);
            }

            $itens[$index] = $this->recalcItemRowData($item);
            $this->itens = $itens;
            $this->recalcHeaderFromItens();
        }

        $this->itemAjusteAlvo = null;
        Notification::make()
            ->title($tipo === 'acrescimo' ? 'Acréscimo aplicado.' : 'Desconto aplicado.')
            ->success()
            ->send();
    }

    /**
     * @return array{descricao: string, preco: float, quantidade: float}|null
     */
    protected function contextoItemAjuste(): ?array
    {
        if ($this->itemAjusteAlvo === 'form' && $this->itemPendingProductId !== null) {
            return [
                'descricao' => $this->produtoAtualNome !== '' ? $this->produtoAtualNome : trim($this->itemProdutoSearch),
                'preco' => ErpMoney::parseBr($this->itemPrecoInput),
                'quantidade' => max(0.0, ErpMoney::parseBr($this->itemQuantidadeInput, 3)),
            ];
        }

        if ($this->itemAjusteAlvo === 'grid' && $this->selectedItemIndex !== null && isset($this->itens[$this->selectedItemIndex])) {
            $item = $this->itens[$this->selectedItemIndex];

            return [
                'descricao' => (string) ($item['descricao'] ?? ''),
                'preco' => ErpMoney::parseBr($item['preco_unitario'] ?? 0),
                'quantidade' => ErpMoney::parseBr($item['quantidade'] ?? 0, 3),
            ];
        }

        return null;
    }

    /**
     * @return array{base: float, deltaUnit: float, ajusteLinha: float, novoPreco: float, total: float}
     */
    protected function calcularItemAjuste(float $base, float $quantidade): array
    {
        return DescontoReaisItemCalculator::calcular(
            $base,
            $quantidade,
            ErpMoney::parseBr($this->itemAjusteValor),
            $this->itemAjusteTipo,
            $this->itemAjusteModo,
        );
    }

    public function itensResumoQuantidadeDisplay(): string
    {
        $count = 0;

        foreach ($this->itens as $row) {
            if ($this->linhaEhSeparador($row)) {
                continue;
            }

            $count++;
        }

        return $count.' '.($count === 1 ? 'item' : 'itens');
    }

    public function itensResumoBrutoDisplay(): string
    {
        $total = 0.0;

        foreach ($this->itens as $row) {
            if ($this->linhaEhSeparador($row)) {
                continue;
            }

            $qtd = ErpMoney::parseBr($row['quantidade'] ?? 0, 3);
            $preco = ErpMoney::parseBr($row['preco_unitario'] ?? 0);
            $total += round($qtd * $preco, 2);
        }

        return ErpMoney::formatBr($total);
    }

    public function itensResumoAcrescimosDisplay(): string
    {
        $total = 0.0;

        foreach ($this->itens as $row) {
            if ($this->linhaEhSeparador($row)) {
                continue;
            }

            $total += ErpMoney::parseBr($row['acrescimo'] ?? 0);
        }

        return ErpMoney::formatBr($total);
    }

    public function itensResumoDescontosDisplay(): string
    {
        $total = ErpMoney::parseBr($this->descontoValorDisplay);

        foreach ($this->itens as $row) {
            if ($this->linhaEhSeparador($row)) {
                continue;
            }

            $qtd = ErpMoney::parseBr($row['quantidade'] ?? 0, 3);
            $preco = ErpMoney::parseBr($row['preco_unitario'] ?? 0);
            $bruto = round($qtd * $preco, 2);
            $acrescimo = ErpMoney::parseBr($row['acrescimo'] ?? 0);
            $liquido = ErpMoney::parseBr($row['total'] ?? 0);
            $total += max(0, round($bruto + $acrescimo - $liquido, 2));
        }

        return ErpMoney::formatBr($total);
    }

    public function itensResumoLiquidoDisplay(): string
    {
        $total = 0.0;

        foreach ($this->itens as $row) {
            if ($this->linhaEhSeparador($row)) {
                continue;
            }

            $total += ErpMoney::parseBr($row['total'] ?? 0);
        }

        $total -= ErpMoney::parseBr($this->descontoValorDisplay);

        return ErpMoney::formatBr(max(0, $total));
    }

    protected function appendProductItem(
        Product $product,
        float $qtd = 1.0,
        ?float $preco = null,
        float $acrescimo = 0.0,
        float $desconto = 0.0,
    ): void {
        $precoService = app(OrcamentoPrecoService::class);
        $preco ??= $precoService->resolvePreco($product, $qtd);
        $bruto = round($qtd * $preco, 2);
        $total = round(max(0, $bruto + $acrescimo - $desconto), 2);

        $itens = $this->itens;
        $newItem = [
            'id' => null,
            'key' => 'new-' . Str::uuid()->toString(),
            'item' => count($itens) + 1,
            'is_separador' => false,
            'product_id' => $product->id,
            'product_codigo' => $product->codigo,
            'descricao' => mb_strtoupper($product->descricao, 'UTF-8'),
            'quantidade' => ErpMoney::formatBr($qtd, 3),
            'unidade' => mb_strtoupper((string) ($product->unidade ?: 'UN'), 'UTF-8'),
            'preco_unitario' => ErpMoney::formatBr($preco),
            'acrescimo' => ErpMoney::formatBr($acrescimo),
            'desconto' => ErpMoney::formatBr($desconto),
            'total' => ErpMoney::formatBr($total),
            'preco_variavel' => (bool) $product->preco_variavel,
            'product_grade_id' => null,
            'grade_descricao' => '',
            'foto' => $product->fotoUrl(),
        ];
        array_unshift($itens, $newItem);
        $this->itens = $this->renumberItens($itens);

        $this->selectedItemIndex = 0;
        $this->produtoAtualNome = $newItem['descricao'];
        $this->produtoAtualFoto = $newItem['foto'];
        $this->recalcHeaderFromItens();
    }

    protected function findProductByCodigo(string $codigo): ?Product
    {
        $codigo = trim($codigo);

        if ($codigo === '') {
            return null;
        }

        $base = Product::query()->where('ativo', true);

        $byCodigo = (clone $base)
            ->where('codigo', $codigo)
            ->orderBy('id')
            ->first();

        if ($byCodigo) {
            return $byCodigo;
        }

        if (ctype_digit($codigo)) {
            $byCast = (clone $base)
                ->whereRaw('CAST(codigo AS CHAR) = ?', [$codigo])
                ->orderBy('id')
                ->first();

            if ($byCast) {
                return $byCast;
            }
        }

        return (clone $base)
            ->where(function ($query) use ($codigo): void {
                $query->where('codigo_barras', $codigo)
                    ->orWhere('codigo_barras_caixa', $codigo)
                    ->orWhere('referencia', $codigo);
            })
            ->orderByRaw(
                'CASE WHEN codigo_barras = ? THEN 0 WHEN codigo_barras_caixa = ? THEN 1 ELSE 2 END',
                [$codigo, $codigo]
            )
            ->orderBy('id')
            ->first();
    }

    protected function findProductByTerm(string $term): ?Product
    {
        return Product::query()
            ->where('ativo', true)
            ->where(function ($query) use ($term): void {
                $query->where('codigo', $term)
                    ->orWhere('codigo_barras', $term)
                    ->orWhere('codigo_barras_caixa', $term)
                    ->orWhere('referencia', $term)
                    ->orWhere('descricao', 'like', '%' . $term . '%');
            })
            ->first();
    }

    protected function validateBeforeSave(bool $finalizar): bool
    {
        if ($this->clienteId === null || blank(trim($this->clienteSearch))) {
            Notification::make()
                ->title($this->clienteAvulsoMode
                    ? 'Informe o nome do cliente no orçamento!'
                    : 'Informe o Cliente!')
                ->warning()
                ->send();

            return false;
        }

        if ($this->vendedorId === null) {
            Notification::make()->title('Informe o Vendedor!')->warning()->send();

            return false;
        }

        if ($finalizar && $this->itens === []) {
            Notification::make()->title('Informe os Itens do Orçamento!')->warning()->send();

            return false;
        }

        if ($finalizar) {
            $temProduto = false;

            foreach ($this->itens as $row) {
                if (! $this->linhaEhSeparador($row)) {
                    $temProduto = true;
                    break;
                }
            }

            if (! $temProduto) {
                Notification::make()->title('Informe os Itens do Orçamento!')->warning()->send();

                return false;
            }
        }

        foreach ($this->itens as $index => $row) {
            if (blank($row['descricao'] ?? null)) {
                $numero = $this->resolveItemDisplayNumber($index);

                Notification::make()
                    ->title($this->linhaEhSeparador($row)
                        ? 'Informe o título do separador'
                        : 'Informe a Descrição do Produto')
                    ->body($numero !== null ? 'Item '.$numero : 'Separador de grupo')
                    ->warning()
                    ->send();

                return false;
            }
        }

        return true;
    }

    public function gravarOrcamento(): void
    {
        if ($this->orcamentoPersistindo) {
            return;
        }

        if (! $this->validateBeforeSave(finalizar: false)) {
            return;
        }

        $this->orcamentoPersistindo = true;

        try {
            if (! $this->persistOrcamento(finalizar: false)) {
                return;
            }

            if ($this->isEditingOrcamento()) {
                $this->notifyOrcamentoGravado();
                $this->openPostSavePrompt();
            }
        } finally {
            $this->orcamentoPersistindo = false;
        }
    }

    public function finalizarOrcamento(): void
    {
        if ($this->orcamentoPersistindo) {
            return;
        }

        if (! $this->validateBeforeSave(finalizar: true)) {
            return;
        }

        $this->orcamentoPersistindo = true;

        try {
            if (! $this->persistOrcamento(finalizar: true)) {
                return;
            }

            Notification::make()
                ->title('Orçamento finalizado.')
                ->success()
                ->send();

            $this->liberarLockEdicaoErpViOrcamento();
            $this->redirectToErpFormReturnOr(
                OrcamentoResource::getUrl('index'),
                'Orçamentos',
            );
        } finally {
            $this->orcamentoPersistindo = false;
        }
    }

    protected function persistOrcamento(bool $finalizar): bool
    {
        if ($this->isEditingOrcamento() && $this->record instanceof Orcamento) {
            $viLocks = app(VendasInternasEdicaoLockService::class);
            $viLocks->assertOrcamentoLivre($this->record);
            $user = Auth::user();
            if ($user instanceof \App\Models\User) {
                $viLocks->tocarErpPorOrcamentoId((int) $this->record->id, $user);
            }
        }

        $subtotal = ErpMoney::parseBr($this->subtotalDisplay);
        $desconto = ErpMoney::parseBr($this->descontoValorDisplay);
        $percentual = ErpMoney::parseBr($this->percentualDescontoDisplay);
        $total = ErpMoney::parseBr($this->totalDisplay);
        $createdId = null;
        $lock = Cache::lock($this->orcamentoPersistLockKey(), 20);

        if (! $lock->get()) {
            Notification::make()
                ->title('O orçamento já está sendo gravado.')
                ->warning()
                ->send();

            return false;
        }

        try {
            if (! $this->isEditingOrcamento()) {
                $duplicado = $this->orcamentoDuplicadoRecente($total);

                if ($duplicado !== null) {
                    if ($finalizar && $duplicado->status === Orcamento::STATUS_ABERTO) {
                        $duplicado->update(['status' => Orcamento::STATUS_FECHADO]);
                    }

                    $createdId = $duplicado->getKey();
                }
            }

            if ($createdId === null) {
            DB::transaction(function () use ($subtotal, $desconto, $percentual, $total, $finalizar, &$createdId): void {
                $attributes = [
                    'data' => $this->data['data'] ?? now()->format('Y-m-d'),
                    'cliente_id' => $this->clienteId,
                    ...$this->clienteSnapshotAttributes(),
                    'vendedor_id' => $this->vendedorId,
                    'subtotal' => $subtotal,
                    'percentual_desconto' => $percentual,
                    'desconto_valor' => $desconto,
                    'forma_pagamento' => mb_strtoupper(trim($this->formaPagamento), 'UTF-8') ?: null,
                    'validade_dias' => max(0, (int) $this->validadeDias),
                    'observacoes' => trim($this->observacoes) ?: null,
                    ...$this->atributosEquipamentoOrcamento(),
                    'total' => $total,
                    'status' => $finalizar ? Orcamento::STATUS_FECHADO : Orcamento::STATUS_ABERTO,
                ];

                if ($this->isEditingOrcamento()) {
                    /** @var Orcamento $orcamento */
                    $orcamento = $this->record;
                    $orcamento->update($attributes);
                } else {
                    $momento = ErpTimezone::toLocal();

                    $orcamento = Orcamento::query()->create([
                        'numero' => Orcamento::nextNumero(),
                        ...$attributes,
                        'hora' => $momento->format('H:i:s'),
                        'plataforma' => Orcamento::PLATAFORMA_ERP,
                    ]);
                    $createdId = $orcamento->getKey();
                }

                $keptIds = [];

                foreach ($this->itens as $index => $row) {
                    $isSeparador = $this->linhaEhSeparador($row);
                    $itemSeq = (int) ($row['item'] ?? max(1, count($this->itens) - $index));

                    if (! $isSeparador && ErpMoney::parseBr($row['preco_unitario'] ?? 0) <= 0) {
                        $historicoSemPreco = false;

                        if (filled($row['id'] ?? null)) {
                            $gravado = OrcamentoItem::query()->find($row['id']);
                            $historicoSemPreco = $gravado
                                && (int) $gravado->orcamento_id === (int) $orcamento->id
                                && (float) $gravado->preco_unitario <= 0;
                        }

                        if (! $historicoSemPreco) {
                            throw new \RuntimeException('Informe o preço do item.');
                        }
                    }

                    $itemData = $isSeparador
                        ? [
                            'item' => $itemSeq,
                            'is_separador' => true,
                            'product_id' => null,
                            'product_grade_id' => null,
                            'quantidade' => 0,
                            'preco_unitario' => 0,
                            'total' => 0,
                            'descricao' => mb_strtoupper((string) ($row['descricao'] ?? ''), 'UTF-8'),
                            'desconto' => 0,
                        ]
                        : [
                            'item' => $itemSeq,
                            'is_separador' => false,
                            'product_id' => (int) $row['product_id'],
                            'product_grade_id' => filled($row['product_grade_id'] ?? null)
                                ? (int) $row['product_grade_id']
                                : null,
                            'quantidade' => ErpMoney::parseBr($row['quantidade'] ?? 0, 3),
                            'preco_unitario' => ErpMoney::parseBr($row['preco_unitario'] ?? 0),
                            'total' => ErpMoney::parseBr($row['total'] ?? 0),
                            'descricao' => mb_strtoupper((string) ($row['descricao'] ?? ''), 'UTF-8'),
                            'desconto' => ErpMoney::parseBr($row['desconto'] ?? 0),
                        ];

                    if (filled($row['id'] ?? null)) {
                        $item = OrcamentoItem::query()->find($row['id']);

                        if ($item && $item->orcamento_id === $orcamento->id) {
                            $item->update($itemData);
                            $keptIds[] = $item->id;
                            $this->itens[$index]['id'] = $item->id;

                            continue;
                        }
                    }

                    $item = $orcamento->itens()->create($itemData);
                    $keptIds[] = $item->id;
                    $this->itens[$index]['id'] = $item->id;
                    $this->itens[$index]['key'] = ($isSeparador ? 'sep-' : 'item-') . $item->id;
                }

                $orcamento->itens()->whereNotIn('id', $keptIds)->delete();

                app(OrcamentoTotaisService::class)->recalcular($orcamento->fresh(['itens']));
            });
            }
        } catch (\Throwable $exception) {
            report($exception);

            Notification::make()
                ->title('Não foi possível salvar o orçamento.')
                ->body($exception->getMessage())
                ->danger()
                ->send();

            return false;
        } finally {
            $lock->release();
        }

        if ($createdId !== null && ! $finalizar) {
            session()->flash('erp_orcamento_post_save_prompt', true);

            $this->redirect(
                $this->orcamentoUrlWithReturn(
                    OrcamentoResource::getUrl('edit', ['record' => $createdId]),
                ),
                navigate: false,
            );

            return true;
        }

        if ($this->isEditingOrcamento()) {
            $this->loadOrcamentoFormFromRecord($this->record->fresh(['cliente', 'itens.product', 'itens.grade']));
        }

        return true;
    }

    protected function orcamentoPersistLockKey(): string
    {
        $alvo = $this->isEditingOrcamento()
            ? (string) $this->record->getKey()
            : 'novo';

        return 'orcamento-gravar:'.(auth()->id() ?? 0).':'.$alvo;
    }

    protected function orcamentoDuplicadoRecente(float $total): ?Orcamento
    {
        $candidato = Orcamento::query()
            ->where('cliente_id', $this->clienteId)
            ->where('vendedor_id', $this->vendedorId)
            ->where('total', round($total, 2))
            ->where('created_at', '>=', now()->subSeconds(8))
            ->orderByDesc('id')
            ->first();

        if ($candidato === null || $candidato->itens()->count() !== count($this->itens)) {
            return null;
        }

        return $candidato;
    }

    protected function orcamentoUrlWithReturn(string $url): string
    {
        $returnUrl = $this->resolveErpFormReturnUrl();

        if ($returnUrl !== null && ErpFormReturnUrl::isMonitorUrl($returnUrl)) {
            return ErpFormReturnUrl::appendToUrl($url, $returnUrl);
        }

        return $url;
    }

    public function getProductOverlayUrlProperty(): string
    {
        return ProductResource::getUrl('create') . '?orcamento=1&os_embed=1';
    }

    public function getPersonOverlayUrlProperty(): string
    {
        return PersonResource::getUrl('create') . '?tipo=clientes&orcamento=1&os_embed=1';
    }

    public function closeProductOverlay(): void
    {
        if (! $this->overlayProductOpen) {
            return;
        }

        $this->overlayProductOpen = false;
        ErpScreen::set('Lançamento de Orçamento');
    }

    public function closePersonOverlay(): void
    {
        if (! $this->overlayPersonOpen) {
            return;
        }

        $this->overlayPersonOpen = false;
        ErpScreen::set('Lançamento de Orçamento');
    }

    public function applyOverlayProdutoSaved(string $codigo): void
    {
        if (filled($codigo)) {
            $codigo = mb_strtoupper(trim($codigo), 'UTF-8');
            $this->itemCodigoInput = $codigo;
            $this->itemProdutoSearch = $codigo;
            $product = $this->findProductByCodigo($codigo);

            if ($product) {
                $this->stageProductForEntry($product);
                $this->closeProductOverlay();

                return;
            }
        }

        $this->closeProductOverlay();
        $this->dispatch('orc-focus-barcode');
        $this->dispatch('erp-orcamento-focus-item-codigo');
    }

    public function applyOverlayPersonSaved(int $clienteId): void
    {
        $person = Person::query()->find($clienteId);

        if ($person) {
            $this->clienteId = $person->id;
            $this->clienteSearch = mb_strtoupper($person->nome_razao, 'UTF-8');
            $this->applyClienteFields($person, enterAvulso: true);
        }

        $this->closePersonOverlay();
        $this->dispatch('erp-orcamento-focus-item-codigo');
    }

    public function handleOrcamentoFormEscape(): void
    {
        if ($this->margemModalOpen) {
            $this->fecharMargemVenda();

            return;
        }

        if ($this->equipamentoModalOpen) {
            $this->fecharEquipamentoOrcamento();

            return;
        }

        if ($this->observacaoOrcamentoModalOpen) {
            $this->fecharObservacaoOrcamento();

            return;
        }

        if ($this->observacaoClienteModalOpen) {
            $this->fecharObservacaoCliente();

            return;
        }

        if ($this->descontoModalOpen) {
            $this->fecharModalDescontoItem();

            return;
        }

        if ($this->clienteLookupOpen) {
            $this->closeClienteLookup();

            return;
        }

        if ($this->orcCidadeSugestoesOpen) {
            $this->fecharOrcCidadeSugestoes();

            return;
        }

        if ($this->produtoLookupOpen) {
            $this->closeProdutoLookup();

            return;
        }

        if ($this->editingItemIndex !== null || $this->itemPendingProductId !== null) {
            $this->cancelItemEdit();

            return;
        }

        if ($this->postSavePromptOpen) {
            $this->sairAposGravarOrcamento();

            return;
        }

        if ($this->overlayProductOpen) {
            $this->closeProductOverlay();

            return;
        }

        if ($this->overlayPersonOpen) {
            $this->closePersonOverlay();

            return;
        }

        $this->cancelForm();
    }

    public function handlePostSavePromptEscape(): void
    {
        $this->sairAposGravarOrcamento();
    }

    protected function notifyOrcamentoGravado(): void
    {
        Notification::make()
            ->title('Orçamento gravado com sucesso!')
            ->success()
            ->send();
    }

    public function openPostSavePromptFromSession(): void
    {
        $this->notifyOrcamentoGravado();
        $this->openPostSavePrompt();
    }

    protected function openPostSavePrompt(): void
    {
        $this->postSavePromptOpen = true;
        $this->dispatch('erp-orcamento-post-save-prompt-opened');
    }

    public function continuarOrcamentoAposGravar(): void
    {
        $this->postSavePromptOpen = false;
        $this->dispatch('erp-orcamento-focus-item-codigo');
    }

    public function sairAposGravarOrcamento(): void
    {
        $this->postSavePromptOpen = false;
        $this->liberarLockEdicaoErpViOrcamento();

        $this->redirectToErpFormReturnOr(
            OrcamentoResource::getUrl('index'),
            'Orçamentos',
        );
    }

    public function iniciarNovoOrcamento(): void
    {
        $this->postSavePromptOpen = false;
        $this->liberarLockEdicaoErpViOrcamento();
        ErpScreen::set('Lançamento de Orçamento');
        $this->redirect(
            $this->orcamentoUrlWithReturn(OrcamentoResource::getUrl('create')),
            navigate: false,
        );
    }

    public function cancelForm(): void
    {
        $this->liberarLockEdicaoErpViOrcamento();
        $this->redirectToErpFormReturnOr(
            OrcamentoResource::getUrl('index'),
            'Orçamentos',
        );
    }

    /**
     * Libera EM EDIÇÃO NO ERP do orçamento VI-linked aberto neste formulário.
     */
    protected function liberarLockEdicaoErpViOrcamento(): void
    {
        $orcamento = $this->record ?? null;
        if (! $orcamento instanceof Orcamento) {
            return;
        }

        $user = Auth::user();
        if (! $user instanceof \App\Models\User) {
            return;
        }

        try {
            app(VendasInternasEdicaoLockService::class)
                ->liberarErpPorOrcamentoId((int) $orcamento->id, $user);
        } catch (\Throwable) {
            // Saída do formulário não deve falhar por lock.
        }
    }

    public function openProdutosCadastro(): void
    {
        ErpScreen::set('Cadastro de Produtos');
        $this->overlayPersonOpen = false;
        $this->overlayProductOpen = true;
    }

    public function openPessoasCadastro(): void
    {
        ErpScreen::set('Cadastro de Pessoas');
        $this->overlayProductOpen = false;
        $this->overlayPersonOpen = true;
    }

    public function openProdutoFromItem(int $index): void
    {
        $productId = (int) ($this->itens[$index]['product_id'] ?? 0);

        if ($productId <= 0) {
            return;
        }

        $this->redirectErpAdmin(ProductResource::getUrl('edit', ['record' => $productId]));
    }
}
