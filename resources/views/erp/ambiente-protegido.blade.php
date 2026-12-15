<!DOCTYPE html>
<html lang="pt-BR">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta http-equiv="refresh" content="15">
    <title>{{ $titulo }}</title>
    <style>
        html,body{height:100%;margin:0}
        body{display:flex;align-items:center;justify-content:center;background:#f1f5f9;color:#0f172a;font-family:system-ui,-apple-system,"Segoe UI",Roboto,sans-serif}
        main{max-width:30rem;margin:1rem;padding:2rem;background:#fff;border:1px solid #e2e8f0;border-radius:.75rem;text-align:center}
        h1{font-size:1.25rem;margin:0 0 .75rem}
        p{margin:.5rem 0;line-height:1.5;color:#334155}
        small{display:block;margin-top:1rem;color:#64748b}
        a{color:#1d4ed8}
        .dot{display:inline-block;width:.6rem;height:.6rem;border-radius:50%;background:#f59e0b;margin-right:.4rem}
        .falha .dot{background:#dc2626}
    </style>
</head>
<body>
<main class="{{ $codigo === 'falha' ? 'falha' : '' }}">
    <h1><span class="dot"></span>{{ $titulo }}</h1>
    <p>{{ $mensagem }}</p>
    @if ($codigo === 'falha')
        <p><a href="{{ url('/admin/login') }}">Recuperação (administrador do servidor)</a></p>
    @endif
    <small>Versão desta instalação: {{ $versaoLocal }} &middot; a página tenta de novo a cada 15 s.</small>
</main>
</body>
</html>
