<?php

namespace App\Filament\Resources\NfeResource\Pages;

use App\Filament\Concerns\EmbedsInPdvOverlay;
use App\Filament\Concerns\InteractsWithErpListPage;
use App\Filament\Concerns\InteractsWithErpPermissions;
use App\Filament\Concerns\InteractsWithLocalClienteSearchLookup;
use App\Filament\Resources\NfeResource;
use App\Filament\Resources\NfeResource\Pages\Concerns\ManagesNfeAjusteModal;
use App\Filament\Resources\NfeResource\Pages\Concerns\ManagesNfeCancelamento;
use App\Filament\Resources\NfeResource\Pages\Concerns\ManagesNfeCartaCorrecao;
use App\Filament\Resources\NfeResource\Pages\Concerns\ManagesNfeCceDispatch;
use App\Filament\Resources\NfeResource\Pages\Concerns\ManagesNfeContadorEmail;
use App\Filament\Resources\NfeResource\Pages\Concerns\ManagesNfeTransportadoraXml;
use App\Filament\Resources\NfeResource\Pages\Concerns\ManagesNfeDanfeEmail;
use App\Filament\Resources\NfeResource\Pages\Concerns\ManagesNfeDuplicacao;
use App\Filament\Resources\NfeResource\Pages\Concerns\ManagesNfeEmissaoModal;
use App\Filament\Resources\NfeResource\Pages\Concerns\ManagesNfeEspelhoModal;
use App\Filament\Resources\NfeResource\Pages\Concerns\ManagesNfeHistoricoModal;
use App\Filament\Resources\NfeResource\Pages\Concerns\ManagesNfeImportacao;
use App\Filament\Resources\NfeResource\Pages\Concerns\ManagesNfeInutilizacao;
use App\Filament\Resources\NfeResource\Pages\Concerns\ManagesNfeRelatorio;
use App\Filament\Resources\TransportadoraResource\Pages\Concerns\ManagesTransportadoraFormModal;
use App\Livewire\Erp\NfeListTable;
use App\Models\DevolucaoCompra;
use App\Models\Empresa;
use App\Models\Nfe;
use App\Models\OperacaoFiscal;
use App\Models\OrdemServico;
use App\Models\OutrasSaidaMovimento;
use App\Models\PdvVenda;
use App\Models\Person;
use App\Models\Transportadora;
use App\Models\Venda;
use App\Models\VendasParametro;
use App\Support\Erp\EmpresaParametros;
use App\Support\Erp\ErpScreen;
use App\Support\Erp\ErpTimezone;
use App\Support\Erp\Nfe\NfeClienteCadastro;
use App\Support\Erp\Nfe\NfeDevolucaoCompraService;
use App\Support\Erp\Nfe\NfeListStatusCounts;
use App\Support\Erp\Nfe\NfeOrdemServicoService;
use App\Support\Erp\Nfe\NfePdvVendaService;
use App\Support\Erp\Nfe\NfeVendaMercadoriaService;
use App\Support\Erp\Pdv\PdvNfeModelo55;
use App\Support\Erp\Os\OrdemServicoRetorno;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Url;

class ListNfes extends ListRecords
{
    use EmbedsInPdvOverlay;
    use InteractsWithErpListPage;
    use InteractsWithErpPermissions;
    use InteractsWithLocalClienteSearchLookup {
        InteractsWithLocalClienteSearchLookup::updatedLocalSearch as protected updatedLocalSearchFromClienteLookup;
    }
    use ManagesNfeEmissaoModal;
    use ManagesNfeAjusteModal;
    use ManagesNfeDanfeEmail;
    use ManagesNfeEspelhoModal;
    use ManagesNfeImportacao;
    use ManagesNfeCancelamento;
    use ManagesNfeDuplicacao;
    use ManagesNfeCartaCorrecao;
    use ManagesNfeCceDispatch;
    use ManagesNfeInutilizacao;
    use ManagesNfeHistoricoModal;
    use ManagesNfeRelatorio;
    use ManagesNfeContadorEmail;
    use ManagesNfeTransportadoraXml;
    use ManagesTransportadoraFormModal;

    protected static string $resource = NfeResource::class;

    protected static ?string $title = '';

    #[Url(as: 'q')]
    public string $localSearch = '';

    #[Url(as: 'campo')]
    public string $searchColumn = 'cliente';

    /** @var list<string> */
    public array $searchFieldsActive = ['cliente', 'data_emissao'];

    /** @var array<string, string> */
    public array $localSearchByField = [];

    public string $clienteFilter = 'todos';

    public string $localSearchDe = '';

    public string $localSearchAte = '';

    #[Url(as: 'status')]
    public string $statusFilter = 'todas';

    public function mount(): void
    {
        parent::mount();

        ErpScreen::set('NF-e');

        $this->statusFilter = $this->normalizeStatusFilter($this->statusFilter);
        $this->searchFieldsActive = $this->ensureTwoSearchFields($this->normalizedSearchFieldsActive());
        $this->searchColumn = $this->searchFieldsActive[array_key_last($this->searchFieldsActive)] ?? 'cliente';
        $this->hydrateLocalSearchByFieldFromLegacy();

        if ($this->activeDateSearchColumn() !== null) {
            $this->applyCurrentMonthDateFilter();
        }

        $movimentoId = (int) request()->query('outras_saida_movimento', 0);
        if ($movimentoId > 0) {
            $this->abrirNfeDeOutrasSaida($movimentoId);

            return;
        }

        $devolucaoCompraId = (int) request()->query('devolucao_compra_id', 0);
        if ($devolucaoCompraId > 0) {
            $this->abrirNfeDeDevolucaoCompra($devolucaoCompraId);

            return;
        }

        $pdvOverlayVendaId = (int) request()->query('pdv_venda_id', 0);
        if (request()->boolean('pdv') && $pdvOverlayVendaId > 0) {
            $this->abrirNfeDePdvVenda($pdvOverlayVendaId);

            return;
        }

        // Fatia 4B1: reabrir NF-e aberta existente (não cria rascunho).
        $nfeId = (int) request()->query('nfe_id', 0);
        if ($nfeId > 0) {
            $this->abrirNfeExistentePorId($nfeId);

            return;
        }

        if (PdvNfeModelo55::operadorSomentePdvNfe()) {
            $pdvVendaIdSomente = (int) request()->query('pdv_venda_id', 0);
            if ($pdvVendaIdSomente > 0) {
                $this->abrirNfeDePdvVenda($pdvVendaIdSomente);

                return;
            }

            Notification::make()
                ->title('Acesso restrito à NF-e da venda do PDV.')
                ->warning()
                ->send();

            return;
        }

        $vendaId = (int) request()->query('venda_id', 0);
        if ($vendaId > 0) {
            $emitenteId = (int) request()->query('empresa_emitente_id', 0);
            $this->abrirNfeDeVendaMercadoria($vendaId, $emitenteId > 0 ? $emitenteId : null);

            return;
        }

        $pdvVendaId = (int) request()->query('pdv_venda_id', 0);
        if ($pdvVendaId > 0) {
            $this->abrirNfeDePdvVenda($pdvVendaId);

            return;
        }

        $ordemServicoId = (int) request()->query('ordem_servico_id', 0);
        if ($ordemServicoId > 0) {
            if (OrdemServicoRetorno::solicitadoNaRequisicao()) {
                $this->nfeRetornoOsId = $ordemServicoId;
            }

            $this->abrirNfeDeOrdemServico($ordemServicoId);
        }
    }

