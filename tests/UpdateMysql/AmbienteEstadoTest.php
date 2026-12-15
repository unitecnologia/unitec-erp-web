<?php

namespace Tests\UpdateMysql;

use App\Support\Erp\Atualizacao\AmbienteEstado;
use Illuminate\Support\Facades\DB;

class AmbienteEstadoTest extends ScratchMariaDbTestCase
{
    private function local(): string
    {
        return AmbienteEstado::versaoLocal();
    }

    private function novaVenda(int $userId, string $situacao = 'A', ?string $atualizadoEm = null): int
    {
        return (int) DB::table('pdv_vendas')->insertGetId([
            'user_id' => $userId,
            'situacao' => $situacao,
            'created_at' => $atualizadoEm ?? now(),
            'updated_at' => $atualizadoEm ?? now(),
        ]);
    }

    public function test_sem_linha_de_estado_nunca_bloqueia_instalacao_legada(): void
    {
        $this->definirPapel('estacao');
        $this->assertNull(AmbienteEstado::ler(true));
        $this->assertNull(AmbienteEstado::bloqueio(1));
        $this->assertTrue(AmbienteEstado::tarefasLiberadas());
    }

    public function test_versao_do_codigo_diferente_do_banco_bloqueia_estacao(): void
    {
        $this->definirPapel('estacao');
        AmbienteEstado::concluir($this->local());
        $this->assertNull(AmbienteEstado::bloqueio(1), 'mesma versao: libera');

        DB::table('erp_schema_estado')->where('id', 1)->update(['versao_schema' => '99.0.0.1']);
        AmbienteEstado::esquecer();
        $this->assertSame('versao_antiga', AmbienteEstado::bloqueio(1)['codigo'] ?? null, 'estacao atras do servidor');

        DB::table('erp_schema_estado')->where('id', 1)->update(['versao_schema' => '1.0.0.1']);
        AmbienteEstado::esquecer();
        $this->assertSame('versao_nova', AmbienteEstado::bloqueio(1)['codigo'] ?? null, 'codigo a frente do banco');
    }

    public function test_servidor_com_arquivos_novos_so_e_liberado_apos_migrations_completas(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::concluir('1.0.0.1'); // banco "antigo"
        // No scratch nao ha tabela migrations => schema nao confirmado => continua protegido.
        $this->assertSame('versao_nova', AmbienteEstado::bloqueio(1)['codigo'] ?? null);

        AmbienteEstado::sincronizarServidor();
        $this->assertSame('1.0.0.1', AmbienteEstado::ler(true)['versao_schema'], 'nao anuncia versao com migration pendente');
    }

    public function test_drenagem_pausa_novas_operacoes_mas_deixa_terminar_as_em_andamento(): void
    {
        $this->definirPapel('estacao');
        AmbienteEstado::concluir($this->local());
        $caixa = $this->abrirCaixa(7);
        DB::table('pdv_vendas')->insert(['user_id' => 7, 'situacao' => 'A', 'pdv_caixa_sessao_id' => $caixa, 'created_at' => now(), 'updated_at' => now()]);

        AmbienteEstado::iniciarDrenagem('99.0.0.1');

        $this->assertSame('drenando', AmbienteEstado::bloqueio(8)['codigo'] ?? null, 'usuario sem operacao e pausado');
        $this->assertNull(AmbienteEstado::bloqueio(7), 'usuario com venda aberta termina o que estava fazendo');
        $this->assertFalse(AmbienteEstado::tarefasLiberadas(), 'agenda global pausada na drenagem');
    }

    public function test_apis_respeitam_a_protecao_contra_novas_operacoes_na_drenagem(): void
    {
        $this->definirPapel('estacao');
        AmbienteEstado::concluir($this->local());
        AmbienteEstado::iniciarDrenagem('99.0.0.1');

        $chamar = function (string $metodo, string $uri): ?array {
            app()->instance('request', \Illuminate\Http\Request::create('/'.$uri, $metodo));

            return AmbienteEstado::bloqueio(null, api: true);
        };

        // Abrem operacao nova: barradas (503 + Retry-After no middleware; apps mantem a fila e reenviam).
        foreach ([
            'api/v1/mesas/lancamentos',
            'api/v1/forca-vendas/sync/push',
            'api/v1/vendas-internas/sync/push',
            'api/v1/entregas/sync/push',
            'api/v1/forca-vendas/pix',
            'api/v1/unitec-os/ordens',
        ] as $uri) {
            $this->assertSame('drenando', $chamar('POST', $uri)['codigo'] ?? null, $uri);
        }

        // Concluem/consultam trabalho existente: seguem.
        foreach ([
            ['GET', 'api/v1/mesas/lancamentos'],
            ['GET', 'api/v1/forca-vendas/sync/pull'],
            ['POST', 'api/v1/pdv/retorno'],
            ['POST', 'api/v1/forca-vendas/webhooks/mercadopago'],
            ['POST', 'api/webhooks/ailos'],
            ['POST', 'api/v1/forca-vendas/pix/10/cancelar'],
            ['POST', 'api/v1/unitec-os/ordens/5/fotos'],
            ['PUT', 'api/v1/unitec-os/ordens/5'],
            ['POST', 'api/v1/forca-vendas/orders/abc/edicao/unlock'],
        ] as [$metodo, $uri]) {
            $this->assertNull($chamar($metodo, $uri), $metodo.' '.$uri);
        }

        // Drenagem abandonada nao prende os apps.
        DB::table('erp_schema_estado')->where('id', 1)->update(['atualizado_em' => now()->subMinutes(10)]);
        AmbienteEstado::esquecer();
        $this->assertNull($chamar('POST', 'api/v1/mesas/lancamentos'));
    }

