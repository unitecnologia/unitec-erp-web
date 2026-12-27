<?php

namespace App\Filament\Resources\ContaPagarResource\Pages\Concerns;

use App\Support\Erp\Financeiro\PlanoContaCadastroService;
use Filament\Notifications\Notification;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

trait ManagesContaPagarPlanoContaRapido
{
    public bool $planoContaRapidoModalOpen = false;

    public bool $planoContaRapidoSalvando = false;

    /** @var array{conta_completa: string, descricao: string, dc: string} */
    public array $planoContaRapidoForm = [
        'conta_completa' => '',
        'descricao' => '',
        'dc' => '',
    ];

    public function openPlanoContaRapidoModal(): void
    {
        if (! $this->contaFormModalOpen || $this->contaFormSalvando || $this->fornecedorRapidoModalOpen) {
            return;
        }

        if (! $this->erpAuthorizeOrNotify('planos_contas.create')) {
            return;
        }

        $this->closeContaFormFornecedorLookup();
        $this->resetPlanoContaRapidoForm();
        $this->planoContaRapidoModalOpen = true;
        $this->dispatch('erp-pagar-plano-rapido-focus');
    }

    public function closePlanoContaRapidoModal(): void
    {
        $this->planoContaRapidoModalOpen = false;
        $this->planoContaRapidoSalvando = false;
        $this->resetPlanoContaRapidoForm();
    }

    public function salvarPlanoContaRapido(): void
    {
        if (! $this->planoContaRapidoModalOpen || $this->planoContaRapidoSalvando) {
            return;
        }

        if (! $this->erpAuthorizeOrNotify('planos_contas.create')) {
            return;
        }

        $this->planoContaRapidoSalvando = true;

        try {
            $data = $this->validate([
                'planoContaRapidoForm.conta_completa' => [
                    'required',
                    'string',
                    'max:80',
                    'regex:/^[0-9]+(\.[0-9]+)*$/',
                    Rule::unique('planos_contas', 'conta_completa'),
                ],
                'planoContaRapidoForm.descricao' => ['required', 'string', 'max:120'],
                'planoContaRapidoForm.dc' => ['required', Rule::in(['D', 'C'])],
            ], [
                'planoContaRapidoForm.conta_completa.required' => 'Informe a conta completa.',
                'planoContaRapidoForm.conta_completa.regex' => 'Use números separados por ponto (ex.: 1.01 ou 2.15).',
                'planoContaRapidoForm.conta_completa.unique' => 'Esta conta completa já está cadastrada.',
                'planoContaRapidoForm.dc.required' => 'Selecione Crédito ou Débito.',
            ], [
                'planoContaRapidoForm.conta_completa' => 'conta completa',
                'planoContaRapidoForm.descricao' => 'descrição',
                'planoContaRapidoForm.dc' => 'tipo',
            ])['planoContaRapidoForm'];

            $descricao = mb_strtoupper(trim((string) $data['descricao']), 'UTF-8');
            $contaCompleta = mb_strtoupper(trim((string) $data['conta_completa']), 'UTF-8');
            $dc = strtoupper((string) $data['dc']);

            if ($descricao === '') {
                $this->addError('planoContaRapidoForm.descricao', 'Informe a descrição.');

                return;
            }

            if ($contaCompleta === '') {
                $this->addError('planoContaRapidoForm.conta_completa', 'Informe a conta completa.');

                return;
            }

            $plano = app(PlanoContaCadastroService::class)->criar([
                'conta_completa' => $contaCompleta,
                'descricao' => $descricao,
                'dc' => $dc,
            ]);

            $this->contaFormPlanoContaId = (string) $plano->getKey();
            $this->resetErrorBag('contaFormPlanoContaId');
            $this->closePlanoContaRapidoModal();

            Notification::make()
                ->title('Plano de contas gravado.')
                ->success()
                ->send();
        } catch (ValidationException $e) {
            throw $e;
        } catch (UniqueConstraintViolationException $e) {
            $msg = mb_strtolower($e->getMessage(), 'UTF-8');

            if (str_contains($msg, 'conta_completa')) {
                $this->addError('planoContaRapidoForm.conta_completa', 'Esta conta completa já está cadastrada.');
            } else {
                Notification::make()
                    ->title('Não foi possível gerar o código. Tente gravar novamente.')
                    ->danger()
                    ->send();
            }
        } catch (\Throwable $e) {
            report($e);
            Notification::make()
                ->title('Não foi possível gravar o plano de contas.')
                ->danger()
                ->send();
        } finally {
            $this->planoContaRapidoSalvando = false;
        }
    }

    protected function resetPlanoContaRapidoForm(): void
    {
        $this->planoContaRapidoForm = [
            'conta_completa' => '',
            'descricao' => '',
            'dc' => '',
        ];
        $this->resetErrorBag([
            'planoContaRapidoForm.conta_completa',
            'planoContaRapidoForm.descricao',
            'planoContaRapidoForm.dc',
        ]);
    }
}
