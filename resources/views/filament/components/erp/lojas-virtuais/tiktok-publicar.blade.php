@php
    // Formulário compacto do anúncio de UM produto (aberto pelo Publicar/Editar da linha da lista).
    $id = (int) $this->tiktokPubEditando;
    $info = $this->tiktokPubFormulario();
    $midias = $this->tiktokPubMidias();
    $d = $this->tiktokPubDiag[$id] ?? ['bloqueios' => [], 'campos' => []];
    $categoria = $this->tiktokPubCategoria;
    $m = $midias[$id] ?? null;
    $qFotos = $m ? count($m['fotos']) : 0;
@endphp

@if ($info)
    <div class="erp-tt-form" role="dialog" aria-modal="true" aria-label="Anúncio na TikTok Shop" wire:key="tt-form-{{ $id }}">
        <div class="erp-tt-form__card">
            <div class="erp-tt-form__head">
                <span><strong>{{ $info['codigo'] }}</strong> {{ $info['descricao'] }}</span>
                <button type="button" class="erp-promo-modal__close" wire:click="fecharAnuncioTiktok" aria-label="Fechar">&times;</button>
            </div>

            @if ($info['erro'] !== '')
                <p class="erp-tt-pub__erro">{{ $info['erro'] }}</p>
            @endif
            @if ($d['bloqueios'] !== [])
                <p class="erp-tt-pub__erro">Resolva no cadastro do ERP: {{ implode('; ', $d['bloqueios']) }}.</p>
            @endif

            {{-- Categoria --}}
            <div class="erp-tt-form__sec">
                @if (! empty($categoria['id']))
                    <p class="erp-tt-pub__cat-sel">
                        Categoria: <strong>{{ $categoria['nome'] }}</strong>
                        @if ($info['categoria_do_grupo'] && $this->tiktokPubAtributosDe)
                            <small class="erp-tt-pub__cat-tag">do grupo {{ $info['grupo'] }}</small>
                            @if ($info['mapeamento_id'])
                                <button type="button" class="erp-tt-pub__link" wire:click="esquecerGrupoTiktok({{ $info['mapeamento_id'] }})" title="Os próximos produtos deste grupo deixam de receber a categoria automaticamente">Esquecer do grupo</button>
                            @endif
                        @endif
                        <button type="button" class="erp-tt-pub__link" wire:click="trocarCategoriaTiktok">Trocar</button>
                    </p>

                    @if ($this->tiktokPubAtributos !== [])
                        <div class="erp-tt-pub__attrs">
                            @foreach ($this->tiktokPubAtributos as $attr)
                                <label class="erp-tt-pub__attr" wire:key="tt-attr-{{ $attr['id'] }}">
                                    <span @if (($attr['nome_original'] ?? $attr['nome']) !== $attr['nome']) title="{{ $attr['nome_original'] }}" @endif>{{ $attr['nome'] }} *</span>
                                    @if ($attr['valores'] !== [])
                                        <select class="erp-promo-field__input" wire:model="tiktokPubValores.{{ $attr['id'] }}.id">
                                            <option value="">— escolha —</option>
                                            @foreach ($attr['valores'] as $valor)
                                                <option value="{{ $valor['id'] }}">{{ $valor['nome'] }}</option>
                                            @endforeach
                                        </select>
                                    @endif
                                    @if (! empty($attr['personalizavel']))
                                        <input type="text" class="erp-promo-field__input" maxlength="200" autocomplete="off" spellcheck="false" data-erp-preserve-case data-erp-allow-browser-hints="1"
                                            placeholder="{{ $attr['valores'] !== [] ? 'ou digite outro valor' : 'Informe o valor' }}"
                                            wire:model="tiktokPubValores.{{ $attr['id'] }}.name">
                                    @endif
                                </label>
                            @endforeach
                        </div>
                    @endif

                    @if (! $this->tiktokPubAtributosDe)
                        <label class="erp-tt-pub__lembrar">
                            <input type="checkbox" wire:model="tiktokPubLembrarGrupo">
                            <span>Lembrar esta categoria para o grupo{{ $info['grupo'] !== '' ? ' '.$info['grupo'] : '' }}</span>
                        </label>
                    @endif
                @else
                    <div class="erp-tt-pub__cat-busca">
                        <input type="text" class="erp-promo-field__input" placeholder="Buscar categoria da TikTok (ex.: fone de ouvido)" maxlength="80" autocomplete="off" spellcheck="false" data-erp-preserve-case data-erp-allow-browser-hints="1"
                            wire:model="tiktokPubBusca" wire:keydown.enter.prevent="buscarCategoriasTiktok">
                        <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="buscarCategoriasTiktok" wire:loading.attr="disabled" wire:target="buscarCategoriasTiktok">
                            <span wire:loading.remove wire:target="buscarCategoriasTiktok">Buscar</span>
                            <span wire:loading wire:target="buscarCategoriasTiktok">Buscando…</span>
                        </button>
                        <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="sugerirCategoriaTiktok" wire:loading.attr="disabled" wire:target="sugerirCategoriaTiktok">
                            <span wire:loading.remove wire:target="sugerirCategoriaTiktok">Sugerir</span>
                            <span wire:loading wire:target="sugerirCategoriaTiktok">Consultando…</span>
                        </button>
                    </div>
                    @if ($this->tiktokPubCategorias !== [])
                        <div class="erp-tt-pub__cat-lista">
                            @foreach ($this->tiktokPubCategorias as $cat)
                                <button type="button" class="erp-tt-pub__cat-item" wire:key="tt-cat-{{ $cat['id'] }}" wire:click="escolherCategoriaTiktok('{{ $cat['id'] }}')" title="{{ $cat['caminho'] ?: $cat['nome'] }}">{{ $cat['caminho'] ?: $cat['nome'] }}</button>
                            @endforeach
                        </div>
                    @endif
                @endif
            </div>

            {{-- Peso e dimensões: só o que o cadastro não tem --}}
            @if (in_array('peso', $d['campos'], true) || in_array('dimensoes', $d['campos'], true))
                <div class="erp-tt-form__sec erp-tt-form__medidas">
                    @if (in_array('peso', $d['campos'], true))
                        <input type="text" inputmode="decimal" class="erp-promo-field__input erp-tt-pub__num" placeholder="Peso (kg)" maxlength="8" autocomplete="off" data-erp-preserve-case data-erp-allow-browser-hints="1" wire:model="tiktokPubMedidas.{{ $id }}.peso">
                    @endif
                    @if (in_array('dimensoes', $d['campos'], true))
                        <input type="text" inputmode="numeric" class="erp-promo-field__input erp-tt-pub__num" placeholder="Compr. cm" maxlength="4" autocomplete="off" data-erp-preserve-case data-erp-allow-browser-hints="1" wire:model="tiktokPubMedidas.{{ $id }}.c">
                        <input type="text" inputmode="numeric" class="erp-promo-field__input erp-tt-pub__num" placeholder="Larg. cm" maxlength="4" autocomplete="off" data-erp-preserve-case data-erp-allow-browser-hints="1" wire:model="tiktokPubMedidas.{{ $id }}.l">
                        <input type="text" inputmode="numeric" class="erp-promo-field__input erp-tt-pub__num" placeholder="Alt. cm" maxlength="4" autocomplete="off" data-erp-preserve-case data-erp-allow-browser-hints="1" wire:model="tiktokPubMedidas.{{ $id }}.a">
                    @endif
                </div>
            @endif

            {{-- Fotos adicionais (até 8) e vídeo (1): arquivos temporários, apagados após o envio --}}
            <div class="erp-tt-form__sec erp-tt-pub__midia-box">
                <div wire:ignore class="erp-tt-pub__midia-acoes" data-tt-midia data-url="{{ route('erp.tiktok.midia', [], false) }}" data-capa-url="{{ route('erp.tiktok.midia.capa', [], false) }}" data-loja="{{ $this->formId }}" data-produto="{{ $id }}">
                    <label class="erp-loja-virtual-modal__cred-btn" title="JPG, PNG, WEBP ou BMP; 300 a 4000 px; até 10 MB cada">+ Fotos (até 8)
                        <input type="file" hidden multiple accept="image/jpeg,image/png,image/webp,image/bmp" data-tt-midia-input="foto">
                    </label>
                    <label class="erp-loja-virtual-modal__cred-btn" title="MP4, MOV, WEBM…; até 100 MB">+ Vídeo
                        <input type="file" hidden accept="video/*,.mkv,.wmv,.flv,.3gp,.mpeg" data-tt-midia-input="video">
                    </label>
                    <small data-tt-midia-status></small>
                </div>
                @if ($info['tem_foto'] || $m)
                    @php
                        // Miniaturas leves (70 × 70); o arquivo completo só é pedido ao clicar (ver erp-tiktok-midia.js).
                        $urlVer = route('erp.tiktok.midia.ver', [], false);
                        $urlMidia = fn (string $arq, bool $mini = false): string => $urlVer.'?'.http_build_query(['loja' => $this->formId, 'produto' => $id, 'arq' => $arq] + ($mini ? ['mini' => 1] : []));
                    @endphp
                    <div class="erp-tt-midias">
                        @if ($info['tem_foto'])
                            <div class="erp-tt-midia" wire:key="tt-m-{{ $id }}-principal">
                                <button type="button" class="erp-tt-midia__btn" data-tt-ver="foto" data-src="{{ $urlMidia('principal') }}" title="Foto principal do ERP — clique para ampliar">
                                    <img src="{{ $urlMidia('principal', true) }}" alt="Foto principal" width="70" height="70" loading="lazy" decoding="async">
                                </button>
                                <small class="erp-tt-midia__rot">Principal</small>
                            </div>
                        @endif
                        @if ($m)
                            @foreach ($m['fotos'] as $i => $f)
                                <div class="erp-tt-midia" wire:key="tt-m-{{ $id }}-{{ $f['arquivo'] }}">
                                    <button type="button" class="erp-tt-midia__btn" data-tt-ver="foto" data-src="{{ $urlMidia($f['arquivo']) }}" title="Foto {{ $i + 1 }} — clique para ampliar">
                                        <img src="{{ $urlMidia($f['arquivo'], true) }}" alt="Foto {{ $i + 1 }}" width="70" height="70" loading="lazy" decoding="async">
                                    </button>
                                    <button type="button" class="erp-tt-midia__x" wire:click="removerMidiaTiktok({{ $id }}, '{{ $f['arquivo'] }}')" title="Remover" aria-label="Remover foto {{ $i + 1 }}">×</button>
                                </div>
                            @endforeach
                            @if ($m['video'])
                                <div class="erp-tt-midia" wire:key="tt-m-{{ $id }}-{{ $m['video']['arquivo'] }}">
                                    <button type="button" class="erp-tt-midia__btn erp-tt-midia__btn--video" data-tt-ver="video" data-src="{{ $urlMidia($m['video']['arquivo']) }}" title="Vídeo — clique para reproduzir">
                                        <img src="{{ $urlMidia($m['video']['arquivo'], true) }}" alt="" width="70" height="70" loading="lazy" decoding="async" onerror="this.style.display='none'">
                                        <span class="erp-tt-midia__play" aria-hidden="true"></span>
                                    </button>
                                    <button type="button" class="erp-tt-midia__x" wire:click="removerMidiaTiktok({{ $id }}, '{{ $m['video']['arquivo'] }}')" title="Remover" aria-label="Remover vídeo">×</button>
                                </div>
                            @endif
                        @endif
                    </div>
                @endif
                <small class="erp-loja-virtual-modal__hint">A foto principal é a do cadastro. Clique em uma miniatura para ampliar. Fotos e vídeo são temporários e apagados após o envio.</small>
            </div>

            <div class="erp-tt-form__foot">
                <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="fecharAnuncioTiktok">Cancelar</button>
                <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="salvarAnuncioTiktok" wire:loading.attr="disabled" wire:target="salvarAnuncioTiktok">
                    <span wire:loading.remove wire:target="salvarAnuncioTiktok">Salvar</span>
                    <span wire:loading wire:target="salvarAnuncioTiktok">Salvando…</span>
                </button>
                <button type="button" class="erp-loja-virtual-modal__cred-btn erp-tt-pub__publicar" wire:click="publicarAnuncioTiktok"
                    wire:confirm="Criar este anúncio na TikTok Shop? Ele entra em análise e fica vinculado por SKU a este produto."
                    wire:loading.attr="disabled" wire:target="publicarAnuncioTiktok">
                    <span wire:loading.remove wire:target="publicarAnuncioTiktok">Publicar</span>
                    <span wire:loading wire:target="publicarAnuncioTiktok">Publicando…</span>
                </button>
            </div>
        </div>
    </div>
@endif
