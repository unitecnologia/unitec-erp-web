<x-filament-panels::page>
    @php
        $lista = $this->servidoresFiltrados();
        $total = count($servidores);
    @endphp

    <div class="gestor-shell" data-theme="{{ $this->gestorTema }}">
        <div class="gestor-shell__inner gestor-shell__inner--hub">
            <header class="gestor-head">
                <div class="gestor-head__text">
                    <p class="gestor-head__eyebrow">UNI Gestor Web</p>
                    <h1 class="gestor-head__title">Minhas empresas</h1>
                    <p class="gestor-head__meta">
                        @if ($total > 0)
                            {{ $total }} {{ $total === 1 ? 'empresa ativa' : 'empresas ativas' }} · acesso independente por servidor
                        @else
                            Cadastre os servidores para alternar com 1 toque
                        @endif
                    </p>
                </div>
                <div class="gestor-head__actions">
                    <a
                        href="{{ $this->gerenciarUrl() }}"
                        class="gestor-icon-btn"
                        title="Gerenciar empresas"
                        aria-label="Gerenciar empresas"
                        wire:navigate
                    >⚙</a>
                    <button
                        type="button"
                        class="gestor-icon-btn"
                        wire:click="toggleTema"
                        title="Tema claro/escuro"
                        aria-label="Alternar tema"
                    >
                        <span class="gestor-icon-btn__glyph" data-theme-toggle></span>
                    </button>
                </div>
            </header>

            @if ($total >= 5)
                <div class="gestor-hub-search">
                    <input
                        type="search"
                        class="gestor-field__input gestor-hub-search__input"
                        wire:model.live.debounce.200ms="busca"
                        placeholder="Buscar por nome, CNPJ ou endereço..."
                        aria-label="Buscar empresa"
                        autocomplete="off"
                    >
                </div>
            @endif

            @if ($total === 0)
                <section class="gestor-hub-empty">
                    <p class="gestor-hub-empty__title">Nenhuma empresa cadastrada no Hub</p>
                    <p class="gestor-hub-empty__text">
                        Cadastre o nome, CNPJ e endereço do Gestor de cada servidor para acessar todas as suas empresas por este endereço único.
                    </p>
                    <div class="gestor-hub-empty__actions">
                        <a href="{{ $this->gerenciarUrl() }}" class="gestor-btn gestor-btn--primary" wire:navigate>
                            + Cadastrar empresas
                        </a>
                        <a href="{{ $this->dashboardUrl() }}" class="gestor-btn gestor-btn--ghost" wire:navigate>
                            Abrir empresa atual
                        </a>
                    </div>
                </section>
            @elseif (count($lista) === 0)
                <section class="gestor-hub-empty">
                    <p class="gestor-hub-empty__title">Nenhuma empresa encontrada</p>
                    <p class="gestor-hub-empty__text">Tente outro nome, CNPJ ou domínio.</p>
                </section>
            @else
                <section class="gestor-hub-list" aria-label="Empresas disponíveis" id="gestor-hub-list">
                    @foreach ($lista as $item)
                        <a
                            href="{{ $item['url_acesso'] }}"
                            class="gestor-hub-card {{ $item['atual'] ? 'is-current' : '' }}"
                            data-gestor-hub-card="{{ $item['id'] }}"
                            data-gestor-hub-nome="{{ $item['nome'] }}"
                            @if ($item['atual']) wire:navigate @endif
                        >
                            <div class="gestor-hub-card__body">
                                <div class="gestor-hub-card__top">
                                    <strong class="gestor-hub-card__name">{{ $item['nome'] }}</strong>
                                    @if ($item['atual'])
                                        <span class="gestor-hub-badge gestor-hub-badge--local">Este servidor</span>
                                    @else
                                        <span class="gestor-hub-badge">Servidor remoto</span>
                                    @endif
                                </div>
                                @if ($item['cnpj'] !== '')
                                    <p class="gestor-hub-card__cnpj">CNPJ {{ $item['cnpj'] }}</p>
                                @endif
                                <p class="gestor-hub-card__host">{{ $item['host'] }}</p>
                            </div>
                            <span class="gestor-hub-card__arrow" aria-hidden="true">›</span>
                        </a>
                    @endforeach
                </section>
            @endif

            <footer class="gestor-hub-foot">
                <a href="{{ $this->gerenciarUrl() }}" class="gestor-hub-foot__link" wire:navigate>
                    Gerenciar empresas e servidores
                </a>
                <p class="gestor-hub-foot__tip" id="gestor-hub-ios-tip" hidden>
                    No iPhone (Safari): toque em <strong>Compartilhar</strong> → <strong>Adicionar à Tela de Início</strong> para abrir como app.
                </p>
            </footer>
        </div>
    </div>

    <script>
        (function () {
            var LAST_KEY = 'unitec_gestor_hub_last_id';

            function markLastAndBind() {
                var list = document.getElementById('gestor-hub-list');
                if (list) {
                    var lastId = null;
                    try { lastId = localStorage.getItem(LAST_KEY); } catch (e) {}

                    list.querySelectorAll('[data-gestor-hub-card]').forEach(function (card) {
                        var id = card.getAttribute('data-gestor-hub-card');
                        if (lastId && id === lastId && !card.querySelector('.gestor-hub-badge--recent')) {
                            var top = card.querySelector('.gestor-hub-card__top');
                            if (top) {
                                var tag = document.createElement('span');
                                tag.className = 'gestor-hub-badge gestor-hub-badge--recent';
                                tag.textContent = 'Último acesso';
                                top.appendChild(tag);
                            }
                        }

                        if (!card.__hubBound) {
                            card.__hubBound = true;
                            card.addEventListener('click', function () {
                                try { localStorage.setItem(LAST_KEY, id || ''); } catch (e) {}
                            });
                        }
                    });
                }

                var tip = document.getElementById('gestor-hub-ios-tip');
                if (tip) {
                    var ua = navigator.userAgent || '';
                    var isIos = /iPad|iPhone|iPod/.test(ua) || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
                    var standalone = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
                    tip.hidden = !(isIos && !standalone);
                }
            }

            document.addEventListener('DOMContentLoaded', markLastAndBind);
            document.addEventListener('livewire:navigated', markLastAndBind);
            if (document.readyState !== 'loading') markLastAndBind();
        })();
    </script>
</x-filament-panels::page>
