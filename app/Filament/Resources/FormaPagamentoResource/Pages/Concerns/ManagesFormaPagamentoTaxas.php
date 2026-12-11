<?php

namespace App\Filament\Resources\FormaPagamentoResource\Pages\Concerns;

use App\Models\CartaoBandeira;
use App\Models\CartaoMaquininha;
use App\Models\CartaoTaxa;
use App\Models\FormaPagamento;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

trait ManagesFormaPagamentoTaxas
{
    public ?int $taxasEditorMaquininhaId = null;

    public ?int $taxasEditorBandeiraId = null;

    /** Índice da aba de parcelas (0 = 1x–12x, 1 = 13x–24x, …). */
    public int $taxasEditorAbaIndex = 0;

    /**
     * Valores do editor da combinação selecionada.
     * Chave = qtd_parcelas; valor string vazia = não cadastrada; "0" = taxa zero.
     *
     * @var array<int|string, string>
     */
    public array $taxasEditorValores = [];

    /**
     * Memória de todas as combinações editadas nesta sessão do formulário.
     * Chave = "{maquininhaId}:{bandeiraId}"; valor = map qtd => string taxa.
     *
     * @var array<string, array<int, string>>
     */
    public array $taxasPorCombo = [];

    /**
     * @return list<array{qtd: int, label: string}>
     */
    public function taxasParcelasDisponiveis(): array
    {
        $tipo = (string) ($this->form['tipo'] ?? '');
        $max = (int) ($this->form['max_parcelas'] ?? 0);

        return CartaoTaxa::parcelasDisponiveisParaTipo($tipo, $max > 0 ? $max : null);
    }

    /**
     * Abas dinâmicas conforme o Nº Máximo de Parcelas (até 36x).
     *
     * @return list<array{index: int, label: string, de: int, ate: int, parcelas: list<array{qtd: int, label: string}>}>
     */
    public function taxasAbasDisponiveis(): array
    {
        return CartaoTaxa::abasDeParcelas($this->taxasParcelasDisponiveis());
    }

    /**
     * Parcelas da aba ativa (até 12 = 3 colunas × 4 linhas).
     *
     * @return list<array{qtd: int, label: string}>
     */
    public function taxasParcelasAbaAtual(): array
    {
        $abas = $this->taxasAbasDisponiveis();
        if ($abas === []) {
            return [];
        }

        $this->garantirTaxasEditorAbaValida($abas);

        return $abas[$this->taxasEditorAbaIndex]['parcelas'] ?? $abas[0]['parcelas'];
    }

    public function selecionarTaxasAba(int $index): void
    {
        $this->persistEditorNoMapa();
        $abas = $this->taxasAbasDisponiveis();
        if ($abas === []) {
            $this->taxasEditorAbaIndex = 0;

            return;
        }

        $this->taxasEditorAbaIndex = max(0, min(count($abas) - 1, $index));
    }

    /**
     * @param  list<array{index: int, label: string, de: int, ate: int, parcelas: list<array{qtd: int, label: string}>}>|null  $abas
     */
    protected function garantirTaxasEditorAbaValida(?array $abas = null): void
    {
        $abas ??= $this->taxasAbasDisponiveis();
        if ($abas === []) {
            $this->taxasEditorAbaIndex = 0;

            return;
        }

        if ($this->taxasEditorAbaIndex < 0 || $this->taxasEditorAbaIndex >= count($abas)) {
            $this->taxasEditorAbaIndex = 0;
        }
    }

    /**
     * @return array<int, string>
     */
    public function taxasMaquininhaOptions(): array
    {
        return CartaoMaquininha::query()
            ->ativas()
            ->orderByPopularidade()
            ->pluck('nome', 'id')
            ->map(fn ($nome): string => (string) $nome)
            ->all();
    }

    /**
     * @return array<int, string>
     */
    public function taxasBandeiraOptions(): array
    {
        return CartaoBandeira::query()
            ->ativas()
            ->orderByPopularidade()
            ->pluck('nome', 'id')
            ->map(fn ($nome): string => (string) $nome)
            ->all();
    }

