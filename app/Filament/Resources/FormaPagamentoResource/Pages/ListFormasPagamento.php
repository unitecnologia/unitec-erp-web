<?php

namespace App\Filament\Resources\FormaPagamentoResource\Pages;

use App\Filament\Concerns\InteractsWithErpListPage;
use App\Filament\Concerns\InteractsWithErpSimpleListPage;
use App\Filament\Concerns\NormalizesErpUppercaseFormData;
use App\Filament\Resources\FormaPagamentoResource;
use App\Filament\Resources\FormaPagamentoResource\Pages\Concerns\ManagesFormaPagamentoBandeiras;
use App\Filament\Resources\FormaPagamentoResource\Pages\Concerns\ManagesFormaPagamentoMaquininhas;
use App\Filament\Resources\FormaPagamentoResource\Pages\Concerns\ManagesFormaPagamentoTaxas;
use App\Models\CaixaConta;
use App\Models\FormaPagamento;
use App\Models\TabelaPrazo;
use App\Support\Erp\FormaPagamentoAtalho;
use App\Support\Erp\ErpScreen;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Url;

class ListFormasPagamento extends ListRecords
{
    use InteractsWithErpListPage;
    use InteractsWithErpSimpleListPage;
    use ManagesFormaPagamentoBandeiras;
    use ManagesFormaPagamentoMaquininhas;
    use ManagesFormaPagamentoTaxas;
    use NormalizesErpUppercaseFormData;

    protected static string $resource = FormaPagamentoResource::class;

    protected static ?string $title = '';

    #[Url(as: 'q')]
    public string $localSearch = '';

    #[Url(as: 'campo')]
    public string $searchColumn = 'codigo';

    public bool $showForm = false;

    public ?int $formId = null;

    /** @var array<string, mixed> */
    public array $form = [];

    public string $prazosRapidos = '';

    /** Em criação: impede sobrescrever Tipo de Movimento após ajuste manual. */
    public bool $tipoMovimentoManual = false;

    public function mount(): void
    {
        parent::mount();

        ErpScreen::set('Forma de Pagamento');
    }

    protected static function erpListPageClass(): string
    {
        return 'erp-formas-pgto-page';
    }

    protected function erpUppercaseIgnoredProperties(): array
    {
        return ['form.tipo', 'form.tipo_movimento', 'form.modo_prazo', 'form.repasse_taxa_cartao'];
    }

    protected function erpListEntityName(): string
    {
        return 'uma forma de pagamento';
    }

    protected function erpSimpleListSearchInput(): string
    {
        return '.erp-unidades__input';
    }

    protected function erpSimpleListCreateMethod(): string
    {
        return 'createFormaPagamento';
    }

    protected function erpSimpleListEditMethod(): string
    {
        return 'editFormaPagamento';
    }

    protected function erpSimpleListDeleteMethod(): string
    {
        return 'deleteFormaPagamento';
    }

    protected function customErpListKeyboardConfig(): array
    {
        return $this->buildSimpleListKeyboardConfig();
    }

    public function table(Table $table): Table
    {
        return $this->applyErpListSelection(FormaPagamentoResource::table($table));
    }

    protected function getTableQuery(): Builder
    {
        $query = parent::getTableQuery();

        if (filled($this->localSearch)) {
            $this->applySimpleLocalSearch($query, $this->localSearch, ['codigo', 'descricao'], 'codigo');
        }

        return $query;
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->gap(false)
            ->components([
                View::make('filament.components.erp.formas-pagamento.screen'),
                EmbeddedTable::make()->columnSpanFull(),
                View::make('filament.components.erp.formas-pagamento.action-bar'),
                View::make('filament.components.erp.formas-pagamento.modal'),
                View::make('filament.components.erp.formas-pagamento.bandeiras-modal'),
            ]);
    }

    /**
     * @return array<int, string>
     */
    public function contaDestinoOptions(): array
    {
        return CaixaConta::query()
            ->visiveisNaEmpresa()
            ->where('ativo', true)
            ->orderBy('nome')
            ->pluck('nome', 'id')
            ->all();
    }

