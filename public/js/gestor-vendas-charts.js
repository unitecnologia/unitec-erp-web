(() => {
    const readJson = (id) => {
        const node = document.getElementById(id);
        if (!node) {
            return null;
        }

        try {
            return JSON.parse(node.textContent || '');
        } catch {
            return null;
        }
    };

    const parseIsoDate = (value) => {
        if (!value) {
            return null;
        }

        const parts = value.split('-').map(Number);
        if (parts.length !== 3) {
            return null;
        }

        return new Date(parts[0], parts[1] - 1, parts[2]);
    };

    const filterSalesPoints = (payload, fromValue, toValue) => {
        const points = payload?.points ?? [];
        const from = parseIsoDate(fromValue);
        const to = parseIsoDate(toValue);
        const today = new Date();
        today.setHours(0, 0, 0, 0);

        if (!from || !to) {
            return points.filter((point) => {
                const date = parseIsoDate(point.date);
                return date && date <= today;
            });
        }

        const lo = from <= to ? from : to;
        const hi = from <= to ? to : from;

        return points.filter((point) => {
            const date = parseIsoDate(point.date);
            return date && date >= lo && date <= hi && date <= today;
        });
    };

    const pointsToChartData = (points) => ({
        labels: points.map((point) => point.label),
        values: points.map((point) => point.value),
    });

    const moneyTick = (value) => `R$ ${Number(value).toLocaleString('pt-BR')}`;

    const axisDefaults = {
        border: { display: false },
        ticks: {
            color: '#475569',
            font: { size: 10, weight: '600' },
        },
    };

    const tooltipDefaults = {
        backgroundColor: '#0f3460',
        titleColor: '#fff',
        bodyColor: '#e2e8f0',
        padding: 10,
        cornerRadius: 6,
        displayColors: false,
    };

    const moneyLabel = (value) =>
        `R$ ${Number(value || 0).toLocaleString('pt-BR', { minimumFractionDigits: 2, maximumFractionDigits: 2 })}`;

    const qtyLabel = (value) => {
        const qty = Number(value || 0).toLocaleString('pt-BR', { maximumFractionDigits: 0 });
        return `${qty} ${Number(value || 0) === 1 ? 'documento' : 'documentos'}`;
    };

    const showSliceTooltip = (chart, index) => {
        const meta = chart.getDatasetMeta(0);
        const element = meta?.data?.[index];
        if (!element) {
            return;
        }

        const active = [{ datasetIndex: 0, index }];
        chart.setActiveElements(active);
        chart.tooltip.setActiveElements(active, {
            x: element.x,
            y: element.y,
        });
        chart.update('none');
    };

    const clearSliceTooltip = (chart) => {
        chart.setActiveElements([]);
        chart.tooltip.setActiveElements([], { x: 0, y: 0 });
        chart.update('none');
    };

    const periodBundle = (payload) => {
        if (payload && (payload.month || payload.day)) {
            return {
                month: payload.month || { labels: [], values: [], colors: [], amounts: [], empty: true },
                day: payload.day || { labels: [], values: [], colors: [], amounts: [], empty: true },
            };
        }

        const flat = payload || { labels: [], values: [], colors: [], amounts: [] };
        return { month: flat, day: flat };
    };

    const pieHasData = (slice) => {
        if (! slice || slice.empty) {
            return false;
        }

        const values = slice.values || [];
        return values.some((value) => Number(value || 0) > 0);
    };

    const doughnutBase = (labels, values, colors, unit, extras = {}) => {
        const amounts = Array.isArray(extras.amounts) ? extras.amounts : [];
        const fiscalDetail = extras.fiscalDetail === true;

        return {
            type: 'doughnut',
            data: {
                labels,
                datasets: [{
                    data: values,
                    amounts,
                    backgroundColor: colors,
                    borderColor: '#ffffff',
                    borderWidth: 3,
                    hoverOffset: 4,
                }],
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '58%',
                // Clique/toque: fatia e legenda abrem o detalhe (necessário no celular).
                events: ['mousemove', 'mouseout', 'click', 'touchstart', 'touchmove', 'touchend'],
                onClick: (event, elements, chart) => {
                    if (! fiscalDetail) {
                        return;
                    }

                    if (! elements?.length) {
                        clearSliceTooltip(chart);
                        return;
                    }

                    showSliceTooltip(chart, elements[0].index);
                },
                plugins: {
                    legend: {
                        position: 'bottom',
                        labels: {
                            boxWidth: 10,
                            boxHeight: 10,
                            color: '#334155',
                            font: { size: 10, weight: '700' },
                            padding: 8,
                        },
                        onClick: (event, legendItem, legend) => {
                            if (! fiscalDetail) {
                                // Comportamento padrão Chart.js (toggle).
                                if (typeof Chart?.defaults?.plugins?.legend?.onClick === 'function') {
                                    Chart.defaults.plugins.legend.onClick.call(legend, event, legendItem, legend);
                                }
                                return;
                            }

                            const index = legendItem?.index;
                            if (typeof index !== 'number') {
                                return;
                            }

                            showSliceTooltip(legend.chart, index);
                        },
                    },
                    tooltip: {
                        ...tooltipDefaults,
                        displayColors: true,
                        events: ['mousemove', 'mouseout', 'click', 'touchstart', 'touchmove', 'touchend'],
                        callbacks: {
                            title: (items) => items?.[0]?.label ?? '',
                            label: (ctx) => {
                                const index = ctx.dataIndex ?? 0;
                                const count = Number(ctx.raw || 0);
                                const sliceAmounts = ctx.dataset?.amounts || [];

                                if (fiscalDetail || unit === 'count') {
                                    const amount = sliceAmounts[index];
                                    if (amount !== undefined && amount !== null) {
                                        return ` ${moneyLabel(amount)}`;
                                    }

                                    return ` ${qtyLabel(count)}`;
                                }

                                return ` ${moneyLabel(count)}`;
                            },
                            afterLabel: (ctx) => {
                                const index = ctx.dataIndex ?? 0;
                                const count = Number(ctx.raw || 0);
                                const sliceAmounts = ctx.dataset?.amounts || [];

                                if (fiscalDetail || (unit === 'count' && sliceAmounts[index] !== undefined)) {
                                    return ` ${qtyLabel(count)}`;
                                }

                                const total = (ctx.dataset.data || []).reduce((sum, item) => sum + Number(item || 0), 0);
                                const pct = total > 0 ? Math.round((count / total) * 100) : 0;
                                return ` ${pct}% do total`;
                            },
                        },
                    },
                },
            },
        };
    };

    const updatePieChart = (chart, slice, defaults) => {
        if (! chart) {
            return;
        }

        const labels = slice?.labels || [];
        const values = slice?.values || [];
        const colors = slice?.colors || defaults.colors;
        const amounts = Array.isArray(slice?.amounts) ? slice.amounts : [];

        chart.data.labels = labels;
        chart.data.datasets[0].data = values;
        chart.data.datasets[0].backgroundColor = colors;
        chart.data.datasets[0].amounts = amounts;
        clearSliceTooltip(chart);
        chart.update();
    };

    const setPieVisibility = (key, visible) => {
        const canvas = document.getElementById(`gestor-${key}-chart`);
        const empty = document.querySelector(`[data-gestor-chart-empty="${key}"]`);
        if (canvas) {
            canvas.hidden = ! visible;
            canvas.style.display = visible ? '' : 'none';
        }
        if (empty) {
            empty.hidden = visible;
        }
    };

    const init = () => {
        if (typeof Chart === 'undefined') {
            return;
        }

        const charts = [];
        const salesPayload = readJson('gestor-sales-data');
        const salesCanvas = document.getElementById('gestor-sales-chart');
        const fromInput = document.querySelector('[data-gestor-sales-from]');
        const toInput = document.querySelector('[data-gestor-sales-to]');

        let salesChart = null;

        const applySalesFilter = () => {
            if (!salesChart || !salesPayload) {
                return;
            }

            const filtered = filterSalesPoints(
                salesPayload,
                fromInput?.value ?? salesPayload.defaultFrom,
                toInput?.value ?? salesPayload.defaultTo,
            );
            const chartData = pointsToChartData(filtered);

            salesChart.data.labels = chartData.labels;
            salesChart.data.datasets[0].data = chartData.values;
            salesChart.update();
        };

        if (salesCanvas && salesPayload) {
            const initial = filterSalesPoints(
                salesPayload,
                fromInput?.value ?? salesPayload.defaultFrom,
                toInput?.value ?? salesPayload.defaultTo,
            );
            const initialData = pointsToChartData(initial);

            salesChart = new Chart(salesCanvas, {
                type: 'line',
                data: {
                    labels: initialData.labels,
                    datasets: [{
                        label: 'Vendas (R$)',
                        data: initialData.values,
                        borderColor: '#1e5a9e',
                        backgroundColor: (ctx) => {
                            const { ctx: c, chartArea } = ctx.chart;
                            if (!chartArea) {
                                return 'rgba(30, 90, 158, 0.14)';
                            }
                            const gradient = c.createLinearGradient(0, chartArea.top, 0, chartArea.bottom);
                            gradient.addColorStop(0, 'rgba(30, 90, 158, 0.28)');
                            gradient.addColorStop(1, 'rgba(30, 90, 158, 0.03)');
                            return gradient;
                        },
                        fill: true,
                        tension: 0.3,
                        borderWidth: 2.5,
                        pointRadius: 2,
                        pointHoverRadius: 5,
                        pointBackgroundColor: '#1e5a9e',
                        pointBorderColor: '#fff',
                        pointBorderWidth: 1.5,
                    }],
                },
                options: {
                    responsive: true,
                    maintainAspectRatio: false,
                    interaction: { mode: 'index', intersect: false },
                    plugins: {
                        legend: { display: false },
                        tooltip: tooltipDefaults,
                    },
                    scales: {
                        y: {
                            ...axisDefaults,
                            ticks: {
                                ...axisDefaults.ticks,
                                callback: moneyTick,
                            },
                            grid: { color: 'rgba(15, 52, 96, 0.08)' },
                        },
                        x: {
                            ...axisDefaults,
                            ticks: {
                                ...axisDefaults.ticks,
                                maxRotation: 0,
                                autoSkip: true,
                                maxTicksLimit: 6,
                            },
                            grid: { display: false },
                        },
                    },
                },
            });

            charts.push(salesChart);
            fromInput?.addEventListener('change', applySalesFilter);
            toInput?.addEventListener('change', applySalesFilter);
            fromInput?.addEventListener('input', applySalesFilter);
            toInput?.addEventListener('input', applySalesFilter);
        }

        const meta = readJson('gestor-charts-meta') || {};
        const mixBundle = periodBundle(readJson('gestor-mix-data'));
        const fiscalBundle = periodBundle(readJson('gestor-fiscal-data'));
        const paymentsBundle = periodBundle(readJson('gestor-payments-data'));

        const mixDefaults = { colors: ['#1e5a9e', '#0d9488', '#d97706'] };
        const fiscalDefaults = { colors: ['#1d4ed8', '#93c5fd', '#0f766e', '#f59e0b', '#7c3aed', '#c4b5fd'] };
        const paymentsDefaults = { colors: ['#db2777', '#6366f1', '#0f766e', '#1d4ed8'] };

        let mixChart = null;
        let fiscalChart = null;
        let paymentsChart = null;

        const mixCanvas = document.getElementById('gestor-mix-chart');
        if (mixCanvas) {
            const initial = mixBundle.month;
            mixChart = new Chart(mixCanvas, doughnutBase(
                initial.labels || [],
                initial.values || [],
                initial.colors || mixDefaults.colors,
                initial.unit || 'money',
            ));
            charts.push(mixChart);
        }

        const fiscalCanvas = document.getElementById('gestor-fiscal-chart');
        if (fiscalCanvas) {
            const initial = fiscalBundle.month;
            fiscalChart = new Chart(fiscalCanvas, doughnutBase(
                initial.labels || [],
                initial.values || [],
                initial.colors || fiscalDefaults.colors,
                initial.unit || 'count',
                {
                    amounts: initial.amounts || [],
                    fiscalDetail: true,
                },
            ));
            charts.push(fiscalChart);
        }

        const paymentsCanvas = document.getElementById('gestor-payments-chart');
        if (paymentsCanvas) {
            const initial = paymentsBundle.month;
            paymentsChart = new Chart(paymentsCanvas, doughnutBase(
                initial.labels || [],
                initial.values || [],
                initial.colors || paymentsDefaults.colors,
                initial.unit || 'money',
            ));
            charts.push(paymentsChart);
        }

        const periodLabel = (period) => (period === 'day' ? 'hoje' : 'mês');

        const applyPeriod = (period) => {
            const key = period === 'day' ? 'day' : 'month';
            const today = meta.today || salesPayload?.today || '';
            const monthFrom = meta.monthFrom || salesPayload?.defaultFrom || '';
            const monthTo = meta.monthTo || salesPayload?.defaultTo || today;

            if (fromInput && toInput) {
                if (key === 'day' && today) {
                    fromInput.value = today;
                    toInput.value = today;
                } else if (monthFrom && monthTo) {
                    fromInput.value = monthFrom;
                    toInput.value = monthTo;
                }
                applySalesFilter();
            }

            const mixSlice = mixBundle[key];
            const fiscalSlice = fiscalBundle[key];
            const paymentsSlice = paymentsBundle[key];

            updatePieChart(mixChart, mixSlice, mixDefaults);
            updatePieChart(fiscalChart, fiscalSlice, fiscalDefaults);
            updatePieChart(paymentsChart, paymentsSlice, paymentsDefaults);

            setPieVisibility('mix', pieHasData(mixSlice));
            setPieVisibility('fiscal', pieHasData(fiscalSlice));
            setPieVisibility('payments', pieHasData(paymentsSlice));

            const label = periodLabel(key);
            document.querySelectorAll('[data-gestor-chart-meta]').forEach((el) => {
                el.textContent = label;
            });

            const mixTitle = document.querySelector('[data-gestor-chart-title="mix"]');
            if (mixTitle) {
                mixTitle.textContent = key === 'day' ? 'Mix de hoje' : 'Mix do mês';
            }

            document.querySelectorAll('[data-gestor-period]').forEach((card) => {
                const active = card.getAttribute('data-gestor-period') === key;
                card.classList.toggle('gestor-spotlight__card--active', active);
                card.setAttribute('aria-pressed', active ? 'true' : 'false');
            });
        };

        document.querySelectorAll('[data-gestor-period]').forEach((card) => {
            card.addEventListener('click', () => {
                applyPeriod(card.getAttribute('data-gestor-period') || 'month');
            });
        });

        applyPeriod(meta.periodDefault === 'day' ? 'day' : 'month');

        const resizeCharts = () => charts.forEach((chart) => chart.resize());
        window.addEventListener('resize', resizeCharts);

        if (typeof ResizeObserver !== 'undefined') {
            const root = document.querySelector('.gestor-charts');
            if (root) {
                new ResizeObserver(resizeCharts).observe(root);
            }
        }
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }
})();
