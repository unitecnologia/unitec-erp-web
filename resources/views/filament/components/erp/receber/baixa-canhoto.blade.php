{{--
  Overlay Canhoto POS sempre no DOM do Baixa de Contas a Receber.
  Visibilidade + taxas/lupa/parcelas via Alpine + $wire (skipRender sem remorph da lista CR).
  Labels de taxa sincronizados em props públicas (crCanhotoTaxa*).
--}}
<div
    class="erp-pdv-canhoto-overlay erp-receber-baixa-canhoto-overlay"
    role="dialog"
    aria-modal="true"
    aria-labelledby="erp-cr-canhoto-title"
    x-show="$wire.finalizarCartaoCanhotoAberta"
    x-cloak
>
    <div class="erp-pdv-parcelas erp-pdv-canhoto erp-receber-baixa-canhoto">
        <header class="erp-pdv-parcelas__header">
            <h3 id="erp-cr-canhoto-title">Canhoto POS</h3>
            <button type="button" class="erp-pdv-modal__close" wire:click="cancelFinalizarCartaoCanhoto" title="Fechar">✕</button>
        </header>

        <div class="erp-pdv-parcelas__toolbar">
            <div class="erp-pdv-parcelas__avulso">
                <span class="erp-pdv-parcelas__avulso-title">Dados do canhoto</span>
                <div class="erp-pdv-parcelas__avulso-fields erp-pdv-canhoto__linha-dados">
                    <label class="erp-pdv-parcelas__field erp-pdv-parcelas__field--total">
                        <span>Total</span>
                        <input
                            type="text"
                            id="erp-cr-canhoto-total"
                            x-bind:value="$wire.crCanhotoTotalLabel"
                            readonly
                            tabindex="-1"
                        >
                    </label>
                    <label class="erp-pdv-parcelas__field erp-pdv-parcelas__field--nsu">
                        <span>NSU</span>
                        <input id="erp-cr-canhoto-nsu" type="text" wire:model="finalizarCartaoNsu" autocomplete="off">
                    </label>
                    <label class="erp-pdv-parcelas__field erp-pdv-parcelas__field--autorizacao">
                        <span>Autorização</span>
                        <input id="erp-cr-canhoto-autorizacao" type="text" wire:model="finalizarCartaoAutorizacao" autocomplete="off">
                    </label>
                    <label class="erp-pdv-parcelas__field erp-pdv-parcelas__field--maquininha">
                        <span>Maquininha</span>
                        <select id="erp-cr-canhoto-maquininha" wire:model.live="finalizarCartaoMaquininha">
                            <option value="">— Selecione —</option>
                            <template x-for="nome in ($wire.crCanhotoMaquininhas || [])" :key="'cr-maq-'+nome">
                                <option :value="nome" x-text="nome"></option>
                            </template>
                        </select>
                    </label>
                    <label class="erp-pdv-parcelas__field erp-pdv-parcelas__field--bandeira">
                        <span>Bandeira</span>
                        <select id="erp-cr-canhoto-bandeira" wire:model.live="finalizarCartaoBandeira">
                            <option value="">— Selecione —</option>
                            <template x-for="nome in ($wire.crCanhotoBandeiras || [])" :key="'cr-band-'+nome">
                                <option :value="nome" x-text="nome"></option>
                            </template>
                        </select>
                    </label>
                </div>
                <div class="erp-pdv-parcelas__avulso-fields" style="margin-top:0.5rem;">
                    <template x-if="$wire.crCanhotoOcultarParcelas">
                        <div class="erp-pdv-parcelas__avulso-fields" style="margin:0; padding:0; border:0; gap:0.5rem;">
                            <p class="erp-pdv-pix-qr__hint" style="margin:0">À vista (1x) — informe NSU/autorização e conclua.</p>
                            <button
                                type="button"
                                class="erp-pdv-modal__btn erp-pdv-canhoto-consultar-taxas"
                                wire:click="abrirConsultaTaxasCartaoCanhoto"
                                title="Consultar taxas cadastradas"
                                x-show="$wire.crCanhotoLupaVisivel"
                                x-cloak
                            >
                                🔍 Consultar taxas
                            </button>
                        </div>
                    </template>
                    <template x-if="! $wire.crCanhotoOcultarParcelas">
                        <div class="erp-pdv-parcelas__avulso-fields" style="margin:0; padding:0; border:0;">
                            <label class="erp-pdv-parcelas__field">
                                <span>Qtd. Parcelas</span>
                                <input id="erp-cr-canhoto-qtd" type="text" wire:model.live.debounce.300ms="finalizarCartaoParcelasQtd" data-mask="integer" inputmode="numeric" autocomplete="off">
                            </label>
                            <label class="erp-pdv-parcelas__field">
                                <span>Intervalo (dias)</span>
                                <input id="erp-cr-canhoto-intervalo" type="text" wire:model="finalizarCartaoIntervalo" data-mask="integer" inputmode="numeric" autocomplete="off">
                            </label>
                            <button type="button" class="erp-pdv-modal__btn erp-pdv-modal__btn--primary" wire:click="gerarParcelasCartaoCanhoto">
                                <kbd>F2</kbd> Gerar
                            </button>
                            <button
                                type="button"
                                class="erp-pdv-modal__btn erp-pdv-canhoto-consultar-taxas"
                                wire:click="abrirConsultaTaxasCartaoCanhoto"
                                title="Consultar taxas cadastradas"
                                x-show="$wire.crCanhotoLupaVisivel"
                                x-cloak
                            >
                                🔍 Consultar taxas
                            </button>
                        </div>
                    </template>
                </div>
            </div>

            <div class="erp-pdv-parcelas__toolbar-actions">
                <button type="button" class="erp-pdv-modal__btn" wire:click="cancelFinalizarCartaoCanhoto">
                    <kbd>Esc</kbd> Cancelar
                </button>
            </div>
        </div>

        <div
            class="erp-pdv-parcelas__tabelas erp-pdv-canhoto-consulta-taxas erp-receber-baixa-consulta-taxas"
            id="erp-cr-cartao-consulta-taxas"
            role="dialog"
            aria-modal="true"
            aria-label="Consultar taxas"
            x-show="$wire.finalizarCartaoConsultaTaxasAberta"
            x-cloak
        >
            <div class="erp-pdv-parcelas__tabelas-head">
                <strong>Consultar taxas</strong>
                <button type="button" class="erp-pdv-parcelas__tabelas-close" wire:click="fecharConsultaTaxasCartaoCanhoto" title="Fechar">✕</button>
            </div>
            <p class="erp-pdv-canhoto-consulta-taxas__meta">
                <span x-text="$wire.finalizarCartaoMaquininha !== '' ? $wire.finalizarCartaoMaquininha : '—'"></span>
                <span>·</span>
                <span x-text="$wire.finalizarCartaoBandeira !== '' ? $wire.finalizarCartaoBandeira : '—'"></span>
                <span>·</span>
                <span x-text="'Total R$ '+($wire.crCanhotoTotalLabel || '0,00')"></span>
            </p>
            <div class="erp-pdv-parcelas__tabelas-list">
                <table class="erp-pdv__grid erp-pdv-parcelas__tabelas-grid erp-pdv-canhoto-consulta-taxas__grid">
                    <thead>
                        <tr>
                            <th>Parcelas</th>
                            <th class="erp-pdv__grid-col-num">Taxa %</th>
                            <th class="erp-pdv__grid-col-num">Taxa R$</th>
                            <th class="erp-pdv__grid-col-num">Líquido</th>
                        </tr>
                    </thead>
                    <tbody>
                        <template x-for="(taxaRow, index) in ($wire.crCanhotoConsultaTaxasRowsUi || [])" :key="'cr-cartao-consulta-taxa-'+index+'-'+(taxaRow.qtd || 0)">
                            <tr
                                x-on:click="$wire.selectFinalizarCartaoConsultaTaxaRow(index)"
                                x-on:dblclick="$wire.aplicarConsultaTaxaCartaoCanhoto()"
                                x-bind:class="{
                                    'erp-pdv__grid-row': true,
                                    'erp-pdv__grid-row--selected': Number($wire.selectedFinalizarCartaoConsultaTaxaIndex) === Number(index),
                                }"
                            >
                                <td x-text="taxaRow.label || ((taxaRow.qtd || 0)+'x')"></td>
                                <td class="erp-pdv__grid-col-num" x-text="taxaRow.taxa_label || '—'"></td>
                                <td class="erp-pdv__grid-col-num erp-pdv-canhoto-taxa__valor" x-text="'R$ '+(taxaRow.valor_taxa_label || '0,00')"></td>
                                <td class="erp-pdv__grid-col-num erp-pdv-canhoto-taxa__liquido" x-text="'R$ '+(taxaRow.valor_liquido_label || '0,00')"></td>
                            </tr>
                        </template>
                    </tbody>
                </table>
            </div>
            <div class="erp-pdv-parcelas__tabelas-actions">
                <button type="button" class="erp-pdv-modal__btn erp-pdv-modal__btn--primary" wire:click="aplicarConsultaTaxaCartaoCanhoto">
                    Enter | Usar parcela
                </button>
                <button type="button" class="erp-pdv-modal__btn" wire:click="fecharConsultaTaxasCartaoCanhoto">
                    ESC | Voltar
                </button>
            </div>
        </div>

        <div class="erp-pdv-parcelas__grid-wrap" id="erp-cr-finalizar-cartao-canhoto">
            <table class="erp-pdv__grid erp-pdv-parcelas__grid">
                <thead>
                    <tr>
                        <th>Documento</th>
                        <th>Vencimento</th>
                        <th class="erp-pdv__grid-col-num">Valor</th>
                    </tr>
                </thead>
                <tbody>
                    <template x-for="(row, index) in ($wire.finalizarCartaoParcelasRows || [])" :key="'cr-cartao-parcela-'+index">
                        <tr
                            x-on:click="$wire.selectFinalizarCartaoParcelaRow(index)"
                            x-bind:id="'erp-cr-finalizar-canhoto-row-'+index"
                            x-bind:class="{
                                'erp-pdv__grid-row': true,
                                'erp-pdv__grid-row--selected': Number($wire.selectedFinalizarCartaoParcelaIndex) === Number(index),
                            }"
                        >
                            <td x-text="row.documento || '—'"></td>
                            <td x-text="row.vencimento || '—'"></td>
                            <td class="erp-pdv__grid-col-num" x-text="'R$ '+(row.valor || '0,00')"></td>
                        </tr>
                    </template>
                    <tr class="erp-pdv__grid-empty" x-show="!($wire.finalizarCartaoParcelasRows || []).length" x-cloak>
                        <td colspan="3" x-text="$wire.crCanhotoOcultarParcelas
                            ? 'À vista (1x) — confirme com F7.'
                            : 'Informe NSU/Autorização/Bandeira e use F2 | Gerar parcelas.'"></td>
                    </tr>
                </tbody>
            </table>
        </div>

        <footer class="erp-pdv-parcelas__footer">
            <div class="erp-pdv-parcelas__footer-meta">
                <div class="erp-pdv-parcelas__total">
                    <span>Total Parcelas</span>
                    <strong x-text="$wire.crCanhotoParcelasTotalLabel !== '' ? ('R$ '+$wire.crCanhotoParcelasTotalLabel) : ''"></strong>
                </div>
                <div
                    class="erp-pdv-canhoto-taxa"
                    x-show="$wire.crCanhotoTaxaVisivel"
                    x-cloak
                    x-bind:title="$wire.finalizarCartaoRepasseMarcado
                        ? 'Taxa repassada ao consumidor (acréscimo na venda).'
                        : 'Sem repasse: valor bruto da venda permanece inalterado. Taxa apenas informativa/prevista.'"
                    x-bind:data-taxa-origem="$wire.crCanhotoTaxaOrigemUi"
                >
                    <template x-if="$wire.crCanhotoTaxaCadastradaUi">
                        <span>
                            <span class="erp-pdv-canhoto-taxa__pct" x-text="'Taxa '+$wire.crCanhotoTaxaPctLabel"></span>
                            <span class="erp-pdv-canhoto-taxa__valor" x-text="'R$ '+$wire.crCanhotoTaxaValorLabel"></span>
                            <span class="erp-pdv-canhoto-taxa__liquido" x-text="'Líquido R$ '+$wire.crCanhotoTaxaLiquidoLabel"></span>
                        </span>
                    </template>
                    <span
                        class="erp-pdv-canhoto-taxa__nao-cadastrada"
                        x-show="$wire.crCanhotoTaxaVisivel && ! $wire.crCanhotoTaxaCadastradaUi"
                        x-cloak
                    >Taxa não cadastrada</span>
                </div>
                <div
                    class="erp-pdv-canhoto-repasse"
                    x-show="$wire.crCanhotoRepasseBlocoVisivel"
                    x-cloak
                >
                    <label
                        class="erp-pdv-canhoto-repasse__check"
                        title="Repasse integral: valor cobrado = valor / (1 - taxa/100)"
                        x-show="$wire.finalizarCartaoRepasseDisponivel"
                        x-cloak
                    >
                        <input type="checkbox" wire:model.live="finalizarCartaoRepasseMarcado">
                        <span>Repassar taxa ao consumidor</span>
                        <strong
                            x-show="$wire.crCanhotoRepasseDeltaLabel !== ''"
                            x-cloak
                            x-text="'+ R$ '+$wire.crCanhotoRepasseDeltaLabel"
                        ></strong>
                    </label>
                    <p
                        class="erp-pdv-canhoto-repasse__aviso"
                        x-show="$wire.finalizarCartaoRepasseAviso !== ''"
                        x-cloak
                        x-text="$wire.finalizarCartaoRepasseAviso"
                    ></p>
                </div>
            </div>
            <div class="erp-pdv-parcelas__footer-actions">
                <button type="button" class="erp-pdv-modal__btn erp-pdv-modal__btn--primary" wire:click="concluirCartaoCanhoto">
                    <kbd>F7</kbd> Concluir
                </button>
            </div>
        </footer>
    </div>
</div>