    protected static function erpListPageClass(): string
    {
        return 'erp-nfe-page';
    }

    public function getPageClasses(): array
    {
        $classes = [
            ...parent::getPageClasses(),
            'erp-list-page',
            static::erpListPageClass(),
            ...$this->erpListExtraPageClasses(),
        ];

        if ($this->embedsInPdv) {
            $classes[] = 'erp-pdv-embed';
        }

        return $classes;
    }

    /**
     * A grade é renderizada pelo Livewire filho {@see NfeListTable}.
     * Evita o EmbeddedTable Filament (HTML pesado + mountTableAction por célula).
     */
    public function mountInteractsWithTable(): void
    {
    }

    private function abrirNfeDeOutrasSaida(int $movimentoId): void
    {
        $empresaId = \App\Support\Erp\ErpContext::currentEmpresaId();

        $movimento = OutrasSaidaMovimento::query()
            ->with('itens')
            ->whereKey($movimentoId)
            ->when($empresaId, fn (Builder $query, int $id) => $query->where('empresa_id', $id))
            ->first();

        if (! $movimento) {
            Notification::make()
                ->title('Movimento de saída não encontrado.')
                ->warning()
                ->send();

            return;
        }

        $rows = $movimento->itens
            ->filter(fn ($item): bool => (int) ($item->product_id ?? 0) > 0)
            ->map(fn ($item): array => [
                'product_id' => (int) $item->product_id,
                'quantidade' => (float) $item->qtd,
                'valor_unitario' => (float) $item->preco,
                'descricao' => (string) ($item->produto_descricao ?? ''),
            ])
            ->values()
            ->all();

        if ($rows === []) {
            Notification::make()
                ->title('O movimento não possui itens vinculados a produtos.')
                ->body('Abra o movimento e grave novamente após incluir os produtos.')
                ->warning()
                ->send();

            return;
        }

        $this->createNfe();

        $perda = $movimento->tipo_movimento === 'perda';
        $empresa = $empresaId ? Empresa::query()->find($empresaId) : null;

        if ($perda) {
            $cnpjEmpresa = preg_replace('/\D/', '', (string) ($empresa?->cnpj ?? '')) ?: '';
            $destinatarioProprio = $cnpjEmpresa === ''
                ? null
                : Person::query()
                    ->whereRaw("REPLACE(REPLACE(REPLACE(cpf_cnpj, '.', ''), '/', ''), '-', '') = ?", [$cnpjEmpresa])
                    ->first();

            if (! $destinatarioProprio) {
                $this->closeNfeModal();
                Notification::make()
                    ->title('Não é possível emitir a NF-e de perda para outro destinatário.')
                    ->body('Cadastre a própria empresa em Pessoas com o mesmo CNPJ da empresa para usar como destinatário da NF-e de perda.')
                    ->danger()
                    ->send();

                return;
            }

            $this->nfeForm['cliente_id'] = (string) $destinatarioProprio->id;
            $this->updatedNfeFormClienteId();
        } elseif ($movimento->fornecedor_id) {
            $this->nfeForm['cliente_id'] = (string) $movimento->fornecedor_id;
            $this->updatedNfeFormClienteId();
        }

        $this->nfeForm['numero_pedido'] = (string) $movimento->numero;
        $this->nfeForm['data_emissao'] = $movimento->data?->format('Y-m-d') ?? ErpTimezone::today();
        $this->nfeForm['data_saida'] = $movimento->data?->format('Y-m-d') ?? ErpTimezone::today();

        if ($perda && $empresaId) {
            $cfop = OperacaoFiscal::forEmpresa($empresaId)->cfopSaidaPerda(false);

            if ($cfop) {
                $this->nfeForm['natureza_operacao'] = \App\Models\Cfop::formatNaturezaLabel($cfop);

                foreach ($rows as $index => $row) {
                    $rows[$index]['cfop'] = (string) $cfop;
                }
            }
        }

        $observacao = trim((string) ($movimento->observacoes ?? ''));
        $origem = 'NF-e originada da saída de estoque nº '.ltrim((string) $movimento->numero, '0').'.';
        $this->nfeForm['obs_contribuinte'] = trim($observacao === '' ? $origem : $origem.' '.$observacao);

        $this->nfeModalRows = $rows;
        $this->recalculateNfeTotais();
        $this->dispatch('erp-nfe-focus-item-codigo');
    }

