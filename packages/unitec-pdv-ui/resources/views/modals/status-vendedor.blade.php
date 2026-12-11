@if ($this->activeModal === 'status_vendedor')
    <div class="erp-pdv-modal" role="dialog" aria-label="Vendedor da venda" aria-modal="true">
        <div class="erp-pdv-modal__backdrop" wire:click="cancelStatusVendedor"></div>
        <div
            class="erp-pdv-modal__window erp-pdv-modal__window--form erp-pdv-tabela-preco-modal"
            id="erp-pdv-status-vendedor-panel"
            data-selected-index="{{ $this->selectedStatusVendedorIndex ?? 0 }}"
        >
            <header class="erp-pdv-modal__header">
                <h2 id="erp-pdv-status-vendedor-title">Vendedor da venda</h2>
            </header>
            <div class="erp-pdv-modal__body">
                <p class="erp-pdv-modal__hint">
                    Selecione o vendedor desta venda. O operador de caixa não é alterado. Use ↑ ↓ e Enter.
                </p>
                <div class="erp-pdv-tabela-preco-scroll">
                    <table class="erp-pdv__grid erp-pdv-modal__grid erp-pdv-tabela-preco-grid" role="listbox" aria-labelledby="erp-pdv-status-vendedor-title">
                        <thead>
                            <tr>
                                <th style="width: 4.5rem">Cód.</th>
                                <th>Vendedor</th>
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($this->statusVendedorResults as $index => $row)
                                @php $selecionado = $this->selectedStatusVendedorIndex === $index; @endphp
                                <tr
                                    wire:key="pdv-status-vend-{{ $row['id'] }}"
                                    wire:click="selectStatusVendedorRow({{ $index }})"
                                    wire:dblclick="confirmStatusVendedorAt({{ $index }})"
                                    onclick="(function(i){const p=document.getElementById('erp-pdv-status-vendedor-panel');if(!p)return;p.dataset.selectedIndex=String(i);p.querySelectorAll('[id^=erp-pdv-status-vendedor-row-]').forEach(function(r,idx){var on=idx===i;r.classList.toggle('erp-pdv__grid-row--selected',on);r.setAttribute('aria-selected',on?'true':'false');});})({{ $index }})"
                                    id="erp-pdv-status-vendedor-row-{{ $index }}"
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
                                    <td colspan="2">Nenhum vendedor disponível.</td>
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
                    id="erp-pdv-status-vendedor-confirm"
                    onclick="window.confirmPdvStatusSelectFromUi && window.confirmPdvStatusSelectFromUi('vendedor'); return false;"
                >Confirmar</button>
                <button type="button" wire:click="cancelStatusVendedor" class="erp-pdv-modal__btn">Cancelar</button>
            </footer>
        </div>
    </div>
@endif
