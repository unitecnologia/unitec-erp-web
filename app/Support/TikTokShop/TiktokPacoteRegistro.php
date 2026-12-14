<?php

namespace App\Support\TikTokShop;

use App\Models\ForcaVendasOrder;
use App\Models\LojaVirtualTiktokPacote;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Guarda os pacotes de um pedido da TikTok (ids e logística que a própria consulta de pedidos já devolve),
 * para a futura expedição. Não faz nenhuma requisição, nunca lança exceção (não pode atrapalhar a importação)
 * e não grava nada se o pedido não tiver pacote.
 */
final class TiktokPacoteRegistro
{
    /**
     * @param  array<string, mixed>  $pedido  pedido como veio da API (Order 202309)
     * @return int pacotes gravados
     */
    public static function gravar(int $lojaId, array $pedido, ?int $forcaVendasOrderId = null): int
    {
        try {
            $pedidoId = trim((string) ($pedido['id'] ?? ''));
            $pacotes = array_values(array_filter((array) ($pedido['packages'] ?? []), static fn ($p): bool => is_array($p) && trim((string) ($p['id'] ?? '')) !== ''));

            if ($pedidoId === '' || $pacotes === [] || ! self::tabelaExiste()) {
                return 0;
            }

            $forcaVendasOrderId ??= (int) ForcaVendasOrder::query()
                ->where('loja_virtual_id', $lojaId)
                ->where('tiktok_order_id', $pedidoId)
                ->value('id');

            $inteiro = static fn (mixed $v): ?int => is_numeric($v) && (int) $v > 0 ? (int) $v : null;
            $texto = static fn (mixed $v, int $max): ?string => trim((string) $v) === '' ? null : Str::limit(trim((string) $v), $max, '');

            $gravados = 0;

            // Rastreio e transportadora: a TikTok só informa depois do envio. Uma resposta sem eles não apaga o que já foi gravado.
            $logistica = array_filter([
                'tracking_number' => $texto($pedido['tracking_number'] ?? '', 80),
                'shipping_provider_id' => $texto($pedido['shipping_provider_id'] ?? '', 40),
                'shipping_provider' => $texto($pedido['shipping_provider'] ?? '', 120),
            ], static fn ($v): bool => $v !== null);

            foreach ($pacotes as $pacote) {
                LojaVirtualTiktokPacote::query()->updateOrCreate(
                    ['loja_virtual_id' => $lojaId, 'package_id' => $texto($pacote['id'], 40)],
                    $logistica + [
                        'forca_vendas_order_id' => $forcaVendasOrderId > 0 ? $forcaVendasOrderId : null,
                        'tiktok_order_id' => $texto($pedidoId, 40),
                        'shipping_type' => $texto($pedido['shipping_type'] ?? '', 30),
                        'fulfillment_type' => $texto($pedido['fulfillment_type'] ?? '', 50),
                        'delivery_option_id' => $texto($pedido['delivery_option_id'] ?? '', 40),
                        'delivery_option_name' => $texto($pedido['delivery_option_name'] ?? '', 120),
                        'warehouse_id' => $texto($pedido['warehouse_id'] ?? '', 40),
                        'rts_time' => $inteiro($pedido['rts_time'] ?? null),
                        'rts_sla_time' => $inteiro($pedido['rts_sla_time'] ?? null),
                        'tts_sla_time' => $inteiro($pedido['tts_sla_time'] ?? null),
                        'collection_due_time' => $inteiro($pedido['collection_due_time'] ?? null),
                    ],
                );
                $gravados++;
            }

            return $gravados;
        } catch (\Throwable $e) {
            Log::warning('tiktok.pacotes.falhou', ['erro' => Str::limit($e->getMessage(), 160, '')]);

            return 0;
        }
    }

    private static function tabelaExiste(): bool
    {
        $chave = 'erp:tiktok:tem_pacotes';
        $guardado = Cache::get($chave);

        if ($guardado !== null) {
            return (int) $guardado === 1;
        }

        $existe = Schema::hasTable('loja_virtual_tiktok_pacotes');

        if ($existe) {
            Cache::forever($chave, 1);
        } else {
            Cache::put($chave, 0, now()->addMinutes(10));
        }

        return $existe;
    }
}
