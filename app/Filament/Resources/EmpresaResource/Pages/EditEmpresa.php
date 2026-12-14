<?php

namespace App\Filament\Resources\EmpresaResource\Pages;

use App\Filament\Resources\EmpresaResource;
use App\Filament\Resources\EmpresaResource\Pages\Concerns\ErpEmpresaFormPage;
use App\Models\Empresa;
use App\Support\Erp\Boleto\BoletoContaApiDefaults;
use App\Support\Erp\EmpresaParametros;
use App\Support\Erp\ErpScreen;
use Filament\Resources\Pages\EditRecord;

class EditEmpresa extends EditRecord
{
    use ErpEmpresaFormPage;

    protected static string $resource = EmpresaResource::class;

    public function mount(int | string $record): void
    {
        parent::mount($record);

        ErpScreen::set('Cadastro de Empresa');

        if (isset($this->data['codigo'])) {
            $this->data['codigo'] = (string) $this->data['codigo'];
        }

        $this->normalizeEmpresaSlugFormData();

        $this->prepareEmpresaParametrosForForm();

        if (static::normalizeOptionalCnpjRepresentante($this->data['cnpj_representante'] ?? null) === null) {
            $this->data['cnpj_representante'] = '';
            $this->form->fill($this->data);
        }

        $this->mountEmpresaLogo();

        if (filled(request()->query('tab'))) {
            $this->setActiveFormTab((string) request()->query('tab'));
        }

        if (filled(request()->query('subtab'))) {
            $this->setActiveParametrosSubTab((string) request()->query('subtab'));
        }

    }

    protected function getRedirectUrl(): string
    {
        return $this->getEmpresaListRedirectUrl();
    }

    protected function afterSave(): void
    {
        $empresa = $this->record;
        if ($empresa instanceof Empresa) {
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
        }
    }
}
