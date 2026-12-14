<?php

namespace App\Filament\Resources\EmpresaResource\Pages;

use App\Filament\Resources\EmpresaResource;
use App\Filament\Resources\EmpresaResource\Pages\Concerns\ErpEmpresaFormPage;
use App\Models\Empresa;
use App\Models\User;
use App\Support\Erp\Boleto\BoletoContaApiDefaults;
use App\Support\Erp\Dre\DrePlanoClassificacaoPadraoService;
use App\Support\Erp\EmpresaParametros;
use App\Support\Erp\EmpresaVendaProntaBootstrap;
use App\Support\Erp\ErpOnboarding;
use App\Support\Erp\ErpScreen;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;

class CreateEmpresa extends CreateRecord
{
    use ErpEmpresaFormPage;

    protected static string $resource = EmpresaResource::class;

    public function mount(): void
    {
        parent::mount();

        ErpScreen::set(Empresa::query()->exists()
            ? 'Cadastro de Empresa'
            : 'Primeiro acesso — Cadastro de Empresa');

        $defaults = [
            ...($this->data ?? []),
            ...static::defaultEmpresaFormData(),
        ];

        $this->data = $defaults;
        $this->form->fill($defaults);
        $this->prepareEmpresaParametrosForForm();
        $this->mountEmpresaLogo();
    }

    public function cancelForm(): void
    {
        if (! Empresa::query()->exists()) {
            \Filament\Notifications\Notification::make()
                ->title('Cadastre a empresa para continuar')
                ->warning()
                ->send();

            return;
        }

        ErpScreen::set('Empresa');
        $this->redirect(EmpresaResource::getUrl('index'), navigate: true);
    }

    protected function afterCreate(): void
    {
        /** @var Empresa $empresa */
        $empresa = $this->record;
        $user = Auth::user();

        \Illuminate\Support\Facades\Cache::forget('erp.empresa.exists');

        if ($user instanceof User) {
            $user->forceFill(['empresa_id' => $empresa->id])->save();

            if (! $user->empresas()->whereKey($empresa->id)->exists()) {
                $user->empresas()->attach($empresa->id);
            }
        }

        session(['erp_empresa_id' => (int) $empresa->id]);

        // Estoque LOJA + caixa PDV + terminal Pedido + operador do usuário logado.
        EmpresaVendaProntaBootstrap::forEmpresa($empresa, $user instanceof User ? $user : null);

        // Classificações DRE iniciais seguras (não sobrescreve; não altera planos_contas).
        try {
            app(DrePlanoClassificacaoPadraoService::class)->aplicarIniciaisSeguras((int) $empresa->id);
        } catch (\Throwable $e) {
            report($e);
        }

        // Contas API Boleto (Ailos + Sicredi) já com homologação Unitec.
        // A flag "Habilitar API Boleto" permanece desligada até o cliente ativar.
        BoletoContaApiDefaults::ensureHomologContasForEmpresa($empresa);
        $this->syncEmpresaNfeEmitentes();
        $this->syncPortalContadorAposSalvar($empresa);
        EmpresaParametros::gravarAtalhoConcluirVenda(
            (int) $empresa->id,
            $this->data[EmpresaParametros::COLUMN_ATALHO_CONCLUIR_VENDA]
                ?? EmpresaParametros::ATALHO_CONCLUIR_VENDA_DEFAULT,
        );
        EmpresaParametros::gravarPerguntarImprimirPosVendaTv(
            (int) $empresa->id,
            $this->data[EmpresaParametros::COLUMN_PERGUNTAR_IMPRIMIR_POS_VENDA_TV] ?? false,
        );
        EmpresaParametros::gravarPermanecerTelaVendaAposConcluir(
            (int) $empresa->id,
            $this->data[EmpresaParametros::COLUMN_PERMANECER_TELA_VENDA_APOS_CONCLUIR] ?? false,
        );
        EmpresaParametros::gravarMonitorPedidosImprimirDuasVias(
            (int) $empresa->id,
            $this->data[EmpresaParametros::COLUMN_MONITOR_PEDIDOS_DUAS_VIAS] ?? false,
        );
        EmpresaParametros::gravarMonitorPedidosImprimirMeiaFolhaA4(
            (int) $empresa->id,
            $this->data[EmpresaParametros::COLUMN_MONITOR_PEDIDOS_MEIA_FOLHA_A4] ?? false,
        );
        EmpresaParametros::gravarPedidoExibirCabecalhoEmpresa(
            (int) $empresa->id,
            $this->data[EmpresaParametros::COLUMN_PEDIDO_CABECALHO_EMPRESA] ?? false,
        );
        EmpresaParametros::gravarForcaVendasAlterarPrecoUnitario(
            (int) $empresa->id,
            $this->data[EmpresaParametros::COLUMN_FORCA_VENDAS_ALTERAR_PRECO_UNITARIO] ?? false,
        );
        EmpresaParametros::gravarUnitecOsAlterarPrecoPeca(
            (int) $empresa->id,
            $this->data[EmpresaParametros::COLUMN_UNITEC_OS_ALTERAR_PRECO_PECA] ?? false,
        );
        EmpresaParametros::gravarSolicitarVendedorCadaVenda(
            (int) $empresa->id,
            $this->data[EmpresaParametros::COLUMN_SOLICITAR_VENDEDOR_CADA_VENDA] ?? false,
        );
        if (! filter_var($empresa->param_boleto_habilitar ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $empresa->forceFill(['param_boleto_habilitar' => false])->saveQuietly();
        }

        // Pronto para vender (não fiscal). NFC-e/certificado fica para depois.
        ErpOnboarding::complete();

        Notification::make()
            ->title('Empresa pronta para vender')
            ->body(
                'Modo não fiscal liberado: estoque LOJA, caixa PDV e operador foram criados. '.
                'Cadastre produtos e abra o PDV. NFC-e pode ser configurada depois.'
            )
            ->success()
            ->send();
    }

    protected function getRedirectUrl(): string
    {
        return filament()->getUrl();
    }
}