    private function abrirNfeDeDevolucaoCompra(int $devolucaoCompraId): void
    {
        $empresaId = \App\Support\Erp\ErpContext::currentEmpresaId();

        $devolucao = DevolucaoCompra::query()
            ->with(['itens.product', 'compra', 'fornecedor', 'empresa'])
            ->whereKey($devolucaoCompraId)
            ->when($empresaId, fn (Builder $query, int $id) => $query->where('empresa_id', $id))
            ->first();

        if (! $devolucao) {
            Notification::make()
                ->title('Devolução de compra não encontrada.')
                ->warning()
                ->send();

            return;
        }

        $service = app(NfeDevolucaoCompraService::class);
        $aberta = $service->nfeAberta($devolucao);

        if ($aberta) {
            $nfe = Nfe::query()
                ->with(['cliente', 'transportadora', 'itens.product', 'faturas', 'referencias', 'empresa', 'venda', 'devolucaoCompra.compra'])
                ->find($aberta->id);

            if ($nfe) {
                $this->loadNfeIntoModal($nfe);

                $finalizada = $devolucao->situacao === DevolucaoCompra::SITUACAO_FINALIZADA;
                $confere = ! $finalizada || $service->motivoDesatualizado($nfe, $devolucao) === null;

                if (! $finalizada) {
                    Notification::make()
                        ->title('Devolução não finalizada.')
                        ->body('O rascunho segue vinculado, mas só poderá ser transmitido depois de finalizar a devolução novamente.')
                        ->warning()
                        ->send();
                } elseif (! $confere) {
                    // Rascunho ficou defasado (devolução reaberta e alterada): usa os itens atuais da devolução.
                    try {
                        $payload = $service->montarPayload($devolucao);
                        $this->nfeModalRows = $payload['rows'];
                        // Tipo (troca em garantia) muda finalidade/CFOP/natureza; observação refaz a origem.
                        $this->nfeForm['finalidade'] = $payload['finalidade'];
                        $this->nfeForm['natureza_operacao'] = $payload['natureza_operacao'];
                        $this->nfeForm['obs_contribuinte'] = mb_strtoupper((string) $payload['obs_contribuinte'], 'UTF-8');
                        $this->recalculateNfeTotais();

                        Notification::make()
                            ->title('Itens do rascunho atualizados.')
                            ->body('A devolução foi alterada depois que o rascunho foi criado. Os itens foram refeitos conforme a devolução atual; revise antes de transmitir.')
                            ->warning()
                            ->send();
                    } catch (\Throwable $exception) {
                        $this->closeNfeModal();

                        Notification::make()
                            ->title('Rascunho divergente da devolução.')
                            ->body($exception->getMessage())
                            ->warning()
                            ->send();

                        return;
                    }
                } else {
                    Notification::make()
                        ->title('NF-e de devolução reaberta.')
                        ->body('Já existia um rascunho aberto. Revise os dados e transmita a nota.')
                        ->success()
                        ->send();
                }

                $this->dispatch('erp-nfe-focus-item-codigo');

                return;
            }
        }

        try {
            $payload = $service->montarPayload($devolucao);

            $this->createNfe();

            $this->nfeModalDevolucaoCompraId = (int) $payload['devolucao_compra_id'];
            $this->nfeForm['cliente_id'] = (string) $payload['cliente_id'];
            $this->updatedNfeFormClienteId();
            $this->nfeForm['finalidade'] = $payload['finalidade'];
            $this->nfeForm['movimento'] = $payload['movimento'];
            $this->nfeForm['numero_pedido'] = $payload['numero_pedido'];
            $this->nfeForm['natureza_operacao'] = $payload['natureza_operacao'];
            $this->nfeForm['data_emissao'] = $payload['data_emissao'];
            $this->nfeForm['data_saida'] = $payload['data_saida'];
            $this->nfeForm['obs_contribuinte'] = mb_strtoupper((string) $payload['obs_contribuinte'], 'UTF-8');

            foreach ($payload['referencias'] as $referencia) {
                $chave = trim((string) ($referencia['referencia'] ?? ''));

                if ($chave !== '') {
                    $this->nfeModalReferencias[] = ['referencia' => $chave];
                }
            }

            $this->nfeModalRows = $payload['rows'];
            $this->recalculateNfeTotais();
        } catch (\Throwable $exception) {
            $this->closeNfeModal();

            Notification::make()
                ->title('Não foi possível preparar a NF-e de devolução.')
                ->body($exception->getMessage())
                ->warning()
                ->send();

            return;
        }

        // saveNfe no mount quebra o layout Livewire (MissingLayoutException).
        // Grava o rascunho no próximo request e recarrega o modal do banco.
        $this->js('queueMicrotask(() => $wire.saveNfeDraftFromMount())');

        Notification::make()
            ->title('NF-e de devolução preparada.')
            ->body('Revise os dados e transmita a nota.')
            ->success()
            ->send();

        $this->dispatch('erp-nfe-focus-item-codigo');
    }

    /**
     * Fatia 4B1: reabre NF-e aberta existente (deep link ?nfe_id=).
     * Não cria rascunho; não altera a listagem multiempresa.
     */
    public function abrirNfeExistentePorId(int $nfeId): void
    {
        if ($nfeId <= 0) {
            Notification::make()
                ->title('NF-e inválida.')
                ->warning()
                ->send();

            return;
        }

        $nfe = Nfe::query()
            ->with(['cliente', 'transportadora', 'itens.product', 'faturas', 'referencias', 'empresa', 'venda.forcaVendasOrder'])
            ->find($nfeId);

        if (PdvNfeModelo55::operadorSomentePdvNfe()) {
            $pdvEsperado = (int) request()->query('pdv_venda_id', 0);

            if (! PdvNfeModelo55::nfeAutorizadaParaOperadorPdv($nfe, $pdvEsperado > 0 ? $pdvEsperado : null)) {
                Notification::make()
                    ->title('Esta NF-e não pertence à venda autorizada do PDV.')
                    ->warning()
                    ->send();

                return;
            }
        }

        if (! $nfe) {
            Notification::make()
                ->title('NF-e não encontrada.')
                ->warning()
                ->send();

            return;
        }

        if ($nfe->status !== Nfe::STATUS_ABERTA) {
            Notification::make()
                ->title('Somente NF-e aberta pode ser reaberta por este caminho.')
                ->body('Status atual: '.(Nfe::statusLabels()[$nfe->status] ?? $nfe->status).'.')
                ->warning()
                ->send();

            return;
        }

        if (! $nfe->venda_id) {
            Notification::make()
                ->title('NF-e sem venda vinculada.')
                ->body('Este caminho de reabertura exige vínculo com uma venda.')
                ->warning()
                ->send();

            return;
        }

        $empresaLogadaId = (int) (\App\Support\Erp\ErpContext::currentEmpresaId() ?? 0);
        $venda = $nfe->venda ?? Venda::query()->with('forcaVendasOrder')->find((int) $nfe->venda_id);

        if (! $venda) {
            Notification::make()
                ->title('Venda vinculada à NF-e não encontrada.')
                ->warning()
                ->send();

            return;
        }

        $vendaEmpresaId = (int) ($venda->forcaVendasOrder?->empresa_id ?? $venda->empresa_id ?? 0);

        if ($empresaLogadaId <= 0 || $vendaEmpresaId !== $empresaLogadaId) {
            Notification::make()
                ->title('NF-e não pertence a uma venda da empresa logada.')
                ->warning()
                ->send();

            return;
        }

        $nfeEmpresaId = (int) ($nfe->empresa_id ?? 0);
        $user = Auth::user();

        if ($nfeEmpresaId <= 0 || ! $user instanceof \App\Models\User) {
            Notification::make()
                ->title('Não foi possível validar o acesso à empresa da NF-e.')
                ->warning()
                ->send();

            return;
        }

        $acessiveis = array_map('intval', $user->accessibleEmpresaIds());

        if (! in_array($nfeEmpresaId, $acessiveis, true)) {
            Notification::make()
                ->title('Sem acesso à empresa emitente desta NF-e.')
                ->warning()
                ->send();

            return;
        }

        if ($nfeEmpresaId !== $empresaLogadaId) {
            $resolver = app(\App\Support\Erp\Nfe\NfeMonitorEmitenteResolver::class);
            $matriz = \App\Support\Erp\ErpContext::currentEmpresa();

            if (! $resolver->emitentePermitida($nfeEmpresaId, $matriz, $user)) {
                Notification::make()
                    ->title('Empresa emitente não autorizada para esta Matriz.')
                    ->body('A NF-e pertence a uma empresa que não está liberada como emitente no Monitor.')
                    ->warning()
                    ->send();

                return;
            }
        }

        $this->loadNfeIntoModal($nfe);
        $this->dispatch('erp-nfe-focus-item-codigo');
    }

