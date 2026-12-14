<?php

namespace App\Support\TikTokShop;

final class TiktokConfig
{
    /**
     * Escopos que o app do cliente deve ter selecionado no Partner Center.
     *
     * @return list<string>
     */
    public static function escopos(): array
    {
        return array_values(array_map('strval', (array) config('tiktok.required_scopes', [])));
    }

    /**
     * @param  list<string>  $concedidos
     * @return list<string>
     */
    public static function escoposFaltando(array $concedidos): array
    {
        return array_values(array_diff(self::escopos(), $concedidos));
    }
}
