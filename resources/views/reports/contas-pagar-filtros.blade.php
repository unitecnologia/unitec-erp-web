<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Relatório de Contas a Pagar — Filtros</title>
    <link rel="stylesheet" href="{{ asset('css/erp-relatorio-vendas-geral.css') }}?v=10">
    <style>
        .erp-rcp-loading {
            position: absolute;
            inset: 0;
            z-index: 20;
            display: flex;
            align-items: center;
            justify-content: center;
            background: rgba(238, 242, 247, 0.82);
        }
        .erp-rcp-loading[hidden] { display: none; }
        .erp-rcp-loading__box {
            display: inline-flex;
            align-items: center;
            gap: 0.55rem;
            padding: 0.55rem 0.8rem;
            border: 1px solid #94a3b8;
            border-radius: 6px;
            background: #fff;
            color: #0f2847;
            font-size: 0.8rem;
            font-weight: 700;
        }
        .erp-rcp-loading__spin {
            width: 1rem;
            height: 1rem;
            border: 2px solid #cbd5e1;
            border-top-color: #1e5a9e;
            border-radius: 50%;
            animation: erp-rcp-spin 0.7s linear infinite;
        }
        @keyframes erp-rcp-spin {
            to { transform: rotate(360deg); }
        }
        .erp-rvg-window { position: relative; }
        .erp-rcp-filtros-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 0.28rem 0.45rem;
        }
        .erp-rcp-filtros-grid .erp-rvg-field--span3 {
            grid-column: 1 / -1;
        }
        .erp-rcp-colunas .erp-rvg-checks {
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 0.12rem 0.4rem;
        }
        .erp-rcp-datas {
            display: grid;
            gap: 0.22rem;
        }
        .erp-rcp-periodo {
            display: grid;
            grid-template-columns: 6.4rem minmax(0, 1fr) minmax(0, 1fr);
            align-items: center;
            gap: 0.35rem 0.45rem;
        }
        .erp-rcp-periodo__nome {
            font-size: 0.72rem;
            font-weight: 700;
            color: #0f2847;
        }
        .erp-rcp-periodo label {
            display: grid;
            grid-template-columns: 1.7rem minmax(0, 1fr);
            align-items: center;
            gap: 0.28rem;
            min-width: 0;
            font-size: 0.68rem;
            font-weight: 700;
            color: #475569;
        }
        .erp-rcp-periodo input {
            width: 100%;
            height: 32px;
            min-height: 32px;
            padding: 0.2rem 0.45rem;
            border: 1px solid #94a3b8;
            border-radius: 5px;
            font-size: 0.78rem;
            color: #0f172a;
            background: #fff;
            box-sizing: border-box;
        }
        .erp-rcp-block-title {
            font-size: 0.72rem;
            font-weight: 700;
            color: #0f2847;
            margin-bottom: 0.28rem;
        }
        @media (max-width: 900px) {
            .erp-rcp-filtros-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }
        @media (max-width: 560px) {
            .erp-rcp-filtros-grid,
            .erp-rcp-periodo {
                grid-template-columns: 1fr;
            }
            .erp-rcp-filtros-grid .erp-rvg-field--span3 {
                grid-column: auto;
            }
            .erp-rcp-colunas .erp-rvg-checks {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }
    </style>
</head>
<body class="erp-rvg-body-page">
<div class="erp-rvg-page">
    <div class="erp-rvg-window" role="dialog" aria-labelledby="erp-rcp-title">
        <header class="erp-rvg-titlebar">
            <span id="erp-rcp-title">Relatório de Contas a Pagar</span>
            <a href="{{ $closeUrl }}" class="erp-rvg-close" title="Fechar" aria-label="Fechar">&times;</a>
        </header>

        <div class="erp-rvg-shell">
            <div class="erp-rvg-alert" id="erp-rcp-erro" role="alert" @if ($erro === '') hidden @endif>{{ $erro }}</div>

            <div class="erp-rvg-empresa" title="Empresa logada">
                <span class="erp-rvg-empresa__label">Empresa</span>
                <strong>{{ $empresaLabel }}</strong>
            </div>

            <form method="get" action="{{ $reportUrl }}" id="erp-rcp-form" class="erp-rvg-form">
                <input type="hidden" name="gerar" value="1">
                <input type="hidden" name="return" value="{{ $filtersUrl }}">

                <div class="erp-rvg-scroll">
                    <section class="erp-rvg-block" aria-label="Filtros">
                        <div class="erp-rcp-block-title">Filtros</div>
                        <div class="erp-rcp-filtros-grid">
                            @if ($empresaOptions !== [])
                                <label class="erp-rvg-field">
                                    <span>Empresa</span>
                                    <select name="empresa">
                                        @foreach ($empresaOptions as $value => $label)
                                            <option value="{{ $value }}" @selected($values['empresa'] === (string) $value)>{{ $label }}</option>
                                        @endforeach
                                    </select>
                                </label>
                            @endif
                            <label class="erp-rvg-field">
                                <span>Situação</span>
                                <select name="situacao">
                                    @foreach ($situacaoOptions as $value => $label)
                                        <option value="{{ $value }}" @selected($values['situacao'] === (string) $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="erp-rvg-field">
                                <span>Plano de contas</span>
                                <select name="plano_conta">
                                    @foreach ($planoOptions as $value => $label)
                                        <option value="{{ $value }}" @selected($values['plano_conta'] === (string) $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="erp-rvg-field">
                                <span>Agrupar por</span>
                                <select name="agrupar">
                                    @foreach ($agruparOptions as $value => $label)
                                        <option value="{{ $value }}" @selected($values['agrupar'] === (string) $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>

                            <label class="erp-rvg-field erp-rvg-field--cliente">
                                <span>Fornecedor (código ou nome)</span>
                                <div
                                    id="erp-rvg-cliente-lookup"
                                    class="erp-rvg-cliente-lookup"
                                    data-lookup-url="{{ $fornecedorLookupUrl }}"
                                >
                                    <input
                                        id="erp-rvg-cliente-q"
                                        type="text"
                                        name="fornecedor_q"
                                        value="{{ $values['fornecedor_q'] }}"
                                        placeholder="Digite código, nome ou CPF/CNPJ"
                                        autocomplete="off"
                                        aria-autocomplete="list"
                                        aria-expanded="false"
                                        aria-controls="erp-rvg-cliente-lookup-panel"
                                    >
                                </div>
                            </label>
                            <label class="erp-rvg-field">
                                <span>Competência</span>
                                <input type="text" name="competencia" value="{{ $values['competencia'] }}" placeholder="MM/AAAA" maxlength="7" autocomplete="off">
                            </label>

                            <label class="erp-rvg-field erp-rvg-field--span3">
                                <span>Número / documento / histórico</span>
                                <input type="text" name="q" value="{{ $values['q'] }}" placeholder="Opcional" autocomplete="off">
                            </label>
                        </div>
                    </section>

                    <section class="erp-rvg-block" aria-label="Períodos">
                        <div class="erp-rcp-block-title">Períodos</div>
                        <div class="erp-rcp-datas">
                            <div class="erp-rcp-periodo">
                                <span class="erp-rcp-periodo__nome">Inclusão</span>
                                <label>De <input type="date" name="inclusao_de" value="{{ $values['inclusao_de'] }}" data-erp-native-date></label>
                                <label>Até <input type="date" name="inclusao_ate" value="{{ $values['inclusao_ate'] }}" data-erp-native-date></label>
                            </div>
                            <div class="erp-rcp-periodo">
                                <span class="erp-rcp-periodo__nome">Emissão</span>
                                <label>De <input type="date" name="emissao_de" value="{{ $values['emissao_de'] }}" data-erp-native-date></label>
                                <label>Até <input type="date" name="emissao_ate" value="{{ $values['emissao_ate'] }}" data-erp-native-date></label>
                            </div>
                            <div class="erp-rcp-periodo">
                                <span class="erp-rcp-periodo__nome">Vencimento</span>
                                <label>De <input type="date" name="venc_de" value="{{ $values['venc_de'] }}" data-erp-native-date></label>
                                <label>Até <input type="date" name="venc_ate" value="{{ $values['venc_ate'] }}" data-erp-native-date></label>
                            </div>
                            <div class="erp-rcp-periodo">
                                <span class="erp-rcp-periodo__nome">Pagamento</span>
                                <label>De <input type="date" name="pag_de" value="{{ $values['pag_de'] }}" data-erp-native-date></label>
                                <label>Até <input type="date" name="pag_ate" value="{{ $values['pag_ate'] }}" data-erp-native-date></label>
                            </div>
                        </div>
                    </section>

                    <section class="erp-rvg-block erp-rcp-colunas" aria-label="Colunas">
                        <div class="erp-rcp-block-title">Colunas</div>
                        <div class="erp-rvg-checks">
                            @foreach ($columnOptions as $colKey => $colLabel)
                                <label class="erp-rvg-check">
                                    <input
                                        type="checkbox"
                                        name="cols[]"
                                        value="{{ $colKey }}"
                                        @checked(in_array($colKey, $selectedCols, true))
                                        data-erp-rcp-col
                                    >
                                    {{ $colLabel }}
                                </label>
                            @endforeach
                        </div>
                    </section>
                </div>

                <footer class="erp-rvg-actions">
                    <div class="erp-rvg-actions__left">
                        <a class="erp-rvg-btn" href="{{ $filtersUrl }}">Limpar Filtros</a>
                        <button type="submit" class="erp-rvg-btn erp-rvg-btn--primary" id="erp-rcp-gerar">Gerar Relatório</button>
                    </div>
                    <div class="erp-rvg-actions__right">
                        <a class="erp-rvg-btn" href="{{ $closeUrl }}">Sair</a>
                    </div>
                </footer>
            </form>
        </div>
        <div id="erp-rcp-loading" class="erp-rcp-loading" hidden>
            <div class="erp-rcp-loading__box" role="status" aria-live="polite">
                <span class="erp-rcp-loading__spin" aria-hidden="true"></span>
                <span>Gerando relatório, aguarde...</span>
            </div>
        </div>
    </div>
</div>
<script src="{{ asset('js/erp-rvg-cliente-lookup.js') }}?v=2" defer></script>
<script>
(function () {
    var form = document.getElementById('erp-rcp-form');
    var erro = document.getElementById('erp-rcp-erro');
    var btn = document.getElementById('erp-rcp-gerar');
    var loading = document.getElementById('erp-rcp-loading');
    var gerando = false;

    function mostrarCarga() {
        gerando = true;
        if (btn) {
            btn.disabled = true;
        }
        if (loading) {
            loading.hidden = false;
        }
    }

    function ocultarCarga() {
        gerando = false;
        if (btn) {
            btn.disabled = false;
        }
        if (loading) {
            loading.hidden = true;
        }
    }

    if (!form) {
        return;
    }

    form.addEventListener('submit', function (event) {
        if (gerando) {
            event.preventDefault();
            return;
        }

        var boxes = form.querySelectorAll('input[data-erp-rcp-col]');
        var marcado = false;
        for (var i = 0; i < boxes.length; i++) {
            if (boxes[i].checked) {
                marcado = true;
                break;
            }
        }
        if (!marcado) {
            event.preventDefault();
            ocultarCarga();
            if (erro) {
                erro.hidden = false;
                erro.textContent = 'Selecione pelo menos uma coluna.';
            }
            return;
        }

        mostrarCarga();
    });

    window.addEventListener('pageshow', function () {
        ocultarCarga();
    });
    window.addEventListener('error', function () {
        ocultarCarga();
    });
})();
</script>
</body>
</html>
