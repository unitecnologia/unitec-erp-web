@if ($this->nfeTranspXmlModalOpen)
    @php
        $lista = $this->nfeTranspXmlListaPagina();
        $todasMarcadas = $this->nfeTranspXmlTodas && $this->nfeTranspXmlExcluidas === [];
    @endphp
    <div
        class="erp-lookup-modal erp-orc-email-modal erp-nfe-transp-xml-modal"
        wire:keydown.escape="closeNfeTransportadoraXmlModal"
        wire:keydown.f5.prevent="sendNfeTranspXmlEmail"
    >
        <div class="erp-lookup-modal__backdrop" wire:click="closeNfeTransportadoraXmlModal"></div>

        <div class="erp-lookup-modal__window" role="dialog" aria-modal="true" aria-labelledby="erp-nfe-transp-xml-title">
            <div class="erp-lookup-modal__titlebar">
                <span id="erp-nfe-transp-xml-title">Enviar Transportadora</span>
                <button
                    type="button"
                    class="erp-lookup-modal__close"
                    wire:click="closeNfeTransportadoraXmlModal"
                    title="Fechar"
                >✕</button>
            </div>

            <div class="erp-lookup-modal__body erp-orc-email-modal__body">
                <div class="erp-orc-email-modal__field erp-nfe-transp-xml-modal__lookup">
                    <label class="erp-orc-email-modal__label" for="nfe-transp-xml-busca">Transportadora:</label>
                    <div class="erp-nfe-transp-xml-modal__lookup-wrap">
                        <input
                            id="nfe-transp-xml-busca"
                            type="text"
                            wire:model.live.debounce.250ms="nfeTranspXmlBusca"
                            class="erp-orc-email-modal__input"
                            autocomplete="off"
                            placeholder="Código, nome ou CNPJ"
                        >
                        @if ($this->nfeTranspXmlSugestoesOpen)
                            @if ($this->nfeTranspXmlSugestoes !== [])
                                <ul class="erp-nfe-transportadora__suggest" role="listbox" aria-label="Transportadoras encontradas">
                                    @foreach ($this->nfeTranspXmlSugestoes as $sug)
                                        <li wire:key="nfe-transp-xml-sug-{{ $sug['id'] }}" role="presentation">
                                            <button
                                                type="button"
                                                role="option"
                                                wire:click="selecionarNfeTranspXmlTransportadora({{ $sug['id'] }})"
                                            >
                                                <span class="erp-nfe-transportadora__suggest-code">{{ $sug['codigo'] ?: '—' }}</span>
                                                <span class="erp-nfe-transportadora__suggest-nome">{{ $sug['nome'] }}</span>
                                                @if (filled($sug['cpf_cnpj'] ?? null))
                                                    <span class="erp-nfe-transportadora__suggest-doc">{{ $sug['cpf_cnpj'] }}</span>
                                                @endif
                                            </button>
                                        </li>
                                    @endforeach
                                </ul>
                            @else
                                <div class="erp-nfe-transportadora__suggest erp-nfe-transportadora__suggest--empty" role="status">
                                    <p class="erp-nfe-transportadora__suggest-empty-text">Nenhuma transportadora cadastrada encontrada.</p>
                                </div>
                            @endif
                        @endif
                    </div>
                </div>

                <div class="erp-nfe-transp-xml-modal__periodo">
                    <div class="erp-orc-email-modal__field">
                        <label class="erp-orc-email-modal__label" for="nfe-transp-xml-de">Data inicial:</label>
                        <input
                            id="nfe-transp-xml-de"
                            type="date"
                            wire:model.live="nfeTranspXmlDe"
                            class="erp-orc-email-modal__input"
                        >
                    </div>
                    <div class="erp-orc-email-modal__field">
                        <label class="erp-orc-email-modal__label" for="nfe-transp-xml-ate">Data final:</label>
                        <input
                            id="nfe-transp-xml-ate"
                            type="date"
                            wire:model.live="nfeTranspXmlAte"
                            class="erp-orc-email-modal__input"
                        >
                    </div>
                </div>

                <div class="erp-nfe-transp-xml-modal__lista">
                    <div class="erp-nfe-transp-xml-modal__lista-head">
                        <label class="erp-nfe-transp-xml-modal__todas">
                            <input
                                type="checkbox"
                                wire:click.prevent="toggleNfeTranspXmlTodas"
                                @checked($todasMarcadas)
                            >
                            <span>Todas</span>
                        </label>
                        <span>{{ $lista['selecionadas'] }} de {{ $lista['total'] }} NF-e autorizada(s)</span>
                    </div>

                    <div class="erp-nfe-transp-xml-modal__grid-wrap">
                        <table class="erp-nfe-transp-xml-modal__grid">
                            <thead>
                                <tr>
                                    <th></th>
                                    <th>Número</th>
                                    <th>Série</th>
                                    <th>Emissão</th>
                                    <th>Cliente</th>
                                    <th>Total</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($lista['itens'] as $nota)
                                    <tr wire:key="nfe-transp-xml-nota-{{ $nota['id'] }}">
                                        <td>
                                            <input
                                                type="checkbox"
                                                wire:click.prevent="toggleNfeTranspXmlNota({{ $nota['id'] }})"
                                                @checked($this->nfeTranspXmlNotaMarcada($nota['id']))
                                            >
                                        </td>
                                        <td>{{ $nota['numero'] }}</td>
                                        <td>{{ $nota['serie'] }}</td>
                                        <td>{{ $nota['data'] }}</td>
                                        <td>{{ $nota['cliente'] }}</td>
                                        <td>{{ $nota['total'] }}</td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="6" class="erp-nfe-transp-xml-modal__empty">
                                            {{ $this->nfeTranspXmlTransportadoraId ? 'Nenhuma NF-e autorizada neste período.' : 'Selecione a transportadora e o período.' }}
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>

                    @if ($lista['paginas'] > 1)
                        <div class="erp-nfe-transp-xml-modal__pager">
                            <button type="button" wire:click="nfeTranspXmlPaginaAnterior" @disabled($lista['pagina'] <= 1)>Anterior</button>
                            <span>Página {{ $lista['pagina'] }} de {{ $lista['paginas'] }}</span>
                            <button type="button" wire:click="nfeTranspXmlPaginaProxima" @disabled($lista['pagina'] >= $lista['paginas'])>Próxima</button>
                        </div>
                    @endif
                </div>

                <div class="erp-orc-email-modal__field">
                    <label class="erp-orc-email-modal__label" for="nfe-transp-xml-email-to">Email:</label>
                    <input
                        id="nfe-transp-xml-email-to"
                        type="email"
                        wire:model="nfeTranspXmlEmailTo"
                        class="erp-orc-email-modal__input"
                        autocomplete="off"
                    >
                    @error('nfeTranspXmlEmailTo')
                        <span class="erp-orc-email-modal__error">{{ $message }}</span>
                    @enderror
                </div>

                <div class="erp-orc-email-modal__field">
                    <label class="erp-orc-email-modal__label" for="nfe-transp-xml-whatsapp-to">WhatsApp:</label>
                    <input
                        id="nfe-transp-xml-whatsapp-to"
                        type="text"
                        wire:model="nfeTranspXmlWhatsAppTo"
                        class="erp-orc-email-modal__input"
                        data-mask="mobile-phone"
                        autocomplete="off"
                        placeholder="(00) 00000-0000"
                    >
                    @error('nfeTranspXmlWhatsAppTo')
                        <span class="erp-orc-email-modal__error">{{ $message }}</span>
                    @enderror
                </div>

                <div class="erp-orc-email-modal__field">
                    <label class="erp-orc-email-modal__label" for="nfe-transp-xml-email-subject">Assunto:</label>
                    <input
                        id="nfe-transp-xml-email-subject"
                        type="text"
                        wire:model="nfeTranspXmlEmailSubject"
                        class="erp-orc-email-modal__input"
                    >
                    @error('nfeTranspXmlEmailSubject')
                        <span class="erp-orc-email-modal__error">{{ $message }}</span>
                    @enderror
                </div>

                <div class="erp-orc-email-modal__field">
                    <label class="erp-orc-email-modal__label" for="nfe-transp-xml-email-message">Mensagem:</label>
                    <input
                        id="nfe-transp-xml-email-message"
                        type="text"
                        wire:model="nfeTranspXmlEmailMessage"
                        class="erp-orc-email-modal__input"
                    >
                    @error('nfeTranspXmlEmailMessage')
                        <span class="erp-orc-email-modal__error">{{ $message }}</span>
                    @enderror
                </div>

                <div class="erp-orc-email-modal__field">
                    <span class="erp-orc-email-modal__label">Anexo:</span>
                    <div class="erp-orc-email-modal__attachments">
                        <span class="erp-orc-email-modal__attachment is-selected">
                            {{ $this->nfeTranspXmlPacoteAnexoLabel() }}
                        </span>
                    </div>
                </div>
            </div>

            <div class="erp-lookup-modal__actions erp-pcad-actions erp-orc-email-modal__actions">
                <button
                    type="button"
                    wire:click="baixarNfeTranspXmlZip"
                    wire:loading.attr="disabled"
                    wire:target="baixarNfeTranspXmlZip,sendNfeTranspXmlEmail,sendNfeTranspXmlWhatsApp"
                    wire:loading.class="is-busy"
                    class="erp-pcad-actions__btn"
                >
                    <span class="erp-pcad-actions__icon erp-pcad-actions__icon--save">⬇</span>
                    <span class="erp-pcad-actions__label" wire:loading.remove wire:target="baixarNfeTranspXmlZip">Baixar ZIP</span>
                    <span class="erp-pcad-actions__label" wire:loading wire:target="baixarNfeTranspXmlZip">Gerando…</span>
                </button>
                <button
                    type="button"
                    wire:click="sendNfeTranspXmlEmail"
                    wire:loading.attr="disabled"
                    wire:target="baixarNfeTranspXmlZip,sendNfeTranspXmlEmail,sendNfeTranspXmlWhatsApp"
                    wire:loading.class="is-busy"
                    class="erp-pcad-actions__btn"
                    data-erp-key="F5"
                >
                    <span class="erp-pcad-actions__icon erp-pcad-actions__icon--save">✉</span>
                    <span class="erp-pcad-actions__label" wire:loading.remove wire:target="sendNfeTranspXmlEmail"><kbd>F5</kbd> | Email</span>
                    <span class="erp-pcad-actions__label" wire:loading wire:target="sendNfeTranspXmlEmail">Enviando…</span>
                </button>
                <button
                    type="button"
                    wire:click="sendNfeTranspXmlWhatsApp"
                    wire:loading.attr="disabled"
                    wire:target="baixarNfeTranspXmlZip,sendNfeTranspXmlEmail,sendNfeTranspXmlWhatsApp"
                    wire:loading.class="is-busy"
                    class="erp-pcad-actions__btn"
                    data-erp-key="WhatsApp"
                >
                    <span class="erp-pcad-actions__icon erp-pcad-actions__icon--save">✆</span>
                    <span class="erp-pcad-actions__label" wire:loading.remove wire:target="sendNfeTranspXmlWhatsApp">WhatsApp</span>
                    <span class="erp-pcad-actions__label" wire:loading wire:target="sendNfeTranspXmlWhatsApp">Enviando…</span>
                </button>
                <button
                    type="button"
                    wire:click="closeNfeTransportadoraXmlModal"
                    wire:loading.attr="disabled"
                    wire:target="baixarNfeTranspXmlZip,sendNfeTranspXmlEmail,sendNfeTranspXmlWhatsApp"
                    class="erp-pcad-actions__btn"
                    data-erp-key="Escape"
                >
                    <span class="erp-pcad-actions__icon erp-pcad-actions__icon--exit">✕</span>
                    <span class="erp-pcad-actions__label"><kbd>ESC</kbd> | Fechar</span>
                </button>
            </div>

            <div
                class="erp-orc-email-modal__busy"
                wire:loading.flex
                wire:target="baixarNfeTranspXmlZip,sendNfeTranspXmlEmail,sendNfeTranspXmlWhatsApp"
                role="status"
                aria-live="polite"
                aria-busy="true"
            >
                <div class="erp-orc-email-modal__busy-backdrop" aria-hidden="true"></div>
                <div class="erp-orc-email-modal__busy-panel">
                    <div class="erp-orc-email-modal__busy-spinner" aria-hidden="true"></div>
                    <p class="erp-orc-email-modal__busy-status" wire:loading wire:target="baixarNfeTranspXmlZip">
                        Gerando ZIP…
                    </p>
                    <p class="erp-orc-email-modal__busy-status" wire:loading wire:target="sendNfeTranspXmlEmail">
                        Gerando pacote e enviando e-mail…
                    </p>
                    <p class="erp-orc-email-modal__busy-status" wire:loading wire:target="sendNfeTranspXmlWhatsApp">
                        Gerando pacote e enviando WhatsApp…
                    </p>
                    <div
                        class="erp-orc-email-modal__busy-track"
                        role="progressbar"
                        aria-valuemin="0"
                        aria-valuemax="100"
                        aria-label="Progresso do envio"
                    >
                        <div class="erp-orc-email-modal__busy-bar"></div>
                    </div>
                    <p class="erp-orc-email-modal__busy-hint">Aguarde, não feche esta tela.</p>
                </div>
            </div>
        </div>
    </div>
@endif
