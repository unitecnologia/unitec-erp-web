<?php

namespace App\Support\Erp\Atualizacao;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Operacoes que NAO podem ser interrompidas por migrate/copia de arquivos:
 * vendas abertas em caixa aberto, NFC-e em transmissao, TEF e PIX aguardando retorno.
 *
 * Regra: uma operacao so deixa de contar quando o PROPRIO ESTADO dela encerra
 * (venda finalizada/cancelada, caixa fechado, NFC-e autorizada/rejeitada, TEF concluido,
 * PIX pago ou com validade vencida). Tempo decorrido sozinho NAO encerra venda, TEF nem PIX: registro
 * antigo ainda pendente continua protegendo a atualizacao e aparece no diagnostico
 * (unitec:schema-estado operacoes) para o operador resolver.
 *
 * Excecao deliberada, so para NFC-e: so conta a transmissao REALMENTE em execucao (registro pendente
 * gravado dentro da janela de uma requisicao SEFAZ). NFC-e pendente parada ("gravada, nao confirmada",
 * aguardando F5) e o historico nfce_tentativas nao seguram a atualizacao e NUNCA sao alterados ou apagados.
 *
 * Observacao: o PDV web monta o cupom na sessao do navegador e so grava a venda ao finalizar. Esse cupom
 * sem registro e coberto pelo marcador compartilhado de CupomAtivo (cupons_em_andamento): ele entra quando
 * o cupom ganha item e sai quando e finalizado/limpo/encerrado. Ociosidade NAO encerra cupom; so deixa de
 * valer o marcador cuja sessao ja nao existe mais (CupomAtivo::validadeMinutos).
 */
final class OperacoesEmAndamento
{
    /** @var array<string, bool> */
    private static array $colunas = [];

    /** @var list<int>|null */
    private static ?array $usuariosMemo = null;

    private static float $usuariosMemoEm = 0.0;

    /**
     * @return array<string, int> categoria => quantidade (so as > 0)
     */
    public static function resumo(): array
    {
        $out = [];
        foreach (self::categorias() as $nome => $fabrica) {
            $q = $fabrica();
            if ($q === null) {
                continue;
            }
            try {
                $n = (int) $q->count();
            } catch (Throwable) {
                // Nao conseguir consultar nao pode liberar a atualizacao: conta como pendente.
                $n = 1;
            }
            if ($n > 0) {
                $out[$nome] = $n;
            }
        }

        return $out;
    }

    public static function total(): int
    {
        return array_sum(self::resumo());
    }

    /**
     * Diagnostico para o operador: por categoria, quantidade e o registro mais antigo ainda em andamento.
     *
     * @return array<string, array{quantidade: int, mais_antigo_id: int|string|null, mais_antigo_desde: string|null}>
     */
    public static function detalhes(): array
    {
        $out = [];
        $colunaData = [
            'vendas_abertas' => ['v.id', 'v.created_at'],
            'nfce_em_transmissao' => ['pdv_venda_nfce.id', 'pdv_venda_nfce.updated_at'],
            'tef_em_andamento' => ['tef_intencoes.id', 'tef_intencoes.updated_at'],
            'pix_pendentes' => ['pix_cobrancas.id', 'pix_cobrancas.created_at'],
            'cupons_em_andamento' => ['erp_cupons_ativos.sessao', 'erp_cupons_ativos.atualizado_em'],
        ];

        foreach (self::categorias() as $nome => $fabrica) {
            $q = $fabrica();
            if ($q === null) {
                continue;
            }
            try {
                $n = (int) (clone $q)->count();
                if ($n === 0) {
                    continue;
                }
                [$idCol, $dataCol] = $colunaData[$nome];
                $primeiro = (clone $q)->orderBy($dataCol)->first([$idCol.' as id', $dataCol.' as desde']);
                $out[$nome] = [
                    'quantidade' => $n,
                    'mais_antigo_id' => $primeiro->id ?? null,
                    'mais_antigo_desde' => isset($primeiro->desde) ? (string) $primeiro->desde : null,
                ];
            } catch (Throwable) {
                $out[$nome] = ['quantidade' => 1, 'mais_antigo_id' => null, 'mais_antigo_desde' => null];
            }
        }

        return $out;
    }

