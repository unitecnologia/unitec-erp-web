<?php

namespace App\Console\Commands;

use App\Models\LojaVirtual;
use App\Models\LojaVirtualProduto;
use App\Models\LojaVirtualTiktok;
use App\Models\LojaVirtualTiktokPublicacao;
use App\Support\TikTokShop\LojaVirtualTiktokProdutosService;
use App\Support\TikTokShop\LojaVirtualTiktokPublicacaoService;
use App\Support\TikTokShop\TiktokNfeEnvioService;
use App\Support\TikTokShop\TiktokRepassesService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Rotina por minuto das lojas virtuais TikTok conectadas: 1º importa os pedidos novos/alterados (e reserva o
 * estoque no Monitor de Pedidos) e só depois envia à TikTok os preços/estoques que mudaram.
 *
 * - Sem loja TikTok ativa e conectada: UMA consulta local e encerra (nenhum serviço é montado, sem rede).
 * - Rotina automática (a cada minuto): olha só os produtos vinculados com sinal de alteração desde a
 *   última rodada; sem alterações não há requisição à TikTok nem gravação (ver `sincronizarAlteracoes`).
 * - `--completa` (ou `--forcar`) confere todos os produtos vinculados, como o botão da tela.
 */
class TiktokSyncProdutosCommand extends Command
{
    protected $signature = 'tiktok:sync-produtos {--loja= : ID da loja virtual} {--completa : confere todos os produtos vinculados} {--forcar : reenvia SKUs com erro recente (implica --completa)} {--repasses : consulta os repasses financeiros agora, sem esperar o intervalo}';

    protected $description = 'TikTok Shop: importa pedidos novos/alterados e sincroniza preço e estoque dos produtos vinculados (somente alterações)';

    /**
     * IDs das lojas TikTok Shop ativas e conectadas (uma consulta local). Falha de banco = nenhuma loja.
     *
     * @return list<int>
     */
    public static function lojasConectadasIds(?int $lojaId = null, ?int $limite = 50): array
    {
        try {
            return DB::table('lojas_virtuais as l')
                ->join('loja_virtual_tiktok as t', 't.loja_virtual_id', '=', 'l.id')
                ->where('l.plataforma', LojaVirtual::PLATAFORMA_TIKTOK_SHOP)
                ->where('l.ativo', true)
                ->where('t.status', LojaVirtualTiktok::STATUS_CONECTADA)
                ->whereNotNull('t.shop_id')
                ->when($lojaId, static fn ($q, $id) => $q->where('l.id', (int) $id))
                ->orderBy('l.id')
                ->when($limite, static fn ($q, $n) => $q->limit((int) $n))
                ->pluck('l.id')
                ->map(static fn ($id): int => (int) $id)
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    public function handle(): int
    {
        // Primeira e única checagem antes de qualquer outra coisa: sem loja conectada, encerra aqui.
        $ids = self::lojasConectadasIds($this->option('loja') ? (int) $this->option('loja') : null);

        if ($ids === []) {
            return self::SUCCESS;
        }

        $lojas = LojaVirtual::query()->whereKey($ids)->orderBy('id')->get();

        // Estoque/preço só para lojas com produto vinculado (uma consulta de ids); a importação de pedidos não depende disso.
        $comVinculo = LojaVirtualProduto::query()
            ->whereIn('loja_virtual_id', $ids)
            ->whereNotNull('externo_sku_id')
            ->distinct()
            ->pluck('loja_virtual_id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $servico = app(LojaVirtualTiktokProdutosService::class);
        $publicacao = app(LojaVirtualTiktokPublicacaoService::class);
        $completa = (bool) $this->option('completa') || (bool) $this->option('forcar');

        foreach ($lojas as $loja) {
            // 1) Pedidos e reservas ANTES do estoque: o estoque enviado já desconta o que acabou de ser vendido.
            try {
                $pedidos = $servico->importarPedidos($loja);
            } catch (\Throwable $e) {
                $pedidos = ['ok' => false, 'message' => 'Falha ao importar pedidos: '.mb_substr($e->getMessage(), 0, 200), 'data' => []];
            }

            // Rodada sem novidade: nenhuma linha no log (roda a cada minuto).
            if (! $pedidos['ok'] || (int) ($pedidos['data']['novidades'] ?? 0) > 0) {
                $this->line('['.now()->format('d/m H:i').'] #'.$loja->id.' '.$loja->nome.' (pedidos): '.$pedidos['message']);
            }

            // 1b) Envio da NF-e (modelo 55 autorizada) à TikTok: só com pedidos importados e NF-e pendente/aguardando
            // confirmação; sem trabalho não faz requisição. Falha aqui nunca interrompe o estoque.
            if ($pedidos['ok']) {
                try {
                    $nfe = app(TiktokNfeEnvioService::class)->processar($loja);

                    if (! $nfe['ok'] || (int) ($nfe['data']['novidades'] ?? 0) > 0) {
                        $this->line('['.now()->format('d/m H:i').'] #'.$loja->id.' '.$loja->nome.' (nfe): '.$nfe['message']);
                    }
                } catch (\Throwable $e) {
                    $this->line('['.now()->format('d/m H:i').'] #'.$loja->id.' '.$loja->nome.' (nfe): falha: '.mb_substr($e->getMessage(), 0, 200));
                }
            }

            // 2) Preço e estoque dos produtos vinculados.
            if (in_array((int) $loja->id, $comVinculo, true)) {
                $r = $completa
                    ? $servico->sincronizar($loja, (bool) $this->option('forcar'))
                    : $servico->sincronizarAlteracoes($loja);

                if ($completa || (($r['data']['candidatos'] ?? null) !== 0)) {
                    $this->line('['.now()->format('d/m H:i').'] #'.$loja->id.' '.$loja->nome.': '.$r['message']);
                }
            }

            // Produtos publicados pelo ERP e ainda "Em análise": consulta a situação (poucas chamadas, espaçadas).
            $intervalo = max(1, (int) config('tiktok.sync_situacao_minutos', 10));

            if (LojaVirtualTiktokPublicacao::query()->where('loja_virtual_id', $loja->id)->where('situacao', LojaVirtualTiktokPublicacao::EM_ANALISE)->exists()
                && Cache::add('tiktok:situacao:'.$loja->id, 1, now()->addMinutes($intervalo))) {
                $this->line('   publicacao: '.$publicacao->atualizarSituacoes($loja)['message']);
            }

            // Repasses financeiros (Etapa 5.1): so consulta e armazena, a cada 3 h (controle em cache dentro do servico);
            // fora do intervalo nao faz requisicao. Falha aqui nunca interrompe as demais rotinas.
            try {
                $repasses = app(TiktokRepassesService::class)->processar($loja, (bool) $this->option('repasses'));

                if (! $repasses['ok'] || (int) ($repasses['data']['novidades'] ?? 0) > 0 || (int) ($repasses['data']['atualizados'] ?? 0) > 0) {
                    $this->line('['.now()->format('d/m H:i').'] #'.$loja->id.' '.$loja->nome.' (repasses): '.$repasses['message']);
                }
            } catch (\Throwable $e) {
                $this->line('['.now()->format('d/m H:i').'] #'.$loja->id.' '.$loja->nome.' (repasses): falha: '.mb_substr($e->getMessage(), 0, 200));
            }
        }

        return self::SUCCESS;
    }
}
