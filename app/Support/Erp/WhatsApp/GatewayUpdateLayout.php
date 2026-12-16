<?php

namespace App\Support\Erp\WhatsApp;

/**
 * Mesmo pacote (gateway-deps.zip + manifesto) no instalador e no UPDATE.
 * Código vivo só é substituído junto com o node_modules.
 */
final class GatewayUpdateLayout
{
    public const INCOMING_DIR = '.incoming';

    /** @var list<string> */
    public const CODIGO_VIVO = ['index.js', 'package.json', 'package-lock.json'];

    public static function isCodigoVivo(string $relative): bool
    {
        $relative = str_replace('\\', '/', $relative);

        return (bool) preg_match('#^services/erp-whatsapp-gateway/(index\.js|package\.json|package-lock\.json)$#', $relative);
    }

    public static function incomingRelative(string $basename): string
    {
        return 'services/erp-whatsapp-gateway/'.self::INCOMING_DIR.'/'.basename($basename);
    }

    /**
     * UPDATE em instalação existente: não sobrescreve index.js/package*.json até a troca conjunta.
     */
    public static function devePreservarCodigoVivo(string $relative, string $targetRoot): bool
    {
        if (! self::isCodigoVivo($relative)) {
            return false;
        }

        $root = rtrim($targetRoot, '\\/').DIRECTORY_SEPARATOR.'services'.DIRECTORY_SEPARATOR.'erp-whatsapp-gateway';

        return is_file($root.DIRECTORY_SEPARATOR.'index.js')
            || is_dir($root.DIRECTORY_SEPARATOR.'node_modules');
    }
}
