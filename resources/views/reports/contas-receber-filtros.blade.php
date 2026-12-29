<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Relatório de Contas a Receber — Filtros</title>
    <link rel="stylesheet" href="{{ asset('css/erp-relatorio-vendas-geral.css') }}?v=10">
    <style>
        .erp-rcr-loading {
            position: absolute;
            inset: 0;
            z-index: 20;
            display: flex;
            align-items: center;
            justify-content: center;
            background: rgba(238, 242, 247, 0.82);
        }
        .erp-rcr-loading[hidden] { display: none; }
        .erp-rcr-loading__box {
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
        .erp-rcr-loading__spin {
            width: 1rem;
            height: 1rem;
            border: 2px solid #cbd5e1;
            border-top-color: #1e5a9e;
            border-radius: 50%;
            animation: erp-rcr-spin 0.7s linear infinite;
        }
        @keyframes erp-rcr-spin {
            to { transform: rotate(360deg); }
        }
        .erp-rvg-window { position: relative; }
        .erp-rcr-filtros-grid {
            display: grid;
            grid-template-columns: repeat(3, minmax(0, 1fr));
            gap: 0.28rem 0.45rem;
        }
        .erp-rcr-filtros-grid .erp-rvg-field--span3 {
            grid-column: 1 / -1;
        }
        .erp-rcr-colunas .erp-rvg-checks {
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 0.12rem 0.4rem;
        }
        .erp-rcr-datas {
            display: grid;
            gap: 0.22rem;
        }
        .erp-rcr-periodo {
            display: grid;
            grid-template-columns: 6.4rem minmax(0, 1fr) minmax(0, 1fr);
            align-items: center;
            gap: 0.35rem 0.45rem;
        }
        .erp-rcr-periodo__nome {
            font-size: 0.72rem;
            font-weight: 700;
            color: #0f2847;
        }
        .erp-rcr-periodo label {
            display: grid;
            grid-template-columns: 1.7rem minmax(0, 1fr);
            align-items: center;
            gap: 0.28rem;
            min-width: 0;
            font-size: 0.68rem;
            font-weight: 700;
            color: #475569;
        }
        .erp-rcr-periodo input {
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
        .erp-rcr-block-title {
            font-size: 0.72rem;
            font-weight: 700;
            color: #0f2847;
            margin-bottom: 0.28rem;
        }
        @media (max-width: 900px) {
            .erp-rcr-filtros-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }
        @media (max-width: 560px) {
            .erp-rcr-filtros-grid,
            .erp-rcr-periodo {
                grid-template-columns: 1fr;
            }
            .erp-rcr-filtros-grid .erp-rvg-field--span3 {
                grid-column: auto;
            }
            .erp-rcr-colunas .erp-rvg-checks {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }
    </style>
</head>
<body class="erp-rvg-body-page">
<div class="erp-rvg-page">
    <div class="erp-rvg-window" role="dialog" aria-labelledby="erp-rcr-title">
        <header class="erp-rvg-titlebar">
            <span id="erp-rcr-title">Relatório de Contas a Receber</span>
            <a href="{{ $closeUrl }}" class="erp-rvg-close" title="Fechar" aria-label="Fechar">&times;</a>
        </header>

        <div class="erp-rvg-shell">
            <div class="erp-rvg-alert" id="erp-rcr-erro" role="alert" @if ($erro === '') hidden @endif>{{ $erro }}</div>

            <div class="erp-rvg-empresa" title="Empresa logada">
                <span class="erp-rvg-empresa__label">Empresa</span>
                <strong>{{ $empresaLabel }}</strong>
            </div>

            <form method="get" action="{{ $reportUrl }}" id="erp-rcr-form" class="erp-rvg-form">
                <input type="hidden" name="gerar" value="1">
                <input type="hidden" name="return" value="{{ $filtersUrl }}">

                <div class="erp-rvg-scroll">
                    <section class="erp-rvg-block" aria-label="Filtros">
                        <div class="erp-rcr-block-title">Filtros</div>
                        <div class="erp-rcr-filtros-grid">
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
                                <span>Forma de pagamento</span>
                                <select name="forma">
                                    @foreach ($formaOptions as $value => $label)
                                        <option value="{{ $value }}" @selected($values['forma'] === (string) $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>
                            <label class="erp-rvg-field">
                                <span>Vendedor</span>
                                <select name="vendedor">
                                    @foreach ($vendedorOptions as $value => $label)
                                        <option value="{{ $value }}" @selected($values['vendedor'] === (string) $value)>{{ $label }}</option>
                                    @endforeach
                                </select>
                            </label>

                            <label class="erp-rvg-field erp-rvg-field--cliente">
                                <span>Cliente (código ou nome)</span>
                                <div
                                    id="erp-rvg-cliente-lookup"
                                    class="erp-rvg-cliente-lookup"
                                    data-lookup-url="{{ $clienteLookupUrl }}"
                                >
                                    <input
                                        id="erp-rvg-cliente-q"
                                        type="text"
                                        name="cliente_q"
                                        value="{{ $values['cliente_q'] }}"
                                        placeholder="Digite código, nome ou CPF/CNPJ"
                                        autocomplete="off"
                                        aria-autocomplete="list"
                                        aria-expanded="false"
                                        aria-controls="erp-rvg-cliente-lookup-panel"
                                    >
                                </div>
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

                            <label class="erp-rvg-field erp-rvg-field--span3">
                                <span>Número / documento / histórico</span>
                                <input type="text" name="q" value="{{ $values['q'] }}" placeholder="Opcional" autocomplete="off">
                            </label>
                        </div>
                    </section>

                    <section class="erp-rvg-block" aria-label="Períodos">
                        <div class="erp-rcr-block-title">Períodos</div>
                        <div class="erp-rcr-datas">
                            <div class="erp-rcr-periodo">
                                <span class="erp-rcr-periodo__nome">Emissão</span>
                                <label>De <input type="date" name="emissao_de" value="{{ $values['emissao_de'] }}" data-erp-native-date></label>
                                <label>Até <input type="date" name="emissao_ate" value="{{ $values['emissao_ate'] }}" data-erp-native-date></label>
                            </div>
                            <div class="erp-rcr-periodo">
                                <span class="erp-rcr-periodo__nome">Vencimento</span>
                                <label>De <input type="date" name="venc_de" value="{{ $values['venc_de'] }}" data-erp-native-date></label>
                                <label>Até <input type="date" name="venc_ate" value="{{ $values['venc_ate'] }}" data-erp-native-date></label>
                            </div>
                            <div class="erp-rcr-periodo">
                                <span class="erp-rcr-periodo__nome">Recebimento</span>
                                <label>De <input type="date" name="receb_de" value="{{ $values['receb_de'] }}" data-erp-native-date></label>
                                <label>Até <input type="date" name="receb_ate" value="{{ $values['receb_ate'] }}" data-erp-native-date></label>
                            </div>
                        </div>
                    </section>

                    <section class="erp-rvg-block erp-rcr-colunas" aria-label="Colunas">
                        <div class="erp-rcr-block-title">Colunas</div>
                        <div class="erp-rvg-checks">
                            @foreach ($columnOptions as $colKey => $colLabel)
                                <label class="erp-rvg-check">
                                    <input
                                        type="checkbox"
                                        name="cols[]"
                                        value="{{ $colKey }}"
                                        @checked(in_array($colKey, $selectedCols, true))
                                        data-erp-rcr-col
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
                        <button type="submit" class="erp-rvg-btn erp-rvg-btn--primary" id="erp-rcr-gerar">Gerar Relatório</button>
                    </div>
                    <div class="erp-rvg-actions__right">
                        <a class="erp-rvg-btn" href="{{ $closeUrl }}">Sair</a>
                    </div>
                </footer>
            </form>
        </div>
        <div id="erp-rcr-loading" class="erp-rcr-loading" hidden>
            <div class="erp-rcr-loading__box" role="status" aria-live="polite">
                <span class="erp-rcr-loading__spin" aria-hidden="true"></span>
                <span>Gerando relatório, aguarde...</span>
            </div>
        </div>
    </div>
</div>
<script src="{{ asset('js/erp-rvg-cliente-lookup.js') }}?v=2" defer></script>
<script>
(function () {
    var form = document.getElementById('erp-rcr-form');
    var erro = document.getElementById('erp-rcr-erro');
    var btn = document.getElementById('erp-rcr-gerar');
    var loading = document.getElementById('erp-rcr-loading');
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

        var boxes = form.querySelectorAll('input[data-erp-rcr-col]');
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
