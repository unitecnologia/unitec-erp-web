<?php

namespace App\Support\Erp\Tef;

use Unitec\FiscalEngine\Util\CaBundleResolver;

/**
 * CA do SuperTEF. A validação SSL permanece ligada.
 * O FrankenPHP do cliente recria o php.ini sem curl.cainfo; o bundle vai na própria requisição.
 */
final class SuperTefSsl
{
    /**
     * @return array<string, mixed>
     */
    public static function opcoes(): array
    {
        CaBundleResolver::setProjectRoot(base_path());
        $ca = CaBundleResolver::resolve();

        if ($ca === null) {
            return ['verify' => true];
        }

        $opcoes = ['verify' => $ca];

        if (defined('CURLOPT_CAINFO_BLOB')) {
            $conteudo = @file_get_contents($ca);
            if (is_string($conteudo) && str_contains($conteudo, 'BEGIN CERTIFICATE')) {
                $opcoes['curl'] = [CURLOPT_CAINFO_BLOB => $conteudo];
            }
        }

        return $opcoes;
    }
}