    /**
     * Resumo compacto das combinações com pelo menos uma taxa cadastrada.
     *
     * @return list<array{key: string, maquininha: string, bandeira: string, qtd: int}>
     */
    public function getTaxasResumoProperty(): array
    {
        $maqNomes = CartaoMaquininha::query()->pluck('nome', 'id')->all();
        $bandNomes = CartaoBandeira::query()->pluck('nome', 'id')->all();

        $resumo = [];

        foreach ($this->taxasPorCombo as $key => $valores) {
            $cadastradas = 0;
            foreach ($valores as $raw) {
                if ($this->taxaValorCadastrado((string) $raw)) {
                    $cadastradas++;
                }
            }

            if ($cadastradas === 0) {
                continue;
            }

            $parts = explode(':', (string) $key, 2);
            $maqId = (int) ($parts[0] ?? 0);
            $bandId = (int) ($parts[1] ?? 0);
            $resumo[] = [
                'key' => (string) $key,
                'maquininha' => (string) ($maqNomes[$maqId] ?? ('#'.$maqId)),
                'bandeira' => (string) ($bandNomes[$bandId] ?? ('#'.$bandId)),
                'qtd' => $cadastradas,
            ];
        }

        usort($resumo, static function (array $a, array $b): int {
            return [$a['maquininha'], $a['bandeira']] <=> [$b['maquininha'], $b['bandeira']];
        });

        return $resumo;
    }

    public function updatingTaxasEditorMaquininhaId(mixed $value): void
    {
        // Persiste a combinação ainda selecionada antes do Livewire trocar o id.
        $this->persistEditorNoMapa();
    }

    public function updatedTaxasEditorMaquininhaId(mixed $value): void
    {
        $this->taxasEditorMaquininhaId = $value !== null && $value !== '' ? (int) $value : null;
        $this->garantirTaxasEditorAbaValida();
        $this->carregarEditorDoMapa();
    }

    public function updatingTaxasEditorBandeiraId(mixed $value): void
    {
        $this->persistEditorNoMapa();
    }

    public function updatedTaxasEditorBandeiraId(mixed $value): void
    {
        $this->taxasEditorBandeiraId = $value !== null && $value !== '' ? (int) $value : null;
        $this->garantirTaxasEditorAbaValida();
        $this->carregarEditorDoMapa();
    }

    public function updatedTaxasEditorValores(mixed $value): void
    {
        $this->persistEditorNoMapa();
    }

    public function selecionarTaxasCombo(string $key): void
    {
        $this->persistEditorNoMapa();

        $parts = explode(':', $key, 2);
        $maqId = (int) ($parts[0] ?? 0);
        $bandId = (int) ($parts[1] ?? 0);
        if ($maqId <= 0 || $bandId <= 0) {
            return;
        }

        $this->taxasEditorMaquininhaId = $maqId;
        $this->taxasEditorBandeiraId = $bandId;
        $this->carregarEditorDoMapa();
    }

    public function limparTaxasComboAtual(): void
    {
        if ($this->taxasEditorMaquininhaId === null || $this->taxasEditorBandeiraId === null) {
            return;
        }

        $key = CartaoTaxa::comboKey((int) $this->taxasEditorMaquininhaId, (int) $this->taxasEditorBandeiraId);
        unset($this->taxasPorCombo[$key]);
        $this->taxasEditorValores = $this->valoresVaziosParaTipoAtual();
    }

    protected function resetTaxasEditor(): void
    {
        $this->taxasEditorMaquininhaId = null;
        $this->taxasEditorBandeiraId = null;
        $this->taxasEditorAbaIndex = 0;
        $this->taxasEditorValores = [];
        $this->taxasPorCombo = [];
    }

