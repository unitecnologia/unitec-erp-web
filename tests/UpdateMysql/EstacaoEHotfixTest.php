<?php

namespace Tests\UpdateMysql;

use App\Support\Erp\Atualizacao\AmbienteEstado;
use App\Support\Erp\Atualizacao\EstacaoSync;
use App\Support\Erp\Hotfix\HotfixAssinatura;
use App\Support\Erp\Hotfix\HotfixService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

class EstacaoEHotfixTest extends ScratchMariaDbTestCase
{
    private string $appDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        // "Instalacao" da estacao isolada: so config/unitec.php com a versao instalada.
        $this->appDir = $this->storageTmp.DIRECTORY_SEPARATOR.'estacao';
        File::ensureDirectoryExists($this->appDir.'/config');
        $this->versaoInstalada('6.4.1.100');
    }

    private function versaoInstalada(string $v): void
    {
        File::put($this->appDir.'/config/unitec.php', "<?php return ['versao' => '{$v}'];");
    }

    private function flag(): string
    {
        return EstacaoSync::flagPath($this->appDir);
    }

    public function test_servidor_nunca_roda_o_acompanhamento_de_estacao(): void
    {
        $this->definirPapel('servidor');
        $this->assertSame('sem_acao', EstacaoSync::tick($this->appDir));
    }

    public function test_estacao_aguarda_enquanto_o_servidor_nao_publicou_versao(): void
    {
        $this->definirPapel('estacao');
        $this->assertSame('aguardando_servidor', EstacaoSync::tick($this->appDir), 'sem linha publicada');

        // Servidor ainda atualizando: so existe a versao anterior publicada (a nova so entra apos arquivos + banco).
        $this->versaoInstalada('6.4.1.200');
        AmbienteEstado::concluir('6.4.1.200');
        $this->assertSame('nada', EstacaoSync::tick($this->appDir), 'nada novo publicado');
        $this->assertFileDoesNotExist($this->flag());
    }

    public function test_estado_antigo_do_288_289_no_banco_nao_impede_a_estacao_de_seguir_o_servidor(): void
    {
        $this->definirPapel('estacao');
        AmbienteEstado::concluir('6.4.1.200');
        DB::table('erp_schema_estado')->where('id', 1)->update(['estado' => 'falha', 'versao_alvo' => '6.4.1.300']);
        AmbienteEstado::esquecer();

        $this->assertSame('download_solicitado', EstacaoSync::tick($this->appDir));
        $this->assertFileExists($this->flag());
    }

    public function test_estacao_atras_do_servidor_pede_download_uma_vez_sem_confirmacao(): void
    {
        $this->definirPapel('estacao');
        AmbienteEstado::concluir('6.4.1.200');

        $this->assertSame('download_solicitado', EstacaoSync::tick($this->appDir));
        $this->assertFileExists($this->flag());
        $dados = json_decode((string) file_get_contents($this->flag()), true);
        $this->assertSame('6.4.1.200', $dados['versao']);

        $mtime = filemtime($this->flag());
        $this->assertSame('download_solicitado', EstacaoSync::tick($this->appDir), 'nao reescreve enquanto o servico nao consumiu');
        $this->assertSame($mtime, filemtime($this->flag()));
    }

    public function test_estacao_na_versao_do_servidor_limpa_flag_e_nao_faz_nada(): void
    {
        $this->definirPapel('estacao');
        AmbienteEstado::concluir('6.4.1.200');
        EstacaoSync::tick($this->appDir);
        $this->assertFileExists($this->flag());

        $this->versaoInstalada('6.4.1.200');
        $this->assertSame('nada', EstacaoSync::tick($this->appDir));
        $this->assertFileDoesNotExist($this->flag());
    }

    public function test_estacao_a_frente_do_banco_nao_baixa_nada(): void
    {
        $this->definirPapel('estacao');
        AmbienteEstado::concluir('6.4.1.050');
        $this->assertSame('aguardando_servidor', EstacaoSync::tick($this->appDir));
        $this->assertFileDoesNotExist($this->flag());
    }

    // ----------------------------------------------------------------- hotfix

    public function test_hotfix_da_estacao_nao_consulta_portal_e_aguarda_o_servidor(): void
    {
        if (! HotfixAssinatura::configurada()) {
            $this->markTestSkipped('Sem chave publica de hotfix nesta build.');
        }

        $this->definirPapel('estacao');
        $r = (new HotfixService)->executar();
        $this->assertSame('aguardando_servidor', $r['resultado'], 'sem estado do servidor: nao decide sozinha');

        // Servidor ok na versao desta instalacao, sem hotfix e estacao sem hotfix => nada a fazer, sem rede.
        AmbienteEstado::concluir(AmbienteEstado::versaoLocal());
        $r = (new HotfixService)->executar();
        $this->assertSame('sem_hotfix', $r['resultado']);

        // Servidor publicou outra versao (estacao ainda nao acompanhou): estacao espera.
        DB::table('erp_schema_estado')->where('id', 1)->update(['versao_schema' => '99.0.0.1']);
        AmbienteEstado::esquecer();
        $r = (new HotfixService)->executar();
        $this->assertSame('aguardando_servidor', $r['resultado']);
    }

    public function test_servidor_voltou_para_revisao_anterior_estacao_desfaz_a_revisao_a_mais(): void
    {
        if (! HotfixAssinatura::configurada()) {
            $this->markTestSkipped('Sem chave publica de hotfix nesta build.');
        }

        $baseOriginal = base_path();
        $fakeBase = $this->storageTmp.DIRECTORY_SEPARATOR.'base_hf';
        File::ensureDirectoryExists($fakeBase);
        $this->app->setBasePath($fakeBase);

        try {
            $v = AmbienteEstado::versaoLocal();
            $s1 = str_repeat('1', 64);
            $s2 = str_repeat('2', 64);

            // Servidor aplicou rev 2, depois reverteu para a rev 1 (sha da rev 1 publicado no banco).
            $this->definirPapel('servidor');
            AmbienteEstado::concluir($v);
            DB::table('erp_schema_estado')->where('id', 1)->update([
                'hotfix_versao_base' => $v, 'hotfix_revisao' => 1, 'hotfix_id' => $v.'-hf1', 'hotfix_sha256' => $s1,
            ]);
            AmbienteEstado::esquecer();

            // Estacao tem a rev 2 aplicada (com backup da rev 1 em "anterior").
            $this->definirPapel('estacao');
            $backup = $this->storageTmp.DIRECTORY_SEPARATOR.'bkp_hf2';
            File::ensureDirectoryExists($backup.DIRECTORY_SEPARATOR.'arquivos');
            File::put($fakeBase.DIRECTORY_SEPARATOR.'arquivo_hf2.txt', 'novo da rev 2');
            File::ensureDirectoryExists(storage_path('app/hotfixes'));
            File::put(storage_path('app/hotfixes/estado.json'), json_encode([
                'versao_base' => $v, 'revisao' => 2, 'id' => $v.'-hf2', 'sha256_pacote' => $s2,
                'backup' => $backup,
                'arquivos_alterados' => [['caminho' => 'arquivo_hf2.txt', 'sha256_anterior' => null]],
                'anterior' => ['versao_base' => $v, 'revisao' => 1, 'id' => $v.'-hf1', 'sha256_pacote' => $s1],
            ]));

            $r = (new HotfixService)->executar();

            $this->assertSame('ja_aplicado', $r['resultado'], $r['mensagem']);
            $this->assertFileDoesNotExist($fakeBase.DIRECTORY_SEPARATOR.'arquivo_hf2.txt', 'revisao 2 desfeita');
            $estado = json_decode((string) file_get_contents(storage_path('app/hotfixes/estado.json')), true);
            $this->assertSame(1, (int) $estado['revisao']);
            $this->assertSame($s1, $estado['sha256_pacote']);
        } finally {
            $this->app->setBasePath($baseOriginal);
        }
    }

    public function test_servidor_publica_a_revisao_de_hotfix_em_vigor(): void
    {
        $this->definirPapel('servidor');
        $v = AmbienteEstado::versaoLocal();
        AmbienteEstado::concluir($v);

        File::ensureDirectoryExists(storage_path('app/hotfixes'));
        File::put(storage_path('app/hotfixes/estado.json'), json_encode([
            'versao_base' => $v, 'revisao' => 2, 'id' => $v.'-hf2', 'sha256_pacote' => str_repeat('b', 64),
        ]));

        AmbienteEstado::sincronizarServidor();
        $row = AmbienteEstado::ler(true);
        $this->assertSame(2, (int) $row['hotfix_revisao']);
        $this->assertSame(str_repeat('b', 64), $row['hotfix_sha256']);

        // Hotfix revertido/removido no servidor => estacoes veem revisao 0.
        File::put(storage_path('app/hotfixes/estado.json'), json_encode(['versao_base' => $v]));
        AmbienteEstado::sincronizarServidor();
        $this->assertNull(AmbienteEstado::ler(true)['hotfix_revisao']);
        $this->assertSame(1, (int) DB::table('erp_schema_estado')->count());
    }
}
