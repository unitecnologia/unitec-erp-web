<?php

namespace App\Support\Erp\Reports;

use App\Models\Empresa;
use App\Models\Estoque;
use App\Models\EstoqueTransferencia;
use App\Models\RhFuncionario;
use App\Support\Erp\EstoqueTransferenciaPreco;
use Illuminate\Support\Facades\Storage;

final class EstoqueTransferenciaReport
{
    public const SESSION_PREFIX = 'erp_transf_print.';

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public static function viewDataFromSnapshot(array $snapshot, ?Empresa $empresa): array
    {
        $itens = [];
        $qtdTotal = 0.0;
        $valorTotal = 0.0;

        foreach ($snapshot['itens'] ?? [] as $item) {
            if (! is_array($item)) {
                continue;
            }

            $qtd = round((float) ($item['qtd'] ?? 0), 3);
            $unitario = round((float) ($item['valor_unitario'] ?? 0), 4);
            $total = round((float) ($item['valor_total'] ?? ($qtd * $unitario)), 2);
            $qtdTotal += $qtd;
            $valorTotal += $total;

            $itens[] = [
                'codigo' => (string) ($item['codigo'] ?? ''),
                'descricao' => (string) ($item['descricao'] ?? ''),
                'unidade' => (string) ($item['unidade'] ?? 'UN'),
                'qtd' => $qtd,
                'valor_unitario' => $unitario,
                'valor_total' => $total,
            ];
        }

        $provisoria = (bool) ($snapshot['provisoria'] ?? true);
        $situacaoBruta = mb_strtoupper((string) ($snapshot['situacao'] ?? 'CONFIRMADA'), 'UTF-8');
        $cancelada = ! $provisoria && str_contains($situacaoBruta, 'CANCEL');
        $situacao = $provisoria
            ? 'PROVISÓRIA'
            : $situacaoBruta;
        $reportTitle = $provisoria
            ? 'TRANSFERÊNCIA DE ESTOQUE — PROVISÓRIA'
            : ($cancelada ? 'TRANSFERÊNCIA DE ESTOQUE — CANCELADA' : 'TRANSFERÊNCIA DE ESTOQUE');

        return [
            'empresa' => $empresa,
            'empresaEndereco' => self::formatEmpresaEndereco($empresa),
            'logoDataUri' => self::logoDataUri($empresa),
            'logoUrl' => $empresa?->logoUrl(),
            'reportTitle' => $reportTitle,
            'provisoria' => $provisoria,
            'numero' => (string) ($snapshot['numero'] ?? ''),
            'data' => (string) ($snapshot['data'] ?? ''),
            'situacao' => $situacao,
            'origem' => (string) ($snapshot['origem'] ?? '—'),
            'destino' => (string) ($snapshot['destino'] ?? '—'),
            'responsavel' => (string) ($snapshot['responsavel'] ?? '—'),
            'observacoes' => (string) ($snapshot['observacoes'] ?? ''),
            'tipoPreco' => (string) ($snapshot['tipo_preco'] ?? ''),
            'itens' => $itens,
            'totalQuantidade' => round($qtdTotal, 3),
            'totalValor' => round($valorTotal, 2),
            'printedAt' => now(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function snapshotFromTransferencia(EstoqueTransferencia $transferencia): array
    {
        $transferencia->loadMissing(['itens.product', 'estoqueOrigem', 'estoqueDestino', 'funcionario']);

        $itens = [];
        foreach ($transferencia->itens as $item) {
            $unidade = trim((string) ($item->product?->unidade ?? ''));
            $itens[] = [
                'codigo' => (string) ($item->produto_codigo ?: $item->product?->codigo ?: ''),
                'descricao' => (string) ($item->produto_descricao ?: $item->product?->descricao ?: ''),
                'unidade' => $unidade !== '' ? $unidade : 'UN',
                'qtd' => (float) $item->qtd,
                'valor_unitario' => (float) ($item->valor_unitario ?? 0),
                'valor_total' => (float) ($item->valor_total ?? 0),
            ];
        }

        $tipo = EstoqueTransferenciaPreco::normalizar((string) ($transferencia->tipo_preco ?? ''));

        return [
            'provisoria' => $transferencia->isRascunho(),
            'numero' => (string) $transferencia->numero,
            'data' => $transferencia->data?->format('d/m/Y') ?? '',
            'situacao' => $transferencia->situacaoLabel(),
            'origem' => self::depositoLabel($transferencia->estoqueOrigem),
            'destino' => self::depositoLabel($transferencia->estoqueDestino),
            'responsavel' => self::funcionarioNome($transferencia->funcionario),
            'observacoes' => (string) ($transferencia->observacoes ?? ''),
            'tipo_preco' => EstoqueTransferenciaPreco::tipos()[$tipo] ?? $tipo,
            'itens' => $itens,
        ];
    }

    public static function depositoLabel(?Estoque $estoque): string
    {
        if ($estoque === null) {
            return '—';
        }

        $codigo = trim((string) ($estoque->codigo ?? ''));
        $nome = trim((string) ($estoque->nome ?? ''));

        if ($codigo !== '' && $nome !== '') {
            return $codigo.' — '.$nome;
        }

        return $nome !== '' ? $nome : ($codigo !== '' ? $codigo : '—');
    }

    public static function funcionarioNome(?RhFuncionario $funcionario): string
    {
        $nome = trim((string) ($funcionario?->nome ?? ''));

        return $nome !== '' ? $nome : '—';
    }

    public static function formatQuantidade(float $value): string
    {
        return number_format($value, 3, ',', '.');
    }

    public static function formatMoney(float $value): string
    {
        return number_format($value, 2, ',', '.');
    }

    public static function formatEmpresaEndereco(?Empresa $empresa): string
    {
        if (! $empresa) {
            return '';
        }

        $partes = array_filter([
            filled($empresa->endereco) ? mb_strtoupper(trim((string) $empresa->endereco), 'UTF-8') : null,
            filled($empresa->numero) ? trim((string) $empresa->numero) : null,
            filled($empresa->bairro) ? mb_strtoupper(trim((string) $empresa->bairro), 'UTF-8') : null,
        ]);

        if ($partes === []) {
            return '';
        }

        $endereco = array_shift($partes);

        if ($partes !== []) {
            $endereco .= ', '.implode(' - ', $partes);
        }

        return 'END: '.$endereco;
    }

    public static function logoDataUri(?Empresa $empresa): ?string
    {
        if (! $empresa || blank($empresa->logo_path)) {
            return null;
        }

        if (! Storage::disk('public')->exists($empresa->logo_path)) {
            return null;
        }

        $contents = Storage::disk('public')->get($empresa->logo_path);
        $mime = Storage::disk('public')->mimeType($empresa->logo_path) ?: 'image/png';

        return 'data:'.$mime.';base64,'.base64_encode($contents);
    }
}
