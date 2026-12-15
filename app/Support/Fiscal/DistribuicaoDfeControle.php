<?php

namespace App\Support\Fiscal;

use App\Models\DfeDistribuicaoControle;
use App\Models\Empresa;
use App\Models\VendasParametro;
use App\Support\Erp\ErpTimezone;
use Illuminate\Support\Facades\DB;
use Unitec\FiscalEngine\Exception\FiscalEngineException;

/**
 * Ponto único de passagem das consultas à Distribuição DF-e (NT 2014.002).
 *
 * Toda chamada à SEFAZ (F2, F3, F4 e recuperação de XML) passa por {@see self::executar()}, que,
 * por CNPJ + ambiente fiscal (tabela dfe_distribuicao_controle):
 *  1. impede consultas simultâneas (trava no banco, vale entre terminais);
 *  2. recusa localmente durante a espera de 1 hora / bloqueio 656, sem chamar a SEFAZ nem renovar prazo;
 *  3. aplica o limite de 20 consultas/hora por chave/NSU;
 *  4. registra o bloqueio quando a SEFAZ devolve a rejeição 656 de fato.
 */
final class DistribuicaoDfeControle
{
    /**
     * Validade da trava. Cada chamada à SEFAZ tem no máximo 90 s (timeout do cURL) e a trava é
     * renovada antes e depois de cada chamada do lote; a validade só serve para recuperar de
     * um processo que morreu no meio da consulta.
     */
    private const TRAVA_SEGUNDOS = 150;

    /** @var array<int, int> id do controle => nível de aninhamento da trava nesta requisição */
    private static array $niveis = [];

    /** @var array<int, string> id do controle => valor atual de consulta_lock_ate gravado por ESTA requisição */
    private static array $valores = [];

    /**
     * @template T
     *
     * @param  string  $tipo  DistribuicaoDfeConfig::TIPO_NSU ou TIPO_CHAVE
     * @param  callable(DfeDistribuicaoControle): T  $consulta
     * @return T
     */
    public static function executar(Empresa $empresa, VendasParametro $parametros, string $tipo, callable $consulta): mixed
    {
        $controle = DistribuicaoDfeConfig::controle($empresa, $parametros);
        $id = (int) $controle->getKey();

        if (! isset(self::$niveis[$id])) {
            self::adquirirTrava($id);
        }

        self::$niveis[$id] = (self::$niveis[$id] ?? 0) + 1;

        try {
            // Com a trava em mãos, lê o estado mais recente (outro terminal pode ter avançado o NSU).
            $controle->refresh();

            DistribuicaoDfeConfig::validarBloqueioSefaz($controle, $tipo);

            if ($tipo === DistribuicaoDfeConfig::TIPO_CHAVE) {
                DistribuicaoDfeConfig::validarLimitePontual($controle);
                DistribuicaoDfeConfig::registrarConsultaPontual($controle);
            }

            try {
                return $consulta($controle);
            } catch (FiscalEngineException $exception) {
                if ($exception->sefazCodigo !== DistribuicaoDfeMensagens::CSTAT_CONSUMO_INDEVIDO) {
                    throw $exception;
                }

                // 656 de fato: bloqueio de 1 hora para o CNPJ neste ambiente. O NSU local não é alterado.
                DistribuicaoDfeConfig::registrarBloqueioConsumoIndevido($controle);
                $controle->refresh();

                throw new FiscalEngineException(
                    trim(
                        DistribuicaoDfeMensagens::consumoIndevido()
                        . ' '
                        . DistribuicaoDfeMensagens::mensagemProximaTentativa($controle->bloqueado_ate),
                    ),
                    DistribuicaoDfeMensagens::CSTAT_CONSUMO_INDEVIDO,
                    $exception->sefazMotivo,
                    $exception,
                    $exception->sefazUltNsu,
                );
            }
        } finally {
            self::$niveis[$id]--;

            if (self::$niveis[$id] <= 0) {
                unset(self::$niveis[$id]);
                self::liberarTrava($id);
            }
        }
    }

    /**
     * Estende a trava durante laços longos. Só renova se a trava ainda é desta requisição:
     * se expirou e outro processo assumiu, aborta antes de qualquer nova chamada à SEFAZ.
     */
    public static function renovarTrava(DfeDistribuicaoControle $controle): void
    {
        $id = (int) $controle->getKey();
        $atual = self::$valores[$id] ?? null;
        $novo = ErpTimezone::toLocal()->addSeconds(self::TRAVA_SEGUNDOS)->format('Y-m-d H:i:s');

        $minha = $atual !== null
            ? DB::table('dfe_distribuicao_controle')->where('id', $id)->where('consulta_lock_ate', $atual)
            : null;

        // Mesmo segundo do valor atual: o UPDATE não altera linha alguma, então só confere que a trava segue minha.
        $renovou = $minha !== null && ($novo === $atual ? $minha->exists() : $minha->update(['consulta_lock_ate' => $novo]) === 1);

        if (! $renovou) {
            throw new FiscalEngineException(
                'A trava da consulta à SEFAZ foi perdida (consulta muito demorada). Nada foi gravado após esse ponto; tente novamente.',
                DistribuicaoDfeMensagens::CODIGO_EM_ANDAMENTO,
            );
        }

        self::$valores[$id] = $novo;
    }

    private static function adquirirTrava(int $id): void
    {
        $agora = ErpTimezone::toLocal();
        $valor = $agora->copy()->addSeconds(self::TRAVA_SEGUNDOS)->format('Y-m-d H:i:s');

        // Atômico no banco: só uma requisição (de qualquer terminal) consegue trocar a trava vencida/livre.
        $obtida = DB::table('dfe_distribuicao_controle')
            ->where('id', $id)
            ->where(function ($query) use ($agora): void {
                $query->whereNull('consulta_lock_ate')
                    ->orWhere('consulta_lock_ate', '<', $agora->format('Y-m-d H:i:s'));
            })
            ->update(['consulta_lock_ate' => $valor]);

        if ($obtida === 0) {
            throw new FiscalEngineException(
                DistribuicaoDfeMensagens::consultaEmAndamento(),
                DistribuicaoDfeMensagens::CODIGO_EM_ANDAMENTO,
            );
        }

        self::$valores[$id] = $valor;
    }

    /** Libera SÓ a trava que esta requisição gravou: se venceu e outro assumiu, não mexe na dele. */
    private static function liberarTrava(int $id): void
    {
        $valor = self::$valores[$id] ?? null;
        unset(self::$valores[$id]);

        if ($valor === null) {
            return;
        }

        DB::table('dfe_distribuicao_controle')
            ->where('id', $id)
            ->where('consulta_lock_ate', $valor)
            ->update(['consulta_lock_ate' => null]);
    }
}
