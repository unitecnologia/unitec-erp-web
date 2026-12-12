<?php

namespace App\Support\UnitecOs;

use App\Models\OrdemServico;
use App\Models\ProductImei;

/**
 * Payload leve para o app Unitec OS.
 */
final class OrdemServicoApiPayload
{
    /**
     * @return array<string, mixed>
     */
    public static function from(OrdemServico $os, ?array $imeisPorProduto = null): array
    {
        $os->loadMissing(['atendente', 'cliente', 'itens.product']);

        $data = $os->data_inicio?->format('d/m/Y');
        $hora = $os->horaInicioExibicao();
        $dataHora = trim(($data ?? '').' '.($hora ?? ''));

        // Em listas, o chamador pré-carrega os IMEIs de todas as OS de uma vez (sem N+1).
        $imeis = $imeisPorProduto ?? self::imeisParaOrdens([$os]);

        $pecas = $os->itens
            ->filter(static fn ($item): bool => ($item->tipo ?? 'P') === 'P')
            ->map(static function ($item) use ($imeis): array {
                $descricao = mb_strtoupper(trim((string) ($item->discriminacao ?: $item->nome ?: '')), 'UTF-8');
                $ean = trim((string) ($item->product?->codigo_barras ?? ''));
                if ($ean === '') {
                    $ean = trim((string) ($item->product?->codigo_barras_caixa ?? ''));
                }
                $productId = $item->product_id ? (int) $item->product_id : 0;

                $preco = (float) ($item->preco ?? 0);
                $qtd = (float) ($item->qtd ?? 1);
                $desconto = (float) ($item->desconto ?? 0);
                $bruto = round($preco * $qtd, 2);
                $total = round(max(0.0, $bruto - $desconto), 2);

                return [
                    'produto_id' => $productId > 0 ? $productId : null,
                    'codigo' => (string) ($item->product?->codigo ?? ''),
                    'codigo_barras' => $ean,
                    'imei' => $productId > 0 ? (string) ($imeis[$productId] ?? '') : '',
                    'descricao' => $descricao,
                    'preco' => $preco,
                    'qtd' => $qtd,
                    'desconto' => $desconto,
                    'total' => $total,
                ];
            })
            ->filter(static fn (array $row): bool => ($row['descricao'] ?? '') !== '')
            ->values()
            ->all();

        $servicos = $os->itens
            ->filter(static fn ($item): bool => ($item->tipo ?? '') === 'S')
            ->map(static function ($item): array {
                $descricao = mb_strtoupper(trim((string) ($item->discriminacao ?: $item->nome ?: '')), 'UTF-8');
                $preco = (float) ($item->preco ?? 0);
                $qtd = (float) ($item->qtd ?? 1);
                $desconto = (float) ($item->desconto ?? 0);
                $bruto = round($preco * $qtd, 2);
                $total = round(max(0.0, $bruto - $desconto), 2);

                return [
                    'produto_id' => $item->product_id ? (int) $item->product_id : null,
                    'codigo' => (string) ($item->product?->codigo ?? ''),
                    'descricao' => $descricao,
                    'preco' => $preco,
                    'qtd' => $qtd,
                    'desconto' => $desconto,
                    'total' => $total,
                ];
            })
            ->filter(static fn (array $row): bool => ($row['descricao'] ?? '') !== '')
            ->values()
            ->all();

        $equipamento = trim((string) ($os->descricao ?: ''));
        if ($equipamento === '') {
            $equipamento = trim((string) ($os->marca ?: $os->marca_veiculo ?: ''));
        }

        $descItensPecas = round(array_sum(array_map(
            static fn (array $r): float => (float) ($r['desconto'] ?? 0),
            $pecas,
        )), 2);
        $descItensServicos = round(array_sum(array_map(
            static fn (array $r): float => (float) ($r['desconto'] ?? 0),
            $servicos,
        )), 2);
        $subPecas = round(array_sum(array_map(
            static fn (array $r): float => (float) ($r['preco'] ?? 0) * (float) ($r['qtd'] ?? 0),
            $pecas,
        )), 2);
        $subServicos = round(array_sum(array_map(
            static fn (array $r): float => (float) ($r['preco'] ?? 0) * (float) ($r['qtd'] ?? 0),
            $servicos,
        )), 2);
        $vlDescPecas = round(max(0.0, (float) ($os->vl_desc_pecas ?? 0)), 2);
        $vlDescServicos = round(max(0.0, (float) ($os->vl_desc_servicos ?? 0)), 2);
        $totalPecas = round(max(0.0, $subPecas - $descItensPecas - $vlDescPecas), 2);
        $totalServicos = round(max(0.0, $subServicos - $descItensServicos - $vlDescServicos), 2);

        return [
            'id' => (int) $os->id,
            'empresa_id' => (int) ($os->empresa_id ?? 0),
            'numero_os' => (string) $os->numero,
            'cliente_id' => $os->cliente_id ? (int) $os->cliente_id : null,
            'cliente' => $os->clienteNome(),
            'telefone' => (string) ($os->fone1 ?: $os->fone2 ?: ''),
            'endereco' => self::endereco($os),
            'equipamento' => $equipamento,
            'modelo' => trim((string) ($os->modelo ?: $os->modelo_veiculo ?: '')),
            'ano' => trim((string) ($os->ano ?: $os->ano_veiculo ?: '')),
            'numero_serie' => trim((string) ($os->numero_serie ?: '')),
            'placa' => trim((string) ($os->placa ?: $os->placa_veiculo ?: '')),
            'km' => $os->km !== null && $os->km !== '' ? (int) $os->km : null,
            'cor' => trim((string) ($os->cor_veiculo ?: '')),
            'chassi' => trim((string) ($os->chassi_veiculo ?: '')),
            'descricao2' => trim((string) ($os->descricao2 ?: '')),
            'problema' => (string) ($os->problema ?: ''),
            'status' => self::statusApp($os),
            'status_codigo' => (string) $os->situacao,
            'data_hora' => $dataHora !== '' ? $dataHora : null,
            'hora_inicio' => $hora,
            'tecnico' => (string) ($os->atendente?->nome ?? ''),
            'servico_realizado' => trim((string) ($os->laudo ?: '')),
            'observacoes' => (string) ($os->observacoes ?: ''),
            'updated_at' => optional($os->updated_at)?->toIso8601String(),
            'pecas' => $pecas,
            'servicos' => $servicos,
            'subtotal_pecas' => $subPecas,
            'subtotal_servicos' => $subServicos,
            'desconto_itens_pecas' => $descItensPecas,
            'desconto_itens_servicos' => $descItensServicos,
            'vl_desc_pecas' => $vlDescPecas,
            'vl_desc_servicos' => $vlDescServicos,
            'total_produtos' => $totalPecas,
            'total_servicos' => $totalServicos,
            'total_geral' => round($totalPecas + $totalServicos, 2),
        ];
    }

