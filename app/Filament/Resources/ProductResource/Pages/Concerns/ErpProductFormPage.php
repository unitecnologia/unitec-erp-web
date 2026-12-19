<?php

namespace App\Filament\Resources\ProductResource\Pages\Concerns;

use App\Filament\Concerns\InteractsWithErpFormReturnUrl;
use App\Filament\Concerns\EmbedsInPdvOverlay;
use App\Filament\Concerns\ManagesCclassTribLookup;
use App\Filament\Concerns\NormalizesErpUppercaseFormData;
use App\Filament\Resources\ProductResource;
use App\Models\Product;
use App\Support\Erp\BrDecimal;
use App\Support\Erp\ErpFormReturnUrl;
use App\Support\Erp\ErpScreen;
use App\Support\Erp\ErpUppercase;
use App\Support\Erp\Printing\Documents\Gondola50x30EtiquetaPrintDocument;
use App\Support\Erp\Printing\Documents\GondolaEtiquetaPrintDocument;
use App\Support\Erp\Printing\EtiquetasPrintPrefs;
use App\Support\Erp\Printing\PrintFacade;
use App\Support\Erp\Printing\PrintTarget;
use App\Support\Erp\ProductEmpresaPrecoService;
use App\Support\Erp\ProductFormValidator;
use App\Support\Erp\ProductLocalizacao;
use App\Support\Erp\Terminais\TerminalFormOptions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\UniqueConstraintViolationException;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Contracts\Support\Htmlable;

trait ErpProductFormPage
{
    /** Dimensões da embalagem para envio (cm) — opcionais. */
    private const DIMENSOES_EMBALAGEM = ['altura_cm', 'largura_cm', 'comprimento_cm'];

    use EmbedsInPdvOverlay;
    use InteractsWithErpFormReturnUrl;
    use ManagesCclassTribLookup;
    use ManagesProductBarcodeLookup;
    use ManagesProductCardex;
    use ManagesProductPhoto;
    use ManagesProductImageSearch;
    use NormalizesErpUppercaseFormData;
    use ManagesProductCadastroLookup;
    use ManagesProductDuplicateCheck;
    use ManagesProductFormUi;
    use ManagesProductGrade;
    use ManagesProductComposicao;
    use ManagesProductReceita;
    use ManagesProductImei;
    use ManagesProductTabPreco;
    use ManagesProductUltimosPrecos;
    use ManagesProductPriceCalculation;
    use ManagesProductPrecificacao;
    use ManagesProductEmpresaPrecos;
    use ManagesProductImpostoPadrao;
    use ManagesProductLocalizacao;
    use ManagesProductReservas;
    use ManagesProductMovimentacoes;
    use ManagesProductLotes;
    use ManagesProductExitConfirm;

    /** Trava de gravação na mesma requisição (F5/clique duplo). Não vai no snapshot Livewire. */
    protected bool $productSaveInFlight = false;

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
        $classes = [
            ...parent::getPageClasses(),
            'erp-form-page',
            'erp-produtos-form-page',
        ];

        if (! $this->isEditingProduct()) {
            $classes[] = 'erp-produtos-form-page--create';
        }

        if ($this->embedsInPdv) {
            $classes[] = 'erp-pdv-embed';
        }

        if ($this->embedsInOrcamento) {
            $classes[] = 'erp-orcamento-embed';
        }

        if ($this->embedsInOsOverlay) {
            $classes[] = 'erp-os-overlay-embed';
        }

        if ($this->embedsInNotaFornecedor) {
            $classes[] = 'erp-orcamento-embed';
            $classes[] = 'erp-nf-forn-embed';
        }