    /**
     * Opções do select Atalho (consulta o banco a cada render — ocupados vêm disabled).
     *
     * @return list<array{value: string, label: string, disabled: bool}>
     */
    public function atalhoSelectOptions(): array
    {
        return FormaPagamentoAtalho::opcoesSelectDetalhadas(
            FormaPagamentoAtalho::normalizar($this->form['atalho'] ?? null),
            $this->formId,
        );
    }

    /**
     * Fingerprint para remount do &lt;select&gt; (Livewire morph costuma perder disabled em &lt;option&gt;).
     */
    public function atalhoSelectOptionsKey(): string
    {
        $parts = [];

        foreach ($this->atalhoSelectOptions() as $opt) {
            $parts[] = $opt['value'].':'.($opt['disabled'] ? '1' : '0').':'.$opt['label'];
        }

        return substr(sha1(implode('|', $parts).'#'.(string) ($this->formId ?? 0)), 0, 16);
    }

    public function createFormaPagamento(): void
    {
        if ($this->showForm) {
            return;
        }

        $this->resetForm();
        $this->resetTaxasEditor();
        $this->form['codigo'] = (int) (FormaPagamento::max('codigo') ?? 0) + 1;
        $this->tipoMovimentoManual = false;
        $this->showForm = true;
    }

    public function editFormaPagamento(): void
    {
        if ($this->showForm) {
            return;
        }

        $recordId = $this->highlightedRecordIdOrNotify('edit');

        if (! $recordId) {
            return;
        }

        $record = FormaPagamento::find($recordId);

        if (! $record) {
            return;
        }

        $this->formId = $record->id;
        $this->tipoMovimentoManual = true;
        $this->form = [
            'codigo' => $record->codigo,
            'descricao' => $record->descricao,
            'conta_destino_id' => $record->conta_destino_id,
            'tipo' => $record->tipo,
            'taxa_cartao' => $this->formatTaxaInput((float) $record->taxa_cartao),
            'controle_taxas_cartao' => (bool) ($record->controle_taxas_cartao ?? false),
            'repasse_taxa_cartao' => FormaPagamento::normalizeRepasseTaxaCartao($record->repasse_taxa_cartao ?? null),
            'prazo_cartao' => $record->prazo_cartao,
            'max_parcelas' => $record->max_parcelas,
            'intervalo_parcelas' => $record->intervalo_parcelas,
            'modo_prazo' => FormaPagamento::normalizeModoPrazo(
                (string) ($record->modo_prazo ?? FormaPagamento::MODO_PRAZO_TABELA)
            ),
            'atalho' => FormaPagamentoAtalho::normalizar($record->atalho),
            'tipo_movimento' => \App\Support\Erp\Financeiro\FormaPagamentoDestino::normalize(
                (string) ($record->tipo_movimento ?: 'nenhum')
            ),
            'ativo' => $record->ativo,
            'usa_tef' => $record->usa_tef,
            'usa_pos' => (bool) ($record->usa_pos ?? false),
            'usa_super_tef' => $record->usa_super_tef,
            'considerar_a_vista' => (bool) ($record->considerar_a_vista ?? false),
            'aparece_venda' => $record->aparece_venda,
            'aparece_contas_receber' => $record->aparece_contas_receber,
            'nfce' => $record->nfce,
            'nao_pagar_comissao' => (bool) ($record->nao_pagar_comissao ?? false),
            'disponivel_mobile' => $record->disponivel_mobile,
            'gerar_qrcode_pdv' => (bool) ($record->gerar_qrcode_pdv ?? false),
            'desconto_automatico' => (bool) ($record->desconto_automatico ?? false),
            'desconto_automatico_percentual' => $this->formatTaxaInput((float) ($record->desconto_automatico_percentual ?? 0)),
            'parcelas' => $this->normalizeParcelas($record->parcelas ?? []),
        ];
        $this->hydrateTaxasFromForma((int) $record->id);
        $this->showForm = true;
    }