    /**
     * Abre o modal de NF-e a partir de uma venda do Monitor.
     *
     * @param  int|null  $empresaEmitenteId  Emitente autorizada (Fatia 3A). Null = fluxo antigo (sessão).
     */
    public function abrirNfeDeVendaMercadoria(int $vendaId, ?int $empresaEmitenteId = null): void
    {
        $empresaId = \App\Support\Erp\ErpContext::currentEmpresaId();

        $venda = Venda::query()
            ->with(['itens.product', 'cliente', 'vendedor', 'forcaVendasOrder.pedido'])
            ->whereKey($vendaId)
            ->when(
                $empresaId,
                fn (Builder $query, int $id) => $query->whereHas(
                    'forcaVendasOrder',
                    fn (Builder $q) => $q->where('empresa_id', $id),
                ),
            )
            ->first();

        if (! $venda) {
            Notification::make()
                ->title('Venda não encontrada.')
                ->warning()
                ->send();

            return;
        }

        $emitente = null;

        if ($empresaEmitenteId !== null && $empresaEmitenteId > 0) {
            $resolver = app(\App\Support\Erp\Nfe\NfeMonitorEmitenteResolver::class);
            $matriz = \App\Support\Erp\ErpContext::currentEmpresa();

            if (! $resolver->emitentePermitida($empresaEmitenteId, $matriz, \Illuminate\Support\Facades\Auth::user())) {
                Notification::make()
                    ->title('Empresa emitente inválida ou não autorizada.')
                    ->body('A emitente informada não está liberada para este usuário nesta Matriz.')
                    ->warning()
                    ->send();

                return;
            }

            $emitente = Empresa::query()->find($empresaEmitenteId);

            if (! $emitente || ! $emitente->ativo) {
                Notification::make()
                    ->title('Empresa emitente inválida ou inativa.')
                    ->warning()
                    ->send();

                return;
            }
        }

        try {
            $permitirCf = EmpresaParametros::permitirIniciarNfeConsumidorFinal()
                && NfeClienteCadastro::ehConsumidorFinalParaBloqueioNfe($venda->cliente);
            $payload = app(NfeVendaMercadoriaService::class)->montarPayload($venda, $emitente, $permitirCf);

            $this->createNfe($emitente?->id);

            $this->nfeModalVendaId = (int) $payload['venda_id'];
            $this->nfeForm['cliente_id'] = (string) $payload['cliente_id'];
            $this->updatedNfeFormClienteId();
            $this->nfeForm['finalidade'] = $payload['finalidade'];
            $this->nfeForm['movimento'] = $payload['movimento'];
            $this->nfeForm['numero_pedido'] = $payload['numero_pedido'];
            $this->nfeForm['natureza_operacao'] = $payload['natureza_operacao'];
            $this->nfeForm['data_emissao'] = $payload['data_emissao'];
            $this->nfeForm['data_saida'] = $payload['data_saida'];
            $this->nfeForm['forma_pgto'] = $payload['forma_pgto'];
            $this->nfeForm['meio_pgto'] = $payload['meio_pgto'];
            $this->nfeForm['obs_contribuinte'] = mb_strtoupper((string) $payload['obs_contribuinte'], 'UTF-8');
            $this->nfeModalFaturas = $payload['faturas'];
            $this->nfeModalRows = $payload['rows'];
            $this->aplicarTransporteDePedidoFv(is_array($payload['transporte'] ?? null) ? $payload['transporte'] : null);
            $this->recalculateNfeTotais();
        } catch (\Throwable $exception) {
            $this->closeNfeModal();

            Notification::make()
                ->title('Não foi possível preparar a NF-e de venda.')
                ->body($exception->getMessage())
                ->warning()
                ->send();

            return;
        }

        // saveNfe no mount quebra o layout Livewire (MissingLayoutException).
        // Grava o rascunho no próximo request e recarrega o modal do banco.
        $this->js('queueMicrotask(() => $wire.saveNfeDraftFromMount())');

        Notification::make()
            ->title('NF-e de venda preparada.')
            ->body('Revise os dados e transmita a nota.')
            ->success()
            ->send();

        $this->dispatch('erp-nfe-focus-item-codigo');
    }

