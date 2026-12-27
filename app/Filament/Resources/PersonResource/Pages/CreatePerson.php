<?php

namespace App\Filament\Resources\PersonResource\Pages;

use App\Filament\Resources\PersonResource;
use App\Filament\Resources\PersonResource\Pages\Concerns\ErpPersonFormPage;
use App\Models\Person;
use App\Support\Erp\ErpAccess;
use App\Support\Erp\ErpScreen;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;

class CreatePerson extends CreateRecord
{
    use ErpPersonFormPage;

    protected static string $resource = PersonResource::class;

    public function mount(): void
    {
        ErpAccess::authorize(Auth::user(), 'pessoas.create');

        if (request()->boolean('pdv')) {
            $this->embedsInPdv = true;
        }

        if (request()->boolean('orcamento')) {
            $this->embedsInOrcamento = true;
        }

        if (request()->boolean('os_embed')) {
            $this->embedsInOsOverlay = true;
            $this->embedsInOrcamento = true;
        }

        parent::mount();

        ErpScreen::set('Cadastro de Pessoas');

        $tipo = request()->query('tipo', 'clientes');

        $flags = match ($tipo) {
            'funcionarios' => ['is_funcionario' => true],
            'fornecedores' => ['is_fornecedor' => true],
            'administradoras' => ['is_administradora' => true],
            'parceiros' => ['is_parceiro' => true],
            default => ['is_cliente' => true],
        };

        $defaults = [
            ...($this->data ?? []),
            'codigo' => Person::nextCodigo(),
            'pessoa_tipo' => Person::PESSOA_JURIDICA,
            'uf' => '',
            'regime_tributario' => '',
            'tipo_contribuinte' => 'nao_contribuinte',
            'limite_credito' => 0,
            'salario' => 0,
            'ativo' => true,
            'visita_dias' => [],
            ...$flags,
        ];

        $this->data = $defaults;
        $this->form->fill($defaults);

        $this->preencherDocumentoPrefillDoOverlay();

        $this->loadPersonContacts();
        $this->loadPersonVisitaDias();
        $this->mountPersonPhoto();
    }

    protected function afterCreate(): void
    {
        $this->commitPersonPhotoAfterSave();
        $this->syncPersonContacts($this->record);
        $this->syncPersonVisitaDias($this->record);

        if ($this->embedsInOrcamento) {
            $this->closeEmbedOverlay([
                'clienteId' => (int) $this->record->getKey(),
            ]);

            return;
        }

        $this->flashOrcamentoReturnContextAfterPersonSave();
    }

    protected function getRedirectUrl(): string
    {
        if ($this->embedsInPdv) {
            return $this->getPersonListRedirectUrl();
        }

        if ($this->embedsInOsOverlay) {
            return static::getResource()::getUrl('create') . '?tipo=clientes&orcamento=1&os_embed=1';
        }

        if ($this->embedsInOrcamento) {
            return static::getResource()::getUrl('create') . '?tipo=clientes&orcamento=1';
        }

        return $this->erpFormReturnRedirectUrl($this->getPersonListRedirectUrl());
    }

    /**
     * F7 do PDV: cadastro aberto com CPF/CNPJ já informado na pesquisa.
     * Só aplica no embed (orcamento/os_embed) para não alterar o cadastro avulso.
     */
    protected function preencherDocumentoPrefillDoOverlay(): void
    {
        if (! $this->embedsInOrcamento) {
            return;
        }

        $digits = preg_replace('/\D/', '', (string) request()->query('cpf_cnpj', '')) ?? '';

        if (! in_array(strlen($digits), [11, 14], true)) {
            return;
        }

        $formatado = strlen($digits) === 11
            ? substr($digits, 0, 3).'.'.substr($digits, 3, 3).'.'.substr($digits, 6, 3).'-'.substr($digits, 9, 2)
            : substr($digits, 0, 2).'.'.substr($digits, 2, 3).'.'.substr($digits, 5, 3).'/'.substr($digits, 8, 4).'-'.substr($digits, 12, 2);

        $this->data['cpf_cnpj'] = $formatado;
        $this->finalizarDocumentoPessoa($formatado);
        $this->form->fill($this->data);
    }
}