    public function saveFormaPagamento(): void
    {
        foreach (['tipo', 'tipo_movimento', 'modo_prazo'] as $enumField) {
            if (is_string($this->form[$enumField] ?? null)) {
                $this->form[$enumField] = mb_strtolower(trim($this->form[$enumField]), 'UTF-8');
            }
        }

        $data = $this->validate([
            'form.codigo' => [
                'required',
                'integer',
                'min:1',
                Rule::unique(FormaPagamento::class, 'codigo')->ignore($this->formId),
            ],
            'form.descricao' => ['required', 'string', 'max:120'],
            'form.conta_destino_id' => [
                'nullable',
                'integer',
                Rule::exists(CaixaConta::class, 'id'),
            ],
            'form.tipo' => ['nullable', Rule::in(array_keys(FormaPagamento::tipoLabels()))],
            'form.taxa_cartao' => ['nullable', 'string', 'max:12', 'regex:/^\d{1,3}([.,]\d{1,4})?$/'],
            'form.prazo_cartao' => ['nullable', 'integer', 'min:0'],
            'form.max_parcelas' => ['nullable', 'integer', 'min:0', 'max:'.\App\Models\CartaoTaxa::QTD_PARCELAS_MAX],
            'form.intervalo_parcelas' => ['nullable', 'integer', 'min:0'],
            'form.modo_prazo' => ['nullable', Rule::in(array_keys(FormaPagamento::modoPrazoLabels()))],
            'form.atalho' => ['nullable', 'string', 'max:5'],
            'form.tipo_movimento' => ['required', Rule::in(array_keys(FormaPagamento::tipoMovimentoLabels()))],
        ], [
            'form.max_parcelas.min' => 'O nº máximo de parcelas deve ser zero ou maior.',
            'form.modo_prazo.in' => 'Selecione Financeiro ou Tabela de Prazo.',
            'form.taxa_cartao.regex' => 'Informe a taxa no formato 2,99 ou 11,96.',
        ], [
            'form.codigo' => 'código',
            'form.descricao' => 'nome',
            'form.tipo_movimento' => 'tipo de movimento',
            'form.max_parcelas' => 'nº máximo de parcelas',
            'form.modo_prazo' => 'forma de definir o prazo',
            'form.conta_destino_id' => 'conta de destino',
            'form.atalho' => 'atalho',
            'form.taxa_cartao' => 'taxa cartão',
        ])['form'];

        $atalhoNormalizado = FormaPagamentoAtalho::normalizar($data['atalho'] ?? null);
        $ativo = (bool) ($this->form['ativo'] ?? false);
        $apareceVenda = (bool) ($this->form['aparece_venda'] ?? false);
        $erroAtalho = FormaPagamentoAtalho::validarParaForma(
            $atalhoNormalizado,
            $ativo,
            $apareceVenda,
            $this->formId,
        );

        if ($erroAtalho !== null) {
            $this->addError('form.atalho', $erroAtalho);

            return;
        }

        $payload = [
            'codigo' => (int) $data['codigo'],
            'descricao' => mb_strtoupper(trim($data['descricao']), 'UTF-8'),
            'conta_destino_id' => $data['conta_destino_id'] ?: null,
            'tipo' => $data['tipo'] ?: null,
            'taxa_cartao' => $this->parseTaxaPercentual($data['taxa_cartao'] ?? 0),
            'controle_taxas_cartao' => (bool) ($this->form['controle_taxas_cartao'] ?? false),
            'repasse_taxa_cartao' => FormaPagamento::normalizeRepasseTaxaCartao($this->form['repasse_taxa_cartao'] ?? null),
            'prazo_cartao' => (int) ($data['prazo_cartao'] ?? 0),
            'max_parcelas' => (int) ($data['max_parcelas'] ?? 0),
            'intervalo_parcelas' => (int) ($data['intervalo_parcelas'] ?? 0),
            'atalho' => $atalhoNormalizado !== '' ? $atalhoNormalizado : null,
            'tipo_movimento' => \App\Support\Erp\Financeiro\FormaPagamentoDestino::normalize(
                (string) ($data['tipo_movimento'] ?? 'nenhum')
            ),
            'ativo' => (bool) ($this->form['ativo'] ?? false),
            'usa_tef' => (bool) ($this->form['usa_tef'] ?? false),
            'usa_pos' => (bool) ($this->form['usa_pos'] ?? false),
            'usa_super_tef' => (bool) ($this->form['usa_super_tef'] ?? false),
            'considerar_a_vista' => (bool) ($this->form['considerar_a_vista'] ?? false),
            'aparece_venda' => (bool) ($this->form['aparece_venda'] ?? false),
            'aparece_contas_receber' => (bool) ($this->form['aparece_contas_receber'] ?? false),
            'nfce' => (bool) ($this->form['nfce'] ?? false),
            'nao_pagar_comissao' => (bool) ($this->form['nao_pagar_comissao'] ?? false),
            'disponivel_mobile' => (bool) ($this->form['disponivel_mobile'] ?? false),
            'gerar_qrcode_pdv' => (bool) ($this->form['gerar_qrcode_pdv'] ?? false),
            'desconto_automatico' => (bool) ($this->form['desconto_automatico'] ?? false),
            'desconto_automatico_percentual' => $this->parseTaxaPercentual($this->form['desconto_automatico_percentual'] ?? 0),
            'parcelas' => $this->normalizeParcelas($this->form['parcelas'] ?? []),
        ];

        if (! \Illuminate\Support\Facades\Schema::hasColumn('formas_pagamento', 'desconto_automatico')) {
            unset($payload['desconto_automatico'], $payload['desconto_automatico_percentual']);
        }

        if (! \Illuminate\Support\Facades\Schema::hasColumn('formas_pagamento', 'controle_taxas_cartao')) {
            unset($payload['controle_taxas_cartao']);
        }

        if (! \Illuminate\Support\Facades\Schema::hasColumn('formas_pagamento', 'repasse_taxa_cartao')) {
            unset($payload['repasse_taxa_cartao']);
        }

        if (! (bool) ($payload['controle_taxas_cartao'] ?? false) && array_key_exists('repasse_taxa_cartao', $payload)) {
            $payload['repasse_taxa_cartao'] = FormaPagamento::REPASSE_TAXA_NAO;
        }

        if (! \Illuminate\Support\Facades\Schema::hasColumn('formas_pagamento', 'considerar_a_vista')) {
            unset($payload['considerar_a_vista']);
        }

        if (! \Illuminate\Support\Facades\Schema::hasColumn('formas_pagamento', 'usa_pos')) {
            unset($payload['usa_pos']);
        }

        if (! \Illuminate\Support\Facades\Schema::hasColumn('formas_pagamento', 'nao_pagar_comissao')) {
            unset($payload['nao_pagar_comissao']);
        }

        // POS / TEF / SuperTEF: no máximo uma modalidade por forma.
        $flagsIntegracao = [
            'usa_pos' => (bool) ($payload['usa_pos'] ?? false),
            'usa_tef' => (bool) ($payload['usa_tef'] ?? false),
            'usa_super_tef' => (bool) ($payload['usa_super_tef'] ?? false),
        ];
        if (count(array_filter($flagsIntegracao)) > 1) {
            $this->addError(
                'form.usa_pos',
                'Escolha apenas uma opção: Usa POS, Usa TEF ou Usa SuperTEF.',
            );

            return;
        }

        if (\Illuminate\Support\Facades\Schema::hasColumn('formas_pagamento', 'modo_prazo')) {
            $payload['modo_prazo'] = FormaPagamento::normalizeModoPrazo(
                (string) ($data['modo_prazo'] ?? FormaPagamento::MODO_PRAZO_TABELA)
            );
        }

        // Cartão com movimento Contas a Receber: mantém a flag alinhada ao rádio.
        if (
            ($payload['tipo_movimento'] ?? '') === 'contas_receber'
            && in_array((string) ($payload['tipo'] ?? ''), ['cartao_credito', 'cartao_debito', 'tef'], true)
        ) {
            $payload['aparece_contas_receber'] = true;
            $this->form['aparece_contas_receber'] = true;
        }

        if ($this->formId) {
            FormaPagamento::whereKey($this->formId)->update($payload);
            $formaId = $this->formId;
        } else {
            $formaId = FormaPagamento::create($payload)->id;
        }

        $this->syncTabelasPrazo($formaId, $payload['parcelas']);
        $this->syncCartaoTaxas((int) $formaId);

        $this->closeForm();
        $this->clearListSelection();
        $this->resetTable();

        Notification::make()
            ->title('Forma de pagamento gravada.')
            ->success()
            ->send();
    }