    /**
     * PDV: abre a tela de NF-e da retaguarda já preenchida com a venda.
     * A venda só é concluída depois da transmissão.
     */
    public function abrirNfeDePdvVenda(int $pdvVendaId): void
    {
        $empresaId = \App\Support\Erp\ErpContext::currentEmpresaId();

        $pdvVenda = PdvVenda::query()
            ->with(['itens.product', 'pagamentos', 'person', 'venda', 'sessao'])
            ->whereKey($pdvVendaId)
            ->when(
                $empresaId,
                fn (Builder $query, int $id) => $query->whereHas(
                    'sessao',
                    fn (Builder $sessao) => $sessao->where('empresa_id', $id),
                ),
            )
            ->first();

        if (! $pdvVenda) {
            Notification::make()
                ->title('Venda do PDV não encontrada.')
                ->warning()
                ->send();

            return;
        }

        if (PdvNfeModelo55::operadorSomentePdvNfe()
            && ! PdvNfeModelo55::vendaPdvAutorizadaParaOperador($pdvVenda)) {
            Notification::make()
                ->title('Esta venda do PDV não está autorizada para o operador.')
                ->warning()
                ->send();

            return;
        }

        $existente = PdvNfeModelo55::nfeAtivaDaVendaPdv($pdvVenda);

        if ($existente) {
            if ($existente->status === Nfe::STATUS_ABERTA) {
                $existente->load(['cliente', 'transportadora', 'itens.product', 'faturas', 'referencias', 'empresa', 'venda']);
                $this->highlightedRecordId = (int) $existente->id;
                $this->loadNfeIntoModal($existente);

                Notification::make()
                    ->title('NF-e da venda reaberta.')
                    ->body('Revise os dados e transmita a nota.')
                    ->info()
                    ->send();

                return;
            }

            Notification::make()
                ->title('Esta venda já possui NF-e nº '.ltrim((string) $existente->numero, '0').'.')
                ->body('Não é possível emitir outra nota para a mesma venda.')
                ->warning()
                ->send();

            return;
        }

        try {
            $payload = app(NfePdvVendaService::class)->montarPayload($pdvVenda);

            $this->createNfe();

            $this->nfeModalVendaId = (int) $payload['venda_id'];
            $this->nfeModalPdvVendaId = (int) $payload['pdv_venda_id'];
            $this->nfeModalOrigemPdv = true;
            $this->nfeForm['cliente_id'] = (string) $payload['cliente_id'];
            $this->updatedNfeFormClienteId();
            $this->nfeForm['finalidade'] = $payload['finalidade'];
            $this->nfeForm['movimento'] = $payload['movimento'];
            $this->nfeForm['numero_pedido'] = $payload['numero_pedido'];
            $this->nfeForm['natureza_operacao'] = $payload['natureza_operacao'];
            $this->nfeForm['data_emissao'] = $payload['data_emissao'];
            $this->nfeForm['data_saida'] = $payload['data_saida'];
            $this->nfeForm['forma_pgto'] = $payload['forma_pgto'];
            $this->nfeForm['meio_pgto'] = $payload['meio_pgto'];
            $this->nfeForm['obs_contribuinte'] = mb_strtoupper((string) $payload['obs_contribuinte'], 'UTF-8');
            $this->nfeModalFaturas = $payload['faturas'];
            $this->nfeModalRows = $payload['rows'];
            $this->recalculateNfeTotais();
        } catch (\Throwable $exception) {
            $this->nfeModalOpen = false;

            Notification::make()
                ->title('Não foi possível preparar a NF-e da venda do PDV.')
                ->body($exception->getMessage())
                ->warning()
                ->send();

            return;
        }

        $this->js('queueMicrotask(() => $wire.saveNfeDraftFromMount())');

        Notification::make()
            ->title('NF-e de venda preparada.')
            ->body('Revise os dados e transmita a nota.')
            ->success()
            ->send();

        $this->dispatch('erp-nfe-focus-item-codigo');
    }

    private function abrirNfeDeOrdemServico(int $ordemServicoId): void
    {
        $empresaId = \App\Support\Erp\ErpContext::currentEmpresaId();

        $ordem = OrdemServico::query()
            ->with(['itens.product', 'cliente', 'empresa'])
            ->whereKey($ordemServicoId)
            ->when($empresaId, fn (Builder $query, int $id) => $query->where('empresa_id', $id))
            ->first();

        if (! $ordem) {
            Notification::make()
                ->title('Ordem de serviço não encontrada.')
                ->warning()
                ->send();

            return;
        }

        $existente = Nfe::query()
            ->with(['cliente', 'transportadora', 'itens.product', 'faturas', 'referencias', 'empresa', 'venda'])
            ->where('ordem_servico_id', $ordem->id)
            ->whereIn('status', OrdemServico::NFE_PECAS_EMITIDA_STATUS)
            ->when($empresaId, fn (Builder $query, int $id) => $query->where('empresa_id', $id))
            ->latest('id')
            ->first();

        if ($existente) {
            $this->highlightedRecordId = (int) $existente->id;
            $this->loadNfeIntoModal($existente);

            Notification::make()
                ->title('Esta OS já possui NF-e das peças (nº '.ltrim((string) $existente->numero, '0').').')
                ->body($existente->status === Nfe::STATUS_DUPLICIDADE
                    ? 'A nota está em duplicidade e pode já estar autorizada na SEFAZ. Consulte/resolva esta nota antes de emitir outra.'
                    : 'A nota existente foi aberta. Para emitir outra, cancele esta primeiro.')
                ->info()
                ->send();

            return;
        }

        try {
            $payload = app(NfeOrdemServicoService::class)->montarPayload($ordem);

            $this->createNfe();

            $this->nfeModalOrdemServicoId = (int) $payload['ordem_servico_id'];
            $this->nfeForm['cliente_id'] = (string) $payload['cliente_id'];
            $this->updatedNfeFormClienteId();
            $this->nfeForm['finalidade'] = $payload['finalidade'];
            $this->nfeForm['movimento'] = $payload['movimento'];
            $this->nfeForm['numero_pedido'] = $payload['numero_pedido'];
            $this->nfeForm['natureza_operacao'] = $payload['natureza_operacao'];
            $this->nfeForm['data_emissao'] = $payload['data_emissao'];
            $this->nfeForm['data_saida'] = $payload['data_saida'];
            $this->nfeForm['forma_pgto'] = $payload['forma_pgto'];
            $this->nfeForm['meio_pgto'] = $payload['meio_pgto'];
            $this->nfeForm['obs_contribuinte'] = mb_strtoupper((string) $payload['obs_contribuinte'], 'UTF-8');
            $this->nfeModalFaturas = $payload['faturas'];
            $this->nfeModalRows = $payload['rows'];
            $this->aplicarTransporteDePedidoFv(is_array($payload['transporte'] ?? null) ? $payload['transporte'] : null);
            $this->recalculateNfeTotais();
        } catch (\Throwable $exception) {
            $this->closeNfeModal();

            Notification::make()
                ->title('Não foi possível preparar a NF-e da OS.')
                ->body($exception->getMessage())
                ->warning()
                ->send();

            return;
        }

        // saveNfe no mount quebra o layout Livewire (MissingLayoutException).
        $this->js('queueMicrotask(() => $wire.saveNfeDraftFromMount())');

        Notification::make()
            ->title('NF-e das peças da OS preparada.')
            ->body('Revise os dados e transmita a nota.')
            ->success()
            ->send();

        $this->dispatch('erp-nfe-focus-item-codigo');
    }

    protected function erpListEntityName(): string
    {
        return 'uma NF-e';
    }

    protected function customErpListKeyboardConfig(): array
    {
        return [
            'searchInput' => '.erp-nfe__search-text, .erp-nfe__search-date-from, .erp-field-dd__btn',
            'create' => 'createNfe',
            'edit' => 'editNfe',
            'blockingSelector' => '.erp-nfe-transp-xml-modal, .erp-orc-email-modal',
            'extraKeys' => [
                'F4' => ['method' => 'cancelarNfe'],
                'F5' => ['method' => 'inutilizarNfe'],
                'F7' => ['method' => 'handleNfeF7FromList'],
                'F8' => ['method' => 'cartaCorrecaoNfe'],
                'F9' => ['method' => 'openNfeDanfeEmailFromList'],
                'F10' => ['method' => 'printRelatorioNfe'],
                'F11' => ['method' => 'openNfeTransportadoraXmlModal'],
                'F12' => ['method' => 'openNfeContadorEmailModal'],
            ],
        ];
    }

