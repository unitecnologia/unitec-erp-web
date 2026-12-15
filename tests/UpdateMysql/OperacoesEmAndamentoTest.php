<?php

namespace Tests\UpdateMysql;

use App\Support\Erp\Atualizacao\AmbienteEstado;
use App\Support\Erp\Atualizacao\CupomAtivo;
use App\Support\Erp\Atualizacao\OperacoesEmAndamento;
use Illuminate\Support\Facades\DB;

class OperacoesEmAndamentoTest extends ScratchMariaDbTestCase
{
    private function venda(int $user, string $situacao, $quando, ?int $caixa = null): int
    {
        return (int) DB::table('pdv_vendas')->insertGetId([
            'user_id' => $user, 'situacao' => $situacao, 'pdv_caixa_sessao_id' => $caixa,
            'created_at' => $quando, 'updated_at' => $quando,
        ]);
    }

    public function test_vazio_quando_nao_ha_nada_em_andamento(): void
    {
        $this->assertSame([], OperacoesEmAndamento::resumo());
        $this->assertTrue(OperacoesEmAndamento::aguardarVazio(1, null, 1, 0));
    }

    public function test_venda_aberta_so_deixa_de_contar_quando_o_proprio_estado_encerra_nunca_pelo_tempo(): void
    {
        $caixa = $this->abrirCaixa(1);
        $this->venda(1, 'A', now()->subMonths(3), $caixa); // aberta ha meses em caixa ainda aberto: CONTA
        $this->venda(2, 'F', now(), $caixa);                // finalizada
        $this->assertSame(['vendas_abertas' => 1], OperacoesEmAndamento::resumo(), 'tempo decorrido nao encerra operacao');

        // Caixa fechado encerra a venda aberta (estado, nao relogio).
        DB::table('pdv_caixa_sessoes')->where('id', $caixa)->update(['fechado_em' => now()]);
        $this->assertSame([], OperacoesEmAndamento::resumo());
    }

