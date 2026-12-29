<?php

namespace App\Support\Erp;

use App\Models\Empresa;
use App\Models\Product;
use App\Support\Erp\Balanca\BalancaProductRules;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class ProductFormValidator
{
    /**
     * @param  array<string, mixed>  $data
     */
    public static function validateBeforeSave(array $data, ?int $excludeProductId = null): void
    {
        $descricao = Str::upper(trim((string) ($data['descricao'] ?? '')));

        if ($descricao === '') {
            throw ValidationException::withMessages([
                'descricao' => 'Digite DESCRIÇÃO!',
            ]);
        }

        $precoVenda = (float) ($data['preco_venda'] ?? 0);

        if ($precoVenda < 0) {
            throw ValidationException::withMessages([
                'preco_venda' => 'Preço de Varejo não pode ser negativo.',
            ]);
        }

        $unidade = trim((string) ($data['unidade'] ?? ''));

        if ($unidade === '') {
            throw ValidationException::withMessages([
                'unidade' => 'Digite a Unidade!',
            ]);
        }

        self::validateCstIcms((string) ($data['cst_icms'] ?? ''));

        self::validateServicoFiscal($data);

        self::validateCestFormat($data);

        self::validateCombustivel($data);

        self::validateDuplicateBarcode($data, $excludeProductId);

        self::validateDuplicateBarcodeCaixa($data, $excludeProductId);

        self::validateDuplicateReferencia($data, $excludeProductId);

        self::validateBalanca($data);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function normalizeServicoFiscal(array $data): array
    {
        $data['c_trib_nac'] = self::digitsOrNull($data['c_trib_nac'] ?? null);
        $data['c_nbs'] = self::digitsOrNull($data['c_nbs'] ?? null);
        $data['c_trib_mun'] = self::codeOrNull($data['c_trib_mun'] ?? null);
        $data['c_ind_op'] = self::digitsOrNull($data['c_ind_op'] ?? null);

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function validateServicoFiscal(array $data): void
    {
        if (! ($data['is_servico'] ?? false)) {
            return;
        }

        $tribNac = (string) ($data['c_trib_nac'] ?? '');
        $nbs = (string) ($data['c_nbs'] ?? '');
        $tribMun = (string) ($data['c_trib_mun'] ?? '');
        $indOp = (string) ($data['c_ind_op'] ?? '');

        if (strlen($tribNac) !== 6) {
            throw ValidationException::withMessages([
                'c_trib_nac' => 'Informe o código de tributação nacional com 6 dígitos.',
            ]);
        }

        if (strlen($nbs) !== 9) {
            throw ValidationException::withMessages([
                'c_nbs' => 'Informe a NBS com 9 dígitos.',
            ]);
        }

        if ($tribMun !== '' && strlen($tribMun) > 20) {
            throw ValidationException::withMessages([
                'c_trib_mun' => 'O código municipal deve ter no máximo 20 caracteres.',
            ]);
        }

        if ($indOp !== '' && strlen($indOp) !== 6) {
            throw ValidationException::withMessages([
                'c_ind_op' => 'O indicador da operação deve ter 6 dígitos.',
            ]);
        }
    }

    protected static function digitsOrNull(mixed $value): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $value) ?? '';

        return $digits === '' ? null : $digits;
    }

    protected static function codeOrNull(mixed $value): ?string
    {
        $code = strtoupper(trim((string) $value));
        $code = preg_replace('/[^A-Z0-9]/', '', $code) ?? '';

        return $code === '' ? null : $code;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function validateBalanca(array $data): void
    {
        $messages = BalancaProductRules::criticas($data);

        if ($messages === []) {
            return;
        }

        throw ValidationException::withMessages($messages);
    }

    public static function validateGradeStock(array $data, float $gradeTotalQty, bool $bloquearEstoqueNegativo = false): void
    {
        if (! $bloquearEstoqueNegativo) {
            return;
        }

        if (! ($data['is_grade'] ?? false) || ! ($data['contr_est_grade'] ?? false)) {
            return;
        }

        $estoque = BrDecimal::parse($data['estoque'] ?? 0, 3);

        if (round($gradeTotalQty, 3) !== round($estoque, 3)) {
            throw ValidationException::withMessages([
                'estoque' => 'Quantidade em Grade é diferente de Estoque Atual!',
            ]);
        }
    }

    protected static function validateCstIcms(string $cst): void
    {
        $cst = trim($cst);

        if (strlen($cst) !== 3) {
            throw ValidationException::withMessages([
                'cst_icms' => 'CST ICMS inválido.',
            ]);
        }

        $first = (int) $cst[0];
        $lastTwo = (int) substr($cst, 1, 2);

        if ($first < 0 || $first > 7) {
            throw ValidationException::withMessages([
                'cst_icms' => 'CST ICMS inválido.',
            ]);
        }

        if (! in_array($lastTwo, [0, 10, 20, 30, 40, 41, 50, 51, 60, 61, 70, 90], true)) {
            throw ValidationException::withMessages([
                'cst_icms' => 'CST ICMS inválido.',
            ]);
        }
    }

    /**
     * CEST no cadastro é opcional: produto ST migrado pode ainda não ter o código.
     * Se informado, exige 7 dígitos. A emissão continua validando CEST inválido
     * e só inclui o campo no XML quando houver valor.
     *
     * @param  array<string, mixed>  $data
     */
    protected static function validateCestFormat(array $data): void
    {
        $cest = trim((string) ($data['cest'] ?? ''));
        if ($cest === '') {
            return;
        }

        $digits = preg_replace('/\D/', '', $cest) ?? '';
        if (strlen($digits) !== 7) {
            throw ValidationException::withMessages([
                'cest' => 'CEST deve ter 7 dígitos.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function validateCombustivel(array $data): void
    {
        if (! ($data['is_combustivel'] ?? false)) {
            return;
        }

        $anp = preg_replace('/\D/', '', (string) ($data['anp_code'] ?? '')) ?? '';
        if (strlen($anp) !== 9) {
            throw ValidationException::withMessages([
                'anp_code' => 'Informe o Código ANP com 9 dígitos na aba Combustível (obrigatório para gerar o grupo comb na NF-e/NFC-e).',
            ]);
        }

        $glp = BrDecimal::parse($data['glp_pct'] ?? 0, 2);
        $gnn = BrDecimal::parse($data['gnn_pct'] ?? 0, 2);
        $gni = BrDecimal::parse($data['gni_pct'] ?? 0, 2);
        $sum = round($glp + $gnn + $gni, 2);

        if ($anp === '210203001') {
            if ($sum !== 100.0) {
                throw ValidationException::withMessages([
                    'glp_pct' => 'Para GLP (ANP 210203001), a soma de GLP% + GNn% + GNi% deve ser 100%.',
                ]);
            }

            return;
        }

        if ($sum > 0) {
            throw ValidationException::withMessages([
                'glp_pct' => 'Percentuais de GLP/GNn/GNi só se aplicam ao código ANP 210203001 (GLP). Limpe esses campos ou altere o Código ANP.',
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function validateDuplicateBarcode(array $data, ?int $excludeProductId): void
    {
        $barcode = preg_replace('/\D/', '', (string) ($data['codigo_barras'] ?? ''));

        if ($barcode === '' || strtoupper(trim((string) ($data['codigo_barras'] ?? ''))) === 'SEM GTIN') {
            return;
        }

        $existing = Product::query()
            ->where('codigo_barras', $barcode)
            ->when($excludeProductId, fn ($query) => $query->where('id', '!=', $excludeProductId))
            ->first();

        if ($existing) {
            throw ValidationException::withMessages([
                'codigo_barras' => 'Já existe produto cadastrado com este CÓDIGO DE BARRAS! '
                    . $existing->codigo . '-' . $existing->descricao,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function validateDuplicateBarcodeCaixa(array $data, ?int $excludeProductId): void
    {
        $barcode = preg_replace('/\D/', '', (string) ($data['codigo_barras_caixa'] ?? ''));

        if ($barcode === '') {
            return;
        }

        $existing = Product::query()
            ->where('codigo_barras_caixa', $barcode)
            ->when($excludeProductId, fn ($query) => $query->where('id', '!=', $excludeProductId))
            ->first();

        if ($existing) {
            throw ValidationException::withMessages([
                'codigo_barras_caixa' => 'Já existe produto cadastrado com este CÓDIGO DE BARRAS DA CAIXA! '
                    .$existing->codigo.'-'.$existing->descricao,
            ]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected static function validateDuplicateReferencia(array $data, ?int $excludeProductId): void
    {
        $referencia = trim((string) ($data['referencia'] ?? ''));

        if ($referencia === '') {
            return;
        }

        $existing = Product::query()
            ->where('referencia', $referencia)
            ->when($excludeProductId, fn ($query) => $query->where('id', '!=', $excludeProductId))
            ->first();

        if ($existing) {
            throw ValidationException::withMessages([
                'referencia' => 'Referência já cadastrada!',
            ]);
        }
    }

    public static function normalizeBarcodeForSave(array $data): array
    {
        $barcode = trim((string) ($data['codigo_barras'] ?? ''));

        if ($barcode === '') {
            $codigo = (int) preg_replace('/\D/', '', (string) ($data['codigo'] ?? '0'));
            $data['codigo_barras'] = $codigo > 0
                ? ProductEanGenerator::generate($codigo)
                : 'SEM GTIN';
        } elseif (strtoupper($barcode) === 'SEM GTIN') {
            $data['codigo_barras'] = 'SEM GTIN';
        } else {
            $data['codigo_barras'] = preg_replace('/\D/', '', $barcode);
        }

        if (trim((string) ($data['referencia'] ?? '')) === '') {
            $data['referencia'] = (string) ($data['codigo'] ?? '');
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public static function fiscalDefaultsFromEmpresa(?Empresa $empresa): array
    {
        // CRT 3: herda exatamente o Imposto Padrão (pode vir vazio — contador preenche).
        // Demais regimes: se o campo da empresa estiver vazio, usa fallback histórico do Simples.
        $crt = \App\Support\Fiscal\RegimeCrtMapper::toCrt($empresa?->regime_tributario ?? 'simples', false);
        $exatoQuandoVazio = $crt === 3;

        $pad = static function (?string $value, string $fallback, int $length) use ($exatoQuandoVazio): string {
            $trimmed = trim((string) ($value ?? ''));
            if ($trimmed === '') {
                return $exatoQuandoVazio ? '' : str_pad(
                    substr($fallback, 0, $length),
                    $length,
                    '0',
                    STR_PAD_LEFT,
                );
            }

            return str_pad(substr($trimmed, 0, $length), $length, '0', STR_PAD_LEFT);
        };

        $nullable = static function (mixed $value): ?string {
            $trimmed = trim((string) ($value ?? ''));

            return $trimmed === '' ? null : $trimmed;
        };

        $cfopInterno = (string) ($empresa?->param_imp_cfop_venda ?? '5102');
        $cfopExterno = trim((string) ($empresa?->param_imp_cfop_externo ?? ''));
        if ($cfopExterno === '') {
            $cfopExterno = self::cfopExternoFromInterno($cfopInterno);
        }

        $cst = $pad($empresa?->param_imp_icms_cst ?? null, '000', 3);
        $csosn = $pad($empresa?->param_imp_csosn ?? null, '102', 3);
        $cstExterno = $pad($empresa?->param_imp_icms_cst_externo ?? null, $cst !== '' ? $cst : '000', 3);
        $csosnExterno = $pad($empresa?->param_imp_csosn_externo ?? null, $csosn !== '' ? $csosn : '102', 3);

        // Só Imposto Padrão / produto — sem copiar DIFAL.
        $fcp = $empresa?->param_imp_fcp_pct ?? 0;

        $motivoDeson = $nullable($empresa?->param_imp_motivo_desoneracao);

        return [
            'cfop_interno' => $cfopInterno,
            'origem' => (int) ($empresa?->param_imp_origem ?? 0),
            'cst_icms' => $cst,
            'csosn' => $csosn,
            'aliq_icms' => (float) ($empresa?->param_imp_icms_aliquota ?? 0),
            'cfop_externo' => $cfopExterno,
            'cst_externo' => $cstExterno,
            'csosn_externo' => $csosnExterno,
            'aliq_icms_externo' => (float) ($empresa?->param_imp_icms_aliquota_externo ?? $empresa?->param_imp_icms_aliquota ?? 0),
            'cst_entrada' => $pad($empresa?->param_imp_pis_cst ?? null, '99', 2),
            'cst_saida' => $pad($empresa?->param_imp_cofins_cst ?? null, '99', 2),
            'cst_cofins' => $pad(
                $empresa?->param_imp_cst_cofins ?? $empresa?->param_imp_cofins_cst ?? null,
                '99',
                2,
            ),
            'aliq_pis' => (float) ($empresa?->param_imp_pis_aliquota ?? 0),
            'aliq_cofins' => (float) ($empresa?->param_imp_cofins_aliquota ?? 0),
            'cst_ipi' => $pad($empresa?->param_imp_ipi_cst ?? null, '99', 2),
            'aliq_ipi' => (float) ($empresa?->param_imp_ipi_aliquota ?? 0),
            'cod_enq_ipi' => $nullable($empresa?->param_imp_cod_enq_ipi),
            'fcp_pct' => (float) $fcp,
            'mva_pct' => (float) ($empresa?->param_imp_mva_pct ?? 0),
            'mva_normal' => (float) ($empresa?->param_imp_mva_normal ?? 0),
            'reducao_base_pct' => (float) ($empresa?->param_imp_reducao_base_pct ?? 0),
            'cod_beneficio' => $nullable($empresa?->param_imp_cod_beneficio),
            'tipo_tributacao' => $nullable($empresa?->param_imp_tipo_tributacao),
            'icms_diferido' => (float) ($empresa?->param_imp_icms_diferido ?? 0),
            'aliq_deson' => (float) ($empresa?->param_imp_aliq_deson ?? 0),
            'motivo_desoneracao' => $motivoDeson,
            'iva_cst' => $nullable($empresa?->param_imp_iva_cst),
            'cclass_trib' => $nullable($empresa?->param_imp_cclass_trib),
            'aliq_ibs_uf' => (float) ($empresa?->param_imp_aliq_ibs_uf ?? 0),
            'aliq_cbs' => (float) ($empresa?->param_imp_aliq_cbs ?? 0),
            'aliq_ibs_mun' => (float) ($empresa?->param_imp_aliq_ibs_mun ?? 0),
            'aliq_adrem_ibs' => (float) ($empresa?->param_imp_aliq_adrem_ibs ?? 0),
            'aliq_adrem_cbs' => (float) ($empresa?->param_imp_aliq_adrem_cbs ?? 0),
            'reducao_cbs' => (float) ($empresa?->param_imp_reducao_cbs ?? 0),
            'reducao_ibs' => (float) ($empresa?->param_imp_reducao_ibs ?? 0),
            'glp_pct' => 0,
            'gnn_pct' => 0,
            'gni_pct' => 0,
            'peso_liq' => 0,
            'anp_code' => null,
            'issqn' => 0,
            'prefixo_balanca' => null,
        ];
    }

    protected static function cfopExternoFromInterno(string $cfopInterno): string
    {
        if (strlen($cfopInterno) === 4 && str_starts_with($cfopInterno, '5')) {
            return '6' . substr($cfopInterno, 1);
        }

        return '6102';
    }
}
