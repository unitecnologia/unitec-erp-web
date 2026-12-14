<?php

namespace App\Console\Commands;

use App\Models\LojaVirtual;
use App\Support\MercadoLivre\MeliApiClient;
use App\Support\MercadoLivre\MeliOrderIngestService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MeliSyncOrdersCommand extends Command
{
    protected $signature = 'erp:meli-sync-orders {--empresa= : ID da empresa} {--limit=30}';

    protected $description = 'Busca pedidos recentes do Mercado Livre das lojas virtuais conectadas (útil para clientes sem webhook público)';

    public function handle(MeliApiClient $api, MeliOrderIngestService $ingest): int
    {
        $empresaId = $this->option('empresa');
        $limit = max(1, min(50, (int) $this->option('limit')));

        $query = LojaVirtual::query()
            ->where('plataforma', LojaVirtual::PLATAFORMA_MERCADO_LIVRE)
            ->where('ativo', true)
            ->whereHas('meli', static fn ($q) => $q->whereNotNull('access_token'))
            ->with(['meli', 'empresa']);

        if (filled($empresaId)) {
            $query->where('empresa_id', (int) $empresaId);
        }

        $lojas = $query->get();

        if ($lojas->isEmpty()) {
            $this->warn('Nenhuma loja virtual com Mercado Livre conectado.');

            return self::SUCCESS;
        }

        $imported = 0;

        foreach ($lojas as $loja) {
            $meli = $loja->meli;
            $token = $api->accessTokenFor($meli);

            if ($token === null) {
                $this->warn("Loja {$loja->id} (empresa {$loja->empresa_id}): token indisponível.");

                continue;
            }

            $sellerId = trim((string) $meli->user_id);

            if ($sellerId === '') {
                $me = $api->getMe($token);
                $sellerId = (string) ($me['data']['id'] ?? '');
            }

            if ($sellerId === '') {
                $this->warn("Loja {$loja->id}: sem user_id ML.");

                continue;
            }

            $response = Http::acceptJson()
                ->timeout(30)
                ->withToken($token)
                ->get(rtrim((string) config('meli.api_url'), '/').'/orders/search', [
                    'seller' => $sellerId,
                    'sort' => 'date_desc',
                    'limit' => $limit,
                ]);

            if (! $response->successful()) {
                $this->error("Loja {$loja->id}: falha na busca de pedidos.");
                Log::warning('meli.sync.search_failed', [
                    'loja_virtual_id' => $loja->id,
                    'empresa_id' => $loja->empresa_id,
                    'body' => $response->json(),
                ]);

                continue;
            }

            $results = $response->json('results');

            if (! is_array($results)) {
                continue;
            }

            foreach ($results as $row) {
                $orderId = (string) ($row['id'] ?? '');

                if ($orderId === '') {
                    continue;
                }

                $result = $ingest->ingestOrder($loja, $orderId);

                // Só conta pedido realmente criado (ignorados por status e duplicados não entram).
                if (($result['ok'] ?? false) && empty($result['data']['duplicado']) && isset($result['data']['forca_vendas_order_id'])) {
                    $imported++;
                    $this->line("Importado ML #{$orderId}");
                }
            }
        }

        $this->info("Concluído. Novos pedidos: {$imported}");

        return self::SUCCESS;
    }
}