    /**
     * Usuarios que podem terminar o que estavam fazendo durante a drenagem:
     *  - quem tem operacao registrada no banco (venda aberta, NFC-e/TEF pendentes da sua venda);
     *  - quem tem cupom em montagem no PDV (marcador compartilhado de CupomAtivo).
     *
     * @return list<int>
     */
    public static function usuariosComOperacao(): array
    {
        if (self::$usuariosMemo !== null && (microtime(true) - self::$usuariosMemoEm) < 5.0) {
            return self::$usuariosMemo;
        }

        $ids = [];
        try {
            foreach (self::categoriasComVenda() as $q) {
                $ids = array_merge($ids, $q->distinct()->pluck('v.user_id')->all());
            }

            $cupons = self::cuponsEmAndamento();
            if ($cupons !== null) {
                $ids = array_merge($ids, $cupons->distinct()->pluck('user_id')->all());
            }
        } catch (Throwable) {
            // sem lista: ninguem e "liberado"; a drenagem continua valendo para todos
        }

        self::$usuariosMemo = array_values(array_unique(array_map('intval', array_filter($ids))));
        self::$usuariosMemoEm = microtime(true);

        return self::$usuariosMemo;
    }

    /**
     * Espera ate zerar ou estourar o tempo. O chamador mantem o batimento e a mensagem.
     *
     * Zerar = nenhuma operacao registrada e nenhum cupom em andamento. Tempo sem requisicao nao conta.
     *
     * @param  callable(array<string, int>): void|null  $aoAguardar
     * @return bool true = nada em andamento
     */
    public static function aguardarVazio(
        int $timeoutSegundos,
        ?callable $aoAguardar = null,
        int $intervaloSegundos = 4,
        int $confirmacaoSegundos = 5,
    ): bool {
        $limite = time() + max(0, $timeoutSegundos);

        while (true) {
            $resumo = self::resumo();

            if ($resumo === []) {
                if ($confirmacaoSegundos <= 0) {
                    return true;
                }

                // Requisicao que ja passou pelo bloqueio pode ainda estar abrindo uma venda: confirma depois da folga.
                sleep($confirmacaoSegundos);
                if (self::resumo() === []) {
                    return true;
                }

                continue;
            }
            if (time() >= $limite) {
                return false;
            }
            if ($aoAguardar !== null) {
                $aoAguardar($resumo);
            }
            sleep($intervaloSegundos);
        }
    }

    public static function descrever(array $resumo): string
    {
        $rotulos = [
            'vendas_abertas' => 'venda(s) aberta(s) em caixa aberto',
            'nfce_em_transmissao' => 'NFC-e em transmissão',
            'tef_em_andamento' => 'pagamento(s) TEF em andamento',
            'pix_pendentes' => 'PIX aguardando pagamento',
            'cupons_em_andamento' => 'cupom(ns) em andamento no PDV',
        ];

        $partes = [];
        foreach ($resumo as $k => $n) {
            $partes[] = $n.' '.($rotulos[$k] ?? $k);
        }

        return implode(', ', $partes);
    }

    public static function esquecer(): void
    {
        self::$usuariosMemo = null;
        self::$usuariosMemoEm = 0.0;
        self::$colunas = [];
    }

    // ------------------------------------------------------------------ internos

    /**
     * @return array<string, callable(): ?Builder>
     */
    private static function categorias(): array
    {
        return [
            'vendas_abertas' => static fn (): ?Builder => self::tem('pdv_vendas', 'situacao')
                && self::tem('pdv_vendas', 'pdv_caixa_sessao_id')
                && self::tem('pdv_caixa_sessoes', 'fechado_em')
                ? DB::table('pdv_vendas as v')
                    ->join('pdv_caixa_sessoes as s', 's.id', '=', 'v.pdv_caixa_sessao_id')
                    ->where('v.situacao', 'A')->whereNull('s.fechado_em')
                : null,
            // nfce_tentativas NAO entra aqui: e historico imutavel (copia de registros antigos arquivados quando a
            // chave/XML muda); o "status" dela e o do momento do arquivamento, nunca uma transmissao em curso.
            'nfce_em_transmissao' => static fn (): ?Builder => self::nfceEmTransmissao(),
            'tef_em_andamento' => static fn (): ?Builder => self::tem('tef_intencoes', 'status')
                ? DB::table('tef_intencoes')->whereIn('status', ['criada', 'post_enviado', 'pendente'])
                : null,
            // PIX encerra quando e pago/cancelado OU quando a validade registrada (expira_em) vence.
            'pix_pendentes' => static fn (): ?Builder => self::tem('pix_cobrancas', 'status')
                ? DB::table('pix_cobrancas')->where('status', 'pendente')
                    ->when(self::tem('pix_cobrancas', 'expira_em'), static function (Builder $q): void {
                        $q->where(static function (Builder $w): void {
                            $w->whereNull('expira_em')->orWhere('expira_em', '>', now());
                        });
                    })
                : null,
            'cupons_em_andamento' => static fn (): ?Builder => self::cuponsEmAndamento(),
        ];
    }

