<?php

namespace App\Filament\Pages\Concerns;

use App\Models\PdvVenda;
use App\Models\PdvVendaNfce;
use App\Support\Erp\ErpContext;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\Pdv\PdvConsultaVendaDocumentos;
use App\Support\Erp\Pdv\PdvEstornoMotivo;
use App\Support\Erp\Vendas\EstornarVendaService;
use DomainException;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Js;
use Unitec\FiscalEngine\Exception\FiscalEngineException;

/**
 * Ctrl+O — Consulta / Reimpressão / Estorno. Ctrl+I e Ctrl+P abrem a mesma tela
 * já com a ação do Enter definida (NFC-e ou Pedido), como as antigas reimpressões.
 */
trait ManagesPdvConsultaVenda
{
    public string $consultaVendaSearch = '';

    /** Ação do Enter: documento (principal da venda), nfce (Ctrl+I) ou pedido (Ctrl+P). */
    public string $consultaVendaAcaoPadrao = 'documento';

    /** @var array<int, array<string, mixed>> */
    public array $consultaVendaResults = [];

    public ?int $selectedConsultaVendaIndex = null;

    /** @var array<string, mixed>|null */
    public ?array $consultaVendaDetalhe = null;

    public ?int $consultaVendaEstornoId = null;

    public ?string $consultaVendaEstornoNumero = null;

    public string $consultaVendaMotivoEstorno = '';

    public function openConsultaVendaModal(string $acaoPadrao = 'documento'): void
    {
        if (! $this->caixaAberto) {
            $this->notifyPdvError('Caixa fechado.');

            return;
        }

        $this->consultaVendaAcaoPadrao = in_array($acaoPadrao, [PdvConsultaVendaDocumentos::PEDIDO, PdvConsultaVendaDocumentos::NFCE], true)
            ? $acaoPadrao
            : 'documento';
        $this->consultaVendaSearch = '';
        $this->selectedConsultaVendaIndex = null;
        $this->consultaVendaDetalhe = null;
        $this->consultaVendaEstornoId = null;
        $this->consultaVendaEstornoNumero = null;
        $this->consultaVendaMotivoEstorno = '';
        $this->refreshConsultaVendaResults();

        if ($this->consultaVendaAcaoPadrao === PdvConsultaVendaDocumentos::NFCE) {
            $this->selecionarPrimeiraVendaConsulta(
                'nfce_imprimivel',
                'Não há NFC-e disponível para reimpressão.',
                'Só é possível reimprimir NFC-e autorizada ou em contingência válida deste caixa.',
            );
        } elseif ($this->consultaVendaAcaoPadrao === PdvConsultaVendaDocumentos::PEDIDO) {
            $this->selecionarPrimeiraVendaConsulta(
                'pedido_imprimivel',
                'Não há Pedido disponível para reimpressão.',
                'As vendas deste caixa foram concretizadas por documento fiscal.',
            );
        }

        $this->openPdvModal('consulta_venda');
        $this->dispatch('erp-pdv-focus-consulta-venda');
    }

    /** Ctrl+I / Ctrl+P: marca a venda mais recente com aquele documento ("atalho, Enter" continua valendo). */
    protected function selecionarPrimeiraVendaConsulta(string $flag, string $titulo, string $corpo): void
    {
        foreach ($this->consultaVendaResults as $index => $row) {
            if ($row[$flag] ?? false) {
                if ($this->selectedConsultaVendaIndex !== $index) {
                    $this->selectConsultaVendaRow((int) $index);
                }

                return;
            }
        }

        if ($this->consultaVendaResults !== []) {
            Notification::make()->title($titulo)->body($corpo)->warning()->send();
        }
    }

    public function updatedConsultaVendaSearch(string $value): void
    {
        $upper = mb_strtoupper($value, 'UTF-8');

        if ($this->consultaVendaSearch !== $upper) {
            $this->consultaVendaSearch = $upper;
        }

        $this->refreshConsultaVendaResults();
    }

