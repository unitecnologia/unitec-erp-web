<?php

/**
 * Verifica OsFiscalLock na base MySQL DEV (bkp) com transaction + rollback.
 * Uso: tools\php\php.exe scripts\verificar-os-fiscal-lock-dev.php
 */

declare(strict_types=1);

use App\Http\Controllers\Api\UnitecOs\OrdemServicoController;
use App\Models\Empresa;
use App\Models\Nfe;
use App\Models\Nfse;
use App\Models\OrdemServico;
use App\Models\OrdemServicoItem;
use App\Models\PdvVenda;
use App\Models\PdvVendaNfce;
use App\Models\Person;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendedor;
use App\Support\Erp\ErpContext;
use App\Support\Erp\Os\OsFiscalLock;
use App\Support\Erp\Os\OsReabrirService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

require __DIR__.'/../vendor/autoload.php';

$app = require __DIR__.'/../bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Console\Kernel::class);
$kernel->bootstrap();

if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
    fwrite(STDERR, 'ERRO: esperado MySQL DEV, veio '.DB::getDriverName().PHP_EOL);
    exit(1);
}

echo 'DB='.DB::connection()->getDatabaseName().' driver='.DB::getDriverName().PHP_EOL;

$failed = 0;
$passed = 0;

$assert = static function (bool $ok, string $label) use (&$failed, &$passed): void {
    if ($ok) {
        echo '[OK] '.$label.PHP_EOL;
        $passed++;

        return;
    }

    echo '[FAIL] '.$label.PHP_EOL;
    $failed++;
};

DB::beginTransaction();