    public function table(Table $table): Table
    {
        // Mantido por compatibilidade Filament; a UI usa {@see NfeListTable}.
        return $this->applyErpListSelection(NfeResource::table($table));
    }

    public function toggleNfeSelecionado(int $recordId): void
    {
        if ((int) $this->highlightedRecordId === $recordId) {
            $this->highlightedRecordId = null;
        } else {
            $this->highlightedRecordId = $recordId;
        }

        $this->pushNfeListRefresh(skipParentRender: true);
    }

    protected function getTableQuery(): Builder
    {
        return $this->buildListQuery();
    }

    /**
     * Filtros da listagem / totais.
     * A grade leve aplica o mesmo filtro em {@see NfeListTable} com SELECT enxuto (sem XML).
     */
    protected function buildListQuery(): Builder
    {
        $query = $this->buildCountsBaseQuery();

        if ($this->statusFilter !== 'todas') {
            $query->where('status', $this->statusFilter);
        }

        return $query;
    }

    /**
     * Empresa + pesquisa (sem status da aba) — base dos contadores e da listagem.
     *
     * @return Builder<Nfe>
     */
    protected function buildCountsBaseQuery(): Builder
    {
        $query = parent::getTableQuery();

        if (PdvNfeModelo55::operadorSomentePdvNfe()) {
            $query->whereRaw('1 = 0');

            return $query;
        }

        $empresaId = \App\Support\Erp\ErpContext::currentEmpresaId();

        if ($empresaId !== null) {
            $query->where('empresa_id', $empresaId);
        }

        foreach ($this->normalizedSearchFieldsActive() as $column) {
            if ($this->isDateSearchColumn($column)) {
                $this->applyLocalSearchDateRange($query, $column);

                continue;
            }

            if ($column === 'cliente') {
                if ($this->clienteFilter !== 'todos' && is_numeric($this->clienteFilter)) {
                    $query->where('cliente_id', (int) $this->clienteFilter);

                    continue;
                }

                if ($this->shouldSkipLocalSearchWhileTyping()) {
                    continue;
                }
            }

            $term = trim((string) ($this->localSearchByField[$column] ?? ''));

            if ($term === '') {
                continue;
            }

            $this->applyLocalSearchForColumn($query, $term, $column);
        }

        return $query;
    }

    /**
     * Contadores das abas: 1× GROUP BY status (total da pesquisa, não da página).
     *
     * @return array<string, string>
     */
    #[Computed]
    public function statusTabCounts(): array
    {
        return NfeListStatusCounts::paraAbas($this->buildCountsBaseQuery());
    }

    /** Sync DOM das abas (wire:ignore) após mudança de filtro. */
    protected function syncStatusTabCountsDom(): void
    {
        unset($this->statusTabCounts);

        $this->js(sprintf(
            'window.ErpNfeTabCounts && window.ErpNfeTabCounts.applyNfe(%s);',
            json_encode($this->statusTabCounts, JSON_UNESCAPED_UNICODE),
        ));
    }

    protected function pushNfeListRefresh(bool $resetSort = false, bool $skipParentRender = true): void
    {
        $this->dispatch(
            'erp-nfe-list-refresh',
            statusFilter: $this->statusFilter,
            searchColumn: $this->searchColumn,
            searchFieldsActive: $this->normalizedSearchFieldsActive(),
            localSearchByField: $this->localSearchByField,
            clienteFilter: $this->clienteFilter,
            localSearchDe: $this->localSearchDe,
            localSearchAte: $this->localSearchAte,
            skipLocalClienteSearch: $this->shouldSkipLocalSearchWhileTyping(),
            perPage: (int) ($this->tableRecordsPerPage ?: 50),
            resetSort: $resetSort,
            highlightedRecordId: $this->highlightedRecordId,
        )->to(NfeListTable::class);

        if ($skipParentRender) {
            $this->skipRender();
        }
    }

    public function resetTable(): void
    {
        unset($this->filteredTotal, $this->filteredTotalCanceladas);
        $this->pushNfeListRefresh(skipParentRender: false);
        $this->syncStatusTabCountsDom();
    }

    /**
     * Após gravar transportadora pelo modal reutilizado na NF-e, vincula ao lançamento aberto.
     * Não destaca linha da grade de NF-e (IDs diferentes).
     */
    protected function afterTransportadoraSaved(Transportadora $record, bool $created): void
    {
        if ($this->nfeModalOpen) {
            $this->selecionarNfeTransportadora((int) $record->getKey());
        }
    }

    public function refreshTable(): void
    {
        unset($this->filteredTotal, $this->filteredTotalCanceladas);
        $this->pushNfeListRefresh(skipParentRender: false);
        $this->syncStatusTabCountsDom();

        Notification::make()
            ->title('Lista atualizada.')
            ->success()
            ->send();
    }

    /**
     * @return array<int, string>
     */
    protected function localSearchColumns(): array
    {
        return ['numero', 'data_emissao', 'data_saida', 'cliente', 'chave', 'protocolo', 'total'];
    }

    protected function applyLocalSearch(Builder $query, string $term): void
    {
        $column = in_array($this->searchColumn, $this->localSearchColumns(), true)
            ? $this->searchColumn
            : 'cliente';

        if ($this->isDateSearchColumn($column)) {
            return;
        }

        $this->applyLocalSearchForColumn($query, $term, $column);
    }

    protected function applyLocalSearchForColumn(Builder $query, string $term, string $column): void
    {
        $term = mb_strtoupper(trim($term), 'UTF-8');

        if ($term === '') {
            return;
        }

        $like = '%'.$term.'%';

        match ($column) {
            'numero' => $query->where('numero', 'like', $like),
            'cliente' => $query->whereHas('cliente', fn (Builder $clienteQuery): Builder => $clienteQuery->where('nome_razao', 'like', $like)),
            'chave' => $query->where('chave', 'like', '%'.(preg_replace('/\D/', '', $term) ?? '').'%'),
            'protocolo' => $query->where('protocolo', 'like', $like),
            'total' => $this->applyLocalSearchByTotal($query, $term),
            default => null,
        };
    }

    protected function applyLocalSearchDateRange(Builder $query, string $column): void
    {
        if (! filled($this->localSearchDe) && ! filled($this->localSearchAte)) {
            return;
        }

        if (filled($this->localSearchDe)) {
            $query->whereDate($column, '>=', $this->localSearchDe);
        }

        if (filled($this->localSearchAte)) {
            $query->whereDate($column, '<=', $this->localSearchAte);
        }
    }

