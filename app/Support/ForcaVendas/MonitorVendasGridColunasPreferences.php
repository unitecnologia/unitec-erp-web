<?php

namespace App\Support\ForcaVendas;

use App\Models\ErpUserPreference;
use App\Models\ForcaVendasOrder;
use App\Support\Erp\ErpContext;
use Illuminate\Support\Facades\Auth;

/**
 * Colunas ocultas, extras do cliente e conteúdo da coluna Cliente no Monitor de Vendas.
 * Só altera o que o usuário vê; não grava pedido, valor nem documento fiscal.
 */
final class MonitorVendasGridColunasPreferences
{
    public const KEY = 'monitor_vendas.grid_colunas';

    public const CLIENTE_NOME = 'nome';

    public const CLIENTE_FANTASIA = 'fantasia';

    public const CLIENTE_CODIGO = 'codigo';

    public const CLIENTE_CPF_CNPJ = 'cpf_cnpj';

    public const CLIENTE_CIDADE = 'cidade';

    public const CLIENTE_BAIRRO = 'bairro';

    public const CLIENTE_ENDERECO = 'endereco';

    public const EXTRA_CODIGO = 'cli_codigo';

    public const EXTRA_FANTASIA = 'cli_fantasia';

    public const EXTRA_CPF_CNPJ = 'cli_cpf_cnpj';

    public const EXTRA_CIDADE = 'cli_cidade';

    public const EXTRA_BAIRRO = 'cli_bairro';

    public const EXTRA_ENDERECO = 'cli_endereco';