    protected function hydrateTaxasFromForma(?int $formaId): void
    {
        $this->resetTaxasEditor();

        if ($formaId === null || $formaId <= 0 || ! Schema::hasTable('cartao_taxas')) {
            return;
        }

        $rows = CartaoTaxa::query()
            ->where('forma_pagamento_id', $formaId)
            ->orderBy('cartao_maquininha_id')
            ->orderBy('cartao_bandeira_id')
            ->orderBy('qtd_parcelas')
            ->get(['cartao_maquininha_id', 'cartao_bandeira_id', 'qtd_parcelas', 'taxa_percentual']);

        foreach ($rows as $row) {
            $key = CartaoTaxa::comboKey((int) $row->cartao_maquininha_id, (int) $row->cartao_bandeira_id);
            if (! isset($this->taxasPorCombo[$key])) {
                $this->taxasPorCombo[$key] = [];
            }
            $this->taxasPorCombo[$key][(int) $row->qtd_parcelas] = $this->formatTaxaInput((float) $row->taxa_percentual);
        }
    }

    /**
     * Persiste o mapa de taxas da forma. Célula vazia = remove (não cadastrada); 0 = grava taxa zero.
     */
    protected function syncCartaoTaxas(int $formaId): void
    {
        if (! Schema::hasTable('cartao_taxas')) {
            return;
        }

        $this->persistEditorNoMapa();

        $controleAtivo = (bool) ($this->form['controle_taxas_cartao'] ?? false);
        $tipo = (string) ($this->form['tipo'] ?? '');
        $ui = FormaPagamento::uiCamposPorTipo($tipo);

        if (! $controleAtivo || empty($ui['controle_taxas_cartao'])) {
            CartaoTaxa::query()->where('forma_pagamento_id', $formaId)->delete();

            return;
        }

        $parcelasOk = [];
        foreach ($this->taxasParcelasDisponiveis() as $item) {
            $parcelasOk[(int) $item['qtd']] = true;
        }

        $desejadas = [];

        foreach ($this->taxasPorCombo as $key => $valores) {
            [$maqId, $bandId] = array_map('intval', explode(':', (string) $key, 2) + [0, 0]);
            if ($maqId <= 0 || $bandId <= 0) {
                continue;
            }

            foreach ($valores as $qtdRaw => $taxaRaw) {
                $qtd = (int) $qtdRaw;
                if ($qtd < CartaoTaxa::QTD_PARCELAS_MIN || $qtd > CartaoTaxa::QTD_PARCELAS_MAX) {
                    continue;
                }
                if (! isset($parcelasOk[$qtd])) {
                    continue;
                }
                if (! $this->taxaValorCadastrado((string) $taxaRaw)) {
                    continue;
                }

                $desejadas[$maqId.':'.$bandId.':'.$qtd] = [
                    'forma_pagamento_id' => $formaId,
                    'cartao_maquininha_id' => $maqId,
                    'cartao_bandeira_id' => $bandId,
                    'qtd_parcelas' => $qtd,
                    'taxa_percentual' => $this->parseTaxaPercentual($taxaRaw),
                ];
            }
        }

        DB::transaction(function () use ($formaId, $desejadas, $parcelasOk): void {
            $existentes = CartaoTaxa::query()
                ->where('forma_pagamento_id', $formaId)
                ->get();

            $vistos = [];

            foreach ($existentes as $row) {
                $k = ((int) $row->cartao_maquininha_id).':'
                    .((int) $row->cartao_bandeira_id).':'
                    .((int) $row->qtd_parcelas);
                $qtd = (int) $row->qtd_parcelas;

                if (! isset($desejadas[$k])) {
                    // Preserva taxas fora do Nº Máximo atual (usuário pode voltar o teto depois).
                    if (! isset($parcelasOk[$qtd])) {
                        continue;
                    }
                    $row->delete();

                    continue;
                }

                $novo = $desejadas[$k]['taxa_percentual'];
                if ((float) $row->taxa_percentual !== (float) $novo) {
                    $row->taxa_percentual = $novo;
                    $row->save();
                }
                $vistos[$k] = true;
            }

            foreach ($desejadas as $k => $payload) {
                if (isset($vistos[$k])) {
                    continue;
                }
                CartaoTaxa::create($payload);
            }
        });
    }

