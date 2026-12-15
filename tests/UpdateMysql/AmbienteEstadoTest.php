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

    public function test_sem_linha_de_estado_nunca_bloqueia_instalacao_legada(): void
    {
        $this->definirPapel('estacao');
        $this->assertNull(AmbienteEstado::ler(true));
        $this->assertNull(AmbienteEstado::bloqueio());
    }

    public function test_estacao_atras_do_servidor_bloqueia_e_igual_ou_a_frente_nao(): void
    {
        $this->definirPapel('estacao');
        AmbienteEstado::concluir($this->local());
        $this->assertNull(AmbienteEstado::bloqueio(), 'mesma versao: libera');

        DB::table('erp_schema_estado')->where('id', 1)->update(['versao_schema' => '99.0.0.1']);
        AmbienteEstado::esquecer();
        $this->assertSame('versao_antiga', AmbienteEstado::bloqueio()['codigo'] ?? null, 'estacao atras do servidor');

        DB::table('erp_schema_estado')->where('id', 1)->update(['versao_schema' => '1.0.0.1']);
        AmbienteEstado::esquecer();
        $this->assertNull(AmbienteEstado::bloqueio(), 'estacao a frente: nao ha trava propria (guarda de migrations cobre)');
    }

    public function test_servidor_e_pc_unico_nunca_sao_bloqueados_nem_leem_o_banco(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::concluir('1.0.0.1');
        DB::table('erp_schema_estado')->where('id', 1)->update(['versao_schema' => '99.0.0.1']);
        AmbienteEstado::esquecer();

        $this->assertNull(AmbienteEstado::bloqueio());
    }

    public function test_estados_antigos_das_versoes_288_e_289_nao_bloqueiam_mais_ninguem(): void
    {
        foreach (['servidor', 'estacao'] as $papel) {
            $this->definirPapel($papel);
            AmbienteEstado::concluir($this->local());

            foreach (['drenando', 'atualizando', 'falha'] as $estado) {
                DB::table('erp_schema_estado')->where('id', 1)->update([
                    'estado' => $estado, 'versao_alvo' => '99.0.0.1', 'atualizado_em' => now(),
                ]);
                AmbienteEstado::esquecer();

                $this->assertNull(AmbienteEstado::bloqueio(), $papel.' em '.$estado);
            }
        }
    }

    public function test_servidor_so_anuncia_versao_com_migrations_completas(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::concluir('1.0.0.1'); // banco "antigo"

        // No scratch nao ha tabela migrations => schema nao confirmado => nao publica a versao nova.
        AmbienteEstado::sincronizarServidor();
        $this->assertSame('1.0.0.1', AmbienteEstado::ler(true)['versao_schema']);
    }

    public function test_concluir_publica_versao_e_limpa_estado_antigo(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::concluir($this->local());
        DB::table('erp_schema_estado')->where('id', 1)->update(['estado' => 'falha', 'mensagem' => 'x', 'versao_alvo' => '99.0.0.1']);
        AmbienteEstado::esquecer();

        AmbienteEstado::concluir($this->local());
        $row = AmbienteEstado::ler(true);
        $this->assertSame('ok', $row['estado']);
        $this->assertSame($this->local(), $row['versao_schema']);
        $this->assertNull($row['versao_alvo']);
        $this->assertNull($row['mensagem']);
    }

    public function test_hotfix_do_servidor_so_vale_para_a_versao_instalada(): void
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

        DB::table('erp_schema_estado')->where('id', 1)->update(['versao_schema' => '99.0.0.1']);
        AmbienteEstado::esquecer();
        $this->assertNull(AmbienteEstado::hotfixDoServidor($this->local()), 'servidor em outra versao: estacao aguarda');
    }
}
