<style>
    @page {
        margin: 10mm 5mm 8mm 5mm;
        size: A4 portrait;
    }

    .danfe-rtc {
        width: 100%;
        border-collapse: collapse;
        table-layout: fixed;
        font-family: Arial, Helvetica, sans-serif;
        font-size: 6.5pt;
        color: #000;
        page-break-inside: avoid;
    }

    .danfe-rtc td,
    .danfe-rtc th {
        border: 1px solid #000;
        vertical-align: top;
        padding: 1px 2px;
    }

    .danfe-rtc__cabecalho {
        margin-top: -1px;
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
        border: 1px solid #000;
        padding: 0 4px;
        font-size: 6.5pt;
        font-weight: 700;
        margin-top: 2px;
    }

    .danfe-rtc__barcode {
        display: block;
        width: 100%;
        max-height: 36px;
        margin: 1px auto;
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
        width: 100%;
        border-collapse: collapse;
        table-layout: fixed;
        font-family: Arial, Helvetica, sans-serif;
        font-size: 5.5pt;
        color: #000;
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
        border: 1px solid #000;
        padding: 1px;
        font-size: 5pt;
        font-weight: 700;
        text-align: center;
        vertical-align: middle;
        background: #f3f3f3;
    }

    .danfe-rtc__doc td {
        border: 1px solid #000;
        padding: 1px 2px;
        vertical-align: top;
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
        page-break-inside: auto;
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
        display: none;
    }

    @media print {
        .danfe-rtc__folha-html {
            display: block;
            font-size: 6pt;
            font-weight: 700;
            text-align: center;
        }

        .danfe-rtc__folha-html::after {
            content: "Folha " counter(page) "/" counter(pages);
        }
    }

    .danfe-pdf .danfe-rtc__folha-html {
        display: none;
    }
</style>