    /**
     * Primeiro IMEI de cada produto das OS informadas (1 consulta para o lote inteiro).
     * Só para exibir no app. Não entra no cálculo da OS.
     *
     * @param  iterable<OrdemServico>  $ordens
     * @return array<int, string>
     */
    public static function imeisParaOrdens(iterable $ordens): array
    {
        $ids = [];
        foreach ($ordens as $os) {
            $os->loadMissing('itens');
            foreach ($os->itens as $item) {
                if ($item->product_id) {
                    $ids[(int) $item->product_id] = true;
                }
            }
        }
        if ($ids === []) {
            return [];
        }

        // Menor id por produto (primeiro IMEI cadastrado), sem trazer todos os IMEIs.
        $primeiros = ProductImei::query()
            ->whereIn('product_id', array_keys($ids))
            ->groupBy('product_id')
            ->selectRaw('MIN(id) as id')
            ->pluck('id');
        if ($primeiros->isEmpty()) {
            return [];
        }

        $mapa = [];
        foreach (ProductImei::query()->whereIn('id', $primeiros)->get(['product_id', 'imei']) as $row) {
            $mapa[(int) $row->product_id] = trim((string) ($row->imei ?? ''));
        }

        return $mapa;
    }
    public static function statusApp(OrdemServico $os): string
    {
        if ($os->aguardandoFaturamento()) {
            return 'Em faturamento';
        }

        return match ((string) $os->situacao) {
            OrdemServico::SITUACAO_ABERTA => 'Pendente',
            OrdemServico::SITUACAO_ANDAMENTO => 'Em andamento',
            OrdemServico::SITUACAO_FINALIZADA,
            OrdemServico::SITUACAO_ENTREGUE => 'Finalizada',
            OrdemServico::SITUACAO_CANCELADA => 'Cancelada',
            default => $os->situacaoLabel(),
        };
    }

    /**
     * Situações operacionais que o app pode gravar via PUT `status`.
     * Finalizar/cancelar/faturar NÃO passam por aqui — usam `finalizar` ou o ERP.
     */
    public static function situacaoFromApp(string $status): ?string
    {
        return match (trim($status)) {
            'Pendente' => OrdemServico::SITUACAO_ABERTA,
            'Em andamento' => OrdemServico::SITUACAO_ANDAMENTO,
            // Apps antigos enviavam "Em faturamento" cedo demais; ignorar (exige finalizar=true).
            'Em faturamento', 'Finalizada', 'Cancelada' => null,
            default => null,
        };
    }

    /** Status que o app não pode aplicar direto (bypassariam faturamento/reabertura). */
    public static function statusProibidoSemFluxoOficial(string $status): bool
    {
        return in_array(trim($status), ['Finalizada', 'Cancelada'], true);
    }

    private static function endereco(OrdemServico $os): string
    {
        $partes = array_filter([
            trim((string) ($os->endereco ?? '')),
            trim((string) ($os->bairro ?? '')),
            trim((string) ($os->cidade ?? '')),
            trim((string) ($os->uf ?? '')),
        ], static fn (string $p): bool => $p !== '');

        return implode(' — ', $partes);
    }
}