    protected function persistEditorNoMapa(): void
    {
        if ($this->taxasEditorMaquininhaId === null || $this->taxasEditorBandeiraId === null) {
            return;
        }

        $key = CartaoTaxa::comboKey((int) $this->taxasEditorMaquininhaId, (int) $this->taxasEditorBandeiraId);
        // Merge: preserva qtds de outras abas se o Livewire só reenviar a aba visível.
        $merged = $this->taxasPorCombo[$key] ?? [];

        foreach ($this->taxasEditorValores as $qtd => $raw) {
            $qtd = (int) $qtd;
            $texto = trim((string) $raw);
            if ($texto === '') {
                unset($merged[$qtd]);
            } else {
                $merged[$qtd] = $texto;
            }
        }

        if ($merged === []) {
            unset($this->taxasPorCombo[$key]);
        } else {
            $this->taxasPorCombo[$key] = $merged;
        }
    }

    protected function carregarEditorDoMapa(): void
    {
        $this->garantirTaxasEditorAbaValida();
        $base = $this->valoresVaziosParaTipoAtual();

        if ($this->taxasEditorMaquininhaId === null || $this->taxasEditorBandeiraId === null) {
            $this->taxasEditorValores = $base;

            return;
        }

        $key = CartaoTaxa::comboKey((int) $this->taxasEditorMaquininhaId, (int) $this->taxasEditorBandeiraId);
        $salvos = $this->taxasPorCombo[$key] ?? [];

        foreach ($salvos as $qtd => $valor) {
            $qtd = (int) $qtd;
            if (array_key_exists($qtd, $base) || array_key_exists((string) $qtd, $base)) {
                $base[$qtd] = (string) $valor;
            }
        }

        $this->taxasEditorValores = $base;
    }
    /**
     * @return array<int, string>
     */
    protected function valoresVaziosParaTipoAtual(): array
    {
        $valores = [];
        foreach ($this->taxasParcelasDisponiveis() as $item) {
            $valores[(int) $item['qtd']] = '';
        }

        return $valores;
    }

    protected function taxaValorCadastrado(string $raw): bool
    {
        $texto = trim(str_replace(['%', ' '], '', $raw));

        if ($texto === '') {
            return false;
        }

        return $this->normalizeTaxaDecimalString($texto) !== null;
    }

    /**
     * Aceita 2,99 / 11.96 / 0 e devolve float com até 4 casas.
     */
    protected function parseTaxaPercentual(mixed $raw): float
    {
        $texto = trim(str_replace(['%', ' '], '', (string) $raw));
        if ($texto === '') {
            return 0.0;
        }

        $normalizado = $this->normalizeTaxaDecimalString($texto);

        return $normalizado === null ? 0.0 : round((float) $normalizado, 4);
    }

    /**
     * Exibe percentual no padrão BR (2,99 / 11,96), preservando até 4 casas úteis.
     */
    protected function formatTaxaInput(float $valor): string
    {
        $rounded = round($valor, 4);
        $texto = number_format($rounded, 4, ',', '');
        [$inteiro, $decimais] = array_pad(explode(',', $texto, 2), 2, '00');
        $decimais = rtrim($decimais, '0');
        if (strlen($decimais) < 2) {
            $decimais = str_pad($decimais, 2, '0');
        }

        return $inteiro.','.$decimais;
    }

    /**
     * @return non-empty-string|null decimal com ponto, pronto para (float)
     */
    protected function normalizeTaxaDecimalString(string $texto): ?string
    {
        if (! preg_match('/^\d{1,3}([.,]\d{1,4})?$/', $texto)) {
            return null;
        }

        if (str_contains($texto, ',') && str_contains($texto, '.')) {
            // 1.234,56 (BR) vs 1,234.56 (US)
            if (strrpos($texto, ',') > strrpos($texto, '.')) {
                $texto = str_replace('.', '', $texto);
                $texto = str_replace(',', '.', $texto);
            } else {
                $texto = str_replace(',', '', $texto);
            }
        } else {
            $texto = str_replace(',', '.', $texto);
        }

        return is_numeric($texto) ? $texto : null;
    }
}
