<?php

namespace App\Filament\Pages\Concerns;

use App\Filament\Resources\PersonResource;
use App\Support\Erp\ClienteFechamentoDocumento;
use App\Support\Erp\ErpScreen;
use Filament\Notifications\Notification;

/**
 * Cadastro rápido de cliente na Tela de Venda — mesmo overlay/embed da OS (?tipo=clientes&orcamento=1&os_embed=1).
 * os_embed: altura ao conteúdo (evita faixa estreita com formulário oculto).
 */
trait ManagesForcaVendasTelaVendaClienteCadastro
{
    public bool $overlayPersonOpen = false;

    public bool $finalizarConfirmCadastrarCliente = false;

    public string $finalizarClienteDocumentoPendente = '';

    public ?string $personOverlayPrefillCpfCnpj = null;

    public function getPersonOverlayUrlProperty(): string
    {
        $url = PersonResource::getUrl('create').'?tipo=clientes&orcamento=1&os_embed=1';
        $digits = preg_replace('/\D/', '', (string) ($this->personOverlayPrefillCpfCnpj ?? '')) ?? '';

        if (in_array(strlen($digits), [11, 14], true)) {
            $url .= '&cpf_cnpj='.$digits;
        }

        return $url;
    }

    public function openPessoasCadastro(): void
    {
        if (! in_array($this->etapa, ['venda', 'finalizacao'], true)) {
            Notification::make()
                ->title('Volte para a venda para cadastrar um cliente.')
                ->warning()
                ->send();

            return;
        }

        if (
            $this->descontoModalOpen
            || $this->excluirItemModalOpen
            || $this->fvImportarOrcamentoOpen
            || $this->fvListarVendasOpen
            || $this->tabPrecoItemModalOpen
            || $this->margemModalOpen
            || $this->observacaoPedidoModalOpen
            || $this->observacaoClienteModalOpen
            || $this->fvSairConfirmOpen
            || $this->finalizarConfirmCadastrarCliente
            || $this->overlayPersonOpen
            || $this->overlayProductOpen
        ) {
            return;
        }

        ErpScreen::set('Cadastro de Pessoas');
        $this->personOverlayPrefillCpfCnpj = null;
        $this->overlayProductOpen = false;
        $this->overlayPersonOpen = true;
    }

    public function closePersonOverlay(): void
    {
        if (! $this->overlayPersonOpen) {
            return;
        }

        $this->overlayPersonOpen = false;
        $this->personOverlayPrefillCpfCnpj = null;
        ErpScreen::set('Tela de Venda');
        $this->dispatch($this->etapa === 'finalizacao' ? 'erp-fv-fin-focus-cliente' : 'fv-tela-venda-focus-cliente');
    }

    public function applyOverlayPersonSaved(int $clienteId): void
    {
        $this->overlayPersonOpen = false;
        $this->personOverlayPrefillCpfCnpj = null;
        $this->finalizarClienteDocumentoPendente = '';
        ErpScreen::set('Tela de Venda');

        if ($clienteId <= 0) {
            $this->dispatch($this->etapa === 'finalizacao' ? 'erp-fv-fin-focus-cliente' : 'fv-tela-venda-focus-cliente');

            return;
        }

        // Mesma seleção da pesquisa: preserva itens, descontos, vendedor e demais dados.
        // Sem skipRender: o remorph remove o iframe do cadastro neste mesmo request.
        $this->selecionarCliente($clienteId);
    }

    /**
     * Enter no fechamento com CPF/CNPJ: seleciona se existir; senão valida e oferece cadastro.
     */
    public function pesquisarClienteFinalizarPorDocumento(string $termo): void
    {
        if ($this->etapa !== 'finalizacao') {
            return;
        }

        $analise = app(ClienteFechamentoDocumento::class)->analisar($termo);

        if ($analise['status'] === 'incompleto') {
            $this->dispatch('erp-fv-fin-focus-cliente');

            return;
        }

        if ($analise['status'] === 'encontrado' && $analise['cliente']) {
            $this->selecionarCliente((int) $analise['cliente']->id);

            return;
        }

        $this->clienteBusca = $analise['digits'];
        $this->dispatch('erp-fv-fin-cliente-synced', value: $analise['digits']);

        if ($analise['status'] === 'ja_cadastrado' || $analise['status'] === 'invalido') {
            Notification::make()
                ->title($analise['status'] === 'invalido' ? (string) $analise['mensagem'] : 'Documento já cadastrado.')
                ->body($analise['status'] === 'ja_cadastrado' ? (string) $analise['mensagem'] : $analise['digits'])
                ->warning()
                ->send();
            $this->dispatch('erp-fv-fin-focus-cliente');

            return;
        }

        $this->finalizarClienteDocumentoPendente = $analise['digits'];
        $this->finalizarConfirmCadastrarCliente = true;
        $this->dispatch('erp-fv-fin-cadastro-cliente-opened');
    }

    public function confirmarCadastrarClienteFinalizar(): void
    {
        if (! $this->finalizarConfirmCadastrarCliente) {
            return;
        }

        $digits = preg_replace('/\D/', '', $this->finalizarClienteDocumentoPendente) ?? '';
        $this->finalizarConfirmCadastrarCliente = false;

        if (! in_array(strlen($digits), [11, 14], true)) {
            $this->finalizarClienteDocumentoPendente = '';
            $this->dispatch('erp-fv-fin-focus-cliente');

            return;
        }

        $this->openPessoasCadastro();
        $this->personOverlayPrefillCpfCnpj = $digits;
    }

    public function cancelarCadastrarClienteFinalizar(): void
    {
        if (! $this->finalizarConfirmCadastrarCliente) {
            return;
        }

        $this->finalizarConfirmCadastrarCliente = false;
        $this->finalizarClienteDocumentoPendente = '';
        $this->dispatch('erp-fv-fin-focus-cliente');
    }
}
