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

    private function prop(object $obj, string $nome, mixed $valor): void
    {
        $p = (new ReflectionClass($obj))->getProperty($nome);
        $p->setAccessible(true);
        $p->setValue($obj, $valor);
    }

    // ------------------------------------------------------------ middleware

    public function test_middleware_exibe_atualizando_503_e_deixa_login_logout_e_health_passarem(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::concluir(AmbienteEstado::versaoLocal());
        AmbienteEstado::entrarAtualizando('99.0.0.1');

        $r = $this->passa(Request::create('/admin/erp/pdv', 'GET'));
        $this->assertSame(503, $r->getStatusCode());
        $this->assertStringContainsString('Atualizando o sistema', $r->getContent());

        $api = $this->passa(Request::create('/api/mesas/pedidos', 'GET', server: ['HTTP_ACCEPT' => 'application/json']));
        $this->assertSame(503, $api->getStatusCode());
        $this->assertSame('atualizando', json_decode($api->getContent(), true)['codigo']);

        foreach (['/admin/login', '/api/health', '/gestor/login'] as $livre) {
            $this->assertSame(200, $this->passa(Request::create($livre, 'GET'))->getStatusCode(), $livre.' deve passar');
        }
    }

    public function test_middleware_livewire_interrompe_por_excecao(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::concluir(AmbienteEstado::versaoLocal());
        AmbienteEstado::falhar('x');

        $req = Request::create('/admin/erp/pdv', 'POST');
        $req->headers->set('X-Livewire', 'true');

        try {
            $this->passa($req);
            $this->fail('Livewire deveria ser interrompido');
        } catch (HttpResponseException $e) {
            $this->assertSame(503, $e->getResponse()->getStatusCode());
            $this->assertStringContainsString('Atualização incompleta', $e->getResponse()->getContent());
        }
    }

    public function test_middleware_libera_quando_ambiente_ok(): void
    {
        $this->definirPapel('servidor');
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

    // ------------------------------------------------- apply: drenagem/falha

    public function test_drenagem_sem_operacoes_entra_em_atualizando(): void
    {
        config(['unitec.atualizacao.drenagem_confirmacao_segundos' => 0]);
        $this->definirPapel('servidor');
        AmbienteEstado::concluir(AmbienteEstado::versaoLocal());

        $svc = new AtualizacaoApplyService;
        $this->chamar($svc, 'drenarServidor', '99.0.0.1', $this->storageTmp);

        $row = AmbienteEstado::ler(true);
        $this->assertSame('atualizando', $row['estado']);
        $this->assertSame('99.0.0.1', $row['versao_alvo']);
    }

    public function test_drenagem_com_venda_aberta_estoura_e_antes_da_copia_libera_o_ambiente(): void
    {
        config([
            'unitec.atualizacao.drenagem_confirmacao_segundos' => 0,
            'unitec.atualizacao.drenagem_timeout_segundos' => 1,
        ]);
        $this->definirPapel('servidor');
        AmbienteEstado::concluir(AmbienteEstado::versaoLocal());
        $caixa = $this->abrirCaixa(3);
        DB::table('pdv_vendas')->insert(['user_id' => 3, 'pdv_caixa_sessao_id' => $caixa, 'situacao' => 'A', 'created_at' => now(), 'updated_at' => now()]);

        $svc = new AtualizacaoApplyService;
        try {
            $this->chamar($svc, 'drenarServidor', '99.0.0.1', $this->storageTmp);
            $this->fail('deveria adiar por venda aberta');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('operações em andamento', $e->getMessage());
            $this->assertStringContainsString('venda(s) aberta(s)', $e->getMessage());
        }
        $this->assertSame('drenando', AmbienteEstado::ler(true)['estado']);

        // arquivos ainda intocados => volta ao normal (sem prender o cliente)
        $this->chamar($svc, 'tratarFalhaCompartilhada', $e->getMessage(), $this->storageTmp);
        $this->assertSame('ok', AmbienteEstado::ler(true)['estado']);
        $this->assertSame(AmbienteEstado::versaoLocal(), AmbienteEstado::ler(true)['versao_schema']);
    }

    public function test_falha_depois_da_copia_ou_em_recuperacao_mantem_ambiente_protegido(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::concluir(AmbienteEstado::versaoLocal());

        foreach (['copiou', 'recuperacao'] as $flag) {
            AmbienteEstado::iniciarDrenagem('99.0.0.1');
            AmbienteEstado::entrarAtualizando('99.0.0.1');

            $svc = new AtualizacaoApplyService;
            $this->prop($svc, 'estadoCompartilhadoTocado', true);
            $this->prop($svc, $flag, true);

            $this->chamar($svc, 'tratarFalhaCompartilhada', 'migrate falhou', $this->storageTmp);

            $row = AmbienteEstado::ler(true);
            $this->assertSame('falha', $row['estado'], "flag {$flag}");
            $this->assertStringContainsString('migrate falhou', (string) $row['mensagem']);
            $this->assertSame('falha', AmbienteEstado::bloqueio(1)['codigo'] ?? null);

            AmbienteEstado::concluir(AmbienteEstado::versaoLocal());
        }
    }

    public function test_falha_antes_da_copia_remove_o_marcador_local(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::marcarLocalEmCurso('99.0.0.1');

        $svc = new AtualizacaoApplyService;
        $this->chamar($svc, 'tratarFalhaCompartilhada', 'x', $this->storageTmp);
        $this->assertNull(AmbienteEstado::localEmCurso());
    }

    public function test_servidor_portal_indisponivel_ou_sem_base_nega_a_atualizacao_fail_closed(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::concluir(AmbienteEstado::versaoLocal());

        // Scratch minimo: sem tabela de empresas => nao ha como confirmar o portal => nega (nunca libera por erro).
        $svc = new AtualizacaoApplyService;
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('não autorizada pelo portal');
        $this->chamar($svc, 'prepararPapelAntesDaCopia', '99.0.0.1', $this->storageTmp);
    }

    // ------------------------------------------------------ apply: estacao

    public function test_estacao_so_acompanha_a_versao_exata_aplicada_no_servidor(): void
    {
        $this->definirPapel('estacao');
        $svc = new AtualizacaoApplyService;

        try {
            $this->chamar($svc, 'validarEstacao', '99.0.0.1', $this->storageTmp);
            $this->fail('sem estado do servidor');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Estado do servidor indisponível', $e->getMessage());
        }

        AmbienteEstado::concluir('99.0.0.1');
        AmbienteEstado::entrarAtualizando('99.0.0.2');
        try {
            $this->chamar($svc, 'validarEstacao', '99.0.0.1', $this->storageTmp);
            $this->fail('servidor atualizando');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('ainda está atualizando', $e->getMessage());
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
