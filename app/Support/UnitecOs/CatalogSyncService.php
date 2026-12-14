<?php

namespace App\Support\UnitecOs;

use App\Models\EstoqueReserva;
use App\Models\Person;
use App\Models\Product;
use App\Models\User;
use App\Models\Vendedor;
use App\Support\Erp\EstoqueReservaService;
use App\Support\Erp\ProductEmpresaPrecoService;
use Illuminate\Support\Carbon;
use App\Support\Erp\ErpSchema;

/**
 * Catálogo offline do app Unitec OS (clientes, produtos, grupos).
 * Pull completo ou incremental (?since=) no padrão do Força de Vendas.
 */
final class CatalogSyncService
{
    /**
     * @return array{
     *   clientes: list<array<string, mixed>>,
     *   produtos: list<array<string, mixed>>,
     *   grupos: list<string>,
     *   full: bool
     * }
     */
    public function pull(
        User $user,
        ?Carbon $since = null,
        ?int $limit = null,
        int $clientesApos = 0,
        int $produtosApos = 0,
    ): array {
        $empresaId = (int) ($user->empresa_id ?? 0);
        if ($empresaId <= 0) {
            return ['clientes' => [], 'produtos' => [], 'grupos' => [], 'full' => true];
        }

        $full = $since === null;
        $paginas = [
            'clientes' => ['has_more' => false, 'next_after' => 0],
            'produtos' => ['has_more' => false, 'next_after' => 0],
        ];

        return [
            'clientes' => $this->clientes($since, $limit, $clientesApos, $paginas['clientes']),
            'produtos' => $this->produtos($user, $empresaId, $since, $limit, $produtosApos, $paginas['produtos']),
            'grupos' => $this->grupos(),
            'full' => $full,
            // Parâmetros da empresa que o app precisa manter em dia (antes só vinham no login).
            'config' => [
                'bloquear_estoque_negativo' => $this->bloqueiaEstoqueNegativo($user),
                'alterar_preco_peca' => $this->permiteAlterarPrecoPeca($empresaId),
            ],
            // Só presente na leitura paginada (app novo). Sem `limit` mantém o formato antigo.
            'paging' => $limit !== null ? $paginas : null,
        ];
    }

    /**
     * Assinatura barata para ETag (padrão FV).
     */
    public function pullSignature(User $user): string
    {
        $empresaId = (int) ($user->empresa_id ?? 0);
        $estoqueId = (int) ($this->estoqueDoUsuario($user) ?? 0);

        // O conteúdo do pull depende de empresa (preços, parâmetros), usuário/técnico e do
        // depósito dele (saldo físico): todos entram no ETag.
        $parts = [
            'empresa:'.$empresaId,
            'user:'.(int) $user->id,
            'estoque_user:'.$estoqueId,
            'bloqueio_neg:'.($this->bloqueiaEstoqueNegativo($user) ? 1 : 0),
            'preco_peca:'.($this->permiteAlterarPrecoPeca($empresaId) ? 1 : 0),
        ];

        // Uma consulta (COUNT + MAX) por tabela; o COUNT pega exclusões, que não mudam o MAX.
        $parts[] = 'clientes:'.$this->contagemEMaximo(Person::query()->where('is_cliente', true));
        $parts[] = 'produtos:'.$this->contagemEMaximo(Product::query());

        $grupos = $this->grupos();
        $parts[] = 'grupos:'.count($grupos).':'.sha1(implode('|', $grupos));

        if (ErpSchema::hasTable('estoque_reservas')) {
            $parts[] = 'estoque_reservas:'.$this->contagemEMaximo(
                EstoqueReserva::query()->where('status', EstoqueReserva::STATUS_ATIVA)
            ).':'.(string) EstoqueReserva::query()->max('updated_at');
        }

        if (ErpSchema::hasTable('product_estoque_saldos') && ErpSchema::hasColumnActual('product_estoque_saldos', 'updated_at')) {
            $parts[] = 'saldos:'.(string) \App\Models\ProductEstoqueSaldo::query()->max('updated_at');
        }

        // Preço específico da empresa (não mexe no updated_at do produto).
        if (ErpSchema::hasTable('product_empresa_precos') && ErpSchema::hasColumnActual('product_empresa_precos', 'updated_at')) {
            $parts[] = 'precos_empresa:'.$this->contagemEMaximo(
                \App\Models\ProductEmpresaPreco::query()->where('empresa_id', $empresaId)
            );
        }

        return sha1(implode('|', $parts));
    }