    public function refreshConsultaVendaResults(): void
    {
        if (! $this->caixaSessaoId) {
            $this->consultaVendaResults = [];
            $this->selectedConsultaVendaIndex = null;
            $this->consultaVendaDetalhe = null;

            return;
        }

        $term = trim($this->consultaVendaSearch);
        $like = $term !== '' ? '%' . $term . '%' : null;

        $query = PdvVenda::query()
            ->select(['id', 'numero', 'total', 'forma_pagamento', 'situacao', 'fiscal', 'nfce_operacao', 'venda_id'])
            ->with('nfce:id,pdv_venda_id,numero,status,simulada')
            ->where('pdv_caixa_sessao_id', $this->caixaSessaoId)
            ->where('situacao', '!=', 'C')
            ->orderByDesc('numero');

        if ($like) {
            $query->where(function ($q) use ($like, $term): void {
                $q->where('numero', 'like', $like)
                    ->orWhere('vendedor_nome', 'like', $like);

                if (is_numeric($term)) {
                    $q->orWhere('numero', (int) $term)
                        ->orWhereHas('nfce', fn ($nfce) => $nfce->where('numero', (int) $term));
                }
            });
        }

        $previousVendaId = $this->resolveConsultaVendaMarkedId();
        $vendas = $query->limit(50)->get();
        $nfes = PdvConsultaVendaDocumentos::nfesDasVendas($vendas);

        $this->consultaVendaResults = $vendas
            ->map(fn (PdvVenda $venda): array => [
                'venda_id' => $venda->id,
                'numero' => str_pad((string) $venda->numero, 6, '0', STR_PAD_LEFT),
                'documento' => PdvConsultaVendaDocumentos::rotuloGrade($venda, $nfes[(int) $venda->id] ?? null),
                'pedido_imprimivel' => ! PdvConsultaVendaDocumentos::vendaFiscalizada($venda, $nfes[(int) $venda->id] ?? null),
                'nfce_imprimivel' => (bool) $venda->fiscal
                    && $venda->nfce !== null
                    && ! $venda->nfce->simulada
                    && in_array((string) $venda->nfce->status, [PdvVendaNfce::STATUS_AUTORIZADA, PdvVendaNfce::STATUS_CONTINGENCIA], true),
                'total' => ErpMoney::formatBr($venda->total),
                'forma' => $venda->forma_pagamento ?? '—',
                'situacao' => $venda->situacao ?? 'F',
            ])
            ->values()
            ->all();

        // Mantém a venda marcada; senão a primeira, para Enter/Ctrl+P/Ctrl+I agirem direto.
        $this->selectedConsultaVendaIndex = $this->consultaVendaResults === [] ? null : 0;

        if ($previousVendaId > 0) {
            foreach ($this->consultaVendaResults as $idx => $row) {
                if ((int) ($row['venda_id'] ?? 0) === $previousVendaId) {
                    $this->selectedConsultaVendaIndex = $idx;
                    break;
                }
            }
        }

        $this->loadConsultaVendaDetalhe();
    }

    public function selectConsultaVendaRow(int $index): void
    {
        $index = (int) $index;

        if (! isset($this->consultaVendaResults[$index])) {
            return;
        }

        $this->selectedConsultaVendaIndex = $index;
        $this->loadConsultaVendaDetalhe();
    }

    public function isConsultaVendaRowSelected(int $index): bool
    {
        return $this->selectedConsultaVendaIndex !== null
            && (int) $this->selectedConsultaVendaIndex === $index;
    }

    public function moveConsultaVendaSelection(int $delta): void
    {
        if ($this->consultaVendaResults === []) {
            return;
        }

        $count = count($this->consultaVendaResults);

        if ($this->selectedConsultaVendaIndex === null) {
            if ($delta > 0) {
                $this->selectConsultaVendaRow(0);
            } elseif ($delta < 0) {
                $this->selectConsultaVendaRow($count - 1);
            }

            return;
        }

        $index = $this->selectedConsultaVendaIndex + $delta;
        $this->selectConsultaVendaRow(max(0, min($count - 1, $index)));
    }

