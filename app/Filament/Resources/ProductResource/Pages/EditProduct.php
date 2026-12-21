<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Pages\Concerns\ErpProductFormPage;
use App\Models\Product;
use App\Support\Erp\ErpFormReturnUrl;
use App\Support\Erp\ErpScreen;
use App\Support\Erp\ProductListReturnContext;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditProduct extends EditRecord
{
    use ErpProductFormPage;

    protected static string $resource = ProductResource::class;

    public function mount(int | string $record): void
    {
        if (request()->boolean('pdv')) {
            $this->embedsInPdv = true;
        }

        parent::mount($record);

        if ($this->isMainProductListReturn()) {
            ProductListReturnContext::rememberFromRequest();
        }

        ErpScreen::set('Cadastro de Produtos');
        $this->ensureProductFormEmpresaId();

        // Um único format+fill (evita syncProductFormData + fill duplicados na abertura).
        $this->data = $this->formatProductFormDataForDisplay($this->form->getState());
        $this->applyEmpresaPrecosToFormData($this->record);
        $this->hydrateNcmDescricaoFromCatalog(fillForm: false);
        $this->form->fill($this->data);
        $this->refreshProductFotoPreviewUrl();
        $this->mountProductPhoto();
        $this->captureLastSavedProductPrices($this->record instanceof Product ? $this->record : null);

        // Tab preço / grade / etc. sob demanda; aba ativa (padrão Estoque) carrega só o necessário.
        $this->ensureProductTabPayload($this->activeFormTab);

        $this->captureProductFormBaseline();
    }

    protected function getHeaderActions(): array
    {
        return [];
    }

    protected function getRedirectUrl(): string
    {
        if ($this->embedsInPdv) {
            return $this->urlWithPdvEmbed(ProductResource::getUrl('index'));
        }

        if ($this->isMainProductListReturn() && $this->record instanceof Product) {
            return ProductListReturnContext::exactFilterUrl(
                (int) $this->record->id,
                (string) $this->record->codigo,
                (bool) $this->record->ativo,
                (string) ($this->record->codigo_barras ?? ''),
            );
        }

        return $this->erpFormReturnRedirectUrl($this->getProductListRedirectUrl());
    }

    protected function afterSave(): void
    {
        $this->syncProductChildRecords($this->record);

        if ($this->record instanceof Product) {
            // Um único uso do record já persistido — evita 2× fresh().
            app(\App\Support\Erp\ProductLoteService::class)->garantirLoteInicial($this->record);
        }

        $returnToMainList = $this->isMainProductListReturn();

        if (! $returnToMainList) {
            // Sem syncProductFormData completo (getState + fill + reservas sempre).
            $this->refreshProductFormAfterSave();

            if ($this->record instanceof Product && $this->activeFormTab === 'lotes') {
                $this->loadProductLotes($this->record);
            }
        } elseif ($this->record instanceof Product) {
            ProductListReturnContext::flashSavedProduct([
                'id' => (int) $this->record->id,
                'codigo' => (string) $this->record->codigo,
                'codigo_barras' => (string) ($this->record->codigo_barras ?? ''),
                'ativo' => (bool) $this->record->ativo,
            ]);
        }

        Notification::make()
            ->title('Produto gravado com sucesso.')
            ->success()
            ->send();

        $this->flashOrcamentoReturnContextAfterProductSave();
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
        if ($this->isMainProductListReturn()) {
            ProductListReturnContext::markReturning();
            $this->redirectErpAdmin(ProductListReturnContext::redirectUrlAfterCancel());

            return;
        }

        parent::leaveProductForm();
    }

    protected function isMainProductListReturn(): bool
    {
        if ($this->embedsInPdv || $this->embedsInOrcamento || $this->embedsInNotaFornecedor || $this->embedsInOsOverlay) {
            return false;
        }

        $returnUrl = $this->resolveErpFormReturnUrl();

        if (ErpFormReturnUrl::isOrcamentoUrl($returnUrl) || ErpFormReturnUrl::isMonitorUrl($returnUrl)) {
            return false;
        }

        return true;
    }
}
