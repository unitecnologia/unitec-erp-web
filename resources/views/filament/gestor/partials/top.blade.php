@php
    $empresasOpts = method_exists($this, 'empresasGestor') ? $this->empresasGestor() : [];
    $multiEmpresa = count($empresasOpts) > 1;
    $possuiMultiServidores = method_exists($this, 'possuiMultiServidoresGestor') && $this->possuiMultiServidoresGestor();
    $hubReturnRemoto = method_exists($this, 'hubReturnUrlGestor') ? $this->hubReturnUrlGestor() : null;
    $servidoresSwitch = $possuiMultiServidores ? $this->servidoresMultiEmpresaGestor() : [];
    $metaExtra = $subtitle ?? null;
    if ($multiEmpresa && is_string($metaExtra) && $metaExtra !== '') {
        $nomeEmpresa = method_exists($this, 'empresaNome') ? (string) $this->empresaNome() : '';
        if ($nomeEmpresa !== '') {
            $metaExtra = trim((string) preg_replace('/^\s*'.preg_quote($nomeEmpresa, '/').'\s*[·•\-]\s*/u', '', $metaExtra));
        }
    }
@endphp

<header class="gestor-head">
    <div class="gestor-head__text">
        <p class="gestor-head__eyebrow">{{ $eyebrow ?? 'Unitec Executivo' }}</p>
        <h1 class="gestor-head__title">{{ $title }}</h1>
        @if ($multiEmpresa)
            <label class="gestor-empresa">
                <span class="gestor-empresa__label">Empresa</span>
                <select
                    class="gestor-empresa__select"
                    wire:model.live="empresaGestorId"
                    aria-label="Trocar empresa"
                >
                    @foreach ($empresasOpts as $id => $nome)
                        <option value="{{ $id }}">{{ $nome }}</option>
                    @endforeach
                </select>
            </label>
            @if (filled($metaExtra))
                <p class="gestor-head__meta">{{ $metaExtra }}</p>
            @endif
        @elseif (! empty($subtitle))
            <p class="gestor-head__meta">{{ $subtitle }}</p>
        @endif

        @if ($possuiMultiServidores)
            <button
                type="button"
                class="gestor-switch-chip"
                onclick="window.UnitecGestorSwitch && window.UnitecGestorSwitch.open()"
                aria-haspopup="dialog"
                aria-controls="gestor-switch-sheet"
            >
                <span class="gestor-switch-chip__icon" aria-hidden="true">⇄</span>
                <span>Trocar empresa</span>
            </button>
        @elseif (filled($hubReturnRemoto))
            <a href="{{ $hubReturnRemoto }}" class="gestor-switch-chip">
                <span class="gestor-switch-chip__icon" aria-hidden="true">⇄</span>
                <span>Trocar empresa</span>
            </a>
        @endif
    </div>
    <div class="gestor-head__actions">
        @isset($notify_url)
            <a href="{{ $notify_url }}" class="gestor-icon-btn" title="Notificações / aprovações" aria-label="Notificações" wire:navigate>🔔</a>
        @endisset
        <button type="button" class="gestor-icon-btn" wire:click="toggleTema" title="Tema claro/escuro" aria-label="Alternar tema">
            <span class="gestor-icon-btn__glyph" data-theme-toggle></span>
        </button>
        @if (! empty($refresh))
            <button type="button" class="gestor-icon-btn" wire:click="{{ $refresh }}" title="Atualizar" aria-label="Atualizar">
                ↻
            </button>
        @endif
    </div>
</header>

@if ($possuiMultiServidores)
    <div
        class="gestor-sheet-backdrop"
        id="gestor-switch-sheet"
        hidden
        role="dialog"
        aria-modal="true"
        aria-label="Selecionar empresa"
        onclick="if (event.target === this && window.UnitecGestorSwitch) window.UnitecGestorSwitch.close()"
    >
        <div class="gestor-sheet">
            <div class="gestor-sheet__handle" aria-hidden="true"></div>
            <div class="gestor-sheet__head">
                <h2>Trocar empresa</h2>
                <button
                    type="button"
                    class="gestor-sheet__close"
                    onclick="window.UnitecGestorSwitch && window.UnitecGestorSwitch.close()"
                    aria-label="Fechar"
                >✕</button>
            </div>
            <div class="gestor-sheet__list">
                @foreach ($servidoresSwitch as $srv)
                    <a
                        href="{{ $srv['url_acesso'] }}"
                        class="gestor-sheet__item {{ $srv['atual'] ? 'is-current' : '' }}"
                        onclick="window.UnitecGestorSwitch && window.UnitecGestorSwitch.mark({{ $srv['id'] }})"
                        @if ($srv['atual']) wire:navigate @endif
                    >
                        <span class="gestor-sheet__item-copy">
                            <strong>{{ $srv['nome'] }}</strong>
                            @if ($srv['cnpj'] !== '')
                                <small>CNPJ {{ $srv['cnpj'] }}</small>
                            @endif
                            <small class="gestor-sheet__item-host">{{ $srv['host'] }}</small>
                        </span>
                        @if ($srv['atual'])
                            <span class="gestor-hub-badge gestor-hub-badge--local">Atual</span>
                        @else
                            <span class="gestor-sheet__item-arrow" aria-hidden="true">›</span>
                        @endif
                    </a>
                @endforeach
            </div>
            <div class="gestor-sheet__foot">
                <a href="{{ $this->hubUrlGestor() }}" class="gestor-sheet__foot-link" wire:navigate>
                    Abrir Hub
                </a>
                <a href="{{ $this->empresasCadastroUrlGestor() }}" class="gestor-sheet__foot-link" wire:navigate>
                    Gerenciar empresas
                </a>
            </div>
        </div>
    </div>

    <script>
        (function () {
            if (window.UnitecGestorSwitch) return;

            window.UnitecGestorSwitch = {
                open: function () {
                    var el = document.getElementById('gestor-switch-sheet');
                    if (!el) return;
                    el.hidden = false;
                    document.body.style.overflow = 'hidden';
                },
                close: function () {
                    var el = document.getElementById('gestor-switch-sheet');
                    if (!el) return;
                    el.hidden = true;
                    document.body.style.overflow = '';
                },
                mark: function (id) {
                    try { localStorage.setItem('unitec_gestor_hub_last_id', String(id || '')); } catch (e) {}
                    this.close();
                }
            };

            document.addEventListener('keydown', function (e) {
                if (e.key === 'Escape') {
                    window.UnitecGestorSwitch.close();
                }
            });
            document.addEventListener('livewire:navigated', function () {
                document.body.style.overflow = '';
            });
        })();
    </script>
@endif
