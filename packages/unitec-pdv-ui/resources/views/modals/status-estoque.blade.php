@if ($this->activeModal === 'status_estoque')
    <div class="erp-pdv-modal" role="dialog" aria-label="Estoque da venda" aria-modal="true">
        <div class="erp-pdv-modal__backdrop" wire:click="cancelStatusEstoque"></div>
        <div
            class="erp-pdv-modal__window erp-pdv-modal__window--form erp-pdv-tabela-preco-modal"
            id="erp-pdv-status-estoque-panel"
            data-selected-index="{{ $this->selectedStatusEstoqueIndex ?? 0 }}"
        >
            <header class="erp-pdv-modal__header">
                <h2 id="erp-pdv-status-estoque-title">Estoque</h2>
            </header>
            <div class="erp-pdv-modal__body">
                <p class="erp-pdv-modal__hint">
                    Selecione o estoque para baixa no fechamento. Use ↑ ↓ e Enter.
                </p>
                <div class="erp-pdv-tabela-preco-scroll">
                    <table class="erp-pdv__grid erp-pdv-modal__grid erp-pdv-tabela-preco-grid" role="listbox" aria-labelledby="erp-pdv-status-estoque-title">
                        <thead>
                            <tr>
                                <th style="width: 4.5rem">Cód.</th>
                                <th>Estoque</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($this->statusEstoqueResults as $index => $row)
                                @php $selecionado = $this->selectedStatusEstoqueIndex === $index; @endphp
                                <tr
                                    wire:key="pdv-status-est-{{ $row['id'] }}"
                                    wire:click="selectStatusEstoqueRow({{ $index }})"
                                    wire:dblclick="confirmStatusEstoqueAt({{ $index }})"
                                    onclick="(function(i){const p=document.getElementById('erp-pdv-status-estoque-panel');if(!p)return;p.dataset.selectedIndex=String(i);p.querySelectorAll('[id^=erp-pdv-status-estoque-row-]').forEach(function(r,idx){var on=idx===i;r.classList.toggle('erp-pdv__grid-row--selected',on);r.setAttribute('aria-selected',on?'true':'false');});})({{ $index }})"
                                    id="erp-pdv-status-estoque-row-{{ $index }}"
                                    role="option"
                                    aria-selected="{{ $selecionado ? 'true' : 'false' }}"
                                    tabindex="{{ $selecionado ? '0' : '-1' }}"
                                    @class([
                                        'erp-pdv__grid-row',
                                        'erp-pdv__grid-row--selected' => $selecionado,
                                    ])
                                >
                                    <td>{{ $row['codigo'] !== '' ? $row['codigo'] : '—' }}</td>
                                    <td class="erp-pdv__grid-col-descricao">{{ $row['nome'] !== '' ? $row['nome'] : ($row['label'] ?? '—') }}</td>
                                </tr>
                            @empty
                                <tr class="erp-pdv__grid-empty">
                                    <td colspan="2">Nenhum estoque disponível.</td>
                                </tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            </div>
            <footer class="erp-pdv-modal__footer">
                <button
                    type="button"
                    class="erp-pdv-modal__btn erp-pdv-modal__btn--primary"
                    id="erp-pdv-status-estoque-confirm"
                    onclick="window.confirmPdvStatusSelectFromUi && window.confirmPdvStatusSelectFromUi('estoque'); return false;"
                >Confirmar</button>
                <button type="button" wire:click="cancelStatusEstoque" class="erp-pdv-modal__btn">Cancelar</button>
            </footer>
        </div>
    </div>
@endif
