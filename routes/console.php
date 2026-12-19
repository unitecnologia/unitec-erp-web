<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Support\Erp\Atualizacao\AmbienteEstado;
use App\Support\Erp\Atualizacao\EstacaoSync;
use App\Support\Erp\Node\NodeRole;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Agenda global (backup, PIX, contador, TikTok, alertas): so o SERVIDOR roda. Estacao nunca executa estas tarefas.
$tarefaGlobal = static fn (): bool => NodeRole::servidor();

// Servidor publica no banco a versao/hotfix aplicados; estacao acompanha (uma consulta leve por minuto).
Schedule::call(static fn () => AmbienteEstado::sincronizarServidor())
    ->name('erp-ambiente-servidor')
    ->everyMinute()
    ->when(static fn (): bool => NodeRole::servidor());

Schedule::call(static fn () => EstacaoSync::tick())
    ->name('erp-estacao-sync')
    ->everyMinute()
    ->when(static fn (): bool => NodeRole::estacao());

Schedule::command('erp:backup --scheduled')
    ->when($tarefaGlobal)
    ->everyMinute()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/erp-backup-schedule.log'));

Schedule::command('erp:backup-portal-upload')
    ->when($tarefaGlobal)
    ->everyMinute()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/erp-backup-portal-upload.log'));

Schedule::command('gestor:push-alertas')
    ->when($tarefaGlobal)
    ->dailyAt('08:05')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/gestor-push-schedule.log'));

Schedule::command('pix:consultar-pendentes')
    ->when($tarefaGlobal)
    ->everyMinute()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/pix-consultar-pendentes.log'));

// Portal do Contador: reenvia sozinho falhas/pendentes (contingência sem internet, DNS, etc.).
Schedule::command('contador-cloud:retry --limit=100')
    ->when($tarefaGlobal)
    ->everyMinute()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/contador-cloud-retry.log'));

// NFC-e substituída por contingência no fechamento do PDV: transmite a substituta e cancela/inutiliza
// a original fora do caixa. Sem pendência vencida, só uma consulta local leve.
Schedule::call(static fn () => (new \App\Support\Fiscal\NfceSubstituicaoService())->processarPendentes())
    ->name('nfce-substituicoes')
    ->everyMinute()
    ->when(static fn (): bool => $tarefaGlobal() && \App\Support\Fiscal\NfceSubstituicaoService::temPendente());

// Exclusão mútua pelo flock do próprio comando (liberado pelo SO se o processo morrer);
// o mutex de cache do withoutOverlapping/runInBackground podia ficar preso por 24h no Windows.
Schedule::command('unitec:hotfix --agendado')
    ->everyFiveMinutes()
    ->appendOutputTo(storage_path('logs/erp-hotfix-run.log'));

// TikTok Shop: a cada minuto, só preço/estoque que mudou (sem alteração = nenhuma requisição à TikTok).
// Exclusão mútua pelo lock da própria sincronização.
// Sem loja TikTok ativa e conectada, o processo do comando nem é iniciado (uma consulta local leve).
Schedule::command('tiktok:sync-produtos')
    ->everyMinute()
    ->when(static fn (): bool => $tarefaGlobal() && \App\Console\Commands\TiktokSyncProdutosCommand::lojasConectadasIds(null, 1) !== [])
    ->appendOutputTo(storage_path('logs/tiktok-sync-produtos.log'));
