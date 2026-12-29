@php
    $buildUrl = function (array $extra = []) use ($reportUrl, $filters): string {
        $params = [];

        foreach ($filters as $key => $value) {
            if ($key === 'cols' && is_array($value)) {
                foreach ($value as $column) {
                    $params['cols'][] = $column;
                }
                continue;
            }

            if (filled($value) || $value === '0' || $value === 0) {
                $params[$key] = $value;
            }
        }

        foreach ($extra as $key => $value) {
            $params[$key] = $value;
        }

        return $reportUrl.'?'.http_build_query($params);
    };
@endphp
<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <title>Visualizar — Relatório de Contas a Receber</title>
    <style>
        @page { margin: 7mm 6mm 10mm 6mm; size: A4 landscape; }
        * { box-sizing: border-box; }
        body {
            margin: 0;
            padding: 0;
            background: #c7d5e8;
            font-family: Arial, Helvetica, sans-serif;
        }
        .viewer { min-height: 100vh; display: flex; flex-direction: column; }
        .viewer__toolbar {
            display: flex;
            align-items: center;
            gap: 0.35rem;
            flex-wrap: wrap;
            padding: 0.35rem 0.5rem;
            background: linear-gradient(180deg, #f8fafc 0%, #dbeafe 100%);
            border-bottom: 1px solid #94a3b8;
        }
        .viewer__title {
            margin-right: auto;
            font-size: 0.82rem;
            font-weight: 700;
            color: #0f2847;
        }
        .viewer__btn {
            min-width: 5.5rem;
            padding: 0.28rem 0.65rem;
            border: 1px solid #94a3b8;
            border-radius: 4px;
            background: linear-gradient(180deg, #ffffff 0%, #eef4fb 100%);
            color: #0f172a;
            font-size: 0.75rem;
            font-weight: 700;
            cursor: pointer;
            text-decoration: none;
            display: inline-flex;
            align-items: center;
            justify-content: center;
        }
        .viewer__btn:hover { border-color: #1e5a9e; background: #ffffff; }
        .viewer__btn--close {
            background: linear-gradient(180deg, #fef2f2 0%, #fee2e2 100%);
            border-color: #fca5a5;
        }
        .viewer__btn--page {
            min-width: 4.4rem;
            padding: 0.28rem 0.45rem;
        }
        .viewer__btn:disabled {
            opacity: 0.45;
            cursor: default;
        }
        .viewer__pager {
            display: inline-flex;
            align-items: center;
            gap: 0.25rem;
            margin-right: 0.35rem;
        }
        .viewer__page-edit {
            display: inline-flex;
            align-items: center;
            gap: 0.25rem;
            font-size: 0.75rem;
            font-weight: 700;
            color: #0f2847;
        }
        .viewer__page-edit input {
            width: 2.8rem;
            height: 1.7rem;
            padding: 0 0.25rem;
            border: 1px solid #94a3b8;
            border-radius: 4px;
            text-align: center;
            font: inherit;
            font-weight: 700;
        }
        @media screen {
            body.cr-pager-on .cr-page-hide { display: none !important; }
        }
        .viewer__canvas {
            overflow: auto;
            padding: 0.85rem;
            background: #dbe4f0;
            flex: 1;
        }
        .viewer__paper {
            width: min(100%, 297mm);
            margin: 0 auto;
            background: #fff;
            box-shadow: 0 8px 24px rgba(15, 23, 42, 0.18);
        }
        @media print {
            body { background: #fff; }
            .viewer__toolbar,
            .viewer__pager { display: none !important; }
            .viewer__canvas { padding: 0; background: #fff; }
            .viewer__paper { width: 100%; box-shadow: none; }
            body.cr-pager-on tr.cr-page-hide { display: table-row !important; }
            body.cr-pager-on table.cr-page-hide { display: table !important; }
            body.cr-pager-on .cr-receber-doc__footer.cr-page-hide { display: flex !important; }
        }
    </style>
</head>
<body>
    <div class="viewer">
        <div class="viewer__toolbar">
            <span class="viewer__title">Relatório de Contas a Receber</span>
            <div class="viewer__pager" data-erp-no-print="1">
                <button type="button" class="viewer__btn viewer__btn--page" id="cr-page-first" title="Primeira página">Primeira</button>
                <button type="button" class="viewer__btn viewer__btn--page" id="cr-page-prev" title="Página anterior">Anterior</button>
                <label class="viewer__page-edit">
                    <input id="cr-page-input" type="text" inputmode="numeric" value="1" aria-label="Página atual">
                    <span>/ <strong id="cr-page-total">1</strong></span>
                </label>
                <button type="button" class="viewer__btn viewer__btn--page" id="cr-page-next" title="Próxima página">Próxima</button>
                <button type="button" class="viewer__btn viewer__btn--page" id="cr-page-last" title="Última página">Última</button>
            </div>
            <a class="viewer__btn" href="{{ $filtersUrl }}">Filtros</a>
            <button type="button" class="viewer__btn" onclick="window.print()">Imprimir</button>
            <button type="button" class="viewer__btn" onclick="savePdf()">Salvar PDF</button>
            <button type="button" class="viewer__btn" onclick="saveCsv()">Exportar CSV</button>
            <button type="button" class="viewer__btn viewer__btn--close" onclick="closePreview()">Fechar</button>
        </div>

        <div class="viewer__canvas">
            <div class="viewer__paper">
                @include('reports.partials.contas-receber-document-body')
            </div>
        </div>
    </div>

    <script>
        const closeUrl = @json($closeUrl);
        const pdfDownloadUrl = @json($buildUrl(['pdf' => 1]));
        const csvDownloadUrl = @json($buildUrl(['csv' => 1]));

        function savePdf() { window.open(pdfDownloadUrl, '_blank'); }
        function saveCsv() { window.open(csvDownloadUrl, '_blank'); }
        function closePreview() {
            if (window.parent !== window) {
                window.parent.postMessage({ type: 'erp-report-close' }, '*');
                return;
            }
            window.location.href = closeUrl;
        }

        (function () {
            var paper = document.querySelector('.viewer__paper');
            var canvas = document.querySelector('.viewer__canvas');
            var input = document.getElementById('cr-page-input');
            var totalEl = document.getElementById('cr-page-total');
            var btnFirst = document.getElementById('cr-page-first');
            var btnPrev = document.getElementById('cr-page-prev');
            var btnNext = document.getElementById('cr-page-next');
            var btnLast = document.getElementById('cr-page-last');
            var current = 1;
            var total = 1;
            var pageOf = [];
            var blocks = [];

            function clamp(page) {
                page = parseInt(page, 10);
                if (!page || page < 1) return 1;
                if (page > total) return total;
                return page;
            }

            function setHidden(el, hide) {
                if (!el) return;
                if (hide) el.classList.add('cr-page-hide');
                else el.classList.remove('cr-page-hide');
            }

            function showPage(page) {
                current = clamp(page);
                for (var i = 0; i < blocks.length; i++) {
                    setHidden(blocks[i], pageOf[i] !== current);
                }
                if (input) input.value = String(current);
                if (totalEl) totalEl.textContent = String(total);
                if (btnFirst) btnFirst.disabled = current <= 1;
                if (btnPrev) btnPrev.disabled = current <= 1;
                if (btnNext) btnNext.disabled = current >= total;
                if (btnLast) btnLast.disabled = current >= total;
                if (canvas) canvas.scrollTop = 0;
            }

            function buildPages() {
                var doc = document.querySelector('.cr-receber-doc');
                if (!paper || !doc) return;

                document.body.classList.remove('cr-pager-on');
                blocks = [];
                pageOf = [];

                var header = doc.querySelector('.cr-receber-doc__header');
                var rule = doc.querySelector('.cr-receber-doc__rule');
                var title = doc.querySelector('.cr-receber-doc__title');
                var filters = doc.querySelector('.cr-receber-doc__filters');
                var thead = doc.querySelector('.cr-receber-doc__table thead');
                var rows = doc.querySelectorAll('.cr-receber-doc__table tbody tr');
                var resumo = doc.querySelector('.cr-receber-doc__resumo');
                var footer = doc.querySelector('.cr-receber-doc__footer');

                var pageHeight = Math.max(320, Math.round(paper.clientWidth * (210 / 297)));
                var headerH = (header ? header.offsetHeight : 0)
                    + (rule ? rule.offsetHeight : 0)
                    + (title ? title.offsetHeight : 0)
                    + (filters ? filters.offsetHeight : 0)
                    + (thead ? thead.offsetHeight : 0)
                    + 16;
                var usable = Math.max(80, pageHeight - headerH);
                var page = 1;
                var used = 0;

                for (var r = 0; r < rows.length; r++) {
                    var rowH = rows[r].offsetHeight || 14;
                    if (used > 0 && used + rowH > usable) {
                        page += 1;
                        used = 0;
                    }
                    blocks.push(rows[r]);
                    pageOf.push(page);
                    used += rowH;
                }

                var tailH = (resumo ? resumo.offsetHeight : 0) + (footer ? footer.offsetHeight : 0) + 8;
                if (used > 0 && used + tailH > usable) {
                    page += 1;
                }
                if (resumo) {
                    blocks.push(resumo);
                    pageOf.push(page);
                }
                if (footer) {
                    blocks.push(footer);
                    pageOf.push(page);
                }

                total = Math.max(1, page);
                document.body.classList.add('cr-pager-on');
                showPage(current);
            }

            function jumpFromInput() {
                showPage(input ? input.value : 1);
            }

            if (btnFirst) btnFirst.addEventListener('click', function () { showPage(1); });
            if (btnPrev) btnPrev.addEventListener('click', function () { showPage(current - 1); });
            if (btnNext) btnNext.addEventListener('click', function () { showPage(current + 1); });
            if (btnLast) btnLast.addEventListener('click', function () { showPage(total); });
            if (input) {
                input.addEventListener('keydown', function (event) {
                    if (event.key === 'Enter') {
                        event.preventDefault();
                        jumpFromInput();
                    }
                });
                input.addEventListener('change', jumpFromInput);
            }

            window.addEventListener('beforeprint', function () {
                document.body.classList.remove('cr-pager-on');
            });
            window.addEventListener('afterprint', function () {
                document.body.classList.add('cr-pager-on');
                showPage(current);
            });

            var resizeTimer = null;
            window.addEventListener('resize', function () {
                clearTimeout(resizeTimer);
                resizeTimer = setTimeout(buildPages, 150);
            });

            if (document.readyState === 'loading') {
                document.addEventListener('DOMContentLoaded', buildPages);
            } else {
                buildPages();
            }
        })();

        @if ($autoPrint)
        window.addEventListener('load', function () { window.print(); });
        @endif
    </script>
</body>
</html>
