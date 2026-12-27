<x-filament-panels::page>
    @php
        $hubUrl = $this->hubPublicoUrl();
    @endphp

    <div class="gestor-shell" data-theme="{{ $this->gestorTema }}">
        <div class="gestor-shell__inner">
            @include('filament.gestor.partials.top', [
                'title' => 'Multiempresas',
                'subtitle' => 'Cadastre os servidores do UNI Gestor Web',
                'eyebrow' => 'Acesso centralizado',
            ])

            {{-- Endereço único de acesso --}}
            <section class="gestor-multi-link-card" aria-label="Endereço único de acesso">
                <p class="gestor-kicker">Endereço único de acesso (iPhone / Safari)</p>
                <p class="gestor-multi-link-card__url" id="gestor-hub-url-text">{{ $hubUrl }}</p>
                <div class="gestor-multi-link-card__actions">
                    <button
                        type="button"
                        class="gestor-btn gestor-btn--primary gestor-btn--sm"
                        onclick="window.UnitecGestorCopyHubUrl && window.UnitecGestorCopyHubUrl(this)"
                    >
                        Copiar endereço
                    </button>
                    <a href="{{ $this->hubUrlGestor() }}" class="gestor-btn gestor-btn--ghost gestor-btn--sm" wire:navigate>
                        Abrir Hub
                    </a>
                </div>
                <p class="gestor-multi-link-card__hint">
                    Abra este endereço no Safari do iPhone e toque em <strong>Compartilhar → Adicionar à Tela de Início</strong>.
                    Cada servidor mantém seu próprio login e dados.
                </p>
            </section>

            {{-- Barra de ação --}}
            @if (! $mostrarFormulario)
                <div class="gestor-multi-toolbar">
                    <button type="button" class="gestor-btn gestor-btn--primary" wire:click="novoRegistro">
                        + Adicionar empresa
                    </button>
                </div>
            @endif

            {{-- Formulário de cadastro / edição --}}
            @if ($mostrarFormulario)
                <section class="gestor-multi-form" aria-label="Cadastro de empresa">
                    <div class="gestor-multi-form__head">
                        <h2>{{ $editandoId ? 'Editar empresa' : 'Nova empresa' }}</h2>
                        @if (! $editandoId)
                            <button
                                type="button"
                                class="gestor-link-btn"
                                wire:click="preencherComEmpresaAtual"
                            >
                                Usar esta empresa
                            </button>
                        @endif
                    </div>

                    @if ($erroForm !== '')
                        <div class="gestor-multi-alert" role="alert">{{ $erroForm }}</div>
                    @endif

                    <form wire:submit="salvar" class="gestor-multi-form__fields" autocomplete="off">
                        <label class="gestor-field">
                            <span class="gestor-field__label">Nome da empresa *</span>
                            <input
                                type="text"
                                class="gestor-field__input gestor-multi-input"
                                wire:model="nome"
                                maxlength="120"
                                placeholder="Ex.: Loja Centro"
                                required
                            >
                        </label>

                        <label class="gestor-field">
                            <span class="gestor-field__label">CNPJ</span>
                            <input
                                type="text"
                                class="gestor-field__input gestor-multi-input"
                                wire:model="cnpj"
                                data-mask="cpf-cnpj"
                                data-mask-pessoa="juridica"
                                inputmode="numeric"
                                maxlength="18"
                                placeholder="00.000.000/0000-00"
                            >
                        </label>

                        <label class="gestor-field">
                            <span class="gestor-field__label">Endereço do Gestor *</span>
                            <input
                                type="url"
                                class="gestor-field__input gestor-multi-input"
                                wire:model="urlGestor"
                                maxlength="500"
                                inputmode="url"
                                autocapitalize="none"
                                autocorrect="off"
                                spellcheck="false"
                                placeholder="https://loja1.unierp.uk/gestor"
                                required
                            >
                            <small class="gestor-multi-field-hint">
                                Use HTTPS para funcionar corretamente como app na Tela de Início do iPhone.
                            </small>
                        </label>

                        <div class="gestor-multi-form__row">
                            <label class="gestor-field">
                                <span class="gestor-field__label">Ordem</span>
                                <input
                                    type="number"
                                    class="gestor-field__input gestor-multi-input"
                                    wire:model="ordem"
                                    min="0"
                                    max="9999"
                                    inputmode="numeric"
                                >
                            </label>

                            <label class="gestor-multi-check">
                                <input type="checkbox" wire:model="ativo">
                                <span>Ativa no Hub</span>
                            </label>
                        </div>

                        <div class="gestor-multi-form__actions">
                            <button type="submit" class="gestor-btn gestor-btn--primary" wire:loading.attr="disabled">
                                {{ $editandoId ? 'Salvar alterações' : 'Cadastrar empresa' }}
                            </button>
                            <button type="button" class="gestor-btn gestor-btn--ghost" wire:click="cancelarEdicao">
                                Cancelar
                            </button>
                        </div>
                    </form>
                </section>
            @endif

            {{-- Lista de servidores cadastrados --}}
            <section class="gestor-section" aria-label="Empresas cadastradas">
                <div class="gestor-section__head">
                    <h2>Empresas cadastradas ({{ count($registros) }})</h2>
                </div>

                @if ($registros === [])
                    <div class="gestor-hub-empty">
                        <p class="gestor-hub-empty__title">Nenhuma empresa cadastrada</p>
                        <p class="gestor-hub-empty__text">
                            Clientes com apenas uma empresa não precisam configurar esta tela.
                            Adicione 2 ou mais servidores para habilitar a troca rápida.
                        </p>
                    </div>
                @else
                    <div class="gestor-multi-list">
                        @foreach ($registros as $item)
                            <article class="gestor-multi-item {{ ! $item['ativo'] ? 'is-inactive' : '' }}" wire:key="srv-{{ $item['id'] }}">
                                <div class="gestor-multi-item__info">
                                    <div class="gestor-hub-card__top">
                                        <strong class="gestor-hub-card__name">{{ $item['nome'] }}</strong>
                                        @if (! $item['ativo'])
                                            <span class="gestor-hub-badge gestor-hub-badge--off">Inativa</span>
                                        @elseif ($item['atual'])
                                            <span class="gestor-hub-badge gestor-hub-badge--local">Este servidor</span>
                                        @endif
                                    </div>
                                    @if ($item['cnpj'] !== '')
                                        <p class="gestor-hub-card__cnpj">CNPJ {{ $item['cnpj'] }}</p>
                                    @endif
                                    <p class="gestor-hub-card__host">{{ $item['url_gestor'] }}</p>
                                </div>

                                <div class="gestor-multi-item__actions">
                                    @if ($item['ativo'])
                                        <a
                                            href="{{ $item['url_acesso'] }}"
                                            class="gestor-mini-btn gestor-mini-btn--primary"
                                            @if ($item['atual']) wire:navigate @endif
                                        >Abrir</a>
                                    @endif
                                    <button type="button" class="gestor-mini-btn" wire:click="editar({{ $item['id'] }})">
                                        Editar
                                    </button>
                                    <button type="button" class="gestor-mini-btn" wire:click="alternarAtivo({{ $item['id'] }})">
                                        {{ $item['ativo'] ? 'Desativar' : 'Ativar' }}
                                    </button>
                                    <button
                                        type="button"
                                        class="gestor-mini-btn gestor-mini-btn--danger"
                                        wire:click="excluir({{ $item['id'] }})"
                                        wire:confirm="Remover {{ $item['nome'] }} da lista de empresas?"
                                    >
                                        Excluir
                                    </button>
                                </div>
                            </article>
                        @endforeach
                    </div>
                @endif
            </section>
        </div>

        @include('filament.gestor.partials.bottom-nav')
    </div>

    <script>
        window.UnitecGestorCopyHubUrl = function (btn) {
            var el = document.getElementById('gestor-hub-url-text');
            var text = el ? (el.textContent || '').trim() : '';
            if (!text) return;

            function done() {
                if (!btn) return;
                var prev = btn.textContent;
                btn.textContent = 'Endereço copiado!';
                window.setTimeout(function () { btn.textContent = prev; }, 1800);
            }

            if (navigator.clipboard && navigator.clipboard.writeText) {
                navigator.clipboard.writeText(text).then(done).catch(function () {
                    window.prompt('Copie o endereço único:', text);
                });
            } else {
                window.prompt('Copie o endereço único:', text);
            }
        };
    </script>
</x-filament-panels::page>
