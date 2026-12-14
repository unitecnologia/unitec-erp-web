<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('erp:backup --scheduled')
    ->everyMinute()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/erp-backup-schedule.log'));

Schedule::command('erp:backup-portal-upload')
    ->everyMinute()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/erp-backup-portal-upload.log'));

Schedule::command('gestor:push-alertas')
    ->dailyAt('08:05')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/gestor-push-schedule.log'));

Schedule::command('pix:consultar-pendentes')
    ->everyMinute()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/pix-consultar-pendentes.log'));

// Portal do Contador: reenvia sozinho falhas/pendentes (contingência sem internet, DNS, etc.).
Schedule::command('contador-cloud:retry --limit=100')
    ->everyMinute()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/contador-cloud-retry.log'));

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
    ->when(static fn (): bool => \App\Console\Commands\TiktokSyncProdutosCommand::lojasConectadasIds(null, 1) !== [])
    ->appendOutputTo(storage_path('logs/tiktok-sync-produtos.log'));
