@if ($this->showForm)
    @php
        $empresas = $this->empresaOptions();
        $tabelas = $this->priceTableOptions();
        $estoques = $this->estoqueOptions();
        $plataforma = $this->form['plataforma'] ?? 'site';
        $ehTiktok = $plataforma === 'tiktok_shop';
        $ehMeli = $plataforma === 'mercado_livre';
        $tt = $ehTiktok && $this->formId ? $this->tiktokResumo() : null;
        $ml = $ehMeli && $this->formId ? $this->meliResumo() : null;
        // Vínculos SKU ↔ TikTok dos produtos (só com a conta conectada e a loja TikTok escolhida).
        $vincTt = ($tt['status'] ?? '') === 'conectada' && ! empty($tt['shop_id']) ? $this->tiktokVinculos() : null;
    @endphp
    <div
        class="erp-promo-modal erp-loja-virtual-modal"
        x-data
        x-on:keydown.escape.window="$wire.tiktokPubEditando ? $wire.fecharAnuncioTiktok() : $wire.closeForm()"
        x-on:keydown.window="
            if ($event.key === 'F2') { $event.preventDefault(); $wire.saveLojaVirtual(); }
        "
    >
        <div class="erp-promo-modal__backdrop" wire:click="closeForm"></div>

        <div class="erp-promo-modal__dialog" role="dialog" aria-modal="true" aria-labelledby="erp-loja-virtual-title">
            <div class="erp-promo-modal__titlebar">
                <span id="erp-loja-virtual-title">{{ $this->formId ? 'Alterar loja virtual' : 'Nova loja virtual' }}</span>
                <button type="button" class="erp-promo-modal__close" wire:click="closeForm" aria-label="Fechar">&times;</button>
            </div>

            <div class="erp-promo-modal__body">
                <section class="erp-loja-virtual-modal__header">
                    @if (! $this->formId)
                        <label class="erp-promo-field erp-promo-field--wide">
                            <span>Plataforma</span>
                            <select wire:model.live="form.plataforma" class="erp-promo-field__input">
                                <option value="site">Loja Virtual Própria</option>
                                <option value="mercado_livre">Mercado Livre</option>
                                <option value="tiktok_shop">TikTok Shop</option>
                            </select>
                        </label>
                    @endif

                    <label class="erp-promo-field erp-promo-field--wide">
                        <span>Nome</span>
                        <input type="text" wire:model="form.nome" maxlength="120" class="erp-promo-field__input" data-erp-uppercase autofocus>
                    </label>
                    @error('form.nome') <p class="erp-promo-modal__error">{{ $message }}</p> @enderror

                    @unless ($ehTiktok || $ehMeli)
                        <label class="erp-promo-field erp-promo-field--wide">
                            <span>URL do site</span>
                            <input type="url" wire:model="form.url" maxlength="500" class="erp-promo-field__input" placeholder="https://..." data-erp-preserve-case>
                        </label>
                        @error('form.url') <p class="erp-promo-modal__error">{{ $message }}</p> @enderror
                    @endunless

                    <label class="erp-promo-field">
                        <span>Empresa</span>
                        <select wire:model.live="form.empresa_id" class="erp-promo-field__input">
                            <option value="">— Selecione —</option>
                            @foreach ($empresas as $id => $nome)
                                <option value="{{ $id }}">{{ $nome }}</option>
                            @endforeach
                        </select>
                    </label>
                    @error('form.empresa_id') <p class="erp-promo-modal__error">{{ $message }}</p> @enderror

                    <label class="erp-promo-field">
                        <span>Tabela de preços</span>
                        <select wire:model="form.price_table_id" class="erp-promo-field__input">
                            <option value="">Varejo (padrão)</option>
                            @foreach ($tabelas as $id => $label)
                                <option value="{{ $id }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    @error('form.price_table_id') <p class="erp-promo-modal__error">{{ $message }}</p> @enderror

                    <label class="erp-promo-field">
                        <span>Estoque de origem</span>
                        <select wire:model="form.estoque_id" class="erp-promo-field__input">
                            <option value="">— Selecione —</option>
                            @foreach ($estoques as $id => $label)
                                <option value="{{ $id }}">{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                    @error('form.estoque_id') <p class="erp-promo-modal__error">{{ $message }}</p> @enderror

                    <label class="erp-promo-field erp-promo-field--check">
                        <span>Ativa</span>
                        <input type="checkbox" wire:model="form.ativo">
                    </label>

                    @if ($ehTiktok)
                        <div class="erp-loja-virtual-modal__integ" @if (! empty($tt['pendente'])) wire:poll.4s="pollTiktokPareamento" @endif>
                            @if (! $this->formId)
                                <p class="erp-loja-virtual-modal__hint">Grave a loja (F2) para informar as credenciais do app TikTok e conectar a conta. A empresa, a tabela de preços e o estoque acima valem para esta loja.</p>
                            @else
                                @php $tt ??= ['status' => 'nao_conectada', 'conectada' => false, 'pendente' => false, 'credenciais' => false, 'shops' => [], 'escopos_faltando' => [], 'redirect_uri' => url('/integracoes/tiktok/callback')]; @endphp
                                <div class="erp-loja-virtual-modal__integ-status">
                                    <span @class([
                                        'erp-loja-virtual-modal__badge',
                                        'is-ok' => $tt['status'] === 'conectada',
                                        'is-warn' => ! empty($tt['pendente']) || $tt['status'] === 'reautorizar',
                                        'is-err' => $tt['status'] === 'erro',
                                    ])>
                                        {{ match ($tt['status']) {
                                            'conectada' => 'Conectada',
                                            'pendente' => 'Aguardando autorização…',
                                            'reautorizar' => 'Reautorizar',
                                            'erro' => 'Erro',
                                            default => 'Não conectada',
                                        } }}
                                    </span>
                                    <span class="erp-loja-virtual-modal__integ-text">
                                        @if ($tt['status'] === 'conectada')
                                            {{ $tt['seller_name'] ?: 'Vendedor TikTok' }}
                                            @if (! empty($tt['shop_name'])) — {{ $tt['shop_name'] }} ({{ $tt['shop_region'] }}{{ $tt['shop_code'] ? ' · '.$tt['shop_code'] : '' }}) @endif
                                            @if (! empty($tt['vinculado_em'])) · desde {{ $tt['vinculado_em'] }} @endif
                                            @if (! empty($tt['testado_em'])) · testada em {{ $tt['testado_em'] }} @endif
                                        @elseif (! empty($tt['pendente']))
                                            Conclua a autorização na janela da TikTok Shop. Esta tela atualiza sozinha.
                                        @elseif (empty($tt['credenciais']))
                                            Informe as credenciais do app criado no seu Partner Center da TikTok Shop.
                                        @else
                                            Clique em Conectar e autorize a conta do vendedor.
                                        @endif
                                    </span>
                                </div>

                                @if (! empty($tt['ultimo_erro']) && empty($tt['pendente']))
                                    <p class="erp-promo-modal__error">{{ $tt['ultimo_erro'] }}</p>
                                @endif

                                @if (! empty($tt['escopos_faltando']))
                                    <p class="erp-promo-modal__error">Permissões não concedidas pelo vendedor: {{ implode(', ', $tt['escopos_faltando']) }}. Reconecte e aceite todas.</p>
                                @endif

                                @if (($tt['status'] !== 'conectada' || $this->tiktokEditandoCred) && $this->tiktokPodeConectar())
                                    <div class="erp-loja-virtual-modal__integ-cred">
                                        <label class="erp-promo-field">
                                            <span>Chave do aplicativo</span>
                                            <input type="text" wire:model="tiktokCred.app_key" maxlength="80" class="erp-promo-field__input" autocomplete="off" data-erp-preserve-case>
                                        </label>
                                        <label class="erp-promo-field">
                                            <span>Segredo do aplicativo</span>
                                            <span class="erp-secret-field">
                                                <input type="{{ $this->tiktokSegredoVisivel ? 'text' : 'password' }}" wire:model="tiktokCred.app_secret" maxlength="200" class="erp-promo-field__input" autocomplete="new-password" spellcheck="false" data-erp-preserve-case
                                                    @if (! empty($tt['credenciais'])) placeholder="••••••••••••••••••••" title="Segredo salvo. Clique no olho para ver ou digite para alterar." @endif>
                                                @if (! empty($tt['credenciais']) && $this->tiktokPodeConectar())
                                                    <button type="button" class="erp-secret-field__eye" wire:click="alternarSegredoTiktok" wire:loading.attr="disabled" wire:target="alternarSegredoTiktok"
                                                        aria-label="{{ $this->tiktokSegredoVisivel ? 'Ocultar segredo' : 'Mostrar segredo' }}" title="{{ $this->tiktokSegredoVisivel ? 'Ocultar' : 'Mostrar' }}">
                                                        @include('filament.components.erp.lojas-virtuais.icone-olho', ['aberto' => $this->tiktokSegredoVisivel])
                                                    </button>
                                                @endif
                                            </span>
                                        </label>
                                        <label class="erp-promo-field">
                                            <span>ID do serviço</span>
                                            <input type="text" wire:model="tiktokCred.service_id" maxlength="80" class="erp-promo-field__input" autocomplete="off" data-erp-preserve-case>
                                        </label>
                                    </div>
                                    @if ($tt['status'] === 'conectada')
                                        <p class="erp-loja-virtual-modal__hint">Alterar o Segredo ou o ID do serviço mantém a conexão: salve e use Testar conexão. Alterar a Chave do aplicativo exige Reautorizar. Loja TikTok, produtos vinculados, pedidos e sincronização são mantidos.</p>
                                    @endif
                                    <p class="erp-loja-virtual-modal__hint">No Partner Center (app personalizado), cadastre a Redirect URL <code>{{ $tt['redirect_uri'] }}</code> e selecione os escopos de vendedor (produto, pedido, estoque/logística, financeiro, devolução e autorização).</p>
                                @endif

                                @if ($tt['status'] === 'conectada' && empty($tt['shop_id']) && count($tt['shops']) > 1)
                                    <label class="erp-promo-field">
                                        <span>Loja TikTok desta loja virtual</span>
                                        <select class="erp-promo-field__input" wire:change="selecionarLojaTiktok($event.target.value)">
                                            <option value="">— Selecione —</option>
                                            @foreach ($tt['shops'] as $shop)
                                                <option value="{{ $shop['id'] }}">{{ $shop['name'] }} ({{ $shop['region'] }})</option>
                                            @endforeach
                                        </select>
                                    </label>
                                @endif

                                @if (! empty($tt['pendente']))
                                    <div class="erp-loja-virtual-modal__integ-cred erp-loja-virtual-modal__integ-cred--url">
                                        <label class="erp-promo-field erp-promo-field--wide">
                                            <span>Se a janela não voltou ao ERP: cole aqui a URL de retorno da TikTok</span>
                                            <input type="text" wire:model="tiktokUrlRetorno" maxlength="1000" class="erp-promo-field__input" autocomplete="off" spellcheck="false" data-erp-preserve-case placeholder="http://.../integracoes/tiktok/callback?code=...&state=...">
                                        </label>
                                    </div>
                                @endif

                                @if ($this->tiktokPodeConectar())
                                    <div class="erp-loja-virtual-modal__integ-actions">
                                        @if ($tt['status'] !== 'conectada')
                                            <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="salvarCredenciaisTiktok" wire:loading.attr="disabled" wire:target="salvarCredenciaisTiktok">Salvar credenciais</button>
                                            @if (! empty($tt['credenciais']))
                                                <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="conectarTiktok" wire:loading.attr="disabled" wire:target="conectarTiktok">
                                                    <span wire:loading.remove wire:target="conectarTiktok">Conectar TikTok Shop</span>
                                                    <span wire:loading wire:target="conectarTiktok">Abrindo…</span>
                                                </button>
                                            @endif
                                            @if (! empty($tt['pendente']))
                                                <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="concluirTiktokPorUrl" wire:loading.attr="disabled" wire:target="concluirTiktokPorUrl">Concluir com a URL</button>
                                            @endif
                                        @elseif ($this->tiktokEditandoCred)
                                            <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="salvarCredenciaisTiktok" wire:loading.attr="disabled" wire:target="salvarCredenciaisTiktok">Salvar alterações</button>
                                            <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="testarTiktok" wire:loading.attr="disabled" wire:target="testarTiktok" title="Testa as credenciais já salvas">
                                                <span wire:loading.remove wire:target="testarTiktok">Testar conexão</span>
                                                <span wire:loading wire:target="testarTiktok">Testando…</span>
                                            </button>
                                            <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="reautorizarTiktok" wire:loading.attr="disabled" wire:target="reautorizarTiktok"
                                                wire:confirm="Reautorizar a conta na TikTok Shop? A sincronização fica pausada até concluir a autorização. Loja, produtos e pedidos são mantidos.">
                                                <span wire:loading.remove wire:target="reautorizarTiktok">Reautorizar</span>
                                                <span wire:loading wire:target="reautorizarTiktok">Abrindo…</span>
                                            </button>
                                            <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="cancelarEdicaoCredenciaisTiktok">Cancelar</button>
                                        @else
                                            <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="testarTiktok" wire:loading.attr="disabled" wire:target="testarTiktok">
                                                <span wire:loading.remove wire:target="testarTiktok">Testar conexão</span>
                                                <span wire:loading wire:target="testarTiktok">Testando…</span>
                                            </button>
                                            <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="editarCredenciaisTiktok" wire:loading.attr="disabled" wire:target="editarCredenciaisTiktok">Alterar credenciais</button>
                                            @if ($vincTt !== null)
                                                <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="vincularProdutosTiktok" wire:loading.attr="disabled" wire:target="vincularProdutosTiktok">
                                                    <span wire:loading.remove wire:target="vincularProdutosTiktok">Vincular por SKU</span>
                                                    <span wire:loading wire:target="vincularProdutosTiktok">Consultando…</span>
                                                </button>
                                                <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="sincronizarProdutosTiktok" wire:loading.attr="disabled" wire:target="sincronizarProdutosTiktok">
                                                    <span wire:loading.remove wire:target="sincronizarProdutosTiktok">Enviar preço e estoque</span>
                                                    <span wire:loading wire:target="sincronizarProdutosTiktok">Enviando…</span>
                                                </button>
                                                <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="publicarProdutosTiktok" wire:loading.attr="disabled" wire:target="publicarProdutosTiktok"
                                                    wire:confirm="Criar na TikTok Shop os produtos marcados que estiverem prontos?">
                                                    <span wire:loading.remove wire:target="publicarProdutosTiktok">Publicar marcados</span>
                                                    <span wire:loading wire:target="publicarProdutosTiktok">Publicando…</span>
                                                </button>
                                                <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="atualizarSituacaoTiktok" wire:loading.attr="disabled" wire:target="atualizarSituacaoTiktok">
                                                    <span wire:loading.remove wire:target="atualizarSituacaoTiktok">Atualizar situação</span>
                                                    <span wire:loading wire:target="atualizarSituacaoTiktok">Consultando…</span>
                                                </button>
                                            @endif
                                        @endif
                                        @if ($tt['status'] !== 'nao_conectada')
                                            <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="desvincularTiktok" wire:confirm="Remover a conexão desta loja com a TikTok Shop? As credenciais do app são mantidas.">Desvincular</button>
                                        @endif
                                    </div>
                                @endif

                                @if ($vincTt !== null)
                                    @php $rp = $this->tiktokProdutosResumo(); @endphp
                                    <p class="erp-loja-virtual-modal__hint">
                                        Produtos vinculados à TikTok: {{ $rp['vinculados'] }} de {{ $rp['total'] }}
                                        @if ($rp['com_erro'] > 0) · {{ $rp['com_erro'] }} com erro @endif
                                        @if ($rp['ultimo_envio']) · último envio {{ $rp['ultimo_envio'] }} @endif
                                    </p>
                                    @if (! empty($this->tiktokProdutosInfo))
                                        <p class="erp-loja-virtual-modal__hint">{{ $this->tiktokProdutosInfo['texto'] }}
                                            @if (! empty($this->tiktokProdutosInfo['exemplos'])) SKUs da TikTok sem vínculo: {{ implode(', ', $this->tiktokProdutosInfo['exemplos']) }}… @endif
                                        </p>
                                    @endif
                                    @if ($this->tiktokPubEditando)
                                        @include('filament.components.erp.lojas-virtuais.tiktok-publicar')
                                    @endif
                                @endif
                            @endif
                        </div>
                    @elseif ($ehMeli)
                        <div class="erp-loja-virtual-modal__integ" @if ($this->meliHubPairId) wire:poll.3s="pollMeliPareamento" @endif>
                            @if (! $this->formId)
                                <p class="erp-loja-virtual-modal__hint">Grave a loja (F2) para conectar a conta do vendedor Mercado Livre. A empresa, a tabela de preços e o estoque acima valem para esta loja.</p>
                            @else
                                @php
                                    $ml ??= ['conectada' => false, 'nickname' => '', 'user_id' => '', 'vinculado_em' => null, 'is_hub' => false, 'tem_secret' => false, 'webhook_url' => ''];
                                    $aguardandoMeli = filled($this->meliHubPairId);
                                @endphp
                                <div class="erp-loja-virtual-modal__integ-status">
                                    <span @class([
                                        'erp-loja-virtual-modal__badge',
                                        'is-ok' => $ml['conectada'],
                                        'is-warn' => ! $ml['conectada'] && $aguardandoMeli,
                                    ])>{{ $ml['conectada'] ? 'Conectada' : ($aguardandoMeli ? 'Aguardando autorização…' : 'Não conectada') }}</span>
                                    <span class="erp-loja-virtual-modal__integ-text">
                                        @if ($ml['conectada'])
                                            {{ $ml['nickname'] !== '' ? 'Conectada como '.$ml['nickname'] : 'Conta Mercado Livre conectada.' }}
                                            @if (! empty($ml['user_id'])) · ID ML {{ $ml['user_id'] }} @endif
                                            @if (! empty($ml['vinculado_em'])) · em {{ $ml['vinculado_em'] }} @endif
                                        @elseif ($aguardandoMeli)
                                            Conclua a autorização na janela do Mercado Livre. Esta tela atualiza sozinha.
                                        @else
                                            Clique em Conectar e autorize a conta do vendedor. Não é preciso domínio nem app próprio no Mercado Livre.
                                        @endif
                                    </span>
                                </div>

                                @error('meliCfg') <p class="erp-promo-modal__error">{{ $message }}</p> @enderror

                                @if ($this->meliPodeConectar())
                                    <div class="erp-loja-virtual-modal__integ-actions">
                                        <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="conectarMeli" wire:loading.attr="disabled" wire:target="conectarMeli" @disabled($aguardandoMeli)>
                                            <span wire:loading.remove wire:target="conectarMeli">{{ $ml['conectada'] ? 'Reconectar conta' : 'Conectar conta Mercado Livre' }}</span>
                                            <span wire:loading wire:target="conectarMeli">Abrindo autorização…</span>
                                        </button>
                                        @if ($ml['conectada'])
                                            <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="testarMeli" wire:loading.attr="disabled" wire:target="testarMeli">
                                                <span wire:loading.remove wire:target="testarMeli">Testar conexão</span>
                                                <span wire:loading wire:target="testarMeli">Testando…</span>
                                            </button>
                                            <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="desvincularMeli" wire:confirm="Remover o vínculo desta loja com o Mercado Livre? A loja deixa de receber pedidos.">Desvincular</button>
                                        @endif
                                    </div>

                                    <details class="erp-loja-virtual-modal__integ-adv">
                                        <summary>Configuração avançada (Unitec)</summary>
                                        <p class="erp-loja-virtual-modal__hint">Gravados com <kbd>F2</kbd> Salvar (ou ao conectar). No servidor Unitec deixe <strong>Este servidor é o hub</strong> marcado e o APP URL com HTTPS público.</p>
                                        <label class="erp-promo-field erp-promo-field--check">
                                            <span>Este servidor é o hub</span>
                                            <input type="checkbox" wire:model="meliCfg.is_hub">
                                        </label>
                                        <div class="erp-loja-virtual-modal__integ-cred">
                                            <label class="erp-promo-field">
                                                <span>APP URL</span>
                                                <input type="text" wire:model="meliCfg.app_url" maxlength="255" data-erp-preserve-case class="erp-promo-field__input" placeholder="https://unitecnologiasc.com.br" autocomplete="off" spellcheck="false">
                                            </label>
                                            <label class="erp-promo-field">
                                                <span>Hub URL</span>
                                                <input type="text" wire:model="meliCfg.hub_url" maxlength="255" data-erp-preserve-case class="erp-promo-field__input" placeholder="https://unitecnologiasc.com.br" autocomplete="off" spellcheck="false">
                                            </label>
                                            <label class="erp-promo-field">
                                                <span>Webhook</span>
                                                <input type="text" class="erp-promo-field__input" data-erp-preserve-case value="{{ $ml['webhook_url'] }}" readonly onclick="this.select()">
                                            </label>
                                            <label class="erp-promo-field">
                                                <span>Client ID</span>
                                                <input type="text" wire:model="meliCfg.client_id" maxlength="120" data-erp-preserve-case class="erp-promo-field__input" autocomplete="off" spellcheck="false">
                                            </label>
                                            <label class="erp-promo-field">
                                                <span>Client Secret</span>
                                                <span class="erp-secret-field">
                                                    <input type="{{ $this->meliSegredoVisivel ? 'text' : 'password' }}" wire:model="meliCfg.client_secret" maxlength="200" class="erp-promo-field__input" autocomplete="new-password" spellcheck="false" data-erp-preserve-case
                                                        @if (! empty($ml['tem_secret'])) placeholder="••••••••••••••••••••" title="Segredo salvo. Clique no olho para ver ou digite para alterar." @endif>
                                                    @if (! empty($ml['tem_secret']) && $this->meliPodeConectar())
                                                        <button type="button" class="erp-secret-field__eye" wire:click="alternarSegredoMeli" wire:loading.attr="disabled" wire:target="alternarSegredoMeli"
                                                            aria-label="{{ $this->meliSegredoVisivel ? 'Ocultar segredo' : 'Mostrar segredo' }}" title="{{ $this->meliSegredoVisivel ? 'Ocultar' : 'Mostrar' }}">
                                                            @include('filament.components.erp.lojas-virtuais.icone-olho', ['aberto' => $this->meliSegredoVisivel])
                                                        </button>
                                                    @endif
                                                </span>
                                            </label>
                                            <label class="erp-promo-field">
                                                <span>URI de redirect</span>
                                                <input type="text" wire:model="meliCfg.redirect_uri" data-erp-preserve-case class="erp-promo-field__input" autocomplete="off" spellcheck="false">
                                            </label>
                                        </div>
                                        <div class="erp-loja-virtual-modal__integ-actions">
                                            <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="salvarConfigMeli" wire:loading.attr="disabled" wire:target="salvarConfigMeli">Salvar configuração</button>
                                        </div>
                                    </details>
                                @endif
                            @endif
                        </div>
                    @else
                    <div class="erp-loja-virtual-modal__credencial">
                        <label class="erp-promo-field erp-promo-field--wide">
                            <span>Credencial {{ $this->formId && ! $this->credencialGeradaAgora ? '(deixe em branco para manter)' : '' }}</span>
                            <input
                                type="text"
                                wire:model="form.credencial_nova"
                                data-erp-preserve-case
                                class="erp-promo-field__input"
                                autocomplete="off"
                                data-erp-allow-browser-hints="1"
                                @if ($this->formId && ! $this->credencialGeradaAgora) placeholder="••••••••••••" @endif
                            >
                        </label>
                        <button type="button" class="erp-loja-virtual-modal__cred-btn" wire:click="gerarNovaCredencial">Gerar</button>
                        @error('form.credencial_nova') <p class="erp-promo-modal__error">{{ $message }}</p> @enderror
                        @if ($this->credencialGeradaAgora)
                            <p class="erp-loja-virtual-modal__hint">Copie a credencial agora — ela fica cifrada no ERP e não será exibida novamente.</p>
                        @endif
                    </div>
                    @endif

                </section>

                <section class="erp-promo-modal__produtos">
                    <div class="erp-promo-modal__produtos-head">
                        <h3>Produtos publicados <small>({{ $this->catalogoPreviewCount }} ativos)</small></h3>
                        <div class="erp-promo-add">
                            <input
                                type="text"
                                class="erp-promo-field__input erp-promo-add__input"
                                placeholder="Código ou nome…"
                                wire:model.live.debounce.200ms="itemProdutoSearch"
                                wire:focus="abrirProdutoLookup"
                                wire:keydown.enter.prevent="confirmarInclusaoProduto($event.target.value)"
                                wire:keydown.arrow-down.prevent="moverProdutoSelecionado(1)"
                                wire:keydown.arrow-up.prevent="moverProdutoSelecionado(-1)"
                                autocomplete="off"
                                data-erp-uppercase
                            >
                            <button type="button" class="erp-promo-add__btn" wire:click="confirmarInclusaoProduto">+ Adicionar</button>
                        </div>
                    </div>

                    @if ($this->produtoLookupOpen && $this->produtoResults !== [])
                        <div class="erp-promo-lookup">
                            @foreach ($this->produtoResults as $i => $sug)
                                <button
                                    type="button"
                                    class="erp-promo-lookup__row {{ $this->produtoSelecionadoIndex === $i ? 'is-selected' : '' }}"
                                    wire:click="selecionarProdutoInclusao({{ (int) $sug['id'] }})"
                                >
                                    <span class="erp-promo-lookup__code">{{ $sug['codigo'] }}</span>
                                    <span class="erp-promo-lookup__name">{{ $sug['descricao'] }}</span>
                                    <span class="erp-promo-lookup__price">R$ {{ $sug['preco'] }}</span>
                                </button>
                            @endforeach
                        </div>
                    @endif

                    <div class="erp-promo-grid-wrap">
                        <table class="erp-promo-grid">
                            <thead>
                                <tr>
                                    <th>Produto</th>
                                    <th>Grupo</th>
                                    <th class="is-num">Preço</th>
                                    <th class="is-center">Publicar</th>
                                    @if ($vincTt !== null)
                                        <th class="is-center" title="Marcar para publicar em lote">
                                            <input type="checkbox" @checked(! empty($this->tiktokPubSel)) wire:click.prevent="marcarTodosPubTiktok({{ empty($this->tiktokPubSel) ? 'true' : 'false' }})" aria-label="Marcar todos para publicar na TikTok">
                                        </th>
                                        <th>TikTok Shop</th>
                                    @endif
                                    <th></th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse ($this->itens as $index => $item)
                                    <tr class="{{ empty($item['ativo']) ? 'is-inactive' : '' }}">
                                        <td>
                                            <strong>{{ $item['codigo'] }}</strong>
                                            <span>{{ $item['descricao'] }}</span>
                                        </td>
                                        <td>{{ $item['grupo'] ?: '—' }}</td>
                                        <td class="is-num">{{ $item['preco'] }}</td>
                                        <td class="is-center">
                                            <input
                                                type="checkbox"
                                                @checked(! empty($item['ativo']))
                                                wire:click.prevent="toggleItemAtivo({{ $index }})"
                                            >
                                        </td>
                                        @if ($vincTt !== null)
                                            @php $v = $vincTt[(int) ($item['product_id'] ?? 0)] ?? null; @endphp
                                            <td class="is-center">
                                                @if ($v && ! $v['vinculado'] && in_array($v['situacao'], ['', 'nao_publicado', 'erro'], true))
                                                    <input type="checkbox" wire:model="tiktokPubSel.{{ (int) $item['product_id'] }}" aria-label="Publicar na TikTok Shop">
                                                @endif
                                            </td>
                                            <td class="erp-loja-virtual-modal__sku-tt">
                                                @if ($v && $v['vinculado'])
                                                    <span class="{{ $v['erro'] ? 'is-err' : 'is-ok' }}" title="{{ $v['erro'] ?: ($v['enviado_em'] ? 'Enviado em '.$v['enviado_em'] : 'Vinculado — ainda não enviado') }}">{{ $v['sku'] ?: 'vinculado' }} {{ $v['erro'] ? '⚠' : ($v['enviado_em'] ? '✓' : '') }}</span>
                                                    @if ($v['situacao'] !== '')
                                                        <small class="{{ $v['situacao'] === 'erro' ? 'is-err' : ($v['situacao'] === 'publicado' ? 'is-ok' : '') }}" title="{{ $v['situacao_erro'] }}">{{ $v['situacao_rotulo'] }}</small>
                                                    @endif
                                                    <button type="button" class="erp-promo-grid__remove" wire:click="desvincularSkuTiktok({{ (int) $item['product_id'] }})" title="Desfazer vínculo com a TikTok">×</button>
                                                @elseif ($v)
                                                    @php
                                                        $pidTt = (int) $item['product_id'];
                                                        $dgTt = $this->tiktokPubDiag[$pidTt] ?? null;
                                                        $faltaTt = $dgTt ? array_merge(
                                                            array_map(static fn (string $c): string => ['categoria' => 'categoria', 'atributos' => 'atributos', 'peso' => 'peso', 'dimensoes' => 'dimensões'][$c] ?? $c, $dgTt['campos']),
                                                            $dgTt['bloqueios'],
                                                        ) : [];
                                                    @endphp
                                                    <small class="{{ $v['situacao'] === 'erro' ? 'is-err' : '' }}" title="{{ $v['situacao_erro'] }}">{{ $v['situacao'] === '' ? 'Não publicado' : $v['situacao_rotulo'] }}</small>
                                                    @if ($faltaTt !== [])
                                                        <small class="is-err" title="{{ implode('; ', $faltaTt) }}">Faltam: {{ implode(', ', array_slice($faltaTt, 0, 2)) }}{{ count($faltaTt) > 2 ? '…' : '' }}</small>
                                                    @endif
                                                    @if (in_array($v['situacao'], ['', 'nao_publicado', 'erro'], true))
                                                        <button type="button" class="erp-tt-linha-btn" wire:click="abrirAnuncioTiktok({{ $pidTt }})" wire:loading.attr="disabled" wire:target="abrirAnuncioTiktok">{{ $v['situacao'] === '' ? 'Publicar' : 'Editar' }}</button>
                                                    @endif
                                                    <input type="text" class="erp-promo-field__input" placeholder="SKU na TikTok + Enter" maxlength="120" autocomplete="off" spellcheck="false" data-erp-preserve-case title="Já existe na TikTok? Informe o SKU para vincular"
                                                        wire:keydown.enter.prevent="vincularSkuTiktok({{ $pidTt }}, $event.target.value)">
                                                @else
                                                    <small>Salve (F2) para vincular</small>
                                                @endif
                                            </td>
                                        @endif
                                        <td class="is-center">
                                            <button type="button" class="erp-promo-grid__remove" wire:click="removerItemLoja({{ $index }})" title="Remover">×</button>
                                        </td>
                                    </tr>
                                @empty
                                    <tr>
                                        <td colspan="{{ $vincTt !== null ? 7 : 5 }}" class="erp-promo-grid__empty">Nenhum produto selecionado. O cadastro de produtos não é duplicado — apenas vinculado à loja.</td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                </section>
            </div>

            <div class="erp-promo-modal__footer">
                <button type="button" class="erp-promo-modal__btn" wire:click="closeForm">Cancelar</button>
                <button type="button" class="erp-promo-modal__btn erp-promo-modal__btn--primary" wire:click="saveLojaVirtual"><kbd>F2</kbd> Salvar</button>
            </div>
        </div>
    </div>
@endif