    protected function loadConsultaVendaDetalhe(): void
    {
        $index = $this->selectedConsultaVendaIndex;

        if ($index === null || ! isset($this->consultaVendaResults[$index])) {
            $this->consultaVendaDetalhe = null;

            return;
        }

        $vendaId = (int) ($this->consultaVendaResults[$index]['venda_id'] ?? 0);
        $venda = $this->consultaVendaDaSessao($vendaId, ['itens', 'pagamentos', 'person', 'nfce']);

        if (! $venda) {
            $this->consultaVendaDetalhe = null;

            return;
        }

        $this->consultaVendaDetalhe = [
            'documentos' => $this->consultaVendaDocumentos($venda),
            'venda_id' => $venda->id,
            'numero' => str_pad((string) $venda->numero, 6, '0', STR_PAD_LEFT),
            'total' => ErpMoney::formatBr($venda->total),
            'subtotal' => ErpMoney::formatBr($venda->subtotal),
            'desconto' => ErpMoney::formatBr($venda->desconto),
            'acrescimo' => ErpMoney::formatBr($venda->acrescimo),
            // Pagamentos são gravados pelo valor entregue (inclui o troco): recebido = soma das formas.
            'recebido' => $venda->pagamentos->isEmpty()
                ? null
                : ErpMoney::formatBr(round((float) $venda->pagamentos->sum(fn ($pag): float => (float) $pag->valor), 2)),
            'troco' => ErpMoney::formatBr($venda->troco),
            'cliente' => $venda->person?->nome_razao ?? 'CONSUMIDOR FINAL',
            'forma' => $venda->forma_pagamento ?? '—',
            'itens' => $venda->itens->map(fn ($item): array => [
                'descricao' => $item->descricao,
                'quantidade' => (float) $item->quantidade,
                'total' => ErpMoney::formatBr($item->total),
            ])->all(),
            'pagamentos' => $venda->pagamentos->map(fn ($pag): array => [
                'forma' => $pag->forma,
                'valor' => ErpMoney::formatBr($pag->valor),
            ])->all(),
        ];
    }

    /** Enter: ação definida na abertura (Ctrl+O documento principal, Ctrl+I NFC-e, Ctrl+P Pedido). */
    public function imprimirConsultaVenda(): void
    {
        match ($this->consultaVendaAcaoPadrao) {
            PdvConsultaVendaDocumentos::PEDIDO => $this->imprimirPedidoConsultaVenda(),
            PdvConsultaVendaDocumentos::NFCE => $this->imprimirNfceConsultaVenda(),
            default => $this->imprimirDocumentoConsultaVenda(),
        };
    }

    /** Documento principal: NF-e, senão NFC-e, senão Pedido (só venda sem documento fiscal). */
    public function imprimirDocumentoConsultaVenda(): void
    {
        $this->imprimirDocumentoDaConsultaVenda(null);
    }

    public function imprimirPedidoConsultaVenda(): void
    {
        $this->imprimirDocumentoDaConsultaVenda(PdvConsultaVendaDocumentos::PEDIDO);
    }

    public function imprimirNfceConsultaVenda(): void
    {
        $this->imprimirDocumentoDaConsultaVenda(PdvConsultaVendaDocumentos::NFCE);
    }

    public function imprimirNfeConsultaVenda(): void
    {
        $this->imprimirDocumentoDaConsultaVenda(PdvConsultaVendaDocumentos::NFE);
    }

