{{-- TikTok Shop dentro do modal de ações: situação fiscal, logística e ações (mesmos métodos já existentes na página). --}}
@php
    $ctx = $this->tiktokAcao[$entregaId] ?? null;
@endphp

@if ($ctx === null)
    <p class="erp-exp-acoes-modal__aviso">Não foi possível carregar os dados da TikTok para este pedido.</p>
@else
    @php
        $nfe = $ctx['nfe'];
        $cor = $nfe['liberada'] ? 'ok' : (in_array($nfe['codigo'], ['rejeitada', 'erro'], true) ? 'erro' : 'aviso');
        $podeAtualizar = \App\Support\Erp\ErpAccess::currentCan('logistica.update');
        $podeImprimir = \App\Support\Erp\ErpAccess::currentCan('logistica.print');
        $reenviar = in_array($nfe['codigo'], ['rejeitada', 'erro'], true);
        $logistica = $ctx['etiqueta'] ? 'Etiqueta impressa'
            : ($ctx['solicitado'] ? ($ctx['metodo'] === 'DROP_OFF' ? 'Envio solicitado (agência)' : 'Coleta solicitada') : 'Envio ainda não solicitado');
        $situacaoEntrega = \App\Models\ForcaVendasOrder::TIKTOK_LOGISTICA[$ctx['status_tiktok']][0]
            ?? ($ctx['status_tiktok'] === 'CANCELLED' ? 'Cancelado' : '—');
        $rastreioDisponivel = $ctx['etiqueta_apta'] || filled($ctx['rastreio']);
    @endphp

    <section class="erp-exp-acoes-modal__secao">
        <h3>Situação fiscal</h3>
        <p><span class="erp-exp-tt erp-exp-tt--{{ $cor }}">{{ $nfe['label'] }}</span></p>
        <p class="erp-exp-acoes-modal__texto">{{ $nfe['detalhe'] }}</p>
    </section>

    <section class="erp-exp-acoes-modal__secao">
        <h3>Logística</h3>
        <dl class="erp-exp-acoes-modal__dados">
            <dt>Envio</dt><dd>{{ $logistica }}</dd>
            <dt>Situação da entrega</dt><dd>{{ $situacaoEntrega }}</dd>
            <dt>Transportadora</dt><dd>{{ $ctx['transportadora'] ?: '—' }}</dd>
            <dt>Rastreamento</dt><dd>{{ $ctx['rastreio'] ?: '—' }}</dd>
        </dl>
        @if (($ctx['pacotes'] ?? 0) > 1)
            <p class="erp-exp-acoes-modal__aviso">Este pedido tem {{ $ctx['pacotes'] }} pacotes. Trate-o no Seller Center da TikTok.</p>
        @endif
    </section>

    {{-- Histórico: só é consultado ao clicar (1 requisição), não há consulta periódica de rastreamento. --}}
    <section class="erp-exp-acoes-modal__secao">
        <h3>Histórico de rastreamento</h3>
        @if ($this->rastreioConsultado)
            @if ($this->rastreioEventos !== [])
                <ul class="erp-exp-acoes-modal__eventos">
                    @foreach ($this->rastreioEventos as $evento)
                        <li>
                            <span class="erp-exp-acoes-modal__evento-quando">{{ $evento['data'] }} {{ $evento['hora'] }}</span>
                            <span>{{ $evento['descricao'] }}</span>
                        </li>
                    @endforeach
                </ul>
            @else
                <p class="erp-exp-acoes-modal__texto">{{ $this->rastreioMensagem }}</p>
            @endif
        @endif
        <button type="button" wire:click="consultarRastreioTiktok" wire:loading.attr="disabled" wire:target="consultarRastreioTiktok"
            class="erp-exp-acoes-modal__btn" @disabled(! $rastreioDisponivel)
            title="{{ $rastreioDisponivel ? 'Consultar o histórico de rastreamento na TikTok' : 'Disponível depois que o envio ou a coleta for solicitado' }}">{{ $this->rastreioConsultado ? 'Atualizar histórico' : 'Consultar histórico' }}</button>
    </section>

    @if ($this->tiktokEnvioModalAberto)
        <section class="erp-exp-acoes-modal__secao">
            <h3>Solicitar envio</h3>
            <p class="erp-exp-acoes-modal__texto">A TikTok só aceita o envio com a NF-e aceita. A solicitação gera custo logístico e não é repetida para o mesmo pacote.</p>
            <div class="erp-exp-tt-modal__opcoes">
                <button type="button" wire:click="solicitarEnvioTiktok('PICKUP')" class="erp-exp-tt-modal__opcao">
                    Solicitar coleta
                    <small>A transportadora da TikTok busca o pacote.</small>
                </button>
                <button type="button" wire:click="solicitarEnvioTiktok('DROP_OFF')" class="erp-exp-tt-modal__opcao">
                    Levar à agência (drop-off)
                    <small>Você entrega o pacote no ponto de postagem.</small>
                </button>
            </div>
            <button type="button" wire:click="fecharEnvioTiktok" class="erp-exp-tt-modal__cancelar">Voltar</button>
        </section>
    @else
        <section class="erp-exp-acoes-modal__secao">
            <h3>Ações</h3>
            <div class="erp-exp-acoes-modal__botoes">
                @if ($podeAtualizar)
                    <button type="button" wire:click="pedirEnvioTiktok" class="erp-exp-acoes-modal__btn"
                        @disabled(! $nfe['liberada'] || $ctx['solicitado'])
                        title="{{ $nfe['liberada'] ? 'Solicitar envio ou coleta na TikTok' : 'Disponível com a NF-e aceita pela TikTok' }}">Solicitar envio</button>
                @endif
                @if ($podeImprimir)
                    <button type="button" wire:click="imprimirEtiquetaTiktok" class="erp-exp-acoes-modal__btn"
                        @disabled(! $ctx['etiqueta_apta'])
                        title="{{ $ctx['etiqueta_apta'] ? 'Obter e imprimir a etiqueta oficial (PDF)' : 'Disponível depois de solicitar o envio ou a coleta' }}">Etiqueta</button>
                @endif
                <button type="button" wire:click="atualizarTiktok" class="erp-exp-acoes-modal__btn"
                    title="Atualizar rastreio, transportadora e situação da NF-e na TikTok">Atualizar</button>
                @if ($podeAtualizar && $reenviar)
                    <button type="button" wire:click="reenviarNfeTiktok" class="erp-exp-acoes-modal__btn is-warning"
                        title="Reenviar a NF-e que não foi validada ou deu erro">Reenviar NF-e</button>
                @endif
            </div>
        </section>
    @endif
@endif