    /**
     * "contagem:maior updated_at" em UMA consulta.
     */
    private function contagemEMaximo(\Illuminate\Database\Eloquent\Builder $query): string
    {
        $linha = $query->toBase()->selectRaw('COUNT(*) as c, MAX(updated_at) as m')->first();

        return ((int) ($linha->c ?? 0)).':'.(string) ($linha->m ?? '');
    }
    /**
     * @return list<array<string, mixed>>
     */
    private function clientes(?Carbon $since, ?int $limit, int $apos, array &$pagina): array
    {
        $query = Person::query()->where('is_cliente', true);

        if ($since !== null && ErpSchema::hasColumnActual('people', 'updated_at')) {
            $query->where('updated_at', '>', $since);
        } else {
            $query->where('ativo', true);
        }

        if ($limit !== null) {
            // Leitura paginada por chave (id): sem teto silencioso, sem pular nem repetir.
            $lote = $query->where('id', '>', $apos)->orderBy('id')->limit($limit + 1)->get();
            $pagina['has_more'] = $lote->count() > $limit;
            $lote = $lote->take($limit)->values();
            $pagina['next_after'] = $pagina['has_more'] ? (int) ($lote->last()?->id ?? 0) : 0;
        } else {
            $lote = $query
                ->orderBy('nome_razao')
                ->limit($since !== null ? 5000 : 20000)
                ->get();
        }

        return $lote
            ->map(static function (Person $person): array {
                $endereco = trim(implode(' — ', array_filter([
                    trim((string) ($person->endereco ?? '')),
                    trim((string) ($person->numero ?? '')) !== '' ? 'nº '.trim((string) $person->numero) : '',
                    trim((string) ($person->bairro ?? '')),
                    trim((string) ($person->cidade_nome ?? '')),
                    trim((string) ($person->uf ?? '')),
                ], static fn (string $p): bool => $p !== '')));

                return [
                    'id' => (int) $person->id,
                    'nome' => mb_strtoupper((string) $person->nome_razao, 'UTF-8'),
                    'fantasia' => mb_strtoupper((string) ($person->apelido_fantasia ?? ''), 'UTF-8'),
                    'telefone' => (string) ($person->fone1 ?: $person->celular1 ?: $person->fone2 ?: ''),
                    'email' => (string) ($person->email ?? ''),
                    'cpf_cnpj' => (string) ($person->cpf_cnpj ?? ''),
                    'cep' => (string) ($person->cep ?? ''),
                    'endereco' => mb_strtoupper(trim((string) ($person->endereco ?? '')), 'UTF-8'),
                    'endereco_completo' => mb_strtoupper($endereco, 'UTF-8'),
                    'numero' => (string) ($person->numero ?? ''),
                    'bairro' => mb_strtoupper((string) ($person->bairro ?? ''), 'UTF-8'),
                    'cidade' => mb_strtoupper((string) ($person->cidade_nome ?? ''), 'UTF-8'),
                    'uf' => mb_strtoupper((string) ($person->uf ?? ''), 'UTF-8'),
                    'ativo' => (bool) ($person->ativo ?? true),
                    'updated_at' => optional($person->updated_at)?->toIso8601String(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function produtos(User $user, int $empresaId, ?Carbon $since, ?int $limit, int $apos, array &$pagina): array
    {
        $cols = ['id', 'codigo', 'codigo_barras', 'codigo_barras_caixa', 'descricao', 'unidade', 'preco_venda', 'estoque', 'ativo'];
        if (ErpSchema::hasColumnActual('products', 'is_servico')) {
            $cols[] = 'is_servico';
        }
        if (ErpSchema::hasColumnActual('products', 'grupo')) {
            $cols[] = 'grupo';
        }
        if (ErpSchema::hasColumnActual('products', 'foto_path')) {
            $cols[] = 'foto_path';
        }
        if (ErpSchema::hasColumnActual('products', 'updated_at')) {
            $cols[] = 'updated_at';
        }

        $estoqueId = $this->estoqueDoUsuario($user);
        $reservados = (new EstoqueReservaService())->totaisReservadosAtivos($estoqueId);
        $precos = app(ProductEmpresaPrecoService::class);

        $query = Product::query()->select($cols);

        if ($since !== null && ErpSchema::hasColumnActual('products', 'updated_at')) {
            // Cadastro alterado OU saldo/reserva movimentado (não mexe no updated_at do produto).
            $idsSaldo = $this->idsComSaldoAlterado($since, $empresaId);
            $query->where(function ($q) use ($since, $idsSaldo): void {
                $q->where('updated_at', '>', $since);
                if ($idsSaldo !== []) {
                    $q->orWhereIn('id', $idsSaldo);
                }
            });
        } else {
            $query->where('ativo', true);
        }

        if ($limit !== null) {
            $lote = $query->where('id', '>', $apos)->orderBy('id')->limit($limit + 1)->get();
            $pagina['has_more'] = $lote->count() > $limit;
            $lote = $lote->take($limit)->values();
            $pagina['next_after'] = $pagina['has_more'] ? (int) ($lote->last()?->id ?? 0) : 0;
        } else {
            $lote = $query
                ->orderBy('descricao')
                ->limit($since !== null ? 5000 : 30000)
                ->get();
        }

        // Preço da empresa em lote (1 consulta para a página, não 1 por produto).
        $precos->hidratarLote($lote, $empresaId);

        // Saldo físico do depósito do técnico — o mesmo critério de GET /produtos.
        $fisicos = (new \App\Support\Erp\ProductEstoqueSaldoService())->fisicoParaProdutos(
            $lote->pluck('id')->map(static fn ($id): int => (int) $id)->all(),
            $estoqueId,
            $lote->mapWithKeys(static fn (Product $p): array => [(int) $p->id => (float) ($p->estoque ?? 0)])->all(),
        );

        return $lote
            ->map(function (Product $p) use ($precos, $empresaId, $reservados, $fisicos): array {
                $preco = $precos->resolvePrecoVenda($p, $empresaId);
                $ean = trim((string) ($p->codigo_barras ?? ''));
                $eanCaixa = trim((string) ($p->codigo_barras_caixa ?? ''));
                $fisico = (float) ($fisicos[(int) $p->id] ?? (float) ($p->estoque ?? 0));
                $reservado = (float) ($reservados[$p->id] ?? 0);
                $disponivel = $fisico - $reservado;

                return [
                    'id' => (int) $p->id,
                    'codigo' => (string) ($p->codigo ?? ''),
                    'codigo_barras' => $ean !== '' ? $ean : $eanCaixa,
                    'codigo_barras_caixa' => $eanCaixa !== '' && $eanCaixa !== $ean ? $eanCaixa : '',
                    'descricao' => mb_strtoupper((string) ($p->descricao ?? ''), 'UTF-8'),
                    'unidade' => (string) ($p->unidade ?? 'UN'),
                    'grupo' => trim((string) ($p->grupo ?? '')),
                    'preco' => round((float) $preco, 2),
                    'estoque' => round($fisico, 3),
                    'estoque_reservado' => round($reservado, 3),
                    'estoque_disponivel' => round($disponivel, 3),
                    'foto_url' => $this->fotoApp($p),
                    'is_servico' => (bool) ($p->is_servico ?? false),
                    'ativo' => (bool) ($p->ativo ?? true),
                    'updated_at' => optional($p->updated_at)?->toIso8601String(),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return list<string>
     */
    private function grupos(): array
    {
        $nomes = \App\Support\Erp\GrupoAppCatalog::nomesVisiveis();

        if ($nomes === [] && ErpSchema::hasColumnActual('products', 'grupo')) {
            $nomes = Product::query()
                ->where('ativo', true)
                ->whereNotNull('grupo')
                ->where('grupo', '!=', '')
                ->distinct()
                ->orderBy('grupo')
                ->pluck('grupo')
                ->map(static fn ($n): string => trim((string) $n))
                ->filter(static fn (string $n): bool => $n !== '')
                ->values()
                ->all();
        }

        return $nomes;
    }

    /**
     * Mesmo parâmetro e mesma regra do ERP (EstoqueNegativoPolicy), na empresa do usuário.
     */
    private function permiteAlterarPrecoPeca(int $empresaId): bool
    {
        return $empresaId > 0 && \App\Support\Erp\EmpresaParametros::unitecOsAlterarPrecoPeca($empresaId);
    }

    private function bloqueiaEstoqueNegativo(User $user): bool
    {
        $empresa = $user->empresa;

        return $empresa !== null && \App\Support\Erp\EstoqueNegativoPolicy::ativo($empresa);
    }

    /**
     * Produtos cujo SALDO mudou desde [since] sem alterar o cadastro: reserva criada,
     * liberada ou consumida, ou saldo de depósito movimentado.
     *
     * @return list<int>
     */
    private function idsComSaldoAlterado(Carbon $since, int $empresaId): array
    {
        $ids = [];

        // Preço específico da empresa alterado (não mexe no updated_at do produto).
        if (
            $empresaId > 0
            && ErpSchema::hasTable('product_empresa_precos')
            && ErpSchema::hasColumnActual('product_empresa_precos', 'updated_at')
        ) {
            $ids = \App\Models\ProductEmpresaPreco::query()
                ->where('empresa_id', $empresaId)
                ->where('updated_at', '>', $since)
                ->pluck('product_id')
                ->all();
        }

        if (ErpSchema::hasTable('estoque_reservas') && ErpSchema::hasColumnActual('estoque_reservas', 'updated_at')) {
            $ids = EstoqueReserva::query()
                ->where('updated_at', '>', $since)
                ->distinct()
                ->pluck('product_id')
                ->all();
        }

        if (ErpSchema::hasTable('product_estoque_saldos') && ErpSchema::hasColumnActual('product_estoque_saldos', 'updated_at')) {
            $ids = array_merge($ids, \App\Models\ProductEstoqueSaldo::query()
                ->where('updated_at', '>', $since)
                ->distinct()
                ->pluck('product_id')
                ->all());
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    private function estoqueDoUsuario(User $user): ?int
    {
        $vendedorId = $user->vendedor_id ? (int) $user->vendedor_id : 0;
        if ($vendedorId <= 0) {
            return null;
        }

        $raw = Vendedor::query()->whereKey($vendedorId)->value('estoque_id');

        return $raw ? (int) $raw : null;
    }

    private function fotoApp(Product $p): ?string
    {
        if (blank($p->foto_path)) {
            return null;
        }

        $url = route('unitecos.produto.foto', ['product' => $p->id], false);
        $version = optional($p->updated_at)->timestamp;

        return $version ? $url.'?v='.$version : $url;
    }
}