    public function updatedFormTipoMovimento(mixed $value): void
    {
        $this->tipoMovimentoManual = true;
    }

    public function updatedFormUsaPos(mixed $value): void
    {
        if (! filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
            return;
        }
        $this->form['usa_tef'] = false;
        $this->form['usa_super_tef'] = false;
    }

    public function updatedFormUsaTef(mixed $value): void
    {
        if (! filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
            return;
        }
        $this->form['usa_pos'] = false;
        $this->form['usa_super_tef'] = false;
    }

    public function updatedFormUsaSuperTef(mixed $value): void
    {
        if (! filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
            return;
        }
        $this->form['usa_pos'] = false;
        $this->form['usa_tef'] = false;
    }

    /**
     * Avisos informativos (não bloqueiam gravação).
     *
     * @return list<string>
     */
    public function formaPagamentoAvisos(): array
    {
        $tipo = mb_strtolower(trim((string) ($this->form['tipo'] ?? '')), 'UTF-8');
        $movimento = \App\Support\Erp\Financeiro\FormaPagamentoDestino::normalize(
            (string) ($this->form['tipo_movimento'] ?? 'nenhum')
        );
        $contaDestino = (int) ($this->form['conta_destino_id'] ?? 0);
        $mobile = (bool) ($this->form['disponivel_mobile'] ?? false);
        $avisos = [];

        if ($movimento === 'nenhum') {
            $avisos[] = 'Esta forma de pagamento não movimentará Caixa nem Contas a Receber.';
        }

        if ($tipo === 'dinheiro' && $movimento === 'nenhum') {
            $avisos[] = 'Dinheiro com movimento “Nenhum” costuma ser configuração incorreta: vendas à vista não gerarão lançamento de caixa.';
        }

        if ($mobile && $movimento === 'nenhum') {
            $avisos[] = 'Disponível no Mobile com movimento “Nenhum”: pedidos do Força de Vendas não gerarão Caixa nem Contas a Receber.';
        }

        if ($contaDestino > 0 && in_array($movimento, ['caixa', 'deposito'], true)) {
            $avisos[] = 'Conta de Destino definida: ela pode prevalecer sobre o caixa padrão do usuário/vendedor.';
        }

        foreach (FormaPagamentoAtalho::avisosInconsistencia(
            $this->form['atalho'] ?? null,
            (bool) ($this->form['ativo'] ?? false),
            (bool) ($this->form['aparece_venda'] ?? false),
            $this->formId,
        ) as $avisoAtalho) {
            $avisos[] = $avisoAtalho;
        }

        return array_values(array_unique($avisos));
    }

