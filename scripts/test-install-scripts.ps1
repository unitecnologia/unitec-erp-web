#Requires -Version 5.1
<#
.SYNOPSIS
    Valida sintaxe e integridade dos scripts do instalador Windows.
#>

$ErrorActionPreference = 'Stop'

$ProjectRoot = Split-Path -Parent $PSScriptRoot
$ScriptsDir = Join-Path $ProjectRoot 'scripts'
$StagingDir = Join-Path $ProjectRoot 'dist\staging\unitec-erp-web'

$failures = @()

function Add-Failure {
    param([string]$Message)
    $script:failures += $Message
    Write-Host "[FALHA] $Message" -ForegroundColor Red
}

function Add-Pass {
    param([string]$Message)
    Write-Host "[OK] $Message" -ForegroundColor Green
}

Write-Host ''
Write-Host '=== Teste scripts instalador Unitec ERP ===' -ForegroundColor Cyan
Write-Host ''

$scriptFiles = @(
    'unitec-install-lib.ps1',
    'instalar-tudo.ps1',
    'setup-prerequisites.ps1',
    'install-windows.ps1',
    'build-setup.ps1',
    'open-unitec-app.ps1',
    'verificar-pc.ps1'
)

foreach ($name in $scriptFiles) {
    $path = Join-Path $ScriptsDir $name
    if (-not (Test-Path $path)) {
        Add-Failure "Arquivo ausente: $name"
        continue
    }

    $errors = $null
    $tokens = $null
    $ast = [System.Management.Automation.Language.Parser]::ParseFile($path, [ref]$tokens, [ref]$errors)
    if ($errors -and $errors.Count -gt 0) {
        Add-Failure "$name parse: $($errors[0].Message)"
        continue
    }

    Add-Pass "Parse OK: $name"
}

$instalarPath = Join-Path $ScriptsDir 'instalar-tudo.ps1'
$instalarText = Get-Content $instalarPath -Raw
if ($instalarText -match '`\s*\r?\n\s*\r?\n') {
    Add-Failure 'instalar-tudo.ps1 contem linha em branco apos continuacao com backtick'
} else {
    Add-Pass 'instalar-tudo.ps1 sem backtick quebrado por linha em branco'
}

if ($instalarText -notmatch 'Assert-UnitecSystemRequirements') {
    Add-Failure 'instalar-tudo.ps1 nao executa Assert-UnitecSystemRequirements'
} else {
    Add-Pass 'instalar-tudo.ps1 executa checklist de requisitos'
}

if ($instalarText -notmatch '-LaragonInstaller\s+\$laragonInstaller') {
    Add-Failure 'instalar-tudo.ps1 nao passa -LaragonInstaller para setup-prerequisites.ps1'
} else {
    Add-Pass 'instalar-tudo.ps1 repassa -LaragonInstaller'
}

. (Join-Path $ScriptsDir 'unitec-install-lib.ps1')

$normalized = Resolve-UnitecAppPath -Path 'C:\UNITECNOLOGIA_WEB"'
if ($normalized -ne 'C:\UNITECNOLOGIA_WEB') {
    Add-Failure "Resolve-UnitecAppPath nao removeu aspas invalidas: $normalized"
} else {
    Add-Pass 'Resolve-UnitecAppPath corrige caminho com aspas do .bat'
}

try {
    Start-UnitecHiddenProcess -FilePath $env:ComSpec -ArgumentList @('/c', 'exit', '0')
    Add-Pass 'Start-UnitecHiddenProcess aceita argumentos'
    Start-UnitecHiddenProcess -FilePath $env:ComSpec
    Add-Pass 'Start-UnitecHiddenProcess aceita execucao sem argumentos'
} catch {
    Add-Failure "Start-UnitecHiddenProcess: $($_.Exception.Message)"
}

