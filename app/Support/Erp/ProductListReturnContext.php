<?php

namespace App\Support\Erp;

/**
 * Retorno do cadastro principal de produtos.
 * PDV, NF-e, OS e overlays não usam isto.
 */
final class ProductListReturnContext
{
    public const SESSION_LIST = 'erp_produtos_list_return';

    public const SESSION_SAVED = 'erp_produtos_list_saved_row';

    public const SESSION_RETURNING = 'erp_produtos_list_returning';

    /**
     * @param  array<string, mixed>  $state
     */
    public static function rememberList(array $state): void
    {
        session([self::SESSION_LIST => self::normalizeList($state)]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function listState(): ?array
    {
        $state = session(self::SESSION_LIST);

        return is_array($state) ? self::normalizeList($state) : null;
    }

    public static function rememberListUrl(?string $url): void
    {
        $sanitized = self::sanitizeListUrl($url);

        if ($sanitized === null) {
            return;
        }

        $state = self::listState() ?? self::normalizeList([]);
        self::rememberList(array_merge($state, self::queryStateFromUrl($sanitized), ['url' => $sanitized]));
    }

    public static function rememberFromRequest(): void
    {
        $fromQuery = request()->query('list_return');

        if (is_string($fromQuery) && $fromQuery !== '') {
            self::rememberListUrl($fromQuery);
        }
    }

    public static function markReturning(): void
    {
        session([self::SESSION_RETURNING => true]);
    }

    public static function consumeReturning(): bool
    {
        return (bool) session()->pull(self::SESSION_RETURNING, false);
    }

    /**
     * @param  array{id: int, codigo: string, codigo_barras?: string, ativo: bool}  $payload
     */
    public static function flashSavedProduct(array $payload): void
    {
        session([self::SESSION_SAVED => $payload]);
        self::markReturning();
    }

    /**
     * @return array{id: int, codigo: string, codigo_barras: string, ativo: bool}|null
     */
    public static function pullSavedProduct(): ?array
    {
        $payload = session()->pull(self::SESSION_SAVED);

        if (! is_array($payload)) {
            return null;
        }

        $id = (int) ($payload['id'] ?? 0);
        $codigo = trim((string) ($payload['codigo'] ?? ''));
        $codigoBarras = trim((string) ($payload['codigo_barras'] ?? ''));

        if ($id < 1 || ($codigo === '' && $codigoBarras === '')) {
            return null;
        }

        return [
            'id' => $id,
            'codigo' => $codigo,
            'codigo_barras' => $codigoBarras,
            'ativo' => (bool) ($payload['ativo'] ?? true),
        ];
    }

    public static function exactFilterUrl(int $productId, string $codigo, bool $ativo, string $codigoBarras = ''): string
    {
        $codigoBarras = trim($codigoBarras);

        if ($codigoBarras !== '') {
            $params = [
                'campo' => 'descricao',
                'campos' => 'codigo_barras,descricao',
                'q' => $codigoBarras,
            ];
        } else {
            $params = [
                'campo' => 'codigo',
                'campos' => 'codigo',
                'q' => $codigo,
            ];
        }

        if (! $ativo) {
            $params['status'] = 'inativos';
        }

        if ($productId > 0) {
            $params['sel'] = $productId;
        }

        return '/admin/products?'.http_build_query($params);
    }

    public static function redirectUrlAfterCancel(): string
    {
        $state = self::listState();
        $url = is_array($state) ? (string) ($state['url'] ?? '') : '';

        return self::sanitizeListUrl($url) ?? '/admin/products';
    }

    public static function appendListReturnToEditUrl(string $editUrl, ?string $listUrl = null): string
    {
        $listUrl = self::sanitizeListUrl($listUrl) ?? self::sanitizeListUrl(self::listState()['url'] ?? null);

        if ($listUrl === null) {
            return $editUrl;
        }

        return self::urlWithQueryParam($editUrl, 'list_return', $listUrl);
    }

    public static function sanitizeListUrl(mixed $url): ?string
    {
        if (! is_string($url)) {
            return null;
        }

        $url = trim($url);

        if ($url === '') {
            return null;
        }

        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            $parts = parse_url($url);
            $path = (string) ($parts['path'] ?? '');
            $query = (string) ($parts['query'] ?? '');
            $url = $path.($query !== '' ? '?'.$query : '');
        }

        $path = parse_url($url, PHP_URL_PATH);
        $path = is_string($path) ? $path : '';

        if ($path !== '/admin/products' && $path !== '/admin/products/') {
            return null;
        }

        parse_str((string) (parse_url($url, PHP_URL_QUERY) ?? ''), $params);

        foreach (['pdv', 'orcamento', 'nota_fornecedor', 'os_embed'] as $flag) {
            if (! empty($params[$flag])) {
                return null;
            }
        }

        unset($params['sel'], $params['list_return']);

        $query = http_build_query($params);

        return '/admin/products'.($query !== '' ? '?'.$query : '');
    }

    /**
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    public static function normalizeList(array $state): array
    {
        $status = (string) ($state['statusFilter'] ?? 'ativos');
        $view = (string) ($state['viewFilter'] ?? 'produtos');
        $campo = (string) ($state['searchColumn'] ?? 'descricao');
        $fields = $state['searchFieldsActive'] ?? [];
        $fields = is_array($fields) ? array_values(array_filter(array_map('strval', $fields))) : [];

        return [
            'url' => self::sanitizeListUrl($state['url'] ?? null),
            'q' => trim((string) ($state['q'] ?? '')),
            'searchColumn' => $campo !== '' ? $campo : 'descricao',
            'searchFieldsActive' => $fields,
            'searchFieldsQuery' => (string) ($state['searchFieldsQuery'] ?? ''),
            'statusFilter' => in_array($status, ['ativos', 'inativos', 'todos'], true) ? $status : 'ativos',
            'viewFilter' => $view === 'seriais' ? 'seriais' : 'produtos',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function queryStateFromUrl(string $url): array
    {
        parse_str((string) (parse_url($url, PHP_URL_QUERY) ?? ''), $params);

        $campos = trim((string) ($params['campos'] ?? ''));
        $fields = $campos !== '' ? array_values(array_filter(array_map('trim', explode(',', $campos)))) : [];

        return [
            'url' => $url,
            'q' => trim((string) ($params['q'] ?? '')),
            'searchColumn' => (string) ($params['campo'] ?? 'descricao'),
            'searchFieldsActive' => $fields,
            'searchFieldsQuery' => $campos,
            'statusFilter' => (string) ($params['status'] ?? 'ativos'),
            'viewFilter' => (($params['view'] ?? '') === 'seriais') ? 'seriais' : 'produtos',
        ];
    }

    private static function urlWithQueryParam(string $url, string $key, string $value): string
    {
        $parts = parse_url($url);
        $path = (string) ($parts['path'] ?? $url);
        parse_str((string) ($parts['query'] ?? ''), $params);
        $params[$key] = $value;
        $query = http_build_query($params);

        return $path.($query !== '' ? '?'.$query : '');
    }
}
