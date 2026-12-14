<?php

namespace App\Support\TikTokShop;

/**
 * Assinatura das APIs Open da TikTok Shop (HMAC-SHA256).
 *
 * Algoritmo oficial (Partner Center > Sign your API request):
 *   1. parâmetros de query, exceto `sign` e `access_token`, ordenados por chave;
 *   2. concatenar {chave}{valor};
 *   3. prefixar o path da requisição;
 *   4. anexar o corpo (exceto multipart/form-data);
 *   5. envolver o resultado com o App Secret nas duas pontas;
 *   6. HMAC-SHA256 com o App Secret, em hexadecimal.
 * O access token (versão 202309+) vai no header x-tts-access-token e NÃO entra na assinatura.
 */
final class TiktokSigner
{
    /**
     * @param  array<string, scalar|null>  $query
     */
    public static function assinar(string $path, array $query, string $appSecret, string $body = ''): string
    {
        unset($query['sign'], $query['access_token']);

        ksort($query, SORT_STRING);

        $base = $path;

        foreach ($query as $chave => $valor) {
            $base .= $chave.(string) $valor;
        }

        $base .= $body;

        return hash_hmac('sha256', $appSecret.$base.$appSecret, $appSecret);
    }
}