    protected function isDateSearchColumn(string $column): bool
    {
        return in_array($column, ['data_emissao', 'data_saida'], true);
    }

    protected function activeDateSearchColumn(): ?string
    {
        foreach ($this->normalizedSearchFieldsActive() as $column) {
            if ($this->isDateSearchColumn($column)) {
                return $column;
            }
        }

        return null;
    }

    protected function applyCurrentMonthDateFilter(): void
    {
        $hoje = ErpTimezone::toLocal();
        $this->localSearchDe = $hoje->copy()->startOfMonth()->toDateString();
        $this->localSearchAte = $hoje->copy()->endOfMonth()->toDateString();
    }

    protected function applyLocalSearchByTotal(Builder $query, string $term): void
    {
        $normalized = str_replace(['R$', ' '], '', $term);

        if (str_contains($normalized, ',')) {
            $normalized = str_replace('.', '', $normalized);
            $normalized = str_replace(',', '.', $normalized);
        }

        if (is_numeric($normalized)) {
            if ($this->databaseDriver($query) === 'sqlite') {
                $query->whereRaw('CAST(total AS TEXT) LIKE ?', ['%'.$normalized.'%']);

                return;
            }

            $query->where('total', 'like', '%'.$normalized.'%');

            return;
        }

        if ($this->databaseDriver($query) === 'sqlite') {
            $query->whereRaw("REPLACE(printf('%.2f', total), '.', ',') LIKE ?", ['%'.$term.'%']);

            return;
        }

        $query->whereRaw("REPLACE(FORMAT(total, 2), '.', ',') LIKE ?", ['%'.$term.'%']);
    }

    protected function databaseDriver(Builder $query): string
    {
        return $query->getConnection()->getDriverName();
    }

    protected function normalizeStatusFilter(string $filter): string
    {
        $allowed = [
            'todas',
            Nfe::STATUS_ABERTA,
            Nfe::STATUS_TRANSMITIDA,
            Nfe::STATUS_CANCELADA,
            Nfe::STATUS_DUPLICIDADE,
            Nfe::STATUS_INUTILIZADA,
            Nfe::STATUS_DENEGADA,
            Nfe::STATUS_CONTINGENCIA,
        ];

        return in_array($filter, $allowed, true) ? $filter : Nfe::STATUS_ABERTA;
    }

    #[Computed]
    public function empresaNome(): string
    {
        $empresaId = \App\Support\Erp\ErpContext::currentEmpresaId();

        $empresa = $empresaId
            ? Empresa::query()->whereKey($empresaId)->where('ativo', true)->first()
            : null;

        if (! $empresa) {
            return '—';
        }

        return $empresa->fantasia ?: ($empresa->nome ?: $empresa->razao_social);
    }

    protected function nfeSefazUfEmitente(): ?string
    {
        $empresaId = \App\Support\Erp\ErpContext::currentEmpresaId();
        $empresa = $empresaId
            ? Empresa::query()->whereKey($empresaId)->where('ativo', true)->first(['uf'])
            : null;
        $params = $empresaId ? VendasParametro::forEmpresa((int) $empresaId) : null;

        return \App\Support\Fiscal\FiscalEmitenteUf::tryResolve($empresa, $params);
    }

    /** Rótulo do overlay fiscal (UF do emitente — não hardcoded SC). */
    #[Computed]
    public function nfeSefazOrigemLabel(): string
    {
        return \App\Support\Fiscal\FiscalEmitenteUf::sefazOrigemRotulo($this->nfeSefazUfEmitente());
    }

    #[Computed]
    public function clientesOptions(): array
    {
        return Person::query()
            ->where('is_cliente', true)
            ->where('ativo', true)
            ->orderBy('nome_razao')
            ->pluck('nome_razao', 'id')
            ->all();
    }

    #[Computed]
    public function filteredTotal(): float
    {
        return (float) $this->buildListQuery()->sum('total');
    }

    #[Computed]
    public function filteredTotalCanceladas(): float
    {
        return (float) $this->buildListQuery()
            ->where('status', Nfe::STATUS_CANCELADA)
            ->sum('total');
    }

    protected function erpListSelectPrompt(string $action): string
    {
        return match ($action) {
            'whatsapp' => 'uma NF-e transmitida para enviar WhatsApp',
            'email' => 'uma NF-e transmitida para enviar e-mail',
            'imprimir' => 'uma NF-e para imprimir',
            'espelho' => 'uma NF-e aberta para visualizar o espelho',
            'cancelar' => 'uma NF-e transmitida para cancelar',
            'cce' => 'uma NF-e transmitida para Carta de Correção',
            'duplicar' => 'uma NF-e para duplicar',
            default => parent::erpListSelectPrompt($action),
        };
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->gap(false)
            ->components([
                View::make('filament.components.erp.nfe.screen'),
                View::make('filament.components.erp.nfe.table-host')
                    ->columnSpanFull(),
                View::make('filament.components.erp.nfe.footer-total'),
                View::make('filament.components.erp.nfe.action-bar'),
                View::make('filament.components.erp.nfe.lancamento-modal'),
                View::make('filament.components.erp.transportadoras.form-modal'),
                View::make('filament.components.erp.nfe.cliente-fiscal-incompleto-modal'),
                View::make('filament.components.erp.nfe.fiscal-whatsapp-modal'),
                View::make('filament.components.erp.nfe.fiscal-danfe-email-modal'),
                View::make('filament.components.erp.nfe.fiscal-cancel-modal'),
                View::make('filament.components.erp.nfe.fiscal-cancel-aberta-modal'),
                View::make('filament.components.erp.nfe.fiscal-duplicar-modal'),
                View::make('filament.components.erp.nfe.fiscal-inutilizar-modal'),
                View::make('filament.components.erp.nfe.fiscal-inutilizar-sucesso-overlay'),
                View::make('filament.components.erp.nfe.fiscal-erro-overlay'),
                View::make('filament.components.erp.nfe.fiscal-sucesso-overlay'),
                View::make('filament.components.erp.nfe.fiscal-cce-modal'),
                View::make('filament.components.erp.nfe.fiscal-cce-sucesso-overlay'),
                View::make('filament.components.erp.nfe.fiscal-cce-whatsapp-modal'),
                View::make('filament.components.erp.nfe.fiscal-cce-email-modal'),
                View::make('filament.components.erp.nfe.historico-modal'),
                View::make('filament.components.erp.nfe.espelho-modal'),
                View::make('filament.components.erp.nfe.espelho-email-modal'),
                View::make('filament.components.erp.nfe.email-contador-modal'),
                View::make('filament.components.erp.nfe.xml-transportadora-modal'),
            ]);
    }

