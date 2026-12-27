<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'nome',
    'cnpj',
    'url_gestor',
    'ordem',
    'ativo',
])]
class GestorServidor extends Model
{
    protected $table = 'gestor_servidores';

    protected function casts(): array
    {
        return [
            'ordem' => 'integer',
            'ativo' => 'boolean',
        ];
    }

    public static function formatarCnpj(?string $cnpj): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $cnpj) ?? '';

        if ($digits === '') {
            return null;
        }

        if (strlen($digits) !== 14) {
            return trim((string) $cnpj);
        }

        return sprintf(
            '%s.%s.%s/%s-%s',
            substr($digits, 0, 2),
            substr($digits, 2, 3),
            substr($digits, 5, 3),
            substr($digits, 8, 4),
            substr($digits, 12, 2),
        );
    }

    public static function validarCnpj(string $cnpj): bool
    {
        $digits = preg_replace('/\D+/', '', $cnpj) ?? '';

        if (strlen($digits) !== 14) {
            return false;
        }

        if (preg_match('/^(\d)\1{13}$/', $digits) === 1) {
            return false;
        }

        $pesos1 = [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
        $soma = 0;
        for ($i = 0; $i < 12; $i++) {
            $soma += (int) $digits[$i] * $pesos1[$i];
        }
        $resto = $soma % 11;
        $dv1 = $resto < 2 ? 0 : 11 - $resto;

        if ((int) $digits[12] !== $dv1) {
            return false;
        }

        $pesos2 = [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
        $soma = 0;
        for ($i = 0; $i < 13; $i++) {
            $soma += (int) $digits[$i] * $pesos2[$i];
        }
        $resto = $soma % 11;
        $dv2 = $resto < 2 ? 0 : 11 - $resto;

        return (int) $digits[13] === $dv2;
    }

    /**
     * Normaliza e valida a URL do UNI Gestor Web de um servidor.
     * Aceita apenas http/https sem credenciais embutidas.
     * Se o usuário informar apenas a raiz do domínio, completa com /gestor.
     */
    public static function normalizarUrlGestor(string $url): ?string
    {
        $raw = trim($url);

        if ($raw === '' || strlen($raw) > 500 || preg_match('/[\r\n\t\s]/', $raw) === 1) {
            return null;
        }

        if (! preg_match('#^https?://#i', $raw)) {
            $raw = 'https://'.$raw;
        }

        $parts = parse_url($raw);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower(trim((string) ($parts['host'] ?? '')));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            return null;
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            return null;
        }

        $port = isset($parts['port']) ? (int) $parts['port'] : null;
        if ($port !== null && ($port < 1 || $port > 65535)) {
            return null;
        }

        $defaultPort = ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);
        $portSuffix = ($port !== null && ! $defaultPort) ? ':'.$port : '';

        $path = trim((string) ($parts['path'] ?? ''));
        $path = rtrim($path, '/');

        if ($path === '' || $path === '/') {
            $path = '/gestor';
        } elseif (! str_starts_with($path, '/')) {
            $path = '/'.$path;
        }

        return $scheme.'://'.$host.$portSuffix.$path;
    }

    public function hostLabel(): string
    {
        $parts = parse_url((string) $this->url_gestor);
        if (! is_array($parts)) {
            return (string) $this->url_gestor;
        }

        $host = (string) ($parts['host'] ?? '');
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';

        return $host !== '' ? $host.$port : (string) $this->url_gestor;
    }
}