    /**
     * NFC-e com transmissao REALMENTE em execucao. O envio e uma unica requisicao com timeout curto (SOAP 60 s,
     * conexao 30 s, mais a consulta da chave): um registro "pendente" sem nenhuma gravacao ha mais que a janela
     * nao tem requisicao viva — e o estado de repouso "gravada, nao confirmada" que espera o operador transmitir
     * de novo (F5). Esse registro NAO e alterado nem apagado; so deixa de segurar a atualizacao.
     */
    private static function nfceEmTransmissao(): ?Builder
    {
        if (! self::tem('pdv_venda_nfce', 'status')) {
            return null;
        }

        return DB::table('pdv_venda_nfce')->where('status', 'pendente')
            ->when(self::tem('pdv_venda_nfce', 'updated_at'), static function (Builder $q): void {
                $q->where('updated_at', '>', now()->subSeconds(self::janelaTransmissaoSegundos()));
            });
    }

    /** Janela (s) em que um registro pendente ainda pode ter uma transmissao viva. */
    public static function janelaTransmissaoSegundos(): int
    {
        return max(60, (int) config('unitec.atualizacao.nfce_em_execucao_segundos', 300));
    }

    /** Cupons em montagem no PDV cuja sessao ainda existe (ver CupomAtivo::validadeMinutos). */
    private static function cuponsEmAndamento(): ?Builder
    {
        if (! self::tem(CupomAtivo::TABELA, 'sessao')) {
            return null;
        }

        return DB::table(CupomAtivo::TABELA)
            ->where('atualizado_em', '>', now()->subMinutes(CupomAtivo::validadeMinutos()));
    }

    /**
     * Consultas ligadas a uma venda do PDV (alias v = venda), para descobrir o operador.
     *
     * @return list<Builder>
     */
    private static function categoriasComVenda(): array
    {
        $qs = [];

        if (self::tem('pdv_vendas', 'situacao') && self::tem('pdv_vendas', 'pdv_caixa_sessao_id') && self::tem('pdv_caixa_sessoes', 'fechado_em')) {
            $qs[] = DB::table('pdv_vendas as v')
                ->join('pdv_caixa_sessoes as s', 's.id', '=', 'v.pdv_caixa_sessao_id')
                ->where('v.situacao', 'A')->whereNull('s.fechado_em');
        }
        if (self::tem('pdv_venda_nfce', 'pdv_venda_id') && self::tem('pdv_venda_nfce', 'status')) {
            $qs[] = DB::table('pdv_venda_nfce as x')->join('pdv_vendas as v', 'v.id', '=', 'x.pdv_venda_id')
                ->where('x.status', 'pendente')
                ->when(self::tem('pdv_venda_nfce', 'updated_at'), static function (Builder $q): void {
                    $q->where('x.updated_at', '>', now()->subSeconds(self::janelaTransmissaoSegundos()));
                });
        }
        if (self::tem('tef_intencoes', 'pdv_venda_id') && self::tem('tef_intencoes', 'status')) {
            $qs[] = DB::table('tef_intencoes as x')->join('pdv_vendas as v', 'v.id', '=', 'x.pdv_venda_id')
                ->whereIn('x.status', ['criada', 'post_enviado', 'pendente']);
        }

        return $qs;
    }

    private static function tem(string $tabela, string $coluna): bool
    {
        $k = $tabela.'.'.$coluna;
        if (! array_key_exists($k, self::$colunas)) {
            try {
                self::$colunas[$k] = Schema::hasTable($tabela) && Schema::hasColumn($tabela, $coluna);
            } catch (Throwable) {
                self::$colunas[$k] = false;
            }
        }

        return self::$colunas[$k];
    }
}