    public function setStatusFilter(string $filter): void
    {
        // Atalho/compatibilidade (ex.: pós-inutilização). Abas chamam NfeListTable direto (sem remount do pai).
        $normalized = $this->normalizeStatusFilter($filter);

        if ($normalized === $this->statusFilter) {
            $this->skipRender();

            return;
        }

        $this->statusFilter = $normalized;
        $this->clearListSelection();
        // Contadores das abas não dependem da aba ativa — não invalidar aqui.
        unset($this->filteredTotal, $this->filteredTotalCanceladas);
        $this->pushNfeListRefresh(skipParentRender: false);
    }

    public function setSearchColumn(string $column): void
    {
        $this->toggleSearchField($column);
    }

    public function updatedSearchColumn(): void
    {
        $this->toggleSearchField($this->searchColumn);
    }

    public function toggleSearchField(string $column): void
    {
        $allowed = $this->localSearchColumns();

        if (! in_array($column, $allowed, true)) {
            return;
        }

        $active = $this->ensureTwoSearchFields($this->normalizedSearchFieldsActive());

        if (in_array($column, $active, true)) {
            $active = array_values(array_filter($active, fn (string $item): bool => $item !== $column));
            $active[] = $column;
            $this->searchFieldsActive = $active;
            $this->searchColumn = $column;

            return;
        }

        $active[] = $column;
        $active = array_values(array_slice($active, -2));

        $this->searchFieldsActive = $active;
        $this->searchColumn = $column;
        $this->pruneLocalSearchByField();

        if (! in_array('cliente', $active, true)) {
            $this->clienteFilter = 'todos';
            $this->closeLocalClienteLookup();
        }

        $hasDate = collect($active)->contains(fn (string $item): bool => $this->isDateSearchColumn($item));

        if ($hasDate) {
            $this->applyCurrentMonthDateFilter();
        } else {
            $this->localSearchDe = '';
            $this->localSearchAte = '';
        }

        $this->syncLegacyLocalSearch();
        $this->clearListSelection();
        $this->resetTable();
        $this->dispatch('erp-masks-refresh');
    }

    /**
     * @param  list<string>  $active
     * @return list<string>
     */
    protected function ensureTwoSearchFields(array $active): array
    {
        $allowed = $this->localSearchColumns();
        $active = array_values(array_unique(array_filter(
            $active,
            fn (mixed $column): bool => is_string($column) && in_array($column, $allowed, true),
        )));

        $defaults = ['cliente', 'data_emissao'];

        foreach ($defaults as $default) {
            if (count($active) >= 2) {
                break;
            }

            if (! in_array($default, $active, true)) {
                $active[] = $default;
            }
        }

        foreach ($allowed as $column) {
            if (count($active) >= 2) {
                break;
            }

            if (! in_array($column, $active, true)) {
                $active[] = $column;
            }
        }

        return array_values(array_slice($active, 0, 2));
    }

    protected function pruneLocalSearchByField(): void
    {
        $active = $this->normalizedSearchFieldsActive();

        foreach (array_keys($this->localSearchByField) as $column) {
            if (! in_array($column, $active, true) || $this->isDateSearchColumn($column)) {
                unset($this->localSearchByField[$column]);
            }
        }
    }

    protected function syncLegacyLocalSearch(): void
    {
        foreach ($this->normalizedSearchFieldsActive() as $column) {
            if ($this->isDateSearchColumn($column)) {
                continue;
            }

            $this->localSearch = (string) ($this->localSearchByField[$column] ?? '');

            return;
        }

        $this->localSearch = '';
    }

    protected function hydrateLocalSearchByFieldFromLegacy(): void
    {
        if (! filled($this->localSearch)) {
            return;
        }

        foreach ($this->searchFieldsActive as $column) {
            if ($this->isDateSearchColumn($column)) {
                continue;
            }

            if (! filled($this->localSearchByField[$column] ?? null)) {
                $this->localSearchByField[$column] = $this->localSearch;
            }

            return;
        }
    }

    /**
     * @return list<string>
     */
    protected function normalizedSearchFieldsActive(): array
    {
        $allowed = $this->localSearchColumns();
        $active = array_values(array_filter(
            $this->searchFieldsActive,
            fn (mixed $column): bool => is_string($column) && in_array($column, $allowed, true),
        ));

        if ($active === []) {
            $fallback = in_array($this->searchColumn, $allowed, true) ? $this->searchColumn : 'cliente';

            return [$fallback];
        }

        return array_values(array_unique($active));
    }

    public function updatedLocalSearchByField(): void
    {
        $clienteTerm = (string) ($this->localSearchByField['cliente'] ?? '');

        if ($this->isLocalClienteSearchColumn()) {
            $this->onLocalClienteSearchTyped($clienteTerm);
        } else {
            $this->closeLocalClienteLookup();
            $this->clienteFilter = 'todos';
        }

        $this->syncLegacyLocalSearch();
        $this->clearListSelection();
        unset($this->filteredTotal, $this->filteredTotalCanceladas);
        $this->pushNfeListRefresh(skipParentRender: false);
        $this->syncStatusTabCountsDom();
    }

    public function updatedLocalSearch(): void
    {
        $this->clearListSelection();
        unset($this->filteredTotal, $this->filteredTotalCanceladas);
        $this->pushNfeListRefresh(skipParentRender: false);
        $this->syncStatusTabCountsDom();
    }

    public function updatedLocalSearchDe(): void
    {
        $this->clearListSelection();
        unset($this->filteredTotal, $this->filteredTotalCanceladas);
        $this->pushNfeListRefresh(skipParentRender: false);
        $this->syncStatusTabCountsDom();
    }

    public function updatedLocalSearchAte(): void
    {
        $this->clearListSelection();
        unset($this->filteredTotal, $this->filteredTotalCanceladas);
        $this->pushNfeListRefresh(skipParentRender: false);
        $this->syncStatusTabCountsDom();
    }

    public function updatedTableRecordsPerPage(): void
    {
        $this->clearListSelection();
        $this->pushNfeListRefresh(skipParentRender: false);
    }

    public function search(): void
    {
        $this->clearListSelection();
        unset($this->filteredTotal, $this->filteredTotalCanceladas);
        $this->pushNfeListRefresh(skipParentRender: false);
        $this->syncStatusTabCountsDom();
    }

    public function modulePending(string $module): void
    {
        if ($this->nfeModalOpen) {
            $this->showNfeFiscalOverlayInfo($module);

            return;
        }

        Notification::make()
            ->title($module)
            ->body('Em implementação.')
            ->info()
            ->send();
    }
}
