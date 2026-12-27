<?php

namespace App\Support\Erp\Nfe;

/**
 * Pagina o DANFE em folhas A4: quadro de produtos até o rodapé,
 * informações complementares só na última folha, sem alterar a altura das linhas.
 */
final class NfeDanfePageLayout
{
    public const PAGE_INNER_MM = 276.0;

    /**
     * @param  array<string, mixed>  $data
     * @return list<array{first: bool, last: bool, itens: list<array<string, mixed>>, fillMm: float}>
     */
    public function paginate(array $data): array
    {
        $itens = array_values($data['itens'] ?? []);
        $heights = [];
        foreach ($itens as $item) {
            $heights[] = $this->itemHeightMm(is_array($item) ? $item : []);
        }

        $complMm = $this->complHeightMm(
            (string) ($data['informacoesComplementares'] ?? ''),
            (string) ($data['informacoesFisco'] ?? ''),
        );
        $firstOverhead = $this->firstPageOverheadMm($data);
        $contOverhead = $this->continuationOverheadMm();

        $rawPages = [];
        $index = 0;
        $total = count($itens);

        do {
            $first = $rawPages === [];
            $available = self::PAGE_INNER_MM - ($first ? $firstOverhead : $contOverhead);
            $pageItens = [];
            $pageHeights = [];
            $used = 0.0;

            while ($index < $total && ($used + $heights[$index]) <= $available + 0.05) {
                $pageItens[] = $itens[$index];
                $pageHeights[] = $heights[$index];
                $used += $heights[$index];
                $index++;
            }

            if ($pageItens === [] && $index < $total) {
                $pageItens[] = $itens[$index];
                $pageHeights[] = $heights[$index];
                $used += $heights[$index];
                $index++;
            }

            $rawPages[] = [
                'first' => $first,
                'itens' => $pageItens,
                'heights' => $pageHeights,
                'used' => $used,
                'available' => $available,
            ];
        } while ($index < $total);

        $lastIdx = array_key_last($rawPages);
        $last = $rawPages[$lastIdx];
        if (($last['used'] + $complMm) > $last['available'] + 0.05 && $last['itens'] !== []) {
            $movedItens = [];
            $movedHeights = [];
            while ($last['itens'] !== [] && ($last['used'] + $complMm) > $last['available'] + 0.05) {
                array_unshift($movedItens, array_pop($last['itens']));
                $h = array_pop($last['heights']);
                array_unshift($movedHeights, $h);
                $last['used'] -= $h;
            }
            $rawPages[$lastIdx] = $last;

            if ($movedItens !== []) {
                $available = self::PAGE_INNER_MM - $contOverhead;
                $rawPages[] = [
                    'first' => false,
                    'itens' => $movedItens,
                    'heights' => $movedHeights,
                    'used' => array_sum($movedHeights),
                    'available' => $available,
                ];
            } elseif ($last['itens'] === [] && $rawPages[$lastIdx]['first'] === false) {
                // página de continuação ficou só com o quadro vazio + complementar
            } elseif ($last['itens'] === [] && $rawPages[$lastIdx]['first'] === true) {
                $available = self::PAGE_INNER_MM - $contOverhead;
                $rawPages[] = [
                    'first' => false,
                    'itens' => [],
                    'heights' => [],
                    'used' => 0.0,
                    'available' => $available,
                ];
            }
        }

        $pages = [];
        $count = count($rawPages);
        foreach ($rawPages as $i => $page) {
            $isLast = $i === $count - 1;
            $fill = $page['available'] - $page['used'] - ($isLast ? $complMm : 0.0);
            $pages[] = [
                'first' => (bool) $page['first'],
                'last' => $isLast,
                'itens' => $page['itens'],
                'fillMm' => max(0.0, round($fill, 2)),
            ];
        }

        return $pages;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function firstPageOverheadMm(array $data): float
    {
        $totais = is_array($data['totais'] ?? null) ? $data['totais'] : [];
        $duplicatas = $data['duplicatas'] ?? [];
        $fatura = is_array($data['fatura'] ?? null) ? $data['fatura'] : [];
        $hasFatura = $duplicatas !== []
            || filled($fatura['numero'] ?? null)
            || filled($fatura['valor_liquido'] ?? null);

        $mm = 14.6; // canhoto
        $mm += 43.0; // cabeçalho com Folha X/Y
        $mm += 22.4; // destinatário
        if ($hasFatura) {
            $mm += 7.0;
        }
        $mm += 14.4; // totais produtos
        $mm += 8.4; // ICMS
        if (! empty($totais['tem_fcp']) || ! empty($totais['tem_difal'])) {
            $mm += 6.2;
        }
        if (! empty($totais['tem_icms_mono'])) {
            $mm += 6.2;
        }
        $mm += 6.4; // IBS/CBS
        if (! empty($totais['tem_rtc_mono'])) {
            $mm += 6.2;
        }
        $mm += 20.2; // transportador
        $mm += 6.2; // títulos do quadro
        if (! empty($data['espelho'])) {
            $mm += 12.0;
        }

        return $mm;
    }

    public function continuationOverheadMm(): float
    {
        return 43.0 + 6.2;
    }

    /**
     * @param  array<string, mixed>  $item
     */
    public function itemHeightMm(array $item): float
    {
        $codigo = trim((string) ($item['codigo'] ?? ''));
        $descricao = trim((string) ($item['descricao'] ?? ''));
        $info = trim((string) ($item['info_adicionais'] ?? ''));
        $linha = trim($codigo.' — '.$descricao);

        $leftLines = $this->wrapLines($linha, 38);
        if ($info !== '') {
            $leftLines += $this->wrapLines($info, 38);
        }
        $leftLines += 1; // NCM

        $rightLines = 2; // CST / CFOP
        if (filled($item['cst_ibs_cbs'] ?? null)) {
            $rightLines++;
        }

        $baseLines = 0;
        if (filled($item['base_icms'] ?? null)) {
            $baseLines++;
        }
        if (! empty($item['tem_ibscbs']) && filled($item['base_ibs_cbs'] ?? null)) {
            $baseLines++;
        }
        if (! empty($item['tem_is']) && filled($item['base_is'] ?? null)) {
            $baseLines++;
        }
        if (! empty($item['tem_mono']) && filled($item['mono_base'] ?? null)) {
            $baseLines++;
        }

        $aliqLines = 0;
        if (filled($item['aliq_icms'] ?? null)) {
            $aliqLines++;
        }
        if (! empty($item['tem_mono']) || ! empty($item['tem_ibscbs'])) {
            $aliqLines += 3;
        }

        $lines = max($leftLines, $rightLines, $baseLines, $aliqLines, 2);
        $height = 5.7 + max(0, $lines - 2) * 2.4;

        return round($height, 2);
    }

    public function complHeightMm(string $complementares, string $fisco): float
    {
        $left = max(1, $this->wrapLines($complementares !== '' ? $complementares : ' ', 148));
        $right = max(1, $this->wrapLines($fisco !== '' ? $fisco : ' ', 42));
        $lines = max($left, $right);

        return max(10.6, round(5.0 + ($lines * 2.35), 2));
    }

    private function wrapLines(string $text, int $charsPerLine): int
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? $text);
        if ($text === '') {
            return 1;
        }

        $charsPerLine = max(8, $charsPerLine);
        $lines = 0;
        foreach (preg_split("/\r\n|\n|\r/", $text) ?: [$text] as $paragraph) {
            $len = mb_strlen(trim((string) $paragraph));
            $lines += max(1, (int) ceil($len / $charsPerLine));
        }

        return max(1, $lines);
    }
}