    /** Documento fiscal indisponível mostra o motivo; nunca é trocado por Pedido. */
    protected function imprimirDocumentoDaConsultaVenda(?string $tipo): void
    {
        $venda = $this->consultaVendaSelecionadaParaImpressao();

        if (! $venda) {
            return;
        }

        $documentos = $this->consultaVendaDocumentos($venda);
        $tipo ??= $documentos['principal'];
        $doc = $documentos[$tipo] ?? null;

        if (! is_array($doc) || ! ($doc['disponivel'] ?? false)) {
            $this->notifyPdvError(match ($tipo) {
                PdvConsultaVendaDocumentos::NFCE => 'NFC-e indisponível para impressão.',
                PdvConsultaVendaDocumentos::NFE => 'NF-e indisponível para impressão.',
                default => 'Pedido indisponível para impressão.',
            }, $doc['motivo'] ?? null);

            return;
        }

        $vendaId = (int) $venda->id;

        if ($tipo === PdvConsultaVendaDocumentos::NFCE) {
            // Só reabre o DANFE já gravado: sem emitir, retransmitir ou alterar a venda.
            $this->imprimirNfceCupomPosVenda($vendaId, $this->pdvConfig()->viasImpressao());
            $this->concluirImpressaoConsultaVenda('Reimpressão da NFC-e enviada.');

            return;
        }

        if ($tipo === PdvConsultaVendaDocumentos::NFE) {
            $payload = Js::from(['url' => route('erp.reports.nfe-danfe', ['nfe' => (int) $doc['nfe_id']])]);
            $this->js('(function (payload) {
                if (window.ErpPrint?.printInFrame) {
                    window.ErpPrint.printInFrame(payload);
                    return;
                }
                window.open(payload.url, "_blank");
            })('.$payload.')');
            $this->concluirImpressaoConsultaVenda('Impressão do DANFE da NF-e enviada.');

            return;
        }

