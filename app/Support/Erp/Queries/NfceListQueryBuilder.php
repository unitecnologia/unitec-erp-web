<?php

namespace App\Support\Erp\Queries;

use App\Models\PdvVendaNfce;
use App\Support\Erp\Nfce\NfceEmpresaEscopo;
use App\Support\Erp\Nfce\NfceListCaixaLabel;
use App\Support\Erp\Nfce\NfceListPeriodo;
use App\Support\Erp\Nfce\NfceSubstituicaoPendente;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;

class NfceListQueryBuilder
{
    public function __construct(
        public string $statusFilter = PdvVendaNfce::TAB_TRANSMITIDOS,
        public string $searchColumn = 'numero',
        public string $localSearch = '',
        public string $periodoDe = '',
        public string $periodoAte = '',
        public string $chaveFilter = '',
        public ?int $empresaId = null,
    ) {}

    /**
     * Empresa vem sempre da sessão do usuário — nunca da URL.
     */
    public static function fromRequest(Request $request): self
    {
        return new self(
            statusFilter: PdvVendaNfce::normalizeTabFilter((string) $request->query('status', PdvVendaNfce::TAB_TRANSMITIDOS)),
            searchColumn: (string) $request->query('campo', 'numero'),
            localSearch: trim((string) $request->query('q', '')),
            periodoDe: (string) $request->query('de', ''),
            periodoAte: (string) $request->query('ate', ''),
            chaveFilter: trim((string) $request->query('chave', '')),
            empresaId: NfceEmpresaEscopo::empresaIdAtiva(),
        );
    }

    public function build(): Builder
    {
        $query = PdvVendaNfce::query()
            ->with([
                'pdvVenda.sessao.terminal',
                'pdvVenda.user',
                'pdvVenda.vendedor',
                'pdvVenda.venda',
                'pdvVenda.itens.product',
                'pdvVenda.person',
            ]);

        $table = $query->getModel()->getTable();

        // Período primeiro: FROM parte de pdv_vendas (STRAIGHT_JOIN) + fechado_em sargável.
        NfceListPeriodo::aplicar($query, $table, $this->periodoDe, $this->periodoAte);
        NfceEmpresaEscopo::aplicarNaListagem($query, $this->empresaId);

        NfceSubstituicaoPendente::filtrarAba($query, $table, $this->statusFilter);
        PdvVendaNfce::excluirSimuladasForaTransmitidos($query, $this->statusFilter);

        if (filled($this->chaveFilter)) {
            $digits = preg_replace('/\D/', '', $this->chaveFilter) ?? '';
            $query->where("{$table}.chave", 'like', '%'.$digits.'%');
        }

        if (filled($this->localSearch)) {
            $this->applyLocalSearch($query, mb_strtoupper(trim($this->localSearch), 'UTF-8'));
        }

        return $query
            ->orderBy(
                PdvVendaNfce::query()->getModel()->getTable().'.id',
                'asc',
            );
    }

    /** Busca da tela numa query de NFC-e avulsa (ex.: originais canceladas por substituição). */
    public function aplicarBusca(Builder $query): void
    {
        if (filled($this->localSearch)) {
            $this->applyLocalSearch($query, mb_strtoupper(trim($this->localSearch), 'UTF-8'));
        }
    }

    protected function applyLocalSearch(Builder $query, string $term): void
    {
        if ($term === '') {
            return;
        }

        $column = in_array($this->searchColumn, [
            'serie', 'numero', 'chave', 'protocolo', 'cpf', 'caixa', 'usuario', 'vendedor', 'pedido',
        ], true) ? $this->searchColumn : 'numero';

        $like = '%'.$term.'%';
        $table = $query->getModel()->getTable();

        match ($column) {
            'serie' => $query->where("{$table}.serie", 'like', $like),
            'numero' => $query->where("{$table}.numero", 'like', $like),
            'chave' => $query->where("{$table}.chave", 'like', $like),
            'protocolo' => $query->where("{$table}.protocolo", 'like', $like),
            'cpf' => $query->where(function (Builder $outer) use ($like): void {
                $outer->whereHas('pdvVenda', fn (Builder $venda): Builder => $venda->where('cpf_nota', 'like', $like))
                    ->orWhereHas('pdvVenda.person', fn (Builder $person): Builder => $person->where('cpf_cnpj', 'like', $like));
            }),
            'caixa' => NfceListCaixaLabel::aplicarBusca($query, $like),
            'usuario' => $query->whereHas('pdvVenda.user', fn (Builder $user): Builder => $user->where('name', 'like', $like)),
            'vendedor' => $query->where(function (Builder $outer) use ($like): void {
                $outer->whereHas('pdvVenda.vendedor', fn (Builder $vendedor): Builder => $vendedor->where('nome', 'like', $like))
                    ->orWhereHas('pdvVenda', fn (Builder $venda): Builder => $venda->where('vendedor_nome', 'like', $like));
            }),
            'pedido' => $query->whereHas('pdvVenda.venda', fn (Builder $venda): Builder => $venda->where('numero', 'like', $like)),
        };
    }

    /**
     * @return array<string, mixed>
     */
    public function reportFilters(): array
    {
        return [
            'status' => $this->statusFilter,
            'de' => $this->periodoDe,
            'ate' => $this->periodoAte,
            'chave' => $this->chaveFilter,
            'campo' => $this->searchColumn,
            'q' => $this->localSearch,
        ];
    }
}
