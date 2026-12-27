<style>
    @page {
        margin: 0;
        size: A4 portrait;
    }

    .danfe-rtc__page {
        position: relative;
        width: 210mm;
        height: 297mm;
        padding: 10mm 5mm 8mm 5mm;
        box-sizing: border-box;
        overflow: hidden;
        background: #fff;
        page-break-after: always;
        break-after: page;
    }

    .danfe-rtc__page:last-child {
        page-break-after: auto;
        break-after: auto;
    }

    /* DomPDF não aplica border-box na folha; a margem A4 fica no @page. */
    body.danfe-pdf .danfe-rtc__page {
        position: relative;
        width: 100%;
        height: 278mm;
        padding: 0;
        overflow: visible;
    }

    body.danfe-pdf .danfe-rtc__doc {
        table-layout: auto;
    }

    .danfe-rtc,
    .danfe-rtc__doc,
    .danfe-rtc__cabecalho {
        width: 200mm;
        max-width: 100%;
        border-collapse: collapse;
        border-spacing: 0;
        table-layout: fixed;
        font-family: Arial, Helvetica, sans-serif;
        color: #000;
        box-sizing: border-box;
    }

    .danfe-rtc {
        font-size: 6.5pt;
        page-break-inside: avoid;
    }

    .danfe-rtc td,
    .danfe-rtc th,
    .danfe-rtc__doc th,
    .danfe-rtc__doc td {
        border: 0.2mm solid #000;
        vertical-align: top;
        padding: 1px 2px;
        box-sizing: border-box;
    }

    .danfe-rtc__cabecalho {
        margin: 0;
    }

    .danfe-rtc__bloco > td > .danfe-rtc,
    .danfe-rtc__doc-head .danfe-rtc__cabecalho {
        width: 200mm;
        max-width: none;
        margin-top: 0;
        margin-bottom: 0;
        margin-left: calc((100% - 200mm) / 2);
        margin-right: calc((100% - 200mm) / 2);
    }

    .danfe-rtc__page > .danfe-rtc + .danfe-rtc__doc {
        margin-top: -0.2mm;
    }

    .danfe-rtc__bloco + .danfe-rtc__bloco > td > .danfe-rtc > tbody > tr:first-child > td,
    .danfe-rtc__bloco + .danfe-rtc__bloco > td > .danfe-rtc > tr:first-child > td,
    .danfe-rtc__bloco + .danfe-rtc__cols > th,
    .danfe-rtc__cols + .danfe-rtc__cols > th,
    .danfe-rtc__fill + .danfe-rtc__compl > td,
    .danfe-rtc__doc > tbody > tr.danfe-rtc__bloco:first-child > td > .danfe-rtc > tbody > tr:first-child > td,
    .danfe-rtc__doc > tbody > tr.danfe-rtc__bloco:first-child > td > .danfe-rtc > tr:first-child > td,
    .danfe-rtc__doc > tbody > tr.danfe-rtc__cols:first-child > th {
        border-top-width: 0;
    }

    body.danfe-pdf .danfe-rtc,
    body.danfe-pdf .danfe-rtc__doc,
    body.danfe-pdf .danfe-rtc__cabecalho {
        width: 100%;
    }

    body.danfe-pdf .danfe-rtc__bloco > td > .danfe-rtc,
    body.danfe-pdf .danfe-rtc__doc-head .danfe-rtc__cabecalho {
        width: calc(100% + 0.24mm);
        max-width: none;
        margin-left: -0.12mm;
        margin-right: -0.12mm;
    }

    .danfe-rtc__label {
        display: block;
        font-size: 5pt;
        line-height: 1.05;
        margin-bottom: 1px;
    }

    .danfe-rtc__value {
        display: block;
        font-size: 6.5pt;
        font-weight: 700;
        line-height: 1.1;
        word-break: break-word;
    }

    .danfe-rtc__value--normal { font-weight: 400; }
    .danfe-rtc__value--center { text-align: center; }
    .danfe-rtc__value--right { text-align: right; }

    .danfe-rtc__title {
        font-family: "Times New Roman", Times, serif;
        font-size: 14pt;
        font-weight: 700;
        text-align: center;
        line-height: 1;
    }

    .danfe-rtc__subtitle {
        font-size: 6pt;
        text-align: center;
        line-height: 1.05;
    }

    .danfe-rtc__tipo {
        display: inline-block;
        border: 0.2mm solid #000;
        padding: 0 4px;
        font-size: 6.5pt;
        font-weight: 700;
        margin-top: 2px;
    }

    .danfe-rtc__barcode {
        display: block;
        width: 100%;
        height: auto;
        max-width: 100%;
        margin: 1px auto 2px;
        image-rendering: -webkit-optimize-contrast;
        image-rendering: crisp-edges;
    }

    .danfe-rtc__emitente {
        width: 100%;
        border-collapse: collapse;
        table-layout: auto;
        min-height: 22mm;
    }

    .danfe-rtc__cabecalho .danfe-rtc__emitente td {
        border: none;
        padding: 0;
        background: transparent;
        vertical-align: top;
    }

    .danfe-rtc__emitente-text {
        width: 62%;
        padding-right: 3px;
    }

    .danfe-rtc__emitente-logo {
        width: 38%;
        text-align: center;
        vertical-align: middle;
    }

    .danfe-rtc__emitente-logo img {
        display: inline-block;
        max-width: 100%;
        max-height: 20mm;
        width: auto;
        height: auto;
    }

    .danfe-rtc__chave {
        font-size: 6pt;
        font-weight: 700;
        text-align: center;
        line-height: 1.15;
    }

    .danfe-rtc__portal {
        font-size: 5pt;
        text-align: center;
        line-height: 1.1;
    }

    .danfe-rtc__canhoto {
        font-size: 5.5pt;
        line-height: 1.15;
    }

    .danfe-rtc__section {
        font-size: 5.5pt;
        font-weight: 700;
        text-transform: uppercase;
        background: #f3f3f3;
    }

    .danfe-rtc__doc {
        font-size: 5.5pt;
        page-break-inside: auto;
    }

    .danfe-rtc__doc > thead {
        display: table-header-group;
    }

    .danfe-rtc__doc > thead > tr > td,
    .danfe-rtc__doc > tbody > tr.danfe-rtc__bloco > td {
        border: none;
        padding: 0;
        vertical-align: top;
        background: transparent;
    }

    .danfe-rtc__doc > thead > tr.danfe-rtc__doc-head,
    .danfe-rtc__doc > tbody > tr.danfe-rtc__bloco,
    .danfe-rtc__doc > tbody > tr.danfe-rtc__cols,
    .danfe-rtc__doc > tbody > tr.danfe-rtc__item {
        page-break-inside: avoid;
    }

    .danfe-rtc__doc th {
        padding: 1px;
        font-size: 5pt;
        font-weight: 700;
        text-align: center;
        vertical-align: middle;
        background: #f3f3f3;
    }

    .danfe-rtc__desc {
        font-weight: 400;
        white-space: normal;
        word-wrap: break-word;
    }

    .danfe-rtc__sub {
        display: block;
        margin-top: 1px;
        font-size: 5pt;
        font-weight: 400;
        line-height: 1.15;
    }

    .danfe-rtc__stack {
        display: block;
        line-height: 1.15;
        white-space: normal;
        word-break: break-word;
        overflow-wrap: anywhere;
    }

    .danfe-rtc__compl {
        page-break-inside: avoid;
    }

    .danfe-rtc__fill td {
        padding: 0;
        border-top: none;
        background: #fff;
        line-height: 0;
        font-size: 0;
    }

    .danfe-rtc__right { text-align: right; }
    .danfe-rtc__center { text-align: center; }

    .danfe-rtc__info {
        min-height: 28px;
        font-size: 5.5pt;
        line-height: 1.2;
        white-space: pre-wrap;
        word-break: break-word;
        overflow-wrap: anywhere;
    }

    .danfe-rtc__folha-html {
        display: block;
        margin-top: 2px;
        font-size: 6pt;
        font-weight: 700;
        text-align: center;
        line-height: 1.1;
    }

    .danfe-rtc__rodape-externo {
        position: absolute;
        left: 5mm;
        right: 5mm;
        bottom: 4.8mm;
        margin: 0;
        padding: 0;
        border: 0;
        font-family: Arial, Helvetica, sans-serif;
        font-size: 6pt;
        font-weight: 400;
        color: #444;
        text-align: right;
        line-height: 1;
        white-space: nowrap;
    }

    body.danfe-pdf .danfe-rtc__rodape-externo {
        left: 0;
        right: 0;
        bottom: -3.2mm;
    }
</style>