    public function closeForm(): void
    {
        $this->closeBandeiraForm();
        $this->closeMaquininhaForm();
        $this->resetTaxasEditor();
        $this->showForm = false;
        $this->resetForm();
    }

    public function updatedFormControleTaxasCartao(mixed $value): void
    {
        if (filter_var($value, FILTER_VALIDATE_BOOLEAN)) {
            $this->carregarEditorDoMapa();
        }
    }

    public function updatedFormTipo(mixed $value): void
    {
        // Só sugere na criação; edição e escolha manual não são sobrescritas.
        if ($this->formId === null) {
            $tipo = is_string($value) ? mb_strtolower(trim($value), 'UTF-8') : '';

            if (! $this->tipoMovimentoManual) {
                $this->form['tipo_movimento'] = $tipo !== ''
                    ? FormaPagamento::defaultTipoMovimento($tipo)
                    : 'nenhum';
            }

            // Novos cadastros: TROCA sugere "Não pagar comissão" (pode desmarcar).
            if ($tipo === 'troca') {
                $this->form['nao_pagar_comissao'] = true;
            }
        }

        $this->persistEditorNoMapa();
        $this->carregarEditorDoMapa();
    }

    public function updatedFormMaxParcelas(mixed $value): void
    {
        $this->persistEditorNoMapa();
        $this->garantirTaxasEditorAbaValida();
        $this->carregarEditorDoMapa();
    }

    public function deleteFormaPagamento(): void
    {
        if ($this->showForm) {
            return;
        }

        $this->deleteSimpleRecord(FormaPagamento::class, 'Forma de pagamento excluída.');
    }

