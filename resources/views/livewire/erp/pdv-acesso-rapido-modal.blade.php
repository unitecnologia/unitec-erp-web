<div wire:key="erp-pdv-acesso-rapido-host" data-erp-pdv-acesso-rapido="1">
@if ($aberto)
    @php
        $editando = (bool) ($acessoRapidoEditando ?? false);
        $slots = (int) ($acessoRapidoSlotsCount ?? 30);
        $tiles = is_array($acessoRapidoTiles ?? null) ? $acessoRapidoTiles : [];
        $slotAlvo = $acessoRapidoSlotAlvo;
        $abas = is_array($acessoRapidoAbas ?? null) ? $acessoRapidoAbas : [];
        $abaIndex = (int) ($acessoRapidoAbaIndex ?? 0);
        $abaAtual = $abas[$abaIndex] ?? ['type' => 'favoritos', 'label' => 'Favoritos'];
        $isFavoritos = ($abaAtual['type'] ?? '') === 'favoritos';
        $grupoAba = $isFavoritos ? null : mb_strtoupper(trim((string) ($abaAtual['grupo'] ?? '')), 'UTF-8');
        $gruposDisponiveis = is_array($acessoRapidoGruposDisponiveis ?? null) ? $acessoRapidoGruposDisponiveis : [];
        $atalhosPreenchidos = collect($tiles)->filter(fn ($t) => is_array($t))->count();
    @endphp

    <x-pdvui::modal-shell
        title="Acesso Rápido"
        title-id="erp-pdv-acesso-rapido-title"
        eyebrow="PDV"
        :subtitle="$editando ? 'Edite atalhos e abas, depois conclua' : 'Toque no produto para lançar no cupom'"
        close-action="fecharAcessoRapido"
        window-class="erp-pdv-modal__window--wide erp-pdv-acesso-rapido__window"
        class="erp-pdv-acesso-rapido"
    >
        <x-slot:icon>
            <svg viewBox="0 0 24 24" fill="none" xmlns="http://www.w3.org/2000/svg" aria-hidden="true">
                <rect x="3" y="3" width="8" height="8" rx="1.5" stroke="currentColor" stroke-width="2"/>
                <rect x="13" y="3" width="8" height="8" rx="1.5" stroke="currentColor" stroke-width="2"/>
                <rect x="3" y="13" width="8" height="8" rx="1.5" stroke="currentColor" stroke-width="2"/>
                <rect x="13" y="13" width="8" height="8" rx="1.5" stroke="currentColor" stroke-width="2"/>
            </svg>
        </x-slot:icon>

        <div class="erp-pdv-acesso-rapido__tabs" role="tablist" aria-label="Abas do Acesso Rápido">
            @foreach ($abas as $index => $aba)
                <div
                    @class([
                        'erp-pdv-acesso-rapido__tab-wrap',
                        'is-active' => $abaIndex === $index,
                        'is-editing' => $editando,
                    ])
                >
                    <button
                        type="button"
                        role="tab"
                        class="erp-pdv-acesso-rapido__tab"
                        wire:click="selecionarAcessoRapidoAba({{ $index }})"
                        aria-selected="{{ $abaIndex === $index ? 'true' : 'false' }}"
                    >
                        {{ $aba['label'] ?? ($aba['type'] === 'favoritos' ? 'Favoritos' : ($aba['grupo'] ?? 'Grupo')) }}
                    </button>
                    @if ($editando)
                        <div class="erp-pdv-acesso-rapido__tab-actions">
                            <button type="button" wire:click="moverAbaAcessoRapido({{ $index }}, -1)" title="Mover aba à esquerda" @disabled($index <= 0)>‹</button>
                            <button type="button" wire:click="moverAbaAcessoRapido({{ $index }}, 1)" title="Mover aba à direita" @disabled($index >= count($abas) - 1)>›</button>
                            @if (($aba['type'] ?? '') !== 'favoritos')
                                <button type="button" class="is-danger" wire:click="removerAbaAcessoRapido({{ $index }})" title="Remover aba">×</button>
                            @endif
                        </div>
                    @endif
                </div>
            @endforeach
        </div>

        <div class="erp-pdv-acesso-rapido__toolbar">
            <div class="erp-pdv-acesso-rapido__toolbar-left">
                @if ($editando && $isFavoritos)
                    <span class="erp-pdv-acesso-rapido__slots-label">Quadrados</span>
                    <button type="button" class="erp-pdv-acesso-rapido__qty-btn" wire:click="diminuirAcessoRapidoSlots" title="Diminuir">−</button>
                    <strong class="erp-pdv-acesso-rapido__slots-count">{{ $slots }}</strong>
                    <button type="button" class="erp-pdv-acesso-rapido__qty-btn" wire:click="aumentarAcessoRapidoSlots" title="Aumentar">+</button>
                @else
                    <span class="erp-pdv-acesso-rapido__hint">
                        {{ $atalhosPreenchidos }}/{{ $slots }} atalhos
                        @if ($grupoAba)
                            — {{ $grupoAba }}
                        @elseif ($isFavoritos)
                            — Favoritos
                        @endif
                    </span>
                @endif
            </div>
            <button
                type="button"
                class="erp-pdv-acesso-rapido__edit-btn {{ $editando ? 'is-active' : '' }}"
                wire:click="toggleAcessoRapidoEditar"
            >
                {{ $editando ? 'Concluir edição' : 'Editar atalhos' }}
            </button>
        </div>

        @if ($editando)
            <div class="erp-pdv-acesso-rapido__edit-line has-search">
                <div class="erp-pdv-acesso-rapido__edit-grupo">
                    <label class="erp-pdv-acesso-rapido__abas-edit-label" for="erp-pdv-acesso-rapido-grupo-add">Grupo</label>
                    <div class="erp-pdv-acesso-rapido__abas-edit-row">
                        <select
                            id="erp-pdv-acesso-rapido-grupo-add"
                            class="erp-pdv-acesso-rapido__grupo-select"
                            wire:model="acessoRapidoGrupoAdd"
                        >
                            <option value="">Selecione o grupo…</option>
                            @foreach ($gruposDisponiveis as $grupoOpt)
                                <option value="{{ $grupoOpt['nome'] }}">{{ $grupoOpt['label'] }}</option>
                            @endforeach
                        </select>
                        <button
                            type="button"
                            class="erp-pdv-acesso-rapido__add-aba-btn"
                            wire:click="adicionarAbaAcessoRapidoGrupo"
                            @disabled($gruposDisponiveis === [])
                        >
                            Incluir aba
                        </button>
                    </div>
                </div>

                <div class="erp-pdv-acesso-rapido__edit-busca">
                    <label class="erp-pdv-acesso-rapido__abas-edit-label" for="erp-pdv-acesso-rapido-busca">
                        Buscar produto
                        @if ($grupoAba)
                            <span class="erp-pdv-acesso-rapido__busca-filtro">({{ $grupoAba }})</span>
                        @endif
                    </label>
                    <div class="erp-pdv-acesso-rapido__search">
                        <input
                            id="erp-pdv-acesso-rapido-busca"
                            type="text"
                            wire:model.live.debounce.250ms="acessoRapidoBusca"
                            class="erp-pdv-acesso-rapido__search-input"
                            placeholder="{{ $grupoAba ? 'Código ou nome do grupo…' : 'Código ou nome para adicionar…' }}"
                            autocomplete="off"
                            data-erp-uppercase
                        >
                        @if ($slotAlvo !== null)
                            <span class="erp-pdv-acesso-rapido__alvo">Slot {{ $slotAlvo + 1 }}</span>
                        @endif
                    </div>
                </div>
            </div>

            @if (($acessoRapidoBuscaResults ?? []) !== [])
                <div class="erp-pdv-acesso-rapido__results">
                    @foreach ($acessoRapidoBuscaResults as $row)
                        <button
                            type="button"
                            class="erp-pdv-acesso-rapido__result"
                            wire:click="atribuirProdutoAcessoRapido({{ (int) $row['product_id'] }})"
                        >
                            <span class="erp-pdv-acesso-rapido__result-code">{{ $row['codigo'] }}</span>
                            <span class="erp-pdv-acesso-rapido__result-name">{{ $row['descricao'] }}</span>
                            <span class="erp-pdv-acesso-rapido__result-price">R$ {{ $row['preco'] }}</span>
                        </button>
                    @endforeach
                </div>
            @endif
        @endif

        <div class="erp-pdv-acesso-rapido__grid" style="--erp-ar-cols: {{ min(6, max(3, (int) ceil(sqrt($slots)))) }};">
            @for ($i = 0; $i < $slots; $i++)
                @php($tile = $tiles[$i] ?? null)
                <div
                    @class([
                        'erp-pdv-acesso-rapido__tile',
                        'is-empty' => $tile === null,
                        'is-selected' => $editando && $slotAlvo === $i,
                        'is-editing' => $editando,
                    ])
                >
                    @if ($tile === null)
                        @if ($editando)
                            <button
                                type="button"
                                class="erp-pdv-acesso-rapido__tile-btn"
                                wire:click="selecionarSlotAcessoRapido({{ $i }})"
                            >
                                <span class="erp-pdv-acesso-rapido__plus">+</span>
                                <span class="erp-pdv-acesso-rapido__empty-label">Vazio</span>
                            </button>
                        @else
                            <div class="erp-pdv-acesso-rapido__tile-btn" aria-hidden="true">
                                <span class="erp-pdv-acesso-rapido__empty-label">—</span>
                            </div>
                        @endif
                    @else
                        @php($fotoUrl = trim((string) ($tile['foto_url'] ?? '')))
                        <button
                            type="button"
                            @class([
                                'erp-pdv-acesso-rapido__tile-btn',
                                'has-foto' => $fotoUrl !== '',
                            ])
                            x-on:click.prevent="$wire.lancarAcessoRapido({{ $i }}, document.getElementById('erp-pdv-search')?.value ?? '', window.currentPdvAcessoRapidoOpenToken?.() ?? 0)"
                        >
                            @if ($fotoUrl !== '')
                                <span class="erp-pdv-acesso-rapido__foto-wrap" aria-hidden="true">
                                    <img
                                        class="erp-pdv-acesso-rapido__foto"
                                        src="{{ $fotoUrl }}"
                                        alt=""
                                        width="80"
                                        height="96"
                                        loading="lazy"
                                        decoding="async"
                                    >
                                </span>
                                <span class="erp-pdv-acesso-rapido__meta">
                                    <span class="erp-pdv-acesso-rapido__name">{{ \Illuminate\Support\Str::limit($tile['descricao'], 72) }}</span>
                                    <span class="erp-pdv-acesso-rapido__price">R$ {{ $tile['preco'] }}</span>
                                    <span class="erp-pdv-acesso-rapido__code">Cód. {{ $tile['codigo'] }}</span>
                                </span>
                            @else
                                <span class="erp-pdv-acesso-rapido__name">{{ \Illuminate\Support\Str::limit($tile['descricao'], 72) }}</span>
                                <span class="erp-pdv-acesso-rapido__price">R$ {{ $tile['preco'] }}</span>
                                <span class="erp-pdv-acesso-rapido__code">Cód. {{ $tile['codigo'] }}</span>
                            @endif
                        </button>
                        @if ($editando)
                            <div class="erp-pdv-acesso-rapido__tile-actions">
                                <button type="button" wire:click="moverAcessoRapidoSlot({{ $i }}, -1)" title="Mover à esquerda" @disabled($i <= 0)>‹</button>
                                <button type="button" wire:click="moverAcessoRapidoSlot({{ $i }}, 1)" title="Mover à direita" @disabled($i >= $slots - 1)>›</button>
                                <button type="button" wire:click="removerAcessoRapidoSlot({{ $i }})" title="Remover" class="is-danger">×</button>
                            </div>
                        @endif
                    @endif
                </div>
            @endfor
        </div>

        <x-slot:footer>
            <button
                type="button"
                wire:click="fecharAcessoRapido"
                class="erp-pdv-caixa-modal__btn erp-pdv-caixa-modal__btn--primary erp-pdv-acesso-rapido__close-btn"
                title="Fechar (Esc)"
            >
                <kbd>Esc</kbd>
                <span>Fechar</span>
            </button>
        </x-slot:footer>
    </x-pdvui::modal-shell>
@endif
</div>
