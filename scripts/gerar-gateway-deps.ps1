#Requires -Version 5.1
<#
.SYNOPSIS
    Gera o pacote de dependencias do gateway WhatsApp (Baileys) para o UPDATE oficial.

.DESCRIPTION
    Instalador e UPDATE usam o MESMO artefato. O ZIP nunca leva node_modules solto.

      <GatewayDir>\gateway-deps.zip    node_modules/ de producao (npm ci do package-lock.json)
      <GatewayDir>\gateway-deps.json   manifesto: versao do Baileys, Node minimo, SHA256 do ZIP e do lock

    Chamado por criar-pacote-update.ps1 e build-setup.ps1 (sobre o staging). Nao altera o repositorio.

.EXAMPLE
    .\scripts\gerar-gateway-deps.ps1 -GatewayDir C:\Projetos\unitec-erp-web\dist\pacote-update\unitec-erp-web\services\erp-whatsapp-gateway
#>
param(
    [Parameter(Mandatory = $true)][string]$GatewayDir
)

$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.IO.Compression
Add-Type -AssemblyName System.IO.Compression.FileSystem

function Test-UnitecGatewayBaileysPronto {
    param([Parameter(Mandatory = $true)][string]$NodeModules)

    $root = Join-Path $NodeModules '@whiskeysockets\baileys'
    $pkgPath = Join-Path $root 'package.json'
    if (-not (Test-Path -LiteralPath $pkgPath)) { return $false }

    $pkg = Get-Content -LiteralPath $pkgPath -Raw | ConvertFrom-Json
    $candidates = @()
    if ($pkg.main) { $candidates += (Join-Path $root ([string]$pkg.main)) }
    $candidates += @(
        (Join-Path $root 'lib\index.js'),
        (Join-Path $root 'lib\index.mjs'),
        (Join-Path $root 'WAProto\index.js')
    )

    foreach ($path in $candidates) {
        if ($path -and (Test-Path -LiteralPath $path)) { return $true }
    }

    return $false
}

if (-not (Test-Path -LiteralPath (Join-Path $GatewayDir 'package.json'))) { throw "package.json ausente em $GatewayDir" }
if (-not (Test-Path -LiteralPath (Join-Path $GatewayDir 'package-lock.json'))) { throw "package-lock.json ausente em $GatewayDir (necessario para build reproduzivel)" }

$npm = Get-Command npm -ErrorAction SilentlyContinue
if (-not $npm) { throw 'npm nao encontrado no PATH (necessario so na maquina que gera o pacote).' }

$pkg = Get-Content -LiteralPath (Join-Path $GatewayDir 'package.json') -Raw | ConvertFrom-Json
$baileysWanted = [string]$pkg.dependencies.'@whiskeysockets/baileys'
if ($baileysWanted -notmatch '^\d+\.\d+\.\d+$') { throw "Baileys deve estar fixado em versao exata no package.json (encontrado: $baileysWanted)." }