$fakeRoot = Join-Path $env:TEMP ("unitec-staging-test-{0}" -f [guid]::NewGuid().ToString('N'))
try {
    New-Item -ItemType Directory -Path $fakeRoot -Force | Out-Null
    New-Item -ItemType Directory -Path (Join-Path $fakeRoot 'vendor') -Force | Out-Null
    New-Item -ItemType Directory -Path (Join-Path $fakeRoot 'public\build') -Force | Out-Null
    New-Item -ItemType Directory -Path (Join-Path $fakeRoot 'installer\assets') -Force | Out-Null
    New-Item -ItemType File -Path (Join-Path $fakeRoot 'artisan') -Force | Out-Null
    New-Item -ItemType File -Path (Join-Path $fakeRoot 'vendor\autoload.php') -Force | Out-Null
    foreach ($rel in @(
        'scripts\instalar-tudo.ps1',
        'scripts\setup-prerequisites.ps1',
        'scripts\unitec-install-lib.ps1',
        'scripts\verificar-pc.ps1'
    )) {
        $target = Join-Path $fakeRoot $rel
        Ensure-Directory (Split-Path $target)
        Copy-Item (Join-Path $ScriptsDir (Split-Path $rel -Leaf)) $target -Force
    }
    'x' | Set-Content (Join-Path $fakeRoot 'public\build\manifest.json') -Encoding ASCII

    try {
        $null = Test-OfflineBundleReady -ProjectRoot $fakeRoot
        Add-Pass 'Test-OfflineBundleReady sem erro de parametro and'
    } catch {
        Add-Failure "Test-OfflineBundleReady: $($_.Exception.Message)"
    }

    $quotedPassword = Format-EnvValue 'rua@2050bc'
    if ($quotedPassword -notmatch '^".+"$') {
        Add-Failure "Format-EnvValue deveria citar senha com @: $quotedPassword"
    } else {
        Add-Pass 'Format-EnvValue cita senha com @ no .env'
    }

    $iniFile = Join-Path $env:TEMP ("unitec-mysql-ini-{0}.ini" -f [guid]::NewGuid().ToString('N'))
    try {
        @(
            '[mysqld]',
            'datadir='
        ) | Set-Content -Path $iniFile -Encoding ASCII

        $dataDir = Get-MysqlDataDirectoryFromIni -IniPath $iniFile -MysqlHome 'C:\laragon\bin\mysql\mysql-test'
        if ($dataDir -ne 'C:\laragon\bin\mysql\mysql-test\data') {
            Add-Failure "Get-MysqlDataDirectoryFromIni deveria usar fallback data: $dataDir"
        } else {
            Add-Pass 'Get-MysqlDataDirectoryFromIni ignora datadir vazio no my.ini'
        }

        try {
            Test-MysqlDataInitialized -DataDir ''
            Add-Pass 'Test-MysqlDataInitialized aceita caminho vazio sem erro de Path'
        } catch {
            Add-Failure "Test-MysqlDataInitialized com caminho vazio: $($_.Exception.Message)"
        }
    } finally {
        Remove-Item $iniFile -Force -ErrorAction SilentlyContinue
    }

    'x' | Set-Content (Join-Path $fakeRoot 'installer\assets\laragon-wamp.exe') -Encoding ASCII
    'x' | Set-Content (Join-Path $fakeRoot 'installer\assets\php-8.4-win.zip') -Encoding ASCII
    'x' | Set-Content (Join-Path $fakeRoot 'installer\assets\vc_redist.x64.exe') -Encoding ASCII
    New-Item -ItemType Directory -Path (Join-Path $fakeRoot 'installer\assets\mariadb-runtime') -Force | Out-Null
    foreach ($dllName in @('icudt72.dll', 'icuuc72.dll', 'icuin72.dll', 'icuuc.dll', 'icuin.dll', 'LICENSE')) {
        'x' | Set-Content (Join-Path $fakeRoot "installer\assets\mariadb-runtime\$dllName") -Encoding ASCII
    }

    for ($i = 0; $i -lt 1001; $i++) {
        'x' | Set-Content (Join-Path $fakeRoot "pad-$i.txt") -Encoding ASCII
    }

    if (Test-UnitecStagingReady -Root $fakeRoot) {
        Add-Pass 'Test-UnitecStagingReady aceita staging completo simulado'
    } else {
        Add-Failure 'Test-UnitecStagingReady rejeitou staging simulado valido'
    }

    $badRoot = Join-Path $env:TEMP ("unitec-staging-bad-{0}" -f [guid]::NewGuid().ToString('N'))
    New-Item -ItemType Directory -Path (Join-Path $badRoot 'installer\assets') -Force | Out-Null
    'x' | Set-Content (Join-Path $badRoot 'installer\assets\laragon-wamp.exe') -Encoding ASCII
    try {
        Assert-UnitecStagingReady -Root $badRoot
        Add-Failure 'Assert-UnitecStagingReady deveria falhar com staging incompleto'
    } catch {
        Add-Pass 'Assert-UnitecStagingReady bloqueia staging incompleto'
    } finally {
        Remove-Item $badRoot -Recurse -Force -ErrorAction SilentlyContinue
    }
} finally {
    Remove-Item $fakeRoot -Recurse -Force -ErrorAction SilentlyContinue
}

if (Test-Path $StagingDir) {
    if (Test-UnitecStagingReady -Root $StagingDir) {
        $count = (Get-ChildItem $StagingDir -Recurse -File).Count
        Add-Pass "Staging atual valido ($count arquivos): $StagingDir"
    } else {
        Add-Failure "Staging atual incompleto: $StagingDir (rode build-setup.ps1 -SkipCompile)"
    }
} else {
    Write-Host '[INFO] Staging ainda nao existe (normal antes do build-setup)' -ForegroundColor Yellow
}

