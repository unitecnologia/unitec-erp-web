<?php

namespace App\Support\Erp\Expedicao;

use App\Models\Entrega;
use App\Models\ForcaVendasOrder;
use App\Support\TikTokShop\TiktokExpedicaoService;
use Illuminate\Support\Facades\Cache;

/**
 * Plataformas de origem no Controle de Expedição (coluna Plataforma e modal de ações).
 *
 * Só identifica a origem e aponta a vista do modal; a lógica de cada plataforma continua no próprio serviço
 * (hoje só `TiktokExpedicaoService`). Para uma futura plataforma: incluir a chave em `catalogo()`, a identificação
 * em `identificar()` e a vista `expedicao/plataformas/{chave}.blade.php`. Vendas sem plataforma não aparecem aqui.
 */
final class ExpedicaoPlataformas
{
    public const TIKTOK = 'tiktok';

    /** @return array<string, array{label: string, cor: string, vista: string, rotulo_externo: string}> */
    public static function catalogo(): array
    {
        return [
            self::TIKTOK => [
                'label' => 'TikTok Shop',
                'cor' => 'tiktok',
                'vista' => 'filament.components.erp.expedicao.plataformas.tiktok',
                'rotulo_externo' => 'Pedido TikTok',
            ],
        ];
    }

    /** @return array{label: string, cor: string, vista: string, rotulo_externo: string}|null */
    public static function dados(?string $chave): ?array
    {
        return $chave === null ? null : (self::catalogo()[$chave] ?? null);
    }

    /**
     * Número do pedido na plataforma de origem (mostrado no cabeçalho do modal, com opção de copiar).
     * Padrão do cabeçalho para qualquer plataforma: origem, nº do pedido no ERP, nº original na plataforma e cliente;
     * uma nova plataforma só precisa devolver o seu número aqui.
     */
    public static function numeroNaPlataforma(string $chave, Entrega $entrega): ?string
    {
        return match ($chave) {
            self::TIKTOK => ForcaVendasOrder::query()
                ->where('venda_id', (int) $entrega->venda_id)
                ->whereNotNull('tiktok_order_id')
                ->value('tiktok_order_id'),
            default => null,
        };
    }

    /**
     * Plataforma de cada entrega (em lote, consultas curtas). Entregas sem plataforma ficam de fora.
     *
     * @param  iterable<Entrega>  $entregas
     * @return array<int, string> id da entrega => chave da plataforma
     */
    public function identificar(iterable $entregas): array
    {
        $mapa = [];

        foreach (app(TiktokExpedicaoService::class)->origens($entregas) as $entregaId) {
            $mapa[$entregaId] = self::TIKTOK;
        }

        return $mapa;
    }

    /**
     * A tela só ganha as colunas Plataforma/Ações quando existe algum pedido de plataforma no ERP
     * (verificação barata e em cache; sem integração a tela fica exatamente como era).
     */
    public static function existeNoErp(): bool
    {
        if (! TiktokExpedicaoService::disponivel()) {
            return false;
        }

        return (bool) Cache::remember('erp:expedicao:tem-pedido-tiktok', 60, static fn (): bool => ForcaVendasOrder::query()
            ->whereNotNull('tiktok_order_id')
            ->whereNotNull('venda_id')
            ->exists());
    }
}
