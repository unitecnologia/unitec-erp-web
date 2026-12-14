<?php

namespace App\Support\MercadoLivre;

use App\Models\LojaVirtualMeli;

/**
 * Configuração Mercado Livre lida da Loja Virtual (tabela loja_virtual_meli, no banco local).
 */
final class MeliConfig
{
    public const HUB_URL_PADRAO = 'https://unitecnologiasc.com.br';

    /**
     * Configuração do hub: a loja marcada como hub; senão a do contexto; senão a primeira com Client ID.
     */
    public static function hubMeli(?LojaVirtualMeli $context = null): ?LojaVirtualMeli
    {
        $marked = LojaVirtualMeli::query()
            ->where('is_hub', true)
            ->orderBy('id')
            ->first();

        if ($marked instanceof LojaVirtualMeli) {
            return $marked;
        }

        if ($context instanceof LojaVirtualMeli && $context->exists) {
            return $context;
        }

        return LojaVirtualMeli::query()
            ->whereNotNull('client_id')
            ->orderBy('id')
            ->first();
    }

    /**
     * @return array{
     *     client_id: string,
     *     client_secret: string,
     *     redirect_uri: string,
     *     is_hub: bool,
     *     app_url: string,
     *     hub_url: string
     * }
     */
    public static function forMeli(?LojaVirtualMeli $meli): array
    {
        return [
            'client_id' => trim((string) ($meli?->client_id ?? '')),
            'client_secret' => trim((string) ($meli?->client_secret ?? '')),
            'redirect_uri' => self::redirectUri($meli),
            'is_hub' => (bool) ($meli?->is_hub ?? false),
            'app_url' => self::appUrl($meli),
            'hub_url' => self::hubUrl($meli),
        ];
    }

    public static function appUrl(?LojaVirtualMeli $meli): string
    {
        $url = rtrim(trim((string) ($meli?->app_url ?? '')), '/');

        if ($url !== '') {
            return $url;
        }

        return rtrim(trim((string) config('app.url')), '/');
    }

    public static function hubUrl(?LojaVirtualMeli $meli = null): string
    {
        $meli ??= self::hubMeli();

        $url = rtrim(trim((string) ($meli?->hub_url ?? '')), '/');

        if ($url !== '') {
            return $url;
        }

        return self::HUB_URL_PADRAO;
    }

    public static function redirectUri(?LojaVirtualMeli $meli): string
    {
        $uri = trim((string) ($meli?->redirect_uri ?? ''));

        if ($uri !== '') {
            return $uri;
        }

        $appUrl = self::appUrl($meli);

        return $appUrl !== '' ? $appUrl.'/admin/meli/oauth/callback' : '';
    }

    public static function hubRedirectUri(?LojaVirtualMeli $hub = null): string
    {
        return rtrim(self::hubUrl($hub), '/').'/meli/hub/oauth/callback';
    }

    public static function webhookUrl(?LojaVirtualMeli $meli = null): string
    {
        return self::hubUrl($meli).'/api/webhooks/mercadolivre';
    }

    public static function isSelfHub(?LojaVirtualMeli $context = null): bool
    {
        $hub = self::hubMeli($context);

        if ($hub && (bool) $hub->is_hub) {
            return true;
        }

        $hubHost = strtolower((string) (parse_url(self::hubUrl($hub), PHP_URL_HOST) ?: ''));
        $appHost = strtolower((string) (parse_url(self::appUrl($hub ?? $context), PHP_URL_HOST) ?: ''));
        $requestHost = strtolower((string) request()->getHost());
        $redirectHost = strtolower((string) (parse_url(self::redirectUri($hub ?? $context), PHP_URL_HOST) ?: ''));

        if ($hubHost === '') {
            return true;
        }

        return in_array($hubHost, array_filter([$appHost, $requestHost, $redirectHost]), true)
            && ! in_array($requestHost, ['127.0.0.1', 'localhost', '::1'], true);
    }
}