# Deteccao de instalacao existente: ibdata1 sozinho NAO pode marcar Recovery.
$existingProbe = Join-Path $env:TEMP ("unitec-existing-probe-{0}" -f [guid]::NewGuid().ToString('N'))
try {
    New-Item -ItemType Directory -Path (Join-Path $existingProbe 'tools\mysql\data') -Force | Out-Null
    'x' | Set-Content (Join-Path $existingProbe 'tools\mysql\data\ibdata1') -Encoding ASCII

    if (Test-UnitecExistingInstall -AppPath $existingProbe) {
        Add-Failure 'Test-UnitecExistingInstall nao deveria tratar so ibdata1 como instalacao existente'
    } else {
        Add-Pass 'Test-UnitecExistingInstall ignora ibdata1 isolado (instalacao nova)'
    }

    'APP_KEY=base64:test' | Set-Content (Join-Path $existingProbe '.env') -Encoding ASCII
    if (-not (Test-UnitecExistingInstall -AppPath $existingProbe)) {
        Add-Failure 'Test-UnitecExistingInstall deveria detectar .env como instalacao existente'
    } else {
        Add-Pass 'Test-UnitecExistingInstall detecta .env'
    }

    Remove-Item (Join-Path $existingProbe '.env') -Force
    New-Item -ItemType Directory -Path (Join-Path $existingProbe 'tools\mysql\data\unitec_erp') -Force | Out-Null
    1..6 | ForEach-Object {
        'x' | Set-Content (Join-Path $existingProbe ("tools\mysql\data\unitec_erp\table{0}.ibd" -f $_)) -Encoding ASCII
    }
    if (-not (Test-UnitecExistingInstall -AppPath $existingProbe)) {
        Add-Failure 'Test-UnitecExistingInstall deveria detectar schema unitec_erp no datadir'
    } else {
        Add-Pass 'Test-UnitecExistingInstall detecta dados unitec_erp'
    }
} catch {
    Add-Failure ("Test-UnitecExistingInstall probe: {0}" -f $_.Exception.Message)
} finally {
    Remove-Item $existingProbe -Recurse -Force -ErrorAction SilentlyContinue
}

$installWindowsText = Get-Content (Join-Path $ScriptsDir 'install-windows.ps1') -Raw
if ($installWindowsText -notmatch 'Retomada de instalacao incompleta') {
    Add-Failure 'install-windows.ps1 sem logica de retomada com base padrao'
} else {
    Add-Pass 'install-windows.ps1 restaura base padrao em retomada sem usuarios'
}

$libText = Get-Content (Join-Path $ScriptsDir 'unitec-install-lib.ps1') -Raw
if ($libText -notmatch 'Assert-UnitecMysqldVersion') {
    Add-Failure 'unitec-install-lib.ps1 nao valida mysqld.exe --no-defaults --version antes de iniciar o banco'
} else {
    Add-Pass 'unitec-install-lib.ps1 valida mysqld.exe --version antes de inicializar o banco'
}
if ($libText -notmatch 'Copy-UnitecMariaDbRuntimeDlls') {
    Add-Failure 'unitec-install-lib.ps1 nao copia as DLLs ICU do MariaDB'
} else {
    Add-Pass 'unitec-install-lib.ps1 copia o runtime ICU redistribuivel para o MariaDB'
}
if ($libText -match 'System32' -and $libText -match 'Copy-Item -LiteralPath \(Join-Path \$system32') {
    Add-Failure 'unitec-install-lib.ps1 ainda copia ICU do Windows (System32)'
} else {
    Add-Pass 'unitec-install-lib.ps1 nao copia ICU do Windows (System32)'
}
if ($libText -notmatch 'icu4c-72_1-Win64-MSVC2019\.zip' -or $libText -notmatch 'icudt72\.dll') {
    Add-Failure 'unitec-install-lib.ps1 nao empacota ICU 72.1 oficial redistribuivel'
} else {
    Add-Pass 'unitec-install-lib.ps1 empacota ICU 72.1 oficial redistribuivel'
}
if ($libText -notmatch 'Test-UnitecMysqlDataMustKeep') {
    Add-Failure 'unitec-install-lib.ps1 nao preserva banco existente na reinstalacao do MariaDB'
} else {
    Add-Pass 'unitec-install-lib.ps1 preserva banco existente se o MariaDB estiver incompleto'
}

$issText = Get-Content (Join-Path $ProjectRoot 'installer\unitec-erp.iss') -Raw
if ($issText -match 'tools\\mysql\\data\\ibdata1') {
    Add-Failure 'unitec-erp.iss ainda usa ibdata1 como sinal de instalacao existente'
} else {
    Add-Pass 'unitec-erp.iss nao usa ibdata1 isolado para Recovery'
}

Write-Host ''
if ($failures.Count -eq 0) {
    Write-Host 'Todos os testes passaram.' -ForegroundColor Green
    exit 0
}

Write-Host "$($failures.Count) teste(s) falharam." -ForegroundColor Red
exit 1
