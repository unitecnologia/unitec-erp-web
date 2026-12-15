<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;
use App\Support\Erp\Atualizacao\AmbienteEstado;
use App\Support\Erp\Atualizacao\AtualizacaoRetomada;
use App\Support\Erp\Atualizacao\EstacaoSync;
use App\Support\Erp\Node\NodeRole;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Agenda global (backup, PIX, contador, TikTok, alertas): so o SERVIDOR roda, e somente com o
// ambiente liberado (sem drenagem/atualizacao/falha em curso). Estacao nunca executa estas tarefas.
$tarefaGlobal = static fn (): bool => NodeRole::servidor() && AmbienteEstado::tarefasLiberadas();

// Servidor publica no banco a versao/hotfix aplicados; estacao acompanha (uma consulta leve por minuto).
Schedule::call(static function (): void {
    AmbienteEstado::sincronizarServidor();
    AtualizacaoRetomada::tentar(); // queda de energia/falha parcial: retoma sem drenar nem reconsultar o portal
})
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

// Continua durante a drenagem: e o que permite um PIX pendente concluir (a atualizacao espera por ele).
Schedule::command('pix:consultar-pendentes')
    ->when(static fn (): bool => NodeRole::servidor() && AmbienteEstado::tarefasDeConclusaoLiberadas())
    ->everyMinute()
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/pix-consultar-pendentes.log'));

// Portal do Contador: reenvia sozinho falhas/pendentes (contingência sem internet, DNS, etc.).
Schedule::command('contador-cloud:retry --limit=100')
    ->when($tarefaGlobal)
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
    ->when(static fn (): bool => $tarefaGlobal() && \App\Console\Commands\TiktokSyncProdutosCommand::lojasConectadasIds(null, 1) !== [])
    ->appendOutputTo(storage_path('logs/tiktok-sync-produtos.log'));
