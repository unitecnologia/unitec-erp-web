<?php

namespace App\Support\Erp\Financeiro;

use App\Models\ContaPagar;
use App\Models\ContaPagarPagamento;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\ErpTimezone;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

final class ContaPagarDetalheService
{
    /**
     * @return array<string, mixed>|null
     */
    public function montar(int $contaId): ?array
    {
        $with = [
            'fornecedor',
            'compra:id,numero,numero_nota',
            'pagamentos.formaPagamento:id,descricao',
            'pagamentos.planoConta:id,descricao',
            'pagamentos.caixaConta:id,nome',
        ];

        if (Schema::hasColumn('contas_pagar', 'plano_conta_id') && Schema::hasTable('planos_contas')) {
            $with[] = 'planoConta:id,codigo,descricao';
        }

        $conta = ContaPagar::query()
            ->with($with)
            ->find($contaId);

        if (! $conta) {
            return null;
        }

        $fornecedor = $conta->fornecedor;
        $parcelas = $this->parcelasRelacionadas($conta);
        $pagamentos = $this->pagamentosDoTitulo($conta);
        $numeroConta = ltrim((string) $conta->numero, '0') ?: '0';
        $fornecedorNome = mb_strtoupper((string) ($fornecedor?->nome_razao ?? '—'), 'UTF-8');
        $historico = mb_strtoupper(trim((string) ($conta->produto ?? '')), 'UTF-8');

        return [
            'titulo' => 'Conta nº '.$numeroConta.' — '.$fornecedorNome,
            'conta' => [
                'numero' => $numeroConta,
                'documento' => filled($conta->documento) ? (string) $conta->documento : '—',
                'historico' => $historico !== '' ? $historico : '—',
                'emissao' => $conta->emissao?->format('d/m/Y') ?? '—',
                'vencimento' => $conta->vencimento?->format('d/m/Y') ?? '—',
                'competencia' => ContaPagarCompetencia::formatMesAno($conta->competencia ?? null) ?: '—',
                'plano' => $this->rotuloPlano($conta),
                'num_compra' => $this->formatNumero($conta->compra?->numero),
                'nota_fiscal' => filled($conta->compra?->numero_nota) ? (string) $conta->compra->numero_nota : '—',
                'valor' => ErpMoney::formatBr((float) $conta->valor),
                'desconto' => ErpMoney::formatBr((float) $conta->desconto),
                'juros' => ErpMoney::formatBr((float) $conta->juros),
                'multa' => ErpMoney::formatBr((float) ($conta->multa ?? 0)),
                'valor_pago' => ErpMoney::formatBr((float) $conta->valor_pago),
                'pago_em' => $conta->pago_em?->format('d/m/Y') ?? '—',
                'saldo' => ErpMoney::formatBr((float) $conta->saldo),
                'situacao' => $this->situacao($conta),
            ],
            'fornecedor' => [
                'nome' => $fornecedorNome,
                'fantasia' => mb_strtoupper(trim((string) ($fornecedor?->apelido_fantasia ?? '')), 'UTF-8') ?: '—',
                'cpf_cnpj' => $this->formatCpfCnpj($fornecedor?->cpf_cnpj),
                'fone' => $fornecedor?->fone1 ?: ($fornecedor?->celular1 ?: '—'),
                'cidade' => mb_strtoupper((string) ($fornecedor?->cidade_nome ?? '—'), 'UTF-8'),
                'uf' => mb_strtoupper((string) ($fornecedor?->uf ?? '—'), 'UTF-8'),
            ],
            'parcelas' => $parcelas,
            'pagamentos' => $pagamentos,
        ];
    }

    /**
     * @return list<array<string, string>>
     */
    private function parcelasRelacionadas(ContaPagar $conta): array
    {
        $query = ContaPagar::query()->orderBy('vencimento')->orderBy('numero');

        if ((int) ($conta->empresa_id ?? 0) > 0) {
            $query->where('empresa_id', (int) $conta->empresa_id);
        }

        $compraId = (int) ($conta->compra_id ?? 0);
        if ($compraId > 0) {
            $query->where('compra_id', $compraId);
        } else {
            $documento = trim((string) ($conta->documento ?? ''));
            $base = $this->documentoBase($documento);

            if ($base === '' || $base === $documento) {
                return [$this->parcelaRow($conta, true)];
            }

            $query->where('fornecedor_id', (int) $conta->fornecedor_id)
                ->where(function (Builder $sub) use ($base): void {
                    $sub->where('documento', $base)
                        ->orWhere('documento', 'like', $base.' %')
                        ->orWhere('documento', 'like', $base.'/%');
                });
        }

        /** @var Collection<int, ContaPagar> $parcelas */
        $parcelas = $query->get();

        if ($parcelas->isEmpty()) {
            return [$this->parcelaRow($conta, true)];
        }

        return $parcelas
            ->map(fn (ContaPagar $parcela): array => $this->parcelaRow($parcela, (int) $parcela->id === (int) $conta->id))
            ->all();
    }