        $this->imprimirPedidoPosVenda($vendaId, $this->pdvConfig()->viasPedido());
        $this->concluirImpressaoConsultaVenda('Impressão do Pedido enviada.');
    }

    /** Ctrl+I / Ctrl+P (reimpressão rápida) fecham e voltam ao Código; Ctrl+O continua na consulta. */
    protected function concluirImpressaoConsultaVenda(string $titulo): void
    {
        Notification::make()->title($titulo)->success()->send();

        if ($this->consultaVendaAcaoPadrao === 'documento') {
            return;
        }

        $this->closePdvModal();
        $this->dispatch('erp-pdv-focus-search');
    }

    /** Revalida no servidor: a venda tem de ser deste caixa e não estar cancelada. */
    protected function consultaVendaSelecionadaParaImpressao(): ?PdvVenda
    {
        $vendaId = $this->resolveConsultaVendaMarkedId();

        if ($vendaId <= 0) {
            $this->notifyPdvError('Selecione uma venda.');

            return null;
        }

        $venda = $this->consultaVendaDaSessao($vendaId, ['nfce']);

        if (! $venda) {
            $this->notifyPdvError('Venda não encontrada ou já estornada.');

            return null;
        }

        return $venda;
    }

    /**
     * @param  list<string>  $with
     */
    protected function consultaVendaDaSessao(int $vendaId, array $with = []): ?PdvVenda
    {
        $sessaoId = (int) ($this->caixaSessaoId ?? 0);

        if ($vendaId <= 0 || $sessaoId <= 0) {
            return null;
        }

        return PdvVenda::query()
            ->with($with)
            ->whereKey($vendaId)
            ->where('pdv_caixa_sessao_id', $sessaoId)
            ->where('situacao', '!=', 'C')
            ->first();
    }

    /**
     * @return array<string, mixed>
     */
    protected function consultaVendaDocumentos(PdvVenda $venda): array
    {
        $empresaId = (int) (ErpContext::currentEmpresaId() ?? Auth::user()?->empresa_id ?? 0);

        return PdvConsultaVendaDocumentos::documentos(
            $venda,
            PdvConsultaVendaDocumentos::nfeDaVenda($venda),
            $empresaId,
        );
    }

    public function requestEstornarConsultaVenda(): void
    {
        $vendaId = $this->resolveConsultaVendaMarkedId();

        if ($vendaId <= 0) {
            $this->notifyPdvError('Selecione uma venda no grid para estornar.');

            return;
        }

        if ($this->pdvConfig()->pedirAutorizacaoExcluir() && ! $this->pdvAutorizado()) {
            $this->consultaVendaEstornoId = $vendaId;
            $this->pdvAuthPendingAction = 'estornar_venda';
            $this->pdvAuthPassword = '';
            $this->openPdvModal('autorizacao');
            $this->dispatch('erp-pdv-focus-autorizacao');

            return;
        }

        $this->openEstornoVendaModal($vendaId);
    }

    public function openEstornoVendaModal(int $vendaId): void
    {
        $this->consultaVendaEstornoId = $vendaId;
        $this->consultaVendaMotivoEstorno = $this->pdvConfig()->motivoEstornoAutomatico()
            ? PdvEstornoMotivo::MOTIVO_AUTOMATICO
            : '';
        $this->consultaVendaEstornoNumero = null;

        foreach ($this->consultaVendaResults as $row) {
            if ((int) ($row['venda_id'] ?? 0) === $vendaId) {
                $this->consultaVendaEstornoNumero = (string) ($row['numero'] ?? '');
                break;
            }
        }

        $this->openPdvModal('estorno_venda');
        $this->dispatch('erp-pdv-focus-estorno-venda');
    }

    public function cancelEstornoVenda(): void
    {
        $this->consultaVendaMotivoEstorno = '';
        $this->consultaVendaEstornoId = null;
        $this->consultaVendaEstornoNumero = null;
        $this->openPdvModal('consulta_venda');
        $this->dispatch('erp-pdv-focus-consulta-venda');
    }

    public function confirmEstornarConsultaVenda(): void
    {
        $vendaId = (int) ($this->consultaVendaEstornoId ?? 0);
        $motivo = PdvEstornoMotivo::normalize($this->consultaVendaMotivoEstorno);
        $erro = PdvEstornoMotivo::validate($motivo);

        if ($erro !== null) {
            $this->notifyPdvError($erro);

            return;
        }

        if ($vendaId <= 0) {
            $this->notifyPdvError('Venda não selecionada para estorno.');

            return;
        }

        $this->estornarVenda($vendaId, $motivo);
    }

    public function estornarVenda(int $vendaId, string $motivo): void
    {
        $motivo = PdvEstornoMotivo::normalize($motivo);
        $erro = PdvEstornoMotivo::validate($motivo);

        if ($erro !== null) {
            $this->notifyPdvError($erro);

            return;
        }
        if (! $this->caixaAberto || ! $this->caixaSessaoId) {
            return;
        }

        $venda = PdvVenda::query()
            ->with(['itens', 'pagamentos', 'nfce'])
            ->where('pdv_caixa_sessao_id', $this->caixaSessaoId)
            ->where('situacao', '!=', 'C')
            ->find($vendaId);

        if (! $venda) {
            $this->notifyPdvError('Venda não encontrada ou já estornada.');

            return;
        }

        try {
            $result = (new EstornarVendaService())->fromPdvVenda(
                $venda,
                $motivo,
                EstornarVendaService::ORIGEM_PDV,
                $this->pdvConfig()->empresa(),
                (int) $this->caixaSessaoId,
                $this->pdvConfig()->bloquearCancelamentoDocFiscal(),
            );
        } catch (DomainException $exception) {
            $this->notifyPdvError($exception->getMessage());

            return;
        } catch (FiscalEngineException $exception) {
            $this->notifyPdvFiscalError($exception);

            return;
        }

        $this->clearPdvAutorizacao();
        $this->refreshConsultaVendaResults();

        $numeroVenda = str_pad((string) $venda->numero, 6, '0', STR_PAD_LEFT);

        if ($result->protocoloCancelamento !== null) {
            $this->showPdvFiscalOverlaySucessoCancelamento($vendaId, $numeroVenda, $result->protocoloCancelamento);

            return;
        }

        $this->consultaVendaEstornoId = null;
        $this->consultaVendaEstornoNumero = null;
        $this->consultaVendaMotivoEstorno = '';
        $this->openPdvModal('consulta_venda');
        $this->dispatch('erp-pdv-focus-consulta-venda');

        Notification::make()
            ->title('Venda estornada.')
            ->body('Venda #' . $numeroVenda)
            ->success()
            ->send();
    }

    public function cancelConsultaVenda(): void
    {
        $this->closePdvModal();
        $this->dispatch('erp-pdv-focus-search');
    }

    protected function resolveConsultaVendaMarkedId(): int
    {
        $index = $this->selectedConsultaVendaIndex;

        if ($index === null || ! isset($this->consultaVendaResults[$index])) {
            return 0;
        }

        return (int) ($this->consultaVendaResults[$index]['venda_id'] ?? 0);
    }
}