    /**
     * @return array<string, string>
     */
    public static function labels(): array
    {
        return [
            'numero_pedido' => 'Nº DAV',
            'numero_venda' => 'Nº Pedido',
            'nf_nfc' => 'NF/NFC',
            'situacao' => 'Status',
            'local' => 'Local',
            'cliente' => 'Cliente',
            'vendedor' => 'Vendedor',
            'data_abert' => 'Data Abert.',
            'data_fech' => 'Data Fech.',
            'sincronizado' => 'Sincronizado',
            'desconto' => 'Desc.',
            'acrescimo' => 'Acre.',
            'tt_bruto' => 'TT Bruto',
            'total' => 'TT Líquido',
            'meio_pgto' => 'Meio Pgto',
            'plataforma' => 'Plataforma',
            'envio' => 'Env.',
            'financeiro' => 'Financeiro',
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function clienteModos(): array
    {
        return [
            self::CLIENTE_NOME => 'Nome',
            self::CLIENTE_FANTASIA => 'Nome Fantasia',
            self::CLIENTE_CODIGO => 'Código',
            self::CLIENTE_CPF_CNPJ => 'CPF/CNPJ',
            self::CLIENTE_CIDADE => 'Cidade',
            self::CLIENTE_BAIRRO => 'Bairro',
            self::CLIENTE_ENDERECO => 'Endereço',
        ];
    }

    /**
     * @return list<string>
     */
    public static function colunas(): array
    {
        return array_keys(self::labels());
    }

    public static function label(string $coluna): string
    {
        return self::labels()[$coluna] ?? $coluna;
    }

    public static function normalizeClienteModo(mixed $modo): string
    {
        $modo = strtolower(trim((string) $modo));

        return array_key_exists($modo, self::clienteModos()) ? $modo : self::CLIENTE_NOME;
    }

    public static function clienteModoLabel(mixed $modo): string
    {
        $modo = self::normalizeClienteModo($modo);

        return self::clienteModos()[$modo];
    }

    /**
     * Colunas opcionais do cliente, ocultas por padrão.
     *
     * @return array<string, array{label: string, menu: string, campo: string}>
     */
    public static function colunasExtras(): array
    {
        return [
            self::EXTRA_CODIGO => [
                'label' => 'Código',
                'menu' => 'Código do Cliente',
                'campo' => self::CLIENTE_CODIGO,
            ],
            self::EXTRA_FANTASIA => [
                'label' => 'Nome Fantasia',
                'menu' => 'Nome Fantasia',
                'campo' => self::CLIENTE_FANTASIA,
            ],
            self::EXTRA_CPF_CNPJ => [
                'label' => 'CPF/CNPJ',
                'menu' => 'CPF/CNPJ',
                'campo' => self::CLIENTE_CPF_CNPJ,
            ],
            self::EXTRA_CIDADE => [
                'label' => 'Cidade',
                'menu' => 'Cidade',
                'campo' => self::CLIENTE_CIDADE,
            ],
            self::EXTRA_BAIRRO => [
                'label' => 'Bairro',
                'menu' => 'Bairro',
                'campo' => self::CLIENTE_BAIRRO,
            ],
            self::EXTRA_ENDERECO => [
                'label' => 'Endereço',
                'menu' => 'Endereço',
                'campo' => self::CLIENTE_ENDERECO,
            ],
        ];
    }

    /**
     * @return list<string>
     */
    public static function colunasExtrasKeys(): array
    {
        return array_keys(self::colunasExtras());
    }

    public static function isColunaExtra(string $coluna): bool
    {
        return array_key_exists($coluna, self::colunasExtras());
    }

    public static function extraLabel(string $coluna): string
    {
        return self::colunasExtras()[$coluna]['label'] ?? $coluna;
    }

    public static function extraMenuLabel(string $coluna): string
    {
        return self::colunasExtras()[$coluna]['menu'] ?? self::extraLabel($coluna);
    }

    public static function extraCampo(string $coluna): string
    {
        return self::colunasExtras()[$coluna]['campo'] ?? self::CLIENTE_NOME;
    }

    /**
     * @param  mixed  $extras
     * @return list<string>
     */
    public static function normalizeExtras(mixed $extras): array
    {
        if (! is_array($extras)) {
            return [];
        }

        $permitidas = array_fill_keys(self::colunasExtrasKeys(), true);
        $saida = [];

        foreach ($extras as $coluna) {
            $coluna = strtolower(trim((string) $coluna));
            if ($coluna === '' || ! isset($permitidas[$coluna]) || in_array($coluna, $saida, true)) {
                continue;
            }
            $saida[] = $coluna;
        }

        return $saida;
    }

    public static function extraValor(ForcaVendasOrder $order, string $coluna): string
    {
        return self::clienteValor($order, self::extraCampo($coluna));
    }

    /**
     * Valores da coluna Cliente a partir do pedido já carregado.
     *
     * @return array{nome: string, fantasia: string, codigo: string, cpf_cnpj: string, cidade: string, bairro: string, endereco: string}
     */
    public static function clienteValores(ForcaVendasOrder $order): array
    {
        $cliente = $order->relationLoaded('cliente') ? $order->cliente : null;
        $nome = trim((string) ($cliente?->nome_razao ?? ''));
        if ($nome === '') {
            $payload = is_array($order->payload) ? $order->payload : [];
            $nome = trim((string) ($payload['cliente_nome'] ?? ''));
            if ($nome === '' && $order->cliente_id) {
                $nome = '#'.$order->cliente_id;
            }
        }

        $cidade = trim((string) ($cliente?->cidade_nome ?? ''));
        $uf = trim((string) ($cliente?->uf ?? ''));
        if ($cidade !== '' && $uf !== '') {
            $cidade .= '/'.$uf;
        }

        $rua = trim((string) ($cliente?->endereco ?? ''));
        $numero = trim((string) ($cliente?->numero ?? ''));
        $endereco = $rua;
        if ($numero !== '') {
            $endereco = $endereco === '' ? $numero : $endereco.', '.$numero;
        }

        return [
            self::CLIENTE_NOME => $nome !== '' ? $nome : '—',
            self::CLIENTE_FANTASIA => self::textoOuTraco($cliente?->apelido_fantasia),
            self::CLIENTE_CODIGO => self::textoOuTraco($cliente?->codigo),
            self::CLIENTE_CPF_CNPJ => self::textoOuTraco($cliente?->cpf_cnpj),
            self::CLIENTE_CIDADE => $cidade !== '' ? $cidade : '—',
            self::CLIENTE_BAIRRO => self::textoOuTraco($cliente?->bairro),
            self::CLIENTE_ENDERECO => $endereco !== '' ? $endereco : '—',
        ];
    }

    public static function clienteValor(ForcaVendasOrder $order, mixed $modo): string
    {
        $valores = self::clienteValores($order);
        $modo = self::normalizeClienteModo($modo);

        return $valores[$modo] ?? $valores[self::CLIENTE_NOME];
    }

    /**
     * @param  mixed  $ocultas
     * @return list<string>
     */
    public static function normalize(mixed $ocultas): array
    {
        if (! is_array($ocultas)) {
            return [];
        }

        $permitidas = array_fill_keys(self::colunas(), true);
        $saida = [];

        foreach ($ocultas as $coluna) {
            $coluna = strtolower(trim((string) $coluna));
            if ($coluna === '' || ! isset($permitidas[$coluna]) || in_array($coluna, $saida, true)) {
                continue;
            }
            $saida[] = $coluna;
        }

        if (count($saida) >= count($permitidas)) {
            array_pop($saida);
        }

        return $saida;
    }

    /**
     * @return array{ocultas: list<string>, cliente_modo: string, extras: list<string>}
     */
    public static function loadPreferencias(?int $userId = null, ?int $empresaId = null): array
    {
        $defaults = [
            'ocultas' => [],
            'cliente_modo' => self::CLIENTE_NOME,
            'extras' => [],
        ];

        [$userId, $empresaId] = self::ids($userId, $empresaId);

        if ($userId <= 0 || $empresaId <= 0) {
            return $defaults;
        }

        $raw = ErpUserPreference::getValue($userId, $empresaId, self::KEY);

        if ($raw === null || $raw === '') {
            return $defaults;
        }

        $decoded = json_decode($raw, true);

        if (! is_array($decoded)) {
            return $defaults;
        }

        return [
            'ocultas' => self::normalize($decoded['ocultas'] ?? $decoded),
            'cliente_modo' => self::normalizeClienteModo($decoded['cliente_modo'] ?? self::CLIENTE_NOME),
            'extras' => self::normalizeExtras($decoded['extras'] ?? []),
        ];
    }

    /**
     * @return list<string>
     */
    public static function load(?int $userId = null, ?int $empresaId = null): array
    {
        return self::loadPreferencias($userId, $empresaId)['ocultas'];
    }

    /**
     * @param  list<string>|array<int, mixed>  $ocultas
     * @param  list<string>|array<int, mixed>|null  $extras
     */
    public static function save(
        array $ocultas,
        ?string $clienteModo = null,
        ?int $userId = null,
        ?int $empresaId = null,
        ?array $extras = null,
    ): void {
        [$userId, $empresaId] = self::ids($userId, $empresaId);

        if ($userId <= 0 || $empresaId <= 0) {
            return;
        }

        $atual = self::loadPreferencias($userId, $empresaId);
        $payload = json_encode([
            'ocultas' => self::normalize($ocultas),
            'cliente_modo' => self::normalizeClienteModo($clienteModo ?? $atual['cliente_modo']),
            'extras' => self::normalizeExtras($extras ?? $atual['extras']),
        ], JSON_UNESCAPED_UNICODE);

        if (! is_string($payload) || $payload === '') {
            return;
        }

        ErpUserPreference::putValue($userId, $empresaId, self::KEY, $payload);
    }

    private static function textoOuTraco(mixed $valor): string
    {
        $texto = trim((string) ($valor ?? ''));

        return $texto !== '' ? $texto : '—';
    }

    /**
     * @return array{0: int, 1: int}
     */
    private static function ids(?int $userId, ?int $empresaId): array
    {
        $userId = $userId ?? (int) (Auth::id() ?? 0);
        $empresaId = $empresaId ?? (int) (ErpContext::currentEmpresaId() ?? Auth::user()?->empresa_id ?? 0);

        return [$userId, $empresaId];
    }
}
