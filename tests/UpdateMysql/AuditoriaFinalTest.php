<?php

namespace Tests\UpdateMysql;

use App\Support\Erp\Atualizacao\AmbienteEstado;
use App\Support\Erp\Atualizacao\AtualizacaoApplyService;
use App\Support\Erp\Atualizacao\AtualizacaoRetomada;
use App\Support\Erp\Atualizacao\EstacaoSync;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use ReflectionClass;
use RuntimeException;

/**
 * Itens da auditoria final: pacote exato, drenagem, recuperacao, progresso orfao, endpoint do pacote.
 */
class AuditoriaFinalTest extends ScratchMariaDbTestCase
{
    private string $appDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->appDir = $this->storageTmp.DIRECTORY_SEPARATOR.'app_fake';
        File::ensureDirectoryExists($this->appDir.'/config');
        File::ensureDirectoryExists($this->appDir.'/storage/framework');
        File::ensureDirectoryExists($this->appDir.'/storage/logs');
        $this->versaoInstalada('6.4.1.100');
    }

    private function versaoInstalada(string $v): void
    {
        File::put($this->appDir.'/config/unitec.php', "<?php return ['versao' => '{$v}'];");
    }

    /** Arvore minima em atualizacao/ (artisan + vendor/autoload.php + config/unitec.php) com ready.json. */
    private function pacoteEmAtualizacao(string $versao): void
    {
        $r = $this->appDir.'/atualizacao';
        File::ensureDirectoryExists($r.'/vendor');
        File::ensureDirectoryExists($r.'/config');
        File::put($r.'/artisan', '<?php');
        File::put($r.'/vendor/autoload.php', '<?php');
        File::put($r.'/config/unitec.php', "<?php return ['versao' => '{$versao}'];");
        File::put($r.'/ready.json', json_encode(['ready' => true, 'version' => $versao]));
    }

    /** ZIP "retido" pelo servico no servidor (arquivo + sidecar com o SHA256 verdadeiro). */
    private function reterPacote(string $versao): string
    {
        $zip = AmbienteEstado::pacoteCaminho($versao);
        File::ensureDirectoryExists(dirname($zip));
        File::put($zip, str_repeat('Z', 5000));
        File::put($zip.'.json', json_encode([
            'versao' => $versao,
            'sha256' => hash_file('sha256', $zip),
            'size' => filesize($zip),
        ]));

        return $zip;
    }

    private function naoConsole(): void
    {
        $app = $this->app;
        $p = (new ReflectionClass($app))->getProperty('isRunningInConsole');
        $p->setAccessible(true);
        $p->setValue($app, false);
    }

    // ------------------------------------------------------ drenagem / operacoes novas

    public function test_drenando_impede_iniciar_operacao_nova_mas_nao_derruba_quem_ja_opera(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::concluir(AmbienteEstado::versaoLocal());
        $caixa = $this->abrirCaixa(5);
        DB::table('pdv_vendas')->insert(['user_id' => 5, 'pdv_caixa_sessao_id' => $caixa, 'situacao' => 'A', 'created_at' => now(), 'updated_at' => now()]);
        AmbienteEstado::iniciarDrenagem('99.0.0.1');

        $this->assertNull(AmbienteEstado::bloqueio(5), 'quem tem venda em andamento conclui');
        $this->assertSame('drenando', AmbienteEstado::bloqueio(6)['codigo'] ?? null, 'sem operacao: nao entra');

        $this->naoConsole();
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('abrir o caixa');
        AmbienteEstado::garantirNovaOperacao('abrir o caixa');
    }

    public function test_modelo_nao_barra_quando_ambiente_ok_ou_em_console(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::concluir(AmbienteEstado::versaoLocal());
        $this->naoConsole();
        AmbienteEstado::garantirNovaOperacao('abrir o caixa');
        $this->assertTrue(true, 'ok nao barra');

        AmbienteEstado::iniciarDrenagem('99.0.0.1');
        $app = $this->app;
        $p = (new ReflectionClass($app))->getProperty('isRunningInConsole');
        $p->setAccessible(true);
        $p->setValue($app, true);
        AmbienteEstado::garantirNovaOperacao('abrir o caixa'); // console (apply/migrate/seed) nunca e barrado
        $this->assertTrue(true);
    }

    public function test_pix_pendente_continua_sendo_consultado_na_drenagem_mas_nao_em_atualizando(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::concluir(AmbienteEstado::versaoLocal());
        AmbienteEstado::iniciarDrenagem('99.0.0.1');
        $this->assertFalse(AmbienteEstado::tarefasLiberadas(), 'agenda global geral pausa');
        $this->assertTrue(AmbienteEstado::tarefasDeConclusaoLiberadas(), 'PIX/consulta pode terminar a operacao');

        AmbienteEstado::entrarAtualizando('99.0.0.1');
        $this->assertFalse(AmbienteEstado::tarefasDeConclusaoLiberadas());
    }

    // --------------------------------------------------------------- pacote exato

    public function test_servidor_publica_o_pacote_exato_e_a_estacao_monta_o_pedido(): void
    {
        $this->definirPapel('servidor');
        $v = '6.4.1.300';
        $this->reterPacote($v);
        AmbienteEstado::concluir($v);

        $row = AmbienteEstado::ler(true);
        $this->assertSame($v, $row['pacote_versao']);
        $this->assertSame(64, strlen($row['pacote_sha256']));
        $this->assertNotSame('', $row['pacote_token']);

        $token = $row['pacote_token'];
        // sincronizacao periodica nao troca o token de uma versao ja publicada
        AmbienteEstado::sincronizarServidor();
        $this->assertSame($token, AmbienteEstado::ler(true)['pacote_token']);

        config(['unitec.atualizacao.servidor_url' => 'http://192.168.0.10:8765']);
        $p = EstacaoSync::pacoteDoServidor($row, $v);
        $this->assertSame('http://192.168.0.10:8765/api/atualizacao/pacote/'.$v, $p['url']);
        $this->assertSame($row['pacote_sha256'], $p['sha256']);

        // pacote de OUTRA versao nunca e oferecido para o alvo
        $this->assertNull(EstacaoSync::pacoteDoServidor($row, '6.4.1.301'));
    }

    public function test_sem_zip_retido_nao_publica_pacote_e_estacao_cai_no_canal_oficial(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::concluir('6.4.1.300');
        $row = AmbienteEstado::ler(true);
        $this->assertNull($row['pacote_token']);
        $this->assertNull(EstacaoSync::pacoteDoServidor($row, '6.4.1.300'));
    }

    public function test_zip_retido_corrompido_ou_truncado_nao_e_publicado(): void
    {
        $this->definirPapel('servidor');
        $zip = $this->reterPacote('6.4.1.300');
        File::put($zip, 'truncado'); // tamanho diverge do sidecar
        $this->assertNull(AmbienteEstado::pacoteRetido('6.4.1.300'));
    }

    public function test_endpoint_do_pacote_exige_token_papel_servidor_e_suporta_range(): void
    {
        $this->definirPapel('servidor');
        $v = AmbienteEstado::versaoLocal(); // api so responde quando codigo e banco estao na mesma versao
        $zip = $this->reterPacote($v);
        AmbienteEstado::concluir($v);
        $token = AmbienteEstado::ler(true)['pacote_token'];

        $this->get('/api/atualizacao/pacote/'.$v)->assertNotFound();
        $this->get('/api/atualizacao/pacote/'.$v, ['Authorization' => 'Bearer errado'])->assertNotFound();
        $this->get('/api/atualizacao/pacote/6.4.1.999', ['Authorization' => 'Bearer '.$token])->assertNotFound();
        $this->get('/api/atualizacao/pacote/../../.env', ['Authorization' => 'Bearer '.$token])->assertNotFound();

        $ok = $this->get('/api/atualizacao/pacote/'.$v, ['Authorization' => 'Bearer '.$token]);
        $ok->assertOk();
        $this->assertSame(hash_file('sha256', $zip), hash('sha256', (string) file_get_contents($ok->baseResponse->getFile()->getPathname())));

        $parcial = $this->get('/api/atualizacao/pacote/'.$v, ['Authorization' => 'Bearer '.$token, 'Range' => 'bytes=4000-']);
        $this->assertSame(206, $parcial->getStatusCode(), 'download retomavel (Range)');

        // Estacao nunca serve pacote.
        $this->definirPapel('estacao');
        $this->get('/api/atualizacao/pacote/'.$v, ['Authorization' => 'Bearer '.$token])->assertNotFound();
    }

    // -------------------------------------------------------------- estacao: progresso orfao

    public function test_progresso_em_andamento_sem_processo_vivo_nao_trava_a_estacao(): void
    {
        $this->definirPapel('estacao');
        AmbienteEstado::concluir('6.4.1.200');

        // Queda de energia no meio do apply: progress.json ficou "copying", mas nao ha processo/lock.
        File::put($this->appDir.'/storage/framework/atualizacao-progress.json', json_encode(['state' => 'copying']));
        $this->assertFalse(AtualizacaoApplyService::emExecucao($this->appDir));
        $this->assertSame('download_solicitado', EstacaoSync::tick($this->appDir), 'segue o servidor em vez de esperar para sempre');

        // Com o lock realmente ocupado, e um apply vivo.
        $lock = fopen($this->appDir.'/storage/framework/atualizacao-apply.lock', 'c');
        $this->assertTrue(flock($lock, LOCK_EX | LOCK_NB));
        try {
            $this->assertTrue(AtualizacaoApplyService::emExecucao($this->appDir));
            $this->assertSame('apply_em_andamento', EstacaoSync::tick($this->appDir));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function test_flag_de_versao_antiga_e_reescrita_quando_o_servidor_avanca(): void
    {
        $this->definirPapel('estacao');
        AmbienteEstado::concluir('6.4.1.200');
        EstacaoSync::tick($this->appDir);
        $flag = EstacaoSync::flagPath($this->appDir);
        $this->assertSame('6.4.1.200', json_decode((string) file_get_contents($flag), true)['versao']);

        AmbienteEstado::concluir('6.4.1.210'); // servidor avancou antes de o servico consumir a flag
        $this->assertSame('download_solicitado', EstacaoSync::tick($this->appDir));
        $this->assertSame('6.4.1.210', json_decode((string) file_get_contents($flag), true)['versao']);
    }

    public function test_flag_leva_o_pacote_exato_do_servidor(): void
    {
        $this->definirPapel('servidor');
        $this->reterPacote('6.4.1.200');
        AmbienteEstado::concluir('6.4.1.200');

        $this->definirPapel('estacao');
        config(['unitec.atualizacao.servidor_url' => 'http://10.0.0.5:8765']);
        EstacaoSync::tick($this->appDir);
        $dados = json_decode((string) file_get_contents(EstacaoSync::flagPath($this->appDir)), true);
        $this->assertSame('http://10.0.0.5:8765/api/atualizacao/pacote/6.4.1.200', $dados['pacote']['url']);
        $this->assertSame(64, strlen($dados['pacote']['sha256']));
        $this->assertNotSame('', $dados['pacote']['token']);
    }

    // -------------------------------------------------------------------- recuperacao

    public function test_recuperacao_nao_drena_nem_reconsulta_portal_e_mantem_protegido(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::concluir(AmbienteEstado::versaoLocal());
        $this->abrirCaixa(1); // operador "ativo" travaria uma drenagem; recuperacao nao pode esperar por ele
        AmbienteEstado::entrarAtualizando('6.4.1.300');
        AmbienteEstado::marcarLocalEmCurso('6.4.1.300');
        AmbienteEstado::falhar('queda de energia');

        $svc = new AtualizacaoApplyService;
        $m = (new ReflectionClass($svc))->getMethod('iniciarRecuperacao');
        $m->setAccessible(true);
        $t0 = microtime(true);
        $m->invoke($svc, '6.4.1.300', $this->appDir);

        $this->assertLessThan(3.0, microtime(true) - $t0, 'sem drenagem');
        $row = AmbienteEstado::ler(true);
        $this->assertSame('atualizando', $row['estado'], 'continua protegido');
        $this->assertTrue(AmbienteEstado::protegido());
        $this->assertSame('6.4.1.300', AmbienteEstado::versaoAlvoProtegida());
    }

    public function test_recuperacao_recusa_pacote_de_outra_versao(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::concluir(AmbienteEstado::versaoLocal());
        AmbienteEstado::entrarAtualizando('6.4.1.300');
        AmbienteEstado::falhar('x');

        $svc = new AtualizacaoApplyService;
        $m = (new ReflectionClass($svc))->getMethod('iniciarRecuperacao');
        $m->setAccessible(true);
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('6.4.1.300');
        $m->invoke($svc, '6.4.1.400', $this->appDir);
    }

    public function test_retomada_so_age_com_o_pacote_da_versao_alvo_e_respeita_limites(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::concluir(AmbienteEstado::versaoLocal());
        $this->assertSame('nada', AtualizacaoRetomada::tentar($this->appDir), 'ambiente normal: nada a retomar');

        AmbienteEstado::entrarAtualizando('6.4.1.300');
        AmbienteEstado::marcarLocalEmCurso('6.4.1.300');
        AmbienteEstado::falhar('queda de energia');
        $this->assertSame('sem_pacote', AtualizacaoRetomada::tentar($this->appDir));

        $this->pacoteEmAtualizacao('6.4.1.400');
        $this->assertSame('pacote_divergente', AtualizacaoRetomada::tentar($this->appDir), 'nunca aplica outra versao sobre banco meio migrado');
        $this->assertTrue(AmbienteEstado::protegido());

        // Limite de tentativas estourado: segue protegido e pede o suporte.
        $this->pacoteEmAtualizacao('6.4.1.300');
        File::put(AtualizacaoRetomada::caminho(), json_encode(['tentativas' => 5, 'ultima' => time() - 9999]));
        $this->assertSame('limite_tentativas', AtualizacaoRetomada::tentar($this->appDir));

        File::put(AtualizacaoRetomada::caminho(), json_encode(['tentativas' => 1, 'ultima' => time()]));
        $this->assertSame('aguardando_backoff', AtualizacaoRetomada::tentar($this->appDir));

        // apply realmente vivo: nao dispara outro
        $lock = fopen($this->appDir.'/storage/framework/atualizacao-apply.lock', 'c');
        flock($lock, LOCK_EX | LOCK_NB);
        try {
            $this->assertSame('apply_em_andamento', AtualizacaoRetomada::tentar($this->appDir));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function test_retomada_limpa_marcador_quando_ja_estava_concluido_e_so_faltou_limpar(): void
    {
        $this->definirPapel('servidor');
        $this->versaoInstalada('6.4.1.300');
        AmbienteEstado::concluir('6.4.1.300'); // concluiu e caiu a energia antes de limpar o marcador
        AmbienteEstado::marcarLocalEmCurso('6.4.1.300');
        $this->pacoteEmAtualizacao('6.4.1.300');

        $this->assertSame('marcador_limpo', AtualizacaoRetomada::tentar($this->appDir));
        $this->assertNull(AmbienteEstado::localEmCurso());
        $this->assertFileDoesNotExist($this->appDir.'/atualizacao/artisan');
        $this->assertFalse(AmbienteEstado::protegido());
    }

    public function test_estacao_com_marcador_e_pacote_na_versao_certa_reaplica_sem_baixar_de_novo(): void
    {
        $this->definirPapel('estacao');
        $this->versaoInstalada('6.4.1.200');
        AmbienteEstado::concluir('6.4.1.200');
        AmbienteEstado::marcarLocalEmCurso('6.4.1.200');
        $this->pacoteEmAtualizacao('6.4.1.200');

        // Nao dispara processo real: so confere que NAO pede novo download (o pacote ja esta pronto).
        \Illuminate\Support\Facades\Cache::put('erp.estacao.apply.backoff', 1, 180);
        $this->assertSame('aguardando_backoff', EstacaoSync::tick($this->appDir));
        $this->assertFileDoesNotExist(EstacaoSync::flagPath($this->appDir));
    }

    /** Instalacao que ja executou a migration 220000 original (sem pacote_* e sem cupons): a 230000 completa. */
    public function test_instalacao_existente_recebe_novas_tabelas_so_pela_migration_nova(): void
    {
        $schema = \Illuminate\Support\Facades\Schema::getFacadeRoot();
        foreach (['pacote_versao', 'pacote_sha256', 'pacote_size', 'pacote_token'] as $c) {
            DB::statement('ALTER TABLE `t_erp_schema_estado` DROP COLUMN `'.$c.'`');
        }
        DB::statement('DROP TABLE `t_erp_cupons_ativos`');
        AmbienteEstado::esquecer();
        $this->assertFalse($schema->hasTable('erp_cupons_ativos'));

        (require database_path('migrations/2026_12_14_230000_complete_erp_schema_estado_and_create_cupons_ativos.php'))->up();

        $this->assertTrue($schema->hasTable('erp_cupons_ativos'));
        foreach (['pacote_versao', 'pacote_sha256', 'pacote_size', 'pacote_token'] as $c) {
            $this->assertTrue($schema->hasColumn('erp_schema_estado', $c), $c);
        }
    }

    public function test_migration_do_estado_e_idempotente_e_completa_tabela_antiga(): void
    {
        DB::statement('ALTER TABLE `t_erp_schema_estado` DROP COLUMN `pacote_token`');
        AmbienteEstado::esquecer();
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('erp_schema_estado', 'pacote_token'));

        AmbienteEstado::garantirTabela();
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('erp_schema_estado', 'pacote_token'));

        foreach (['2026_12_14_220000_create_erp_schema_estado_table.php', '2026_12_14_230000_complete_erp_schema_estado_and_create_cupons_ativos.php'] as $m) {
            (require database_path('migrations/'.$m))->up(); // reexecuta sem erro
        }
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasTable('erp_cupons_ativos'));
    }
}