try {
    $suffix = (string) random_int(800000, 899999);

    $empresa = Empresa::query()->create([
        'codigo' => $suffix,
        'nome' => 'EMPRESA OS LOCK '.$suffix,
        'tipo_atividade' => Empresa::TIPO_ATIVIDADE_PRESTADOR_SERVICOS,
    ]);

    $vendedor = Vendedor::query()->create([
        'codigo' => $suffix,
        'nome' => 'TECNICO OS '.$suffix,
        'ativo' => true,
    ]);

    $user = User::factory()->create([
        'empresa_id' => $empresa->id,
        'vendedor_id' => $vendedor->id,
        'is_admin' => true,
        'ativo' => true,
    ]);

    Auth::login($user);
    session(['erp_empresa_id' => $empresa->id]);
    ErpContext::clearMemo();

    $cliente = Person::query()->create([
        'codigo' => 'C'.$suffix,
        'pessoa_tipo' => Person::PESSOA_FISICA,
        'nome_razao' => 'CLIENTE OS LOCK '.$suffix,
        'is_cliente' => true,
        'ativo' => true,
    ]);

    $peca = Product::query()->create([
        'codigo' => 'P'.$suffix,
        'descricao' => 'PECA OS LOCK '.$suffix,
        'unidade' => 'UN',
        'preco_venda' => 20,
        'estoque' => 10,
        'ativo' => true,
    ]);

    $criarOs = static function (string $situacao) use ($empresa, $cliente, $vendedor, $peca): OrdemServico {
        $os = new OrdemServico();
        $os->forceFill([
            'empresa_id' => $empresa->id,
            'numero' => (string) (900000 + random_int(1, 99999)),
            'situacao' => $situacao,
            'cliente_id' => $cliente->id,
            'atendente_id' => $vendedor->id,
            'total_geral' => 100,
            'total_produtos' => 40,
            'total_servicos' => 60,
        ])->save();

        foreach ([['P', $peca->id, 2, 20], ['S', null, 1, 60]] as [$tipo, $productId, $qtd, $preco]) {
            $item = new OrdemServicoItem();
            $item->forceFill([
                'ordem_servico_id' => $os->id,
                'empresa_id' => $empresa->id,
                'tipo' => $tipo,
                'product_id' => $productId,
                'funcionario_id' => $vendedor->id,
                'qtd' => $qtd,
                'preco' => $preco,
                'total' => $qtd * $preco,
            ])->save();
        }

        return $os->fresh();
    };

    $criarNfse = static function (OrdemServico $os, string $status): Nfse {
        $nfse = new Nfse();
        $nfse->forceFill([
            'empresa_id' => $os->empresa_id,
            'ordem_servico_id' => $os->id,
            'status' => $status,
            'numero_dps' => random_int(1000, 9999),
            'numero_nfse' => $status === Nfse::STATUS_ABERTA ? null : (string) random_int(100, 999),
            'tomador_nome' => 'CLIENTE OS',
            'competencia' => now()->toDateString(),
            'data_emissao' => now()->toDateString(),
            'serie_dps' => '1',
        ])->save();

        return $nfse;
    };

    // 1) NFS-e autorizada bloqueia e não libera OS sozinha
    $os1 = $criarOs(OrdemServico::SITUACAO_FINALIZADA);
    $criarNfse($os1, Nfse::STATUS_AUTORIZADA);
    $m1 = OsFiscalLock::motivoBloqueioAlteracao($os1);
    $assert($m1 !== null && str_contains((string) $m1, 'NFS-e emitida'), 'NFS-e autorizada bloqueia alteração');
    $assert($os1->fresh()->situacao === OrdemServico::SITUACAO_FINALIZADA, 'OS permanece finalizada após bloqueio');

    // 2) Transmissão em curso
    $os2 = $criarOs(OrdemServico::SITUACAO_FINALIZADA);
    $nfse2 = $criarNfse($os2, Nfse::STATUS_ABERTA);
    $nfse2->forceFill(['transmitindo_em' => now(), 'numero_nfse' => null])->save();
    $m2 = OsFiscalLock::motivoBloqueioAlteracao($os2);
    $assert($m2 !== null && str_contains((string) $m2, 'transmissão'), 'transmitindo_em bloqueia alteração');
    $bloqueouReabrir = false;
    try {
        app(OsReabrirService::class)->reabrir($os2->fresh());
    } catch (\DomainException $e) {
        $bloqueouReabrir = str_contains($e->getMessage(), 'transmissão');
    }
    $assert($bloqueouReabrir, 'reabrir bloqueado durante transmissão');

    // 3) NF-e por ordem_servico_id
    $os3 = $criarOs(OrdemServico::SITUACAO_FINALIZADA);
    Nfe::query()->create([
        'empresa_id' => $os3->empresa_id,
        'cliente_id' => $os3->cliente_id,
        'ordem_servico_id' => $os3->id,
        'numero' => (string) random_int(800000, 899999),
        'serie' => '1',
        'modelo' => '55',
        'data_emissao' => now()->toDateString(),
        'total' => 10,
        'subtotal' => 10,
        'total_itens' => 1,
        'status' => Nfe::STATUS_TRANSMITIDA,
        'situacao' => Nfe::SITUACAO_TRANSMITIDA,
        'cfop' => 5102,
        'finalidade' => '1',
        'movimento' => '1',
        'npedido' => 'OUTRO',
        'obs_contribuinte' => null,
    ]);
    $m3 = OsFiscalLock::motivoBloqueioAlteracao($os3);
    $assert($m3 !== null && str_contains((string) $m3, 'NF-e emitida'), 'NF-e por ordem_servico_id bloqueia');
    $assert(OsFiscalLock::nfeEmitida($os3) instanceof Nfe, 'nfeEmitida encontra por ordem_servico_id');

    // 4) NF-e legado
    $os4 = $criarOs(OrdemServico::SITUACAO_FINALIZADA);
    $numero4 = ltrim(preg_replace('/\D/', '', (string) $os4->numero) ?? '', '0');
    Nfe::query()->create([
        'empresa_id' => $os4->empresa_id,
        'cliente_id' => $os4->cliente_id,
        'ordem_servico_id' => null,
        'numero' => (string) random_int(700000, 799999),
        'serie' => '1',
        'modelo' => '55',
        'data_emissao' => now()->toDateString(),
        'total' => 10,
        'subtotal' => 10,
        'total_itens' => 1,
        'status' => Nfe::STATUS_TRANSMITIDA,
        'situacao' => Nfe::SITUACAO_TRANSMITIDA,
        'cfop' => 5102,
        'finalidade' => '1',
        'movimento' => '1',
        'npedido' => $numero4,
        'obs_contribuinte' => 'NF-E ORIGINADA DA OS Nº '.$numero4.'.',
    ]);
    $assert(str_contains((string) OsFiscalLock::motivoBloqueioAlteracao($os4), 'NF-e emitida'), 'NF-e legado (npedido+obs) bloqueia');

    // 5) Cancelamento parcial
    $os5 = $criarOs(OrdemServico::SITUACAO_FINALIZADA);
    $nfse5 = $criarNfse($os5, Nfse::STATUS_AUTORIZADA);
    Nfe::query()->create([
        'empresa_id' => $os5->empresa_id,
        'cliente_id' => $os5->cliente_id,
        'ordem_servico_id' => $os5->id,
        'numero' => (string) random_int(600000, 699999),
        'serie' => '1',
        'modelo' => '55',
        'data_emissao' => now()->toDateString(),
        'total' => 10,
        'subtotal' => 10,
        'total_itens' => 1,
        'status' => Nfe::STATUS_TRANSMITIDA,
        'situacao' => Nfe::SITUACAO_TRANSMITIDA,
        'cfop' => 5102,
        'finalidade' => '1',
        'movimento' => '1',
    ]);
    $nfse5->forceFill(['status' => Nfse::STATUS_CANCELADA])->save();
    $m5 = OsFiscalLock::motivoBloqueioAlteracao($os5);
    $assert($m5 !== null && str_contains((string) $m5, 'NF-e emitida'), 'cancelamento parcial mantém bloqueio pela NF-e');

    // 6) API bloqueia OS faturada com NFS-e
    $os6 = $criarOs(OrdemServico::SITUACAO_FINALIZADA);
    $criarNfse($os6, Nfse::STATUS_AUTORIZADA);
    $req6 = Request::create('/api/v1/unitec-os/ordens/'.$os6->id, 'PUT', [
        'pecas' => [['produto_id' => $peca->id, 'qtd' => 9, 'preco' => 1]],
        'servico_realizado' => 'ALTERADO INDEVIDAMENTE',
    ]);
    $req6->setUserResolver(static fn () => $user);
    $apiBloqueou = false;
    try {
        app(OrdemServicoController::class)->update($req6, (int) $os6->id);
    } catch (Illuminate\Validation\ValidationException $e) {
        $apiBloqueou = ! empty($e->errors()['os'] ?? []);
    }
    $os6->refresh();
    $assert($apiBloqueou, 'API bloqueia mutação com NFS-e');
    $assert($os6->laudo !== 'ALTERADO INDEVIDAMENTE', 'API não alterou laudo');
    $assert(abs((float) $os6->itens()->where('tipo', 'P')->value('qtd') - 2.0) < 0.001, 'API não alterou qtd peças');

    // 7) API permite OS aberta sem fiscal
    $os7 = $criarOs(OrdemServico::SITUACAO_ABERTA);
    $req7 = Request::create('/api/v1/unitec-os/ordens/'.$os7->id, 'PUT', [
        'servico_realizado' => 'LAUDO OK',
        'observacoes' => 'OBS OK',
        'pecas' => [['produto_id' => $peca->id, 'qtd' => 3, 'preco' => 20]],
    ]);
    $req7->setUserResolver(static fn () => $user);
    $res7 = app(OrdemServicoController::class)->update($req7, (int) $os7->id);
    $os7->refresh();
    $assert($res7->getStatusCode() === 200, 'API altera OS aberta sem fiscal');
    $assert($os7->laudo === 'LAUDO OK', 'API gravou laudo');
    $assert(abs((float) $os7->itens()->where('tipo', 'P')->value('qtd') - 3.0) < 0.001, 'API gravou qtd peças');

    // 8) NFC-e
    $os8 = $criarOs(OrdemServico::SITUACAO_FINALIZADA);
    $pdv = PdvVenda::query()->create([
        'user_id' => $user->id,
        'person_id' => $os8->cliente_id,
        'numero' => random_int(900000, 999999),
        'subtotal' => 10,
        'desconto' => 0,
        'acrescimo' => 0,
        'total' => 10,
        'forma_pagamento' => 'DINHEIRO',
        'origem' => PdvVenda::ORIGEM_OS_NFCE_PECAS,
        'situacao' => 'F',
    ]);
    PdvVendaNfce::query()->create([
        'pdv_venda_id' => $pdv->id,
        'empresa_id' => $os8->empresa_id,
        'ordem_servico_id' => $os8->id,
        'operacao' => 'nfce_transmitir',
        'status' => PdvVendaNfce::STATUS_AUTORIZADA,
        'simulada' => false,
        'numero' => '55',
        'serie' => '1',
        'modelo' => '65',
        'chave' => str_repeat('1', 44),
        'autorizada_em' => now(),
    ]);
    $assert(str_contains((string) OsFiscalLock::motivoBloqueioAlteracao($os8), 'NFC-e emitida'), 'NFC-e autorizada bloqueia');

    // 9) Sem documento
    $os9 = $criarOs(OrdemServico::SITUACAO_ABERTA);
    $assert(OsFiscalLock::motivoBloqueioAlteracao($os9) === null, 'OS sem fiscal não é bloqueada');

    // 10) persistOs não força aberta (via assertPodeAlterar + situação)
    $os10 = $criarOs(OrdemServico::SITUACAO_FINALIZADA);
    $criarNfse($os10, Nfse::STATUS_AUTORIZADA);
    $bloqueouPersist = false;
    try {
        OsFiscalLock::assertPodeAlterar($os10);
    } catch (\DomainException $e) {
        $bloqueouPersist = str_contains($e->getMessage(), 'NFS-e');
    }
    $assert($bloqueouPersist, 'assertPodeAlterar impede gravação com NFS-e');
    $assert($os10->fresh()->situacao === OrdemServico::SITUACAO_FINALIZADA, 'situação não muda sozinha');

} catch (Throwable $e) {
    echo '[ERRO] '.$e->getMessage().PHP_EOL;
    echo $e->getFile().':'.$e->getLine().PHP_EOL;
    $failed++;
} finally {
    DB::rollBack();
    echo 'Rollback OK (nada persistido na base DEV).'.PHP_EOL;
}

echo PHP_EOL."Resultado: {$passed} ok, {$failed} falha(s)".PHP_EOL;
exit($failed > 0 ? 1 : 0);