        return $classes;
    }

    public function content(Schema $schema): Schema
    {
        // Rodapé Salvar/Sair sempre dentro da janela (standalone, PDV, overlay OS/orçamento).
        // Action-bar solto no schema empurrava os botões para o topo do iframe quando
        // o corpo do form colapsava, e deixava faixa vazia abaixo deles.
        $components = [
            View::make('filament.components.erp.produtos.form.window'),
        ];

        $components[] = Form::make([EmbeddedSchema::make('form')])
            ->id('form')
            ->livewireSubmitHandler($this->getSubmitFormLivewireMethodName())
            ->extraAttributes(['class' => 'erp-pcad__filament-hidden']);

        return $schema
            ->gap(false)
            ->components($components);
    }

    public function saveForm(?string $localizacaoFormatted = null): void
    {
        // Protege contra F5/clique duplo na mesma requisição Livewire.
        if ($this->productSaveInFlight) {
            return;
        }

        $this->productSaveInFlight = true;
        $this->productPhotoDownloadFailureNotified = false;

        try {
            if ($localizacaoFormatted !== null) {
                $this->applyLocalizacaoFormatted($localizacaoFormatted);
            }

            $this->syncProductFormDataBeforeSave();

            try {
                $formData = $this->mergeLivewireFormData($this->form->getState());
                $formData = $this->validateAndNormalizeProductBeforeSave($formData);
                // Um único fill antes do create/save do Filament (sem fill prévio em syncBeforeSave).
                $this->form->fill($formData);

                if ($this instanceof EditRecord) {
                    $this->save();
                } else {
                    if ($this->promptDuplicateConfirmIfNeeded($formData)) {
                        return;
                    }

                    /** @var CreateRecord $this */
                    $this->create();
                }

                $this->data = $this->formatProductFormDataForDisplay($formData);
                // Composição pode ter recalculado preços no afterSave — não sobrescrever com o formData antigo.
                $this->syncDerivedPricesFromRecordIntoData();
                $this->captureProductFormBaseline();
            } catch (\Illuminate\Validation\ValidationException $exception) {
                $message = $this->formatProductValidationMessage($exception);

                Notification::make()
                    ->title('Não foi possível gravar o produto.')
                    ->body($message)
                    ->danger()
                    ->send();
            } catch (UniqueConstraintViolationException $exception) {
                if ($this->handleProductUniqueConstraintViolation($exception)) {
                    return;
                }

                report($exception);

                Notification::make()
                    ->title('Não foi possível gravar o produto.')
                    ->body('Já existe um produto com estes dados.')
                    ->danger()
                    ->send();
            } catch (\Illuminate\Database\QueryException $exception) {
                report($exception);

                Notification::make()
                    ->title('Não foi possível gravar o produto.')
                    ->body($this->mensagemErroGravacaoProduto($exception))
                    ->danger()
                    ->send();
            } catch (\Throwable $exception) {
                report($exception);

                Notification::make()
                    ->title('Não foi possível gravar o produto.')
                    ->body('Não foi possível concluir a gravação. Tente novamente.')
                    ->danger()
                    ->send();
            }
        } finally {
            $this->productSaveInFlight = false;
        }
    }

    protected function mensagemErroGravacaoProduto(\Illuminate\Database\QueryException $exception): string
    {
        $sql = $exception->getMessage();

        if (str_contains($sql, 'unitec_product_imeis_fornecedor_id_foreign')) {
            return 'O fornecedor informado no IMEI não está cadastrado. Deixe o campo em branco ou use o ID de um fornecedor existente.';
        }

        if (str_contains($sql, 'Data too long for column') && str_contains($sql, 'ncm_descricao')) {
            return 'A descrição do NCM é muito longa. Atualize o sistema ou limpe o campo Descrição NCM e grave novamente.';
        }

        if (str_contains($sql, 'Integrity constraint violation')) {
            return 'Há um vínculo inválido no cadastro. Confira fornecedor, grupo e demais códigos informados.';
        }

        return 'Não foi possível concluir a gravação. Tente novamente.';
    }

    protected function handleProductUniqueConstraintViolation(UniqueConstraintViolationException $exception): bool
    {
        if (! $this instanceof CreateRecord) {
            return false;
        }

        if (! str_contains($exception->getMessage(), 'products.codigo')) {
            return false;
        }

        $this->data['codigo'] = Product::nextCodigo();
        $this->form->fill($this->data);

        Notification::make()
            ->title('Código do produto já utilizado.')
            ->body('O código foi atualizado automaticamente. Pressione F5 para salvar novamente.')
            ->warning()
            ->send();

        return true;
    }

    protected function syncProductFormDataBeforeSave(): void
    {
        if (! is_array($this->data)) {
            return;
        }

        $this->syncLocalizacaoFromParts();
        $this->recalculateProductPricesBeforeSave();
        // Sem form->fill aqui: mergeLivewireFormData prioriza $this->data no save.
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data = $this->mergeLivewireFormData($data);
        $data = $this->ensureUniqueProductCodigo($data);
        $data = $this->resolveNcmDescricaoInFormData($data);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data = $this->mergeLivewireFormData($data);
        $data = $this->resolveNcmDescricaoInFormData($data);

        return $this->preserveProductEstoqueOnUpdate($data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function resolveNcmDescricaoInFormData(array $data): array
    {
        $catalog = app(\App\Support\Erp\Fiscal\NcmCatalogService::class);
        $ncm = $catalog->normalizeCodigo((string) ($data['ncm'] ?? ''));

        if ($ncm === null) {
            return $data;
        }

        $data['ncm'] = $ncm;
        $record = $catalog->findByCodigo($ncm);

        if ($record) {
            $data['ncm_descricao'] = (string) $record->descricao;
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function preserveProductEstoqueOnUpdate(array $data): array
    {
        if ($this->isEditingProduct()) {
            unset($data['estoque']);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mergeLivewireFormData(array $data): array
    {
        $merged = array_merge($data, $this->data ?? []);

        if ($this->isEditingProduct() && $this->record) {
            $merged['estoque'] = (float) $this->record->estoque;
        }

        $merged = ErpUppercase::normalizeFormData($merged);
        $merged = $this->normalizeProductFormDataForSave($merged);

        if (blank($merged['localizacao'] ?? null) && filled($this->data['localizacao'] ?? null)) {
            $merged['localizacao'] = $this->data['localizacao'];
        }

        if (! empty($merged['validade']) && is_string($merged['validade'])) {
            $validade = trim($merged['validade']);

            if (str_contains($validade, '/')) {
                if (! preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $validade)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'validade' => 'Data de validade inválida!',
                    ]);
                }

                try {
                    $merged['validade'] = \Illuminate\Support\Carbon::createFromFormat('d/m/Y', $validade)->format('Y-m-d');
                } catch (\Throwable) {
                    throw \Illuminate\Validation\ValidationException::withMessages([
                        'validade' => 'Data de validade inválida!',
                    ]);
                }
            }
        }

        if (($merged['validade'] ?? null) === '') {
            $merged['validade'] = null;
        }

        if (($merged['lote'] ?? null) === '') {
            $merged['lote'] = null;
        } elseif (isset($merged['lote'])) {
            $merged['lote'] = mb_substr(trim((string) $merged['lote']), 0, 60);
            if ($merged['lote'] === '') {
                $merged['lote'] = null;
            }
        }

        $merged['controla_lote_validade'] = (bool) ($merged['controla_lote_validade'] ?? false);

        foreach (['promo_data_inicio', 'promo_data_fim'] as $promoDateField) {
            if (! empty($merged[$promoDateField]) && is_string($merged[$promoDateField]) && str_contains($merged[$promoDateField], '/')) {
                try {
                    $merged[$promoDateField] = \Illuminate\Support\Carbon::createFromFormat('d/m/Y', trim($merged[$promoDateField]))->format('Y-m-d');
                } catch (\Throwable) {
                    $merged[$promoDateField] = null;
                }
            }

            if (($merged[$promoDateField] ?? null) === '') {
                $merged[$promoDateField] = null;
            }
        }

        $merged = $this->persistProductPhotoForSave($merged);

        return $merged;
    }

    /**
     * Pós-gravação leve: sem getState + format + fill completos.
     * O saveForm já formata $this->data; aqui só refresca UI derivada.
     */
    protected function refreshProductFormAfterSave(): void
    {
        $this->refreshProductFotoPreviewUrl();

        if (($this->productReservasHydrated ?? false) && method_exists($this, 'loadProductReservas')) {
            $this->loadProductReservas($this->record instanceof Product ? $this->record : null);
        }
    }

    /**
     * Mantido por compatibilidade — preferir refreshProductFormAfterSave no afterSave.
     */
    protected function syncProductFormData(): void
    {
        $this->refreshProductFormAfterSave();

        if (is_array($this->data)) {
            $this->data = $this->formatProductFormDataForDisplay($this->data);
        }

        $this->syncDerivedPricesFromRecordIntoData();
        $this->captureProductFormBaseline();
    }

    /**
     * Após sync de composição, o produto no DB pode ter novos preços de kit.
     *
     * @return void
     */
    protected function syncDerivedPricesFromRecordIntoData(): void
    {
        if (! is_array($this->data) || ! $this->record instanceof Product) {
            return;
        }

        if (! ($this->productCompositionsHydrated ?? false) || ! ($this->record->is_composicao ?? false)) {
            return;
        }

        foreach (['preco_compra', 'preco_custo', 'preco_venda'] as $field) {
            $this->data[$field] = $this->formatBrDecimal($this->record->{$field} ?? 0, 2);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function formatProductFormDataForDisplay(array $data): array
    {
        foreach (['preco_compra', 'preco_custo', 'preco_venda', 'preco_atacado', 'preco_especial', 'preco_custo_anterior', 'preco_venda_anterior', 'ult_compra', 'ult_compra_anterior', 'promo_preco_venda', 'promo_preco_atacado'] as $field) {
            $data[$field] = $this->formatBrDecimal($data[$field] ?? 0, 2);
        }

        foreach (['pct_custos', 'pct_lucro', 'comissao_pct'] as $field) {
            $data[$field] = $this->formatBrDecimal($data[$field] ?? 0, 2);
        }

        foreach (['aliq_icms', 'aliq_icms_externo', 'aliq_pis', 'aliq_cofins', 'aliq_ipi', 'fcp_pct', 'mva_pct', 'reducao_base_pct', 'glp_pct', 'gnn_pct', 'gni_pct', 'issqn'] as $field) {
            $data[$field] = $this->formatBrDecimal($data[$field] ?? 0, 2);
        }

        foreach (['nutri_valor_energetico', 'nutri_carboidratos', 'nutri_proteinas', 'nutri_gorduras_totais', 'nutri_gorduras_saturadas', 'nutri_gorduras_trans', 'nutri_fibra', 'nutri_sodio'] as $field) {
            $data[$field] = $this->formatBrDecimal($data[$field] ?? 0, 1);
        }

        foreach (['mva_normal', 'icms_diferido', 'aliq_deson', 'aliq_ibs_uf', 'aliq_cbs', 'aliq_ibs_mun', 'aliq_adrem_ibs', 'aliq_adrem_cbs', 'reducao_cbs', 'reducao_ibs'] as $field) {
            $data[$field] = $this->formatBrDecimal($data[$field] ?? 0, 4);
        }

        foreach (['valor_pequena', 'valor_media', 'valor_grande'] as $field) {
            $data[$field] = $this->formatBrDecimal($data[$field] ?? 0, 4);
        }

        $data['peso_liq'] = $this->formatBrDecimal($data['peso_liq'] ?? 0, 3);
        $data['e_medio'] = $this->formatBrDecimal($data['e_medio'] ?? 0, 3);

        $data['qtd_atacado'] = $this->formatBrDecimal($data['qtd_atacado'] ?? 0, 0);
        $data['estoque'] = $this->formatBrDecimal($data['estoque'] ?? 0, 3);
        $data['estoque_minimo'] = $this->formatBrDecimal($data['estoque_minimo'] ?? 0, 0);
        $data['peso_kg'] = $this->formatBrDecimal($data['peso_kg'] ?? 0, 3);

        // Dimensões da embalagem (opcionais): vazio quando não informado.
        foreach (self::DIMENSOES_EMBALAGEM as $field) {
            $dim = BrDecimal::tryParse($data[$field] ?? null, 2);
            $data[$field] = $dim !== null && $dim > 0 ? $this->formatBrDecimal($dim, 2) : '';
        }

        if (! empty($data['validade'])) {
            $data['validade'] = $this->formatIsoDateForInput($data['validade']);
        }

        foreach (['promo_data_inicio', 'promo_data_fim'] as $promoDateField) {
            if (! empty($data[$promoDateField])) {
                $data[$promoDateField] = $this->formatIsoDateForInput($data[$promoDateField]);
            }
        }

        return $this->ensureLocalizacaoFormKeys($this->aplicarIssqnPadraoServico($data));
    }

    /**
     * Serviço sem ISSQN % próprio herda a alíquota de ISS das Configurações Fiscais › NFS-e da empresa.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function aplicarIssqnPadraoServico(array $data): array
    {
        if (empty($data['is_servico']) || $this->parseBrDecimal($data['issqn'] ?? 0, 2) > 0) {
            return $data;
        }

        $padrao = (float) ($this->currentEmpresa()?->nfse_aliquota_iss ?? 0);

        if ($padrao > 0) {
            $data['issqn'] = $this->formatBrDecimal($padrao, 2);
        }

        return $data;
    }

    protected function formatIsoDateForInput(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return \Illuminate\Support\Carbon::instance($value)->format('Y-m-d');
        }

        $trimmed = trim((string) $value);

        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $trimmed)) {
            return substr($trimmed, 0, 10);
        }

        if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $trimmed)) {
            try {
                return \Illuminate\Support\Carbon::createFromFormat('d/m/Y', $trimmed)->format('Y-m-d');
            } catch (\Throwable) {
                return null;
            }
        }

        try {
            return \Illuminate\Support\Carbon::parse($trimmed)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    protected function formatBrDateForDisplay(mixed $value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \DateTimeInterface) {
            return \Illuminate\Support\Carbon::instance($value)->format('d/m/Y');
        }

        $trimmed = trim((string) $value);

        if ($trimmed === '') {
            return null;
        }

        if (preg_match('/^\d{2}\/\d{2}\/\d{4}$/', $trimmed)) {
            return $trimmed;
        }

        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $trimmed)) {
            return \Illuminate\Support\Carbon::createFromFormat('Y-m-d', substr($trimmed, 0, 10))->format('d/m/Y');
        }

        try {
            return \Illuminate\Support\Carbon::parse($trimmed)->format('d/m/Y');
        } catch (\Throwable) {
            return $trimmed;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function normalizeProductFormDataForSave(array $data): array
    {
        foreach (['preco_compra', 'preco_custo', 'preco_venda', 'preco_atacado', 'preco_especial', 'preco_custo_anterior', 'preco_venda_anterior', 'ult_compra', 'ult_compra_anterior', 'promo_preco_venda', 'promo_preco_atacado'] as $field) {
            $data[$field] = $this->parseBrDecimal($data[$field] ?? 0, 2);
        }

        foreach (['pct_custos', 'pct_lucro', 'comissao_pct'] as $field) {
            $data[$field] = $this->parseBrDecimal($data[$field] ?? 0, 2);
        }

        foreach (['aliq_icms', 'aliq_icms_externo', 'aliq_pis', 'aliq_cofins', 'aliq_ipi', 'fcp_pct', 'mva_pct', 'reducao_base_pct', 'glp_pct', 'gnn_pct', 'gni_pct', 'issqn'] as $field) {
            $data[$field] = $this->parseBrDecimal($data[$field] ?? 0, 2);
        }

        foreach (['nutri_valor_energetico', 'nutri_carboidratos', 'nutri_proteinas', 'nutri_gorduras_totais', 'nutri_gorduras_saturadas', 'nutri_gorduras_trans', 'nutri_fibra', 'nutri_sodio'] as $field) {
            $data[$field] = $this->parseBrDecimal($data[$field] ?? 0, 1);
        }

        $data['nutri_porcao_qtd'] = max(0, min(999, (int) ($data['nutri_porcao_qtd'] ?? 0)));
        $data['nutri_medida_inteiro'] = max(0, min(99, (int) ($data['nutri_medida_inteiro'] ?? 0)));
        $data['nutri_porcao_unidade'] = in_array(($data['nutri_porcao_unidade'] ?? '0'), ['0', '1', '2'], true)
            ? (string) $data['nutri_porcao_unidade']
            : '0';
        $data['nutri_medida_fracao'] = in_array(($data['nutri_medida_fracao'] ?? '0'), ['0', '1', '2', '3', '4', '5'], true)
            ? (string) $data['nutri_medida_fracao']
            : '0';
        $medidaTipo = preg_replace('/\D/', '', (string) ($data['nutri_medida_tipo'] ?? '00')) ?? '00';
        $data['nutri_medida_tipo'] = str_pad(substr($medidaTipo, 0, 2), 2, '0', STR_PAD_LEFT);

        foreach (['mva_normal', 'icms_diferido', 'aliq_deson', 'aliq_ibs_uf', 'aliq_cbs', 'aliq_ibs_mun', 'aliq_adrem_ibs', 'aliq_adrem_cbs', 'reducao_cbs', 'reducao_ibs'] as $field) {
            $data[$field] = $this->parseBrDecimal($data[$field] ?? 0, 4);
        }

        foreach (['valor_pequena', 'valor_media', 'valor_grande'] as $field) {
            $data[$field] = $this->parseBrDecimal($data[$field] ?? 0, 4);
        }

        $data['menu_id'] = filled($data['menu_id'] ?? null) ? (int) $data['menu_id'] : null;
        $data['qtd_sabores'] = (int) ($data['qtd_sabores'] ?? 0);
        $data['tempo_espera'] = (int) ($data['tempo_espera'] ?? 0);

        $data['peso_liq'] = $this->parseBrDecimal($data['peso_liq'] ?? 0, 3);
        $data['e_medio'] = $this->parseBrDecimal($data['e_medio'] ?? 0, 3);
        $data['origem'] = (int) ($data['origem'] ?? 0);
        $data['motivo_desoneracao'] = filled($data['motivo_desoneracao'] ?? null)
            ? (int) $data['motivo_desoneracao']
            : null;
        $data['principio_ativo_id'] = filled($data['principio_ativo_id'] ?? null)
            ? (int) $data['principio_ativo_id']
            : null;

        $data['qtd_atacado'] = $this->parseBrDecimal($data['qtd_atacado'] ?? 0, 0);
        $data['estoque'] = $this->parseBrDecimal($data['estoque'] ?? 0, 3);
        $data['estoque_minimo'] = $this->parseBrDecimal($data['estoque_minimo'] ?? 0, 0);
        $data['peso_kg'] = $this->parseBrDecimal($data['peso_kg'] ?? 0, 3);

        foreach (self::DIMENSOES_EMBALAGEM as $field) {
            $dim = BrDecimal::tryParse($data[$field] ?? null, 2);
            $data[$field] = $dim !== null && $dim > 0 ? min(999999.99, $dim) : null;
        }

        if (! ($data['is_grade'] ?? false)) {
            $data['contr_est_grade'] = false;
        }

        return ProductLocalizacao::collapseFromForm($data);
    }

    protected function parseBrDecimal(mixed $value, int $decimals = 2): float
    {
        return BrDecimal::parse($value, $decimals);
    }

    protected function formatBrDecimal(mixed $value, int $decimals = 2): string
    {
        if ($value === null || $value === '') {
            return $decimals > 0 ? '0,' . str_repeat('0', $decimals) : '0';
        }

        $number = is_numeric($value) && ! is_string($value)
            ? (float) $value
            : $this->parseBrDecimal($value, $decimals);

        return number_format($number, $decimals, ',', '.');
    }

    public function cancelForm(): void
    {
        if ($this->productExitConfirmOpen) {
            return;
        }

        if ($this->productFormHasUnsavedChanges()) {
            $this->productExitConfirmOpen = true;

            return;
        }

        $this->leaveProductForm();
    }

    protected function leaveProductForm(): void
    {
        if ($this->embedsInPdv) {
            // PDV iframe: full reload obrigatório.
            $this->redirectErpAdmin($this->urlWithPdvEmbed(ProductResource::getUrl('index')));

            return;
        }

        if ($this->embedsInParentOverlay()) {
            $this->closeEmbedOverlay();

            return;
        }

        $this->redirectToErpFormReturnOr(
            $this->getProductListRedirectUrl(),
            'Produtos',
        );
    }

    protected function closePdvEmbedOverlay(): void
    {
        $this->closeEmbedOverlay();
    }

    protected function getProductListRedirectUrl(): string
    {
        return $this->urlWithPdvEmbed(ProductResource::getUrl('index'));
    }

    protected function getRedirectUrl(): string
    {
        if ($this->embedsInPdv) {
            return $this->urlWithPdvEmbed(ProductResource::getUrl('index'));
        }

        if ($this->embedsInOrcamento) {
            return ProductResource::getUrl('create') . '?orcamento=1';
        }

        if ($this->embedsInNotaFornecedor) {
            return ProductResource::getUrl('create') . '?nota_fornecedor=1';
        }

        return $this->erpFormReturnRedirectUrl($this->getProductListRedirectUrl());
    }

    protected function flashOrcamentoReturnContextAfterProductSave(): void
    {
        $returnUrl = $this->resolveErpFormReturnUrl();

        if (! ErpFormReturnUrl::isOrcamentoUrl($returnUrl)) {
            return;
        }

        $codigo = $this->record?->codigo ?? null;

        if (filled($codigo)) {
            session([ErpFormReturnUrl::SESSION_NEW_PRODUTO_CODIGO => (string) $codigo]);
        }
    }

    public function isEditingProduct(): bool
    {
        return $this instanceof EditRecord && $this->record?->exists;
    }

    public function imprimirEtiqueta(): void
    {
        if (! $this->isEditingProduct()) {
            Notification::make()
                ->title('Grave o produto antes de imprimir a etiqueta.')
                ->warning()
                ->send();

            return;
        }

        /** @var Product $product */
        $product = $this->record;

        $prefs = EtiquetasPrintPrefs::load();
        $modelo = trim((string) ($prefs['modelo'] ?? ''));
        $impressora = trim((string) ($prefs['impressora'] ?? ''));

        if ($prefs === null || $modelo === '' || $impressora === '') {
            Notification::make()
                ->title('Configure o modelo e a impressora na tela de Impressão de Etiquetas.')
                ->warning()
                ->send();

            return;
        }

        if (! in_array($modelo, ['gondola', 'gondola_50x30'], true)) {
            Notification::make()
                ->title('Configure o modelo e a impressora na tela de Impressão de Etiquetas.')
                ->warning()
                ->send();

            return;
        }

        $empresaId = $this->currentProductEmpresaId();
        $preco = app(ProductEmpresaPrecoService::class)
            ->resolvePrecoVenda($product, $empresaId > 0 ? $empresaId : null);

        $itens = [[
            'codigo' => (string) ($product->codigo ?? ''),
            'codigo_barras' => (string) ($product->codigo_barras ?? ''),
            'descricao' => (string) ($product->descricao ?? ''),
            'preco' => $preco,
            'unidade' => (string) ($product->unidade ?? 'UN'),
            'quantidade' => 1,
        ]];

        $fromRaw = TerminalFormOptions::windowsPrinterFromPorta($impressora);
        $nomeImpressora = $fromRaw ?? $impressora;
        $base = PrintFacade::targetFromTerminal(1);
        $target = new PrintTarget(
            printerName: $nomeImpressora !== '' ? $nomeImpressora : null,
            copies: 1,
            tipoImpressora: $base->tipoImpressora,
            useDeviceService: true,
        );

        if (! $target->useDeviceService || ! $target->hasPrinter()) {
            Notification::make()
                ->title('Configure o modelo e a impressora na tela de Impressão de Etiquetas.')
                ->warning()
                ->send();

            return;
        }

        $document = $modelo === 'gondola_50x30'
            ? new Gondola50x30EtiquetaPrintDocument($itens)
            : new GondolaEtiquetaPrintDocument($itens);
        $payload = $document->buildEscPosPayload($target);
        $printer = $payload['printer'] ?? null;
        $raw = $payload['raw_base64'] ?? '';

        if (! filled($printer) || $raw === '') {
            Notification::make()
                ->title('Falha ao montar ESC/POS da etiqueta.')
                ->danger()
                ->send();

            return;
        }

        $this->js(
            '(async function () {'
            .'  const printer = '.json_encode($printer).';'
            .'  const data = '.json_encode($raw).';'
            .'  try {'
            .'    if (!window.ErpDeviceService) throw new Error("Device Service indisponível.");'
            .'    const online = await window.ErpDeviceService.status();'
            .'    if (!online) throw new Error("Device Service offline.");'
            .'    await window.ErpDeviceService.printRaw(printer, data, 1);'
            .'    if (window.FilamentNotification) {'
            .'      new FilamentNotification().title("Impressão").body("Etiqueta enviada à impressora.").success().send();'
            .'    }'
            .'  } catch (e) {'
            .'    const msg = (e && e.message) ? e.message : String(e);'
            .'    if (window.FilamentNotification) {'
            .'      new FilamentNotification().title("Impressão").body(msg).danger().send();'
            .'    }'
            .'  }'
            .'})();'
        );
    }

    protected function formatProductValidationMessage(\Illuminate\Validation\ValidationException $exception): string
    {
        $labels = [
            'descricao' => 'Descrição',
            'preco_venda' => 'Preço Varejo',
            'preco_atacado' => 'Preço Atacado',
            'preco_especial' => 'Preço Especial',
            'unidade' => 'Unidade',
            'cst_icms' => 'CST ICMS',
            'cest' => 'CEST',
            'codigo_barras' => 'Código de Barras',
            'referencia' => 'Referência',
            'validade' => 'Validade',
            'lote' => 'Lote',
            'motivo_desoneracao' => 'Motivo Desoneração',
            'menu_id' => 'Menu',
            'principio_ativo_id' => 'Princípio Ativo',
        ];

        $messages = [];

        foreach ($exception->errors() as $field => $fieldMessages) {
            $label = $labels[$field] ?? str_replace('_', ' ', $field);
            $text = $fieldMessages[0] ?? '';

            if ($text === 'validation.numeric' || str_contains($text, 'validation.numeric')) {
                $messages[] = "O campo {$label} deve ser numérico.";
            } elseif (str_starts_with($text, 'validation.')) {
                $messages[] = "O campo {$label} é inválido.";
            } else {
                $messages[] = $text;
            }
        }

        return $messages[0] ?? 'Verifique os campos obrigatórios.';
    }

    protected function currentEmpresa(): ?\App\Models\Empresa
    {
        $empresaId = session('erp_empresa_id', auth()->user()?->empresa_id);

        return $empresaId ? \App\Models\Empresa::query()->find($empresaId) : null;
    }

    /**
     * Empresas que o usuário logado pode usar no seletor do cadastro de produto.
     *
     * @return \Illuminate\Support\Collection<int, \App\Models\Empresa>
     */
    /** @var \Illuminate\Support\Collection<int, \App\Models\Empresa>|null */
    protected $productFormEmpresasMemo = null;

    public function productFormEmpresas()
    {
        if ($this->productFormEmpresasMemo !== null) {
            return $this->productFormEmpresasMemo;
        }

        $user = auth()->user();
        $query = \App\Models\Empresa::query()
            ->where('ativo', true)
            ->orderBy('nome');

        if ($user instanceof \App\Models\User && ! $user->is_admin) {
            $ids = $user->accessibleEmpresaIds();
            $query->whereIn('id', $ids !== [] ? $ids : [0]);
        }

        return $this->productFormEmpresasMemo = $query->get(['id', 'nome', 'codigo']);
    }

    public function switchProductFormEmpresa(int|string|null $empresaId): void
    {
        $empresaId = (int) $empresaId;
        $user = auth()->user();
        $fromEmpresaId = $this->currentProductEmpresaId();

        if ($empresaId <= 0) {
            return;
        }

        if ($user instanceof \App\Models\User && ! $user->canAccessEmpresa($empresaId)) {
            \Filament\Notifications\Notification::make()
                ->title('Você não tem acesso a esta empresa.')
                ->danger()
                ->send();

            return;
        }

        if (! \App\Models\Empresa::query()->whereKey($empresaId)->where('ativo', true)->exists()) {
            return;
        }

        if ($fromEmpresaId === $empresaId) {
            return;
        }

        $this->switchProductFormEmpresaPrecos($fromEmpresaId, $empresaId);
        $this->productFormEmpresaId = $empresaId;

        if (! $this->isEditingProduct()) {
            $this->applyEmpresaImpostoPadraoToProductForm(notify: false);
        }
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaultProductFormData(?\App\Models\Empresa $empresa = null): array
    {
        return [
            'codigo' => Product::nextCodigo(),
            'tipo_produto' => '00',
            'grupo' => 'DIVERSOS',
            'unidade' => 'UN',
            'ncm' => '00000000',
            'ncm_descricao' => 'PRODUTO NAO ESPECIFICADO NA LISTA DE NCM',
            'preco_compra' => 0,
            'pct_custos' => 0,
            'preco_custo' => 0,
            'pct_lucro' => 0,
            'preco_venda' => 0,
            'preco_venda_anterior' => 0,
            'preco_custo_anterior' => 0,
            'e_medio' => 0,
            'ult_compra' => 0,
            'ult_compra_anterior' => 0,
            'qtd_atacado' => 0,
            'preco_atacado' => 0,
            'preco_especial' => 0,
            'localizacao' => null,
            'loc_corredor' => '',
            'loc_modulo' => '',
            'loc_prateleira' => '',
            'loc_gaveta' => '',
            'loc_legado' => null,
            'validade' => null,
            'lote' => null,
            'controla_lote_validade' => false,
            'estoque' => 0,
            'estoque_minimo' => 1,
            'peso_kg' => 0,
            'altura_cm' => '',
            'largura_cm' => '',
            'comprimento_cm' => '',
            'ativo' => true,
            'mostrar_no_app' => true,
            'is_restaurante' => false,
            'tipo_restaurante' => null,
            'menu_id' => null,
            'tipo_alimento' => null,
            'qtd_sabores' => 0,
            'valor_pequena' => 0,
            'valor_media' => 0,
            'valor_grande' => 0,
            'complemento' => null,
            'tempo_espera' => 0,
            'is_remedio' => false,
            'principio_ativo_id' => null,
            'aplicacao' => null,
            'produto_pesado' => false,
            'tem_info_nutricional' => false,
            'nutri_porcao_qtd' => 0,
            'nutri_porcao_unidade' => '0',
            'nutri_medida_inteiro' => 0,
            'nutri_medida_fracao' => '0',
            'nutri_medida_tipo' => '00',
            'nutri_valor_energetico' => 0,
            'nutri_carboidratos' => 0,
            'nutri_proteinas' => 0,
            'nutri_gorduras_totais' => 0,
            'nutri_gorduras_saturadas' => 0,
            'nutri_gorduras_trans' => 0,
            'nutri_fibra' => 0,
            'nutri_sodio' => 0,
            'comissao_pct' => 0,
            'paga_comissao' => false,
            'preco_variavel' => false,
            'is_composicao' => false,
            'is_servico' => false,
            'c_trib_nac' => null,
            'c_nbs' => null,
            'c_trib_mun' => null,
            'c_ind_op' => null,
            'is_grade' => false,
            'usa_tab_preco' => false,
            'is_combustivel' => false,
            'usa_imei' => false,
            'contr_est_grade' => false,
            'foto_path' => null,
            'promo_data_inicio' => null,
            'promo_data_fim' => null,
            'promo_preco_venda' => 0,
            'promo_preco_atacado' => 0,
            ...ProductFormValidator::fiscalDefaultsFromEmpresa($empresa),
        ];
    }
}