    public function test_drenagem_abandonada_nao_prende_o_ambiente(): void
    {
        $this->definirPapel('estacao');
        AmbienteEstado::concluir($this->local());
        AmbienteEstado::iniciarDrenagem('99.0.0.1');
        DB::table('erp_schema_estado')->where('id', 1)->update(['atualizado_em' => now()->subMinutes(10)]);
        AmbienteEstado::esquecer();

        $this->assertNull(AmbienteEstado::bloqueio(8));
        $this->assertTrue(AmbienteEstado::tarefasLiberadas());
    }

    public function test_atualizando_e_falha_protegem_tudo_inclusive_api(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::concluir($this->local());

        AmbienteEstado::entrarAtualizando('99.0.0.1');
        $this->assertSame('atualizando', AmbienteEstado::bloqueio(1)['codigo'] ?? null);
        $this->assertSame('atualizando', AmbienteEstado::bloqueio(null, api: true)['codigo'] ?? null);
        $this->assertTrue(AmbienteEstado::protegido());

        AmbienteEstado::falhar('migrate quebrou');
        $this->assertSame('falha', AmbienteEstado::bloqueio(1)['codigo'] ?? null);
        $this->assertTrue(AmbienteEstado::protegido(), 'falha parcial mantem protegido ate a recuperacao');
        $this->assertFalse(AmbienteEstado::tarefasLiberadas());

        AmbienteEstado::concluir($this->local());
        $this->assertNull(AmbienteEstado::bloqueio(1));
        $this->assertFalse(AmbienteEstado::protegido());
        $this->assertTrue(AmbienteEstado::tarefasLiberadas());
    }

    public function test_cancelar_drenagem_libera_sem_trocar_versao(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::concluir($this->local());
        AmbienteEstado::iniciarDrenagem('99.0.0.1');
        AmbienteEstado::cancelarDrenagem('adiada');

        $row = AmbienteEstado::ler(true);
        $this->assertSame('ok', $row['estado']);
        $this->assertSame($this->local(), $row['versao_schema']);
        $this->assertNull($row['versao_alvo']);
    }

    public function test_marcador_local_incompleto_bloqueia_somente_este_pc(): void
    {
        $this->definirPapel('estacao');
        AmbienteEstado::concluir($this->local());
        $this->assertNull(AmbienteEstado::bloqueio(1));

        AmbienteEstado::marcarLocalEmCurso('99.0.0.1');
        $this->assertSame('local_incompleto', AmbienteEstado::bloqueio(1)['codigo'] ?? null);

        AmbienteEstado::limparLocalEmCurso();
        $this->assertNull(AmbienteEstado::bloqueio(1));
    }

    public function test_hotfix_do_servidor_so_vale_para_a_versao_instalada_e_estado_ok(): void
    {
        $this->definirPapel('estacao');
        $this->assertNull(AmbienteEstado::hotfixDoServidor($this->local()), 'sem linha');

        AmbienteEstado::concluir($this->local());
        $this->assertSame(0, AmbienteEstado::hotfixDoServidor($this->local())['revisao'], 'servidor sem hotfix');

        DB::table('erp_schema_estado')->where('id', 1)->update([
            'hotfix_versao_base' => $this->local(), 'hotfix_revisao' => 3,
            'hotfix_id' => $this->local().'-hf3', 'hotfix_sha256' => str_repeat('a', 64),
        ]);
        AmbienteEstado::esquecer();
        $hf = AmbienteEstado::hotfixDoServidor($this->local());
        $this->assertSame(3, $hf['revisao']);
        $this->assertSame(str_repeat('a', 64), $hf['sha256']);

        DB::table('erp_schema_estado')->where('id', 1)->update(['hotfix_versao_base' => '1.0.0.1']);
        AmbienteEstado::esquecer();
        $this->assertSame(0, AmbienteEstado::hotfixDoServidor($this->local())['revisao'], 'hotfix de outra versao base nao vale');

        AmbienteEstado::entrarAtualizando('99.0.0.1');
        $this->assertNull(AmbienteEstado::hotfixDoServidor($this->local()), 'servidor atualizando: estacao aguarda');
    }

    public function test_garantir_tabela_e_idempotente(): void
    {
        AmbienteEstado::garantirTabela();
        AmbienteEstado::garantirTabela();
        $this->assertTrue(AmbienteEstado::tabelaExiste());
    }
}
