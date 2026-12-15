<?php

namespace Tests\UpdateMysql;

use App\Http\Middleware\EnsureAmbienteProtegido;
use App\Support\Erp\Atualizacao\AmbienteEstado;
use App\Support\Erp\Atualizacao\AtualizacaoApplyService;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use ReflectionClass;
use RuntimeException;

class MiddlewareEApplyTest extends ScratchMariaDbTestCase
{
    private function passa(Request $request): ?\Symfony\Component\HttpFoundation\Response
    {
        return (new EnsureAmbienteProtegido)->handle($request, static fn () => response('passou', 200));
    }

    private function chamar(object $obj, string $metodo, mixed ...$args): mixed
    {
        $m = (new ReflectionClass($obj))->getMethod($metodo);
        $m->setAccessible(true);

        return $m->invoke($obj, ...$args);
    }

    /** Estacao com codigo mais antigo que a versao publicada pelo servidor. */
    private function estacaoAtrasada(): void
    {
        $this->definirPapel('estacao');
        AmbienteEstado::concluir(AmbienteEstado::versaoLocal());
        DB::table('erp_schema_estado')->where('id', 1)->update(['versao_schema' => '99.0.0.1']);
        AmbienteEstado::esquecer();
    }

    // ------------------------------------------------------------ middleware

    public function test_estacao_atrasada_ve_503_e_login_logout_e_health_passam(): void
    {
        $this->estacaoAtrasada();

        $r = $this->passa(Request::create('/admin/erp/pdv', 'GET'));
        $this->assertSame(503, $r->getStatusCode());
        $this->assertStringContainsString('Atualizando esta estação', $r->getContent());

        $api = $this->passa(Request::create('/api/mesas/pedidos', 'GET', server: ['HTTP_ACCEPT' => 'application/json']));
        $this->assertSame(503, $api->getStatusCode());
        $this->assertSame('versao_antiga', json_decode($api->getContent(), true)['codigo']);

        foreach (['/admin/login', '/api/health', '/gestor/login'] as $livre) {
            $this->assertSame(200, $this->passa(Request::create($livre, 'GET'))->getStatusCode(), $livre.' deve passar');
        }
    }

    public function test_middleware_livewire_interrompe_por_excecao(): void
    {
        $this->estacaoAtrasada();

        $req = Request::create('/admin/erp/pdv', 'POST');
        $req->headers->set('X-Livewire', 'true');

        try {
            $this->passa($req);
            $this->fail('Livewire deveria ser interrompido');
        } catch (HttpResponseException $e) {
            $this->assertSame(503, $e->getResponse()->getStatusCode());
        }
    }

    public function test_servidor_e_estacao_na_versao_do_servidor_nunca_ficam_bloqueados(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::concluir(AmbienteEstado::versaoLocal());
        DB::table('erp_schema_estado')->where('id', 1)->update(['estado' => 'drenando', 'versao_alvo' => '99.0.0.1']);
        AmbienteEstado::esquecer();
        $this->assertSame(200, $this->passa(Request::create('/admin/erp/pdv', 'GET'))->getStatusCode(), 'estado antigo do 288/289 e ignorado');
        $this->assertSame(200, $this->passa(Request::create('/api/v1/mesas/lancamentos', 'POST'))->getStatusCode(), 'API do app segue normal');

        $this->definirPapel('estacao');
        AmbienteEstado::concluir(AmbienteEstado::versaoLocal());
        $this->assertSame(200, $this->passa(Request::create('/admin/erp/pdv', 'GET'))->getStatusCode());
    }

    // ----------------------------------------------------------- apply: lock

    public function test_apply_so_um_por_vez_e_filho_herda_a_posse(): void
    {
        $app = $this->storageTmp;
        File::ensureDirectoryExists($app.'/storage/framework');

        $a = new AtualizacaoApplyService;
        $b = new AtualizacaoApplyService;

        $this->chamar($a, 'adquirirLockApply', $app);
        try {
            $this->chamar($b, 'adquirirLockApply', $app);
            $this->fail('segundo apply deveria ser recusado');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('em andamento', $e->getMessage());
        }

        // processo --after-copy: herda a posse do pai (env), nao disputa
        putenv('UNITEC_APPLY_LOCK_HELD=1');
        try {
            $this->chamar($b, 'adquirirLockApply', $app);
            $this->assertTrue(true);
        } finally {
            putenv('UNITEC_APPLY_LOCK_HELD');
        }

        $this->chamar($a, 'liberarLockApply');
        $this->chamar($b, 'adquirirLockApply', $app); // livre de novo
        $this->chamar($b, 'liberarLockApply');
    }

    // ------------------------------------------------- apply: portal (servidor)

    public function test_servidor_portal_indisponivel_ou_sem_base_nega_a_atualizacao_fail_closed(): void
    {
        $this->definirPapel('servidor');

        // Scratch minimo: sem tabela de empresas => nao ha como confirmar o portal => nega (nunca libera por erro).
        $svc = new AtualizacaoApplyService;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('não autorizada pelo portal');
        $this->chamar($svc, 'verificarPapelEPortal', '99.0.0.1', $this->storageTmp);
    }

    public function test_apply_do_servidor_nao_espera_nem_altera_estado_de_bloqueio(): void
    {
        // Nao existe mais drenagem: nenhuma operacao em andamento (venda, NFC-e, PIX, TEF) e consultada pelo apply.
        $this->assertFalse(method_exists(AtualizacaoApplyService::class, 'drenarServidor'));
        foreach (['OperacoesEmAndamento', 'CupomAtivo', 'AtualizacaoRetomada'] as $classe) {
            $this->assertFileDoesNotExist(app_path('Support/Erp/Atualizacao/'.$classe.'.php'));
        }
    }

    public function test_apply_limpa_marcadores_antigos_das_versoes_288_e_289(): void
    {
        $dir = $this->storageTmp.'/storage/framework';
        File::ensureDirectoryExists($dir);
        File::put($dir.'/atualizacao-em-curso.json', '{}');
        File::put($dir.'/atualizacao-retomada.json', '{}');

        $this->chamar(new AtualizacaoApplyService, 'limparMarcadoresAntigos', $this->storageTmp);

        $this->assertFileDoesNotExist($dir.'/atualizacao-em-curso.json');
        $this->assertFileDoesNotExist($dir.'/atualizacao-retomada.json');
    }

    // ------------------------------------------------------ apply: estacao

    public function test_estacao_so_acompanha_a_versao_exata_aplicada_no_servidor(): void
    {
        $this->definirPapel('estacao');
        $svc = new AtualizacaoApplyService;

        try {
            $this->chamar($svc, 'validarEstacao', '99.0.0.1', $this->storageTmp);
            $this->fail('servidor sem versao publicada');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ainda não publicou', $e->getMessage());
        }

        AmbienteEstado::concluir('99.0.0.1');
        try {
            $this->chamar($svc, 'validarEstacao', '99.0.0.2', $this->storageTmp); // pacote diferente do servidor
            $this->fail('versao diferente');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('só acompanha a versão aplicada no servidor', $e->getMessage());
        }

        $this->chamar($svc, 'validarEstacao', '99.0.0.1', $this->storageTmp);
        $this->assertTrue(true, 'versao exata do servidor: aceita sem consultar portal');
    }
}