    /**
     * @return list<array<string, string>>
     */
    private function pagamentosDoTitulo(ContaPagar $conta): array
    {
        return $conta->pagamentos
            ->sortBy('data')
            ->values()
            ->map(fn (ContaPagarPagamento $pagamento): array => [
                'data' => $pagamento->data?->format('d/m/Y') ?? '—',
                'valor_pago' => ErpMoney::formatBr((float) $pagamento->valor_pago),
                'juros' => ErpMoney::formatBr((float) $pagamento->juros),
                'multa' => ErpMoney::formatBr((float) ($pagamento->multa ?? 0)),
                'desconto' => ErpMoney::formatBr((float) $pagamento->desconto),
                'forma' => mb_strtoupper((string) ($pagamento->formaPagamento?->descricao ?? '—'), 'UTF-8'),
                'plano' => mb_strtoupper((string) ($pagamento->planoConta?->descricao ?? '—'), 'UTF-8'),
                'conta' => mb_strtoupper((string) ($pagamento->caixaConta?->nome ?? '—'), 'UTF-8'),
                'cheque' => trim((string) ($pagamento->numero_cheque ?? '')) ?: '—',
            ])
            ->all();
    }

    /**
     * @return array<string, string>
     */
    private function parcelaRow(ContaPagar $conta, bool $atual): array
    {
        return [
            'numero' => ltrim((string) $conta->numero, '0') ?: '0',
            'documento' => filled($conta->documento) ? (string) $conta->documento : '—',
            'vencimento' => $conta->vencimento?->format('d/m/Y') ?? '—',
            'valor' => ErpMoney::formatBr((float) $conta->valor),
            'valor_pago' => ErpMoney::formatBr((float) $conta->valor_pago),
            'saldo' => ErpMoney::formatBr((float) $conta->saldo),
            'situacao' => $this->situacao($conta),
            'atual' => $atual ? '1' : '0',
        ];
    }

    private function situacao(ContaPagar $conta): string
    {
        $hoje = ErpTimezone::toLocal()->startOfDay();
        $vencimento = $conta->vencimento ? ErpTimezone::toLocal($conta->vencimento)->startOfDay() : null;
        $saldo = (float) $conta->saldo;

        return match (true) {
            $saldo <= 0 => 'Paga',
            $vencimento !== null && $vencimento->lt($hoje) => 'Atrasada',
            default => 'A pagar',
        };
    }

    private function documentoBase(string $documento): string
    {
        $documento = trim($documento);
        if ($documento === '') {
            return '';
        }

        $base = preg_replace('/\s+\d{1,3}\/\d{1,3}$/', '', $documento) ?? $documento;
        $base = preg_replace('#/\d+$#', '', $base) ?? $base;

        return trim($base);
    }

    private function rotuloPlano(ContaPagar $conta): string
    {
        if (! Schema::hasColumn('contas_pagar', 'plano_conta_id')) {
            return '—';
        }

        $plano = $conta->planoConta;
        if (! $plano) {
            return '—';
        }

        $codigo = trim((string) ($plano->codigo ?? ''));
        $descricao = trim((string) ($plano->descricao ?? ''));
        $rotulo = trim(($codigo !== '' ? $codigo.' — ' : '').$descricao);

        return $rotulo !== '' ? mb_strtoupper($rotulo, 'UTF-8') : '—';
    }

    private function formatNumero(mixed $numero): string
    {
        $raw = trim((string) ($numero ?? ''));
        if ($raw === '') {
            return '—';
        }

        $limpo = ltrim($raw, '0');

        return $limpo !== '' ? $limpo : '0';
    }

    private function formatCpfCnpj(?string $value): string
    {
        if (! filled($value)) {
            return '—';
        }

        $digits = preg_replace('/\D/', '', $value) ?? '';

        if (strlen($digits) === 14) {
            return preg_replace('/^(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})$/', '$1.$2.$3/$4-$5', $digits) ?: $value;
        }

        if (strlen($digits) === 11) {
            return preg_replace('/^(\d{3})(\d{3})(\d{3})(\d{2})$/', '$1.$2.$3-$4', $digits) ?: $value;
        }

        return $value;
    }
}
