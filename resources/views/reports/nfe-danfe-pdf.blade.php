<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <title>DANFE — NF-e {{ $numeroNota }}</title>
    @include('reports.partials.nfe-danfe-rtc-styles')
    <style>
        @page {
            margin: 10mm 5mm 8mm 5mm;
            size: A4 portrait;
        }
    </style>
</head>
<body class="danfe-pdf" style="margin:0;padding:0;">
    @include('reports.partials.nfe-danfe-rtc-body')
</body>
</html>