    public function test_historico_de_tentativas_e_nfce_pendente_parada_nao_seguram_a_atualizacao_e_nada_e_alterado(): void
    {
        $v = $this->venda(9, 'F', now());

        // Historico imutavel arquivado (status = o do momento do arquivamento) + NFC-e "gravada, nao confirmada" parada.
        DB::table('nfce_tentativas')->insert(['status' => 'pendente', 'created_at' => now()->subDays(60)]);
        DB::table('nfce_tentativas')->insert(['status' => 'pendente', 'created_at' => now()]);
        DB::table('pdv_venda_nfce')->insert(['pdv_venda_id' => $v, 'status' => 'pendente', 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
        DB::table('pdv_venda_nfce')->insert(['pdv_venda_id' => $v, 'status' => 'pendente', 'created_at' => now()->subMinutes(20), 'updated_at' => now()->subMinutes(20)]);

        $this->assertSame([], OperacoesEmAndamento::resumo());
        $this->assertSame([], OperacoesEmAndamento::usuariosComOperacao());
        $this->assertTrue(OperacoesEmAndamento::aguardarVazio(1, null, 1, 0), 'sem transmissao em execucao a drenagem conclui');

        // Preservacao: nenhum registro fiscal foi apagado nem alterado.
        $this->assertSame(2, DB::table('nfce_tentativas')->where('status', 'pendente')->count());
        $this->assertSame(2, DB::table('pdv_venda_nfce')->where('status', 'pendente')->count());

        // Transmissao realmente em execucao (gravada agora) volta a proteger a atualizacao e libera o operador.
        DB::table('pdv_venda_nfce')->insert(['pdv_venda_id' => $v, 'status' => 'pendente', 'created_at' => now(), 'updated_at' => now()->subSeconds(30)]);
        OperacoesEmAndamento::esquecer();
        $this->assertSame(['nfce_em_transmissao' => 1], OperacoesEmAndamento::resumo());
        $this->assertSame([9], OperacoesEmAndamento::usuariosComOperacao());
    }

    public function test_nfce_em_execucao_tef_e_pix_pendentes_contam(): void
    {
        $v = $this->venda(9, 'F', now());

        DB::table('pdv_venda_nfce')->insert(['pdv_venda_id' => $v, 'status' => 'pendente', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pdv_venda_nfce')->insert(['pdv_venda_id' => $v, 'status' => 'pendente', 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
        DB::table('pdv_venda_nfce')->insert(['pdv_venda_id' => $v, 'status' => 'autorizada', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('nfce_tentativas')->insert(['status' => 'pendente', 'created_at' => now()]);
        DB::table('tef_intencoes')->insert(['pdv_venda_id' => $v, 'status' => 'post_enviado', 'created_at' => now()->subDays(5), 'updated_at' => now()->subDays(5)]);
        DB::table('tef_intencoes')->insert(['pdv_venda_id' => $v, 'status' => 'paga', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pix_cobrancas')->insert(['status' => 'pendente', 'created_at' => now(), 'updated_at' => now()]);
        DB::table('pix_cobrancas')->insert(['status' => 'pago', 'created_at' => now(), 'updated_at' => now()]);

        $this->assertSame([
            'nfce_em_transmissao' => 1,
            'tef_em_andamento' => 1,
            'pix_pendentes' => 1,
        ], OperacoesEmAndamento::resumo());

        $this->assertSame([9], OperacoesEmAndamento::usuariosComOperacao());
        $this->assertStringContainsString('NFC-e', OperacoesEmAndamento::descrever(OperacoesEmAndamento::resumo()));
        $this->assertArrayHasKey('nfce_em_transmissao', OperacoesEmAndamento::detalhes());
    }

    public function test_pix_encerra_pelo_estado_registrado_validade_vencida_nao_conta(): void
    {
        DB::table('pix_cobrancas')->insert(['status' => 'pendente', 'expira_em' => now()->subMinute(), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame([], OperacoesEmAndamento::resumo(), 'validade vencida = o PIX nao pode mais ser pago');

        DB::table('pix_cobrancas')->insert(['status' => 'pendente', 'expira_em' => now()->addMinutes(10), 'created_at' => now(), 'updated_at' => now()]);
        $this->assertSame(['pix_pendentes' => 1], OperacoesEmAndamento::resumo());
    }

    public function test_caixa_aberto_sem_cupom_nao_segura_a_atualizacao_nem_libera_operador(): void
    {
        $this->abrirCaixa(21);
        $this->abrirCaixa(22, aberto: false);

        $this->assertSame([], OperacoesEmAndamento::usuariosComOperacao());
        $this->assertSame([], OperacoesEmAndamento::resumo());
    }

    public function test_aguardar_vazio_estoura_o_tempo_com_operacao_ativa_e_libera_quando_conclui(): void
    {
        $caixa = $this->abrirCaixa(4);
        $id = $this->venda(4, 'A', now(), $caixa);

        $chamadas = 0;
        $t0 = microtime(true);
        $ok = OperacoesEmAndamento::aguardarVazio(2, function () use (&$chamadas): void {
            $chamadas++;
        }, 1, 0);
        $this->assertFalse($ok, 'venda aberta impede a atualizacao');
        $this->assertGreaterThanOrEqual(1, $chamadas, 'batimento chamado enquanto espera');
        $this->assertGreaterThanOrEqual(1.5, microtime(true) - $t0);

        DB::table('pdv_vendas')->where('id', $id)->update(['situacao' => 'F']);
        $this->assertTrue(OperacoesEmAndamento::aguardarVazio(2, null, 1, 0));
    }

    public function test_confirmacao_pega_operacao_aberta_na_folga_apos_ficar_vazio(): void
    {
        $ok = OperacoesEmAndamento::aguardarVazio(2, function (): void {}, 1, 1);
        $this->assertTrue($ok);

        $caixa = $this->abrirCaixa(5);
        $this->venda(5, 'A', now(), $caixa);
        $this->assertFalse(OperacoesEmAndamento::aguardarVazio(1, null, 1, 1));
    }

    /** Simula uma requisicao web do operador cuja sessao tem (ou nao) cupom, passando por CupomAtivo. */
    private function requisicaoDoOperador(int $userId, array $cupom, string $sessaoId = 'sessabc'): void
    {
        $store = app('session.store');
        if (! $store->isStarted() || $store->getId() !== str_pad($sessaoId, 40, 'x')) {
            $store->setId(str_pad($sessaoId, 40, 'x'));
            $store->start();
        }
        $store->put('erp.pdv.cupom', $cupom);
        $usuario = new \App\Models\User;
        $usuario->forceFill(['id' => $userId, 'name' => 'Op '.$userId]);
        $this->actingAs($usuario); // sem gravar: o scratch nao tem tabela de usuarios
        CupomAtivo::sincronizar();
    }

    public function test_cupom_em_andamento_nao_e_encerrado_por_ociosidade_so_pelo_estado(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::concluir(AmbienteEstado::versaoLocal());
        AmbienteEstado::iniciarDrenagem('99.0.0.1');

        $this->requisicaoDoOperador(31, [['id' => 1, 'qtd' => 1]]);
        $this->assertSame(['cupons_em_andamento' => 1], OperacoesEmAndamento::resumo());
        $this->assertSame([31], OperacoesEmAndamento::usuariosComOperacao());

        // 20 minutos sem NENHUMA requisicao do operador (muito alem dos 45 s antigos): continua protegendo.
        DB::table('erp_cupons_ativos')->update(['atualizado_em' => now()->subMinutes(20)]);
        OperacoesEmAndamento::esquecer();
        $this->assertSame(['cupons_em_andamento' => 1], OperacoesEmAndamento::resumo());
        $this->assertFalse(OperacoesEmAndamento::aguardarVazio(1, null, 1, 0), 'ociosidade nao libera a atualizacao');

        // Operador conclui a venda (cupom limpo) -> marcador sai e a drenagem pode seguir.
        $this->requisicaoDoOperador(31, []);
        OperacoesEmAndamento::esquecer();
        $this->assertSame([], OperacoesEmAndamento::resumo());
        $this->assertTrue(OperacoesEmAndamento::aguardarVazio(1, null, 1, 0));
    }

    public function test_marcador_de_cupom_so_expira_quando_a_sessao_ja_nao_pode_existir(): void
    {
        $this->requisicaoDoOperador(32, [['id' => 1]], 'sessexpira');
        $this->assertSame(1, OperacoesEmAndamento::resumo()['cupons_em_andamento'] ?? 0);

        DB::table('erp_cupons_ativos')->update(['atualizado_em' => now()->subMinutes(CupomAtivo::validadeMinutos() + 1)]);
        $this->assertSame([], OperacoesEmAndamento::resumo(), 'sessao expirada: cupom em memoria nao existe mais');
    }

    public function test_logout_remove_o_marcador_do_cupom(): void
    {
        $this->requisicaoDoOperador(33, [['id' => 1]], 'sesslogout');
        $this->assertSame(1, DB::table('erp_cupons_ativos')->count());

        CupomAtivo::encerrarSessaoAtual();
        $this->assertSame(0, DB::table('erp_cupons_ativos')->count());
    }

    public function test_operador_com_cupom_segue_na_drenagem_e_sem_cupom_nao_inicia_venda_nova(): void
    {
        $this->definirPapel('servidor');
        AmbienteEstado::concluir(AmbienteEstado::versaoLocal());
        AmbienteEstado::iniciarDrenagem('99.0.0.1');

        $this->requisicaoDoOperador(34, [['id' => 1]], 'sesscom');
        $this->assertNull(AmbienteEstado::bloqueio(34), 'quem tem cupom termina a venda');
        $this->assertSame('drenando', AmbienteEstado::bloqueio(35)['codigo'] ?? null, 'sem cupom: nao inicia nada novo');
    }
}