$tmp = Join-Path ([System.IO.Path]::GetTempPath()) ('gateway-deps-' + [guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $tmp -Force | Out-Null

try {
    Copy-Item -LiteralPath (Join-Path $GatewayDir 'package.json') -Destination $tmp
    Copy-Item -LiteralPath (Join-Path $GatewayDir 'package-lock.json') -Destination $tmp

    Write-Host ">> npm ci --omit=dev (Baileys $baileysWanted, ignore-scripts)" -ForegroundColor White
    Push-Location $tmp
    try {
        & npm ci --omit=dev --ignore-scripts --no-audit --no-fund --loglevel=error
        if ($LASTEXITCODE -ne 0) { throw 'npm ci do gateway falhou.' }
    } finally { Pop-Location }

    $nm = Join-Path $tmp 'node_modules'
    $baileysPkgPath = Join-Path $nm '@whiskeysockets\baileys\package.json'
    if (-not (Test-Path -LiteralPath $baileysPkgPath)) { throw 'Baileys nao foi instalado.' }
    $baileys = Get-Content -LiteralPath $baileysPkgPath -Raw | ConvertFrom-Json
    if ([string]$baileys.version -ne $baileysWanted) { throw "Baileys instalado ($($baileys.version)) difere do package.json ($baileysWanted)." }

    if (-not (Test-UnitecGatewayBaileysPronto -NodeModules $nm)) {
        Write-Host '>> ignore-scripts incompleto; repetindo npm ci com scripts de instalacao' -ForegroundColor Yellow
        Push-Location $tmp
        try {
            & npm ci --omit=dev --no-audit --no-fund --loglevel=error
            if ($LASTEXITCODE -ne 0) { throw 'npm ci do gateway (com scripts) falhou.' }
        } finally { Pop-Location }

        if (-not (Test-UnitecGatewayBaileysPronto -NodeModules $nm)) {
            throw 'Baileys instalado sem arquivos de runtime (lib/index). Pacote recusado.'
        }
    }

    $nodeMin = ([string]$baileys.engines.node) -replace '[^\d\.]', ''
    if ([string]::IsNullOrWhiteSpace($nodeMin)) { $nodeMin = '20.0.0' }

    $zipPath = Join-Path $GatewayDir 'gateway-deps.zip'
    $manifestPath = Join-Path $GatewayDir 'gateway-deps.json'
    Remove-Item -LiteralPath $zipPath, $manifestPath -Force -ErrorAction SilentlyContinue

    # Entradas com "/" (Compress-Archive do PS 5.1 grava "\" e quebra a extracao em outros leitores).
    $root = (Resolve-Path -LiteralPath $nm).Path.TrimEnd('\')
    $fs = [System.IO.File]::Open($zipPath, [System.IO.FileMode]::CreateNew)
    $zip = New-Object System.IO.Compression.ZipArchive($fs, [System.IO.Compression.ZipArchiveMode]::Create)
    $count = 0
    try {
        foreach ($file in Get-ChildItem -LiteralPath $root -Recurse -File -Force) {
            $rel = $file.FullName.Substring($root.Length + 1).Replace('\', '/')
            $entry = $zip.CreateEntry('node_modules/' + $rel, [System.IO.Compression.CompressionLevel]::Optimal)
            $in = [System.IO.File]::OpenRead($file.FullName)
            $out = $entry.Open()
            try { $in.CopyTo($out) } finally { $out.Dispose(); $in.Dispose() }
            $count++
        }
    } finally { $zip.Dispose(); $fs.Dispose() }

    $zipSha = (Get-FileHash -LiteralPath $zipPath -Algorithm SHA256).Hash.ToLowerInvariant()
    $lockSha = (Get-FileHash -LiteralPath (Join-Path $GatewayDir 'package-lock.json') -Algorithm SHA256).Hash.ToLowerInvariant()
    $size = [long](Get-Item -LiteralPath $zipPath).Length

    $manifest = [ordered]@{
        tipo        = 'unitec-gateway-deps'
        baileys     = $baileysWanted
        node_min    = $nodeMin
        arquivos    = $count
        zip         = 'gateway-deps.zip'
        zip_sha256  = $zipSha
        zip_size    = $size
        lock_sha256 = $lockSha
        gerado_em   = (Get-Date).ToString('yyyy-MM-ddTHH:mm:ssK')
    }
    [System.IO.File]::WriteAllText($manifestPath, ($manifest | ConvertTo-Json -Depth 4), (New-Object System.Text.UTF8Encoding($false)))

    Write-Host (">> gateway-deps.zip OK: Baileys {0}, {1} arquivos, {2} MB, sha256={3}" -f $baileysWanted, $count, [math]::Round($size / 1MB, 1), $zipSha) -ForegroundColor Green
} finally {
    Remove-Item -LiteralPath $tmp -Recurse -Force -ErrorAction SilentlyContinue
}
