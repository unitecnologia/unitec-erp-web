@php
    use App\Support\Erp\Printing\Etiqueta\EtiquetaLayout;

    $larguraMm = max(1, (float) $this->editorLargura);
    $alturaMm = max(1, (float) $this->editorAltura);
@endphp

<div class="erp-etiquetas-novo__preview-backdrop erp-etiquetas-novo__preview-backdrop--editor">
    <div class="erp-etiq-editor" role="dialog" aria-modal="true" aria-labelledby="etiq-editor-titulo">
        <header class="erp-etiquetas-novo-window__titlebar">
            <span class="erp-etiquetas-novo-window__title" id="etiq-editor-titulo">Editar modelo — {{ $this->editorNome }}</span>
            <button type="button" class="erp-etiquetas-novo-window__close" wire:click="fecharEditor" aria-label="Fechar">&times;</button>
        </header>

        <div class="erp-etiq-editor__body">
            <div class="erp-etiq-editor__folha-wrap">
                <div
                    class="erp-etiq-editor__folha"
                    style="width: calc({{ $larguraMm }}mm * 2); height: calc({{ $alturaMm }}mm * 2);"
                    x-data="{
                        largura: {{ $larguraMm }},
                        altura: {{ $alturaMm }},
                        arraste: null,
                        tamanho: null,
                        iniciarArraste(event, campo) {
                            if (event.button !== 0) return;
                            const caixa = event.currentTarget.getBoundingClientRect();
                            this.arraste = { campo, ox: event.clientX - caixa.left, oy: event.clientY - caixa.top };
                            event.currentTarget.setPointerCapture(event.pointerId);
                        },
                        moverArraste(event) {
                            if (!this.arraste) return;
                            const folha = this.$root.getBoundingClientRect();
                            const x = (event.clientX - this.arraste.ox - folha.left) / folha.width * this.largura;
                            const y = (event.clientY - this.arraste.oy - folha.top) / folha.height * this.altura;
                            event.currentTarget.style.left = (Math.max(0, x) / this.largura * 100) + '%';
                            event.currentTarget.style.top = (Math.max(0, y) / this.altura * 100) + '%';
                        },
                        soltarArraste(event) {
                            if (!this.arraste) return;
                            const campo = this.arraste.campo;
                            this.arraste = null;
                            const folha = this.$root.getBoundingClientRect();
                            const caixa = event.currentTarget.getBoundingClientRect();
                            const x = (caixa.left - folha.left) / folha.width * this.largura;
                            const y = (caixa.top - folha.top) / folha.height * this.altura;
                            this.$wire.posicionarCampo(campo, Math.round(Math.max(0, x) * 10) / 10, Math.round(Math.max(0, y) * 10) / 10);
                        },
                        iniciarTamanho(event) {
                            event.stopPropagation();
                            const caixa = event.currentTarget.parentElement;
                            const atual = caixa.getBoundingClientRect();
                            this.tamanho = { caixa, x: event.clientX, y: event.clientY, w: atual.width, h: atual.height };
                            event.currentTarget.setPointerCapture(event.pointerId);
                        },
                        moverTamanho(event) {
                            if (!this.tamanho) return;
                            const folha = this.$root.getBoundingClientRect();
                            const w = Math.max(12, this.tamanho.w + (event.clientX - this.tamanho.x));
                            const h = Math.max(12, this.tamanho.h + (event.clientY - this.tamanho.y));
                            this.tamanho.caixa.style.width = (w / folha.width * 100) + '%';
                            this.tamanho.caixa.style.height = (h / folha.height * 100) + '%';
                        },
                        soltarTamanho() {
                            if (!this.tamanho) return;
                            const caixa = this.tamanho.caixa.getBoundingClientRect();
                            this.tamanho = null;
                            const folha = this.$root.getBoundingClientRect();
                            this.$wire.dimensionarCampo('barras', Math.round(caixa.width / folha.width * this.largura * 10) / 10, Math.round(caixa.height / folha.height * this.altura * 10) / 10);
                        }
                    }"
                >
                    @if ($this->editorPrevia !== '')
                        <img src="data:image/png;base64,{{ $this->editorPrevia }}" alt="Pré-visualização do modelo">
                    @endif
                    @foreach ($this->editorCampos as $chave => $campo)
                        @if (! empty($campo['visivel']))
                            <div
                                class="erp-etiq-editor__campo {{ $this->editorCampo === $chave ? 'is-on' : '' }}"
                                style="left: {{ ((float) $campo['x'] / $larguraMm) * 100 }}%; top: {{ ((float) $campo['y'] / $alturaMm) * 100 }}%; width: {{ ((float) $campo['w'] / $larguraMm) * 100 }}%; height: {{ ((float) $campo['h'] / $alturaMm) * 100 }}%;"
                                @pointerdown="iniciarArraste($event, '{{ $chave }}')"
                                @pointermove="moverArraste($event)"
                                @pointerup="soltarArraste($event)"
                                @pointercancel="soltarArraste($event)"
                            >
                                <span>{{ EtiquetaLayout::ROTULOS[$chave] ?? $chave }}</span>
                                @if ($chave === 'barras')
                                    <i
                                        class="erp-etiq-editor__alca"
                                        @pointerdown.stop="iniciarTamanho($event)"
                                        @pointermove.stop="moverTamanho($event)"
                                        @pointerup.stop="soltarTamanho()"
                                        @pointercancel.stop="soltarTamanho()"
                                    ></i>
                                @endif
                            </div>
                        @endif
                    @endforeach
                </div>
            </div>

            <aside class="erp-etiq-editor__painel">
                <div class="erp-etiq-editor__medidas">
                    <label>
                        Largura (mm)
                        <input type="number" min="20" max="120" step="0.1" wire:model.blur="editorLargura">
                    </label>
                    <label>
                        Altura (mm)
                        <input type="number" min="10" max="90" step="0.1" wire:model.blur="editorAltura">
                    </label>
                </div>

                @foreach (EtiquetaLayout::ROTULOS as $chave => $rotulo)
                    @php $campo = $this->editorCampos[$chave] ?? null; @endphp
                    @if (is_array($campo))
                        <fieldset class="erp-etiq-editor__bloco {{ $this->editorCampo === $chave ? 'is-on' : '' }}">
                            <div class="erp-etiq-editor__bloco-head">
                                <label>
                                    <input type="checkbox" wire:model.live="editorCampos.{{ $chave }}.visivel">
                                    {{ $rotulo }}
                                </label>
                                <button type="button" class="erp-etiq-editor__link" wire:click="$set('editorCampo', '{{ $chave }}')">Ajustar</button>
                            </div>
                            @if ($this->editorCampo === $chave)
                                <div class="erp-etiq-editor__grade">
                                    <label>X (mm)<input type="number" min="0" step="0.1" wire:model.blur="editorCampos.{{ $chave }}.x"></label>
                                    <label>Y (mm)<input type="number" min="0" step="0.1" wire:model.blur="editorCampos.{{ $chave }}.y"></label>
                                    <label>Largura<input type="number" min="2" step="0.1" wire:model.blur="editorCampos.{{ $chave }}.w"></label>
                                    <label>Altura<input type="number" min="1.5" step="0.1" wire:model.blur="editorCampos.{{ $chave }}.h"></label>
                                    @if ($chave !== 'barras')
                                        <label>Fonte<input type="number" min="6" max="48" step="1" wire:model.blur="editorCampos.{{ $chave }}.fonte"></label>
                                        <label class="erp-etiq-editor__check">
                                            <input type="checkbox" wire:model.live="editorCampos.{{ $chave }}.negrito">
                                            Negrito
                                        </label>
                                    @endif
                                    <label>
                                        Alinhamento
                                        <select wire:model.live="editorCampos.{{ $chave }}.alinhamento">
                                            <option value="left">Esquerda</option>
                                            <option value="center">Centro</option>
                                            <option value="right">Direita</option>
                                        </select>
                                    </label>
                                </div>
                            @endif
                        </fieldset>
                    @endif
                @endforeach

                <div class="erp-etiq-editor__novo">
                    <label>
                        Novo modelo
                        <input type="text" maxlength="80" wire:model="editorNovoNome" placeholder="Nome do modelo">
                    </label>
                    <button type="button" class="erp-etiquetas-novo__btn" wire:click="salvarModeloEtiquetaComoNovo">Salvar como novo</button>
                </div>
            </aside>
        </div>

        <footer class="erp-etiq-editor__actions">
            <button type="button" class="erp-etiquetas-novo__btn" wire:click="restaurarModeloEtiqueta">Restaurar padrão</button>
            <button type="button" class="erp-etiquetas-novo__btn" wire:click="fecharEditor">Fechar</button>
            <button type="button" class="erp-etiquetas-novo__btn erp-etiquetas-novo__btn--primary" wire:click="salvarModeloEtiqueta">Salvar</button>
        </footer>
    </div>
</div>
