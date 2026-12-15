<x-filament-panels::page>
    @php
        $s = $snapshot;
        $charts = $charts ?? [];
        $salesChart = $charts['sales'] ?? ['defaultFrom' => '', 'defaultTo' => '', 'points' => []];
        $mixChart = $charts['mix'] ?? ['month' => ['labels' => [], 'values' => [], 'colors' => []], 'day' => ['labels' => [], 'values' => [], 'colors' => []]];
        $fiscalChart = $charts['fiscal'] ?? ['month' => ['labels' => [], 'values' => [], 'amounts' => [], 'colors' => [], 'empty' => true], 'day' => ['labels' => [], 'values' => [], 'amounts' => [], 'colors' => [], 'empty' => true]];
        $paymentsChart = $charts['payments'] ?? ['month' => ['labels' => [], 'values' => [], 'colors' => []], 'day' => ['labels' => [], 'values' => [], 'colors' => []]];
        $chartsMeta = [
            'periodDefault' => $charts['periodDefault'] ?? 'month',
            'today' => $charts['today'] ?? ($salesChart['today'] ?? ''),
            'monthFrom' => $charts['monthFrom'] ?? ($salesChart['defaultFrom'] ?? ''),
            'monthTo' => $charts['monthTo'] ?? ($salesChart['defaultTo'] ?? ''),
        ];
        $chartJsV = @filemtime(public_path('js/vendor/chart.umd.min.js')) ?: time();
        $gestorChartsV = @filemtime(public_path('js/gestor-vendas-charts.js')) ?: time();
    @endphp
    <div class="gestor-shell" data-theme="{{ $this->gestorTema }}">
        <div class="gestor-shell__inner">
            @include('filament.gestor.partials.top', [
                'title' => 'Vendas',
                'subtitle' => $this->empresaNome(),
                'eyebrow' => 'Performance',
            ])

            <section class="gestor-spotlight" data-gestor-period-cards aria-label="Período dos gráficos">
                <button
                    type="button"
                    class="gestor-spotlight__card"
                    data-gestor-period="day"
                    aria-pressed="false"
                >
                    <p class="gestor-kicker">Hoje</p>
                    <p class="gestor-spotlight__value">{{ $this->money((float) ($s['faturamento_hoje'] ?? 0)) }}</p>
                    <p class="gestor-spotlight__hint">{{ $s['variacao_dia_hint'] ?? '' }}</p>
                </button>
                <button
                    type="button"
                    class="gestor-spotlight__card gestor-spotlight__card--soft gestor-spotlight__card--active"
                    data-gestor-period="month"
                    aria-pressed="true"
                >
                    <p class="gestor-kicker">Mês</p>
                    <p class="gestor-spotlight__value gestor-spotlight__value--sm">{{ $this->money((float) ($s['faturamento_mes'] ?? 0)) }}</p>
                </button>
            </section>

            <section class="gestor-grid gestor-grid--2">
                <article class="gestor-card">
                    <p class="gestor-kicker">Pedidos pendentes</p>
                    <p class="gestor-card__value">{{ (int) ($s['pedidos_pendentes'] ?? 0) }}</p>
                </article>
                <article class="gestor-card">
                    <p class="gestor-kicker">Entregas</p>
                    <p class="gestor-card__value">{{ (int) ($s['entregas_pendentes'] ?? 0) }}</p>
                </article>
            </section>

            <section class="gestor-charts" aria-label="Indicadores de vendas">
                <article class="gestor-chart-card gestor-chart-card--line">
                    <header class="gestor-chart-card__head">
                        <h2 class="gestor-chart-card__title">Vendas por período</h2>
                        <div class="gestor-chart-filter" data-gestor-sales-filter>
                            <label class="gestor-chart-filter__field">
                                <span>de</span>
                                <input
                                    type="date"
                                    data-gestor-sales-from
                                    value="{{ $salesChart['defaultFrom'] ?? '' }}"
                                    aria-label="Data inicial"
                                >
                            </label>
                            <label class="gestor-chart-filter__field">
                                <span>até</span>
                                <input
                                    type="date"
                                    data-gestor-sales-to
                                    value="{{ $salesChart['defaultTo'] ?? '' }}"
                                    aria-label="Data final"
                                >
                            </label>
                        </div>
                    </header>
                    <div class="gestor-chart-card__body gestor-chart-card__body--line">
                        <canvas id="gestor-sales-chart" aria-label="Gráfico de vendas por período"></canvas>
                    </div>
                </article>

                <div class="gestor-charts__pies">
                    <article class="gestor-chart-card gestor-chart-card--pie" data-gestor-chart-card="mix">
                        <header class="gestor-chart-card__head">
                            <h2 class="gestor-chart-card__title" data-gestor-chart-title="mix">Mix do mês</h2>
                            <span class="gestor-chart-card__meta" data-gestor-chart-meta="mix">mês</span>
                        </header>
                        <div class="gestor-chart-card__body gestor-chart-card__body--pie">
                            <p class="gestor-chart-card__empty" data-gestor-chart-empty="mix" hidden>Sem dados no período</p>
                            <canvas id="gestor-mix-chart" aria-label="Mix de canais"></canvas>
                        </div>
                    </article>

                    <article class="gestor-chart-card gestor-chart-card--pie" data-gestor-chart-card="fiscal">
                        <header class="gestor-chart-card__head">
                            <h2 class="gestor-chart-card__title">Docs. eletrônicos</h2>
                            <span class="gestor-chart-card__meta" data-gestor-chart-meta="fiscal">mês</span>
                        </header>
                        <div class="gestor-chart-card__body gestor-chart-card__body--pie">
                            <p class="gestor-chart-card__empty" data-gestor-chart-empty="fiscal" hidden>Sem documentos no período</p>
                            <canvas id="gestor-fiscal-chart" aria-label="Documentos eletrônicos"></canvas>
                        </div>
                    </article>

                    <article class="gestor-chart-card gestor-chart-card--pie" data-gestor-chart-card="payments">
                        <header class="gestor-chart-card__head">
                            <h2 class="gestor-chart-card__title">Meios de pagamento</h2>
                            <span class="gestor-chart-card__meta" data-gestor-chart-meta="payments">mês</span>
                        </header>
                        <div class="gestor-chart-card__body gestor-chart-card__body--pie">
                            <p class="gestor-chart-card__empty" data-gestor-chart-empty="payments" hidden>Sem dados no período</p>
                            <canvas id="gestor-payments-chart" aria-label="Meios de pagamento"></canvas>
                        </div>
                    </article>
                </div>
            </section>

            @if (! empty($s['metas_vendedores']))
                <section class="gestor-section">
                    <div class="gestor-section__head"><h2>Metas</h2></div>
                    <div class="gestor-metas">
                        @foreach ($s['metas_vendedores'] as $meta)
                            @php $mp = (float) ($meta['percent'] ?? 0); @endphp
                            <article class="gestor-meta">
                                <div class="gestor-meta__row">
                                    <span class="gestor-meta__name">{{ $meta['label'] ?? ($meta['value_label'] ?? 'Vendedor') }}</span>
                                    <span class="gestor-meta__pct">{{ number_format($mp, 0) }}%</span>
                                </div>
                                <div class="gestor-meta__bar"><span style="width: {{ max(0, min(100, $mp)) }}%"></span></div>
                                @if (! empty($meta['stat_left']) || ! empty($meta['stat_right']))
                                    <p class="gestor-meta__stats">
                                        {{ $meta['stat_left_label'] ?? 'Real' }}: {{ $meta['stat_left'] ?? '' }}
                                        · {{ $meta['stat_right_label'] ?? 'Meta' }}: {{ $meta['stat_right'] ?? '' }}
                                    </p>
                                @endif
                            </article>
                        @endforeach
                    </div>
                </section>
            @endif
        </div>
        @include('filament.gestor.partials.bottom-nav')
    </div>

    <script type="application/json" id="gestor-sales-data">@json($salesChart)</script>
    <script type="application/json" id="gestor-mix-data">@json($mixChart)</script>
    <script type="application/json" id="gestor-fiscal-data">@json($fiscalChart)</script>
    <script type="application/json" id="gestor-payments-data">@json($paymentsChart)</script>
    <script type="application/json" id="gestor-charts-meta">@json($chartsMeta)</script>
    <script src="{{ asset('js/vendor/chart.umd.min.js') }}?v={{ $chartJsV }}"></script>
    <script src="{{ asset('js/gestor-vendas-charts.js') }}?v={{ $gestorChartsV }}" defer></script>

    @include('filament.gestor.partials.persist-snapshot')
</x-filament-panels::page>
