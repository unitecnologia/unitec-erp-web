{{-- Modal de ações da plataforma de origem (Controle de Expedição). Só renderiza, e só consulta, com o modal aberto. --}}
@if ($this->acoesEntregaId !== null)
    @php
        $acoesEntrega = $this->acoesEntrega;
        $acoesChave = $acoesEntrega
            ? (app(\App\Support\Erp\Expedicao\ExpedicaoPlataformas::class)->identificar([$acoesEntrega])[$this->acoesEntregaId] ?? null)
            : null;
        $acoesPlataforma = \App\Support\Erp\Expedicao\ExpedicaoPlataformas::dados($acoesChave);
    @endphp
    @if ($acoesEntrega && $acoesPlataforma)
        @php
            // Cabeçalho padrão (vale para qualquer plataforma): origem, nº no ERP, nº original na plataforma e cliente.
            // O ID interno do banco nunca é exibido.
            $numeroErp = ltrim((string) ($acoesEntrega->venda?->numero ?? ''), '0');
            $numeroExterno = \App\Support\Erp\Expedicao\ExpedicaoPlataformas::numeroNaPlataforma($acoesChave, $acoesEntrega);
        @endphp
        <div
            class="erp-exp-acoes-modal"
            role="dialog"
            aria-modal="true"
            aria-labelledby="erp-exp-acoes-title"
            wire:keydown.escape="fecharAcoesPlataforma"
        >
            <div class="erp-exp-acoes-modal__box">
                <header class="erp-exp-acoes-modal__header">
                    <div class="erp-exp-acoes-modal__titulo">
                        <h2 id="erp-exp-acoes-title">Pedido {{ $numeroErp !== '' ? $numeroErp : '—' }}</h2>
                        <span class="erp-exp-plat erp-exp-plat--{{ $acoesPlataforma['cor'] }}">{{ $acoesPlataforma['label'] }}</span>
                    </div>
                    <button type="button" wire:click="fecharAcoesPlataforma" class="erp-exp-acoes-modal__fechar" aria-label="Fechar" title="Fechar (Esc)">&times;</button>
                </header>
                @if (filled($numeroExterno))
                    <p
                        class="erp-exp-acoes-modal__externo"
                        x-data="{
                            copiado: false,
                            copiar() {
                                const texto = @js((string) $numeroExterno);
                                const ok = () => { this.copiado = true; setTimeout(() => this.copiado = false, 1500); };
                                const reserva = () => {
                                    const a = document.createElement('textarea');
                                    a.value = texto;
                                    document.body.appendChild(a);
                                    a.select();
                                    try { document.execCommand('copy'); } catch (e) {}
                                    a.remove();
                                    ok();
                                };
                                navigator.clipboard ? navigator.clipboard.writeText(texto).then(ok, reserva) : reserva();
                            },
                        }"
                    >
                        <span class="erp-exp-acoes-modal__externo-rotulo">{{ $acoesPlataforma['rotulo_externo'] }}</span>
                        <strong>{{ $numeroExterno }}</strong>
                        <button type="button" class="erp-exp-acoes-modal__copiar" x-on:click="copiar()" title="Copiar o número do pedido" aria-label="Copiar o número do pedido">
                            <span x-show="! copiado">Copiar</span>
                            <span x-show="copiado" x-cloak>Copiado</span>
                        </button>
                    </p>
                @endif
                <p class="erp-exp-acoes-modal__cliente">{{ filled($acoesEntrega->cliente_nome) ? $acoesEntrega->cliente_nome : 'CONSUMIDOR' }}</p>

                {{-- Cada plataforma tem a sua vista; nova plataforma = nova vista + entrada em ExpedicaoPlataformas::catalogo(). --}}
                @include($acoesPlataforma['vista'], ['entregaId' => $this->acoesEntregaId])

                <footer class="erp-exp-acoes-modal__rodape">
                    <button type="button" wire:click="fecharAcoesPlataforma" class="erp-exp-tt-modal__cancelar">Fechar</button>
                </footer>
            </div>
        </div>
    @endif
@endif