    protected function resetForm(): void
    {
        $this->formId = null;
        $this->prazosRapidos = '';
        $this->tipoMovimentoManual = false;
        $this->resetErrorBag();
        $this->form = [
            'codigo' => null,
            'descricao' => '',
            'conta_destino_id' => null,
            'tipo' => null,
            'taxa_cartao' => '0,00',
            'controle_taxas_cartao' => false,
            'repasse_taxa_cartao' => FormaPagamento::REPASSE_TAXA_NAO,
            'prazo_cartao' => 0,
            'max_parcelas' => 1,
            'intervalo_parcelas' => 30,
            'modo_prazo' => FormaPagamento::MODO_PRAZO_TABELA,
            'atalho' => FormaPagamentoAtalho::SEM_ATALHO,
            'tipo_movimento' => 'nenhum',
            'ativo' => true,
            'usa_tef' => false,
            'usa_pos' => false,
            'usa_super_tef' => false,
            'considerar_a_vista' => false,
            'aparece_venda' => true,
            'aparece_contas_receber' => false,
            'nfce' => false,
            'nao_pagar_comissao' => false,
            'disponivel_mobile' => false,
            'gerar_qrcode_pdv' => false,
            'desconto_automatico' => false,
            'desconto_automatico_percentual' => '0,00',
            'parcelas' => [],
        ];
    }

    public function gerarParcelasFixas(): void
    {
        $qtd = max(1, (int) ($this->form['max_parcelas'] ?? 1));
        $intervalo = max(0, (int) ($this->form['intervalo_parcelas'] ?? 0));

        $dias = [];

        for ($i = 1; $i <= $qtd; $i++) {
            $dias[] = $intervalo * $i;
        }

        $this->adicionarTabelaPrazo(implode(',', $dias));
    }

    public function gerarPrazosRapidos(): void
    {
        $tabela = $this->normalizeTabelaString($this->prazosRapidos);

        if ($tabela === '') {
            Notification::make()
                ->title('Informe os prazos em dias (ex.: 30,60,90).')
                ->warning()
                ->send();

            return;
        }

        $this->adicionarTabelaPrazo($tabela);
        $this->prazosRapidos = '';
    }

    public function adicionarParcelaVariavel(): void
    {
        $this->adicionarTabelaPrazo('');
    }

    public function removerParcela(int $index): void
    {
        $tabelas = array_values($this->form['parcelas'] ?? []);

        unset($tabelas[$index]);

        $this->form['parcelas'] = array_values($tabelas);
    }

    /**
     * @param  array<int, string>  $tabelas
     */
    protected function syncTabelasPrazo(int $formaId, array $tabelas): void
    {
        TabelaPrazo::where('forma_pagamento_id', $formaId)->delete();

        $ordem = 1;

        foreach ($tabelas as $dias) {
            $dias = trim((string) $dias);

            if ($dias === '') {
                continue;
            }

            TabelaPrazo::create([
                'forma_pagamento_id' => $formaId,
                'dias' => $dias,
                'ordem' => $ordem++,
            ]);
        }
    }

    protected function adicionarTabelaPrazo(string $tabela): void
    {
        $tabelas = array_values($this->form['parcelas'] ?? []);
        $tabelas[] = $tabela;

        $this->form['parcelas'] = $tabelas;
    }

    /**
     * Cada item de "parcelas" é uma tabela de prazo (string de dias separados por vírgula).
     *
     * @param  array<int, mixed>  $parcelas
     * @return array<int, string>
     */
    protected function normalizeParcelas(array $parcelas): array
    {
        // Formato antigo (lista de {numero, dias}) → vira uma única tabela.
        if (isset($parcelas[0]) && is_array($parcelas[0]) && array_key_exists('dias', $parcelas[0])) {
            $dias = [];

            foreach ($parcelas as $parcela) {
                $dias[] = (int) ($parcela['dias'] ?? 0);
            }

            return [implode(',', $dias)];
        }

        $normalized = [];

        foreach (array_values($parcelas) as $item) {
            $tabela = $this->normalizeTabelaString(is_string($item) ? $item : '');

            if ($tabela !== '') {
                $normalized[] = $tabela;
            }
        }

        return $normalized;
    }

    protected function normalizeTabelaString(string $value): string
    {
        $tokens = preg_split('/[\s,;.]+/', trim($value)) ?: [];

        $dias = [];

        foreach ($tokens as $token) {
            if ($token === '' || ! is_numeric($token)) {
                continue;
            }

            $dias[] = (int) $token;
        }

        return implode(',', $dias);
    }
}
