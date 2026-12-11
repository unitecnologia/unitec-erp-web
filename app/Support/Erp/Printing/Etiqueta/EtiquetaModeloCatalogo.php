<?php

namespace App\Support\Erp\Printing\Etiqueta;

use App\Models\EtiquetaModeloRegistro;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Modelos de etiqueta da empresa. O JSON fica isolado por empresa_id.
 * Os códigos de fábrica (89 × 30 e 50 × 30) existem mesmo sem registro.
 */
final class EtiquetaModeloCatalogo
{
    /**
     * @return list<array{codigo: string, nome: string}>
     */
    public static function listar(?int $empresaId): array
    {
        $lista = [
            [
                'codigo' => EtiquetaModelo::GONDOLA,
                'nome' => EtiquetaModelo::spec(EtiquetaModelo::GONDOLA)['rotulo'],
            ],
            [
                'codigo' => EtiquetaModelo::GONDOLA_50,
                'nome' => EtiquetaModelo::spec(EtiquetaModelo::GONDOLA_50)['rotulo'],
            ],
        ];

        if ($empresaId === null || ! self::tabelaPronta()) {
            return $lista;
        }

        $personalizados = EtiquetaModeloRegistro::query()
            ->where('empresa_id', $empresaId)
            ->where('sistema', false)
            ->orderBy('nome')
            ->get(['codigo', 'nome']);

        foreach ($personalizados as $registro) {
            $lista[] = [
                'codigo' => (string) $registro->codigo,
                'nome' => (string) $registro->nome,
            ];
        }

        return $lista;
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function paraImpressao(?int $empresaId, string $codigo): ?array
    {
        $codigo = trim($codigo);
        if ($codigo === '') {
            return null;
        }

        if ($empresaId !== null && self::tabelaPronta()) {
            $registro = EtiquetaModeloRegistro::query()
                ->where('empresa_id', $empresaId)
                ->where('codigo', $codigo)
                ->first();

            if ($registro !== null) {
                return self::doRegistro($registro);
            }
        }

        if (! EtiquetaModelo::valido($codigo)) {
            return null;
        }

        return EtiquetaLayout::padrao($codigo);
    }

    /**
     * @param  array<string, mixed>  $layout
     */
    public static function salvar(int $empresaId, string $codigo, string $nome, array $layout): void
    {
        self::exigirTabela();
        $codigo = trim($codigo);
        $sistema = EtiquetaModelo::valido($codigo);
        if (! $sistema && $codigo === '') {
            throw new \RuntimeException('Modelo de etiqueta inválido.');
        }

        $layout = EtiquetaLayout::normalizar($layout);
        $nome = $sistema
            ? EtiquetaModelo::spec($codigo)['rotulo']
            : self::nome($nome);

        EtiquetaModeloRegistro::query()->updateOrCreate(
            [
                'empresa_id' => $empresaId,
                'codigo' => $codigo,
            ],
            [
                'nome' => $nome,
                'sistema' => $sistema,
                'origem' => $layout['origem'],
                'largura_mm' => $layout['largura_mm'],
                'altura_mm' => $layout['altura_mm'],
                'layout' => $layout,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $layout
     * @return array{codigo: string, nome: string}
     */
    public static function salvarComoNovo(int $empresaId, string $nome, array $layout): array
    {
        self::exigirTabela();
        $nome = self::nome($nome);
        $layout = EtiquetaLayout::normalizar($layout);
        $layout['rotulo'] = $nome;
        $codigo = self::codigoNovo($empresaId);

        EtiquetaModeloRegistro::query()->create([
            'empresa_id' => $empresaId,
            'codigo' => $codigo,
            'nome' => $nome,
            'sistema' => false,
            'origem' => $layout['origem'],
            'largura_mm' => $layout['largura_mm'],
            'altura_mm' => $layout['altura_mm'],
            'layout' => $layout,
        ]);

        return ['codigo' => $codigo, 'nome' => $nome];
    }

    /**
     * Volta o modelo ao desenho de fábrica e devolve esse layout.
     *
     * @return array<string, mixed>
     */
    public static function restaurar(int $empresaId, string $codigo, string $origem): array
    {
        $origem = EtiquetaModelo::valido($origem) ? $origem : EtiquetaModelo::GONDOLA;
        $padrao = EtiquetaLayout::padrao(EtiquetaModelo::valido($codigo) ? $codigo : $origem);

        if (! self::tabelaPronta()) {
            return $padrao;
        }

        if (EtiquetaModelo::valido($codigo)) {
            EtiquetaModeloRegistro::query()
                ->where('empresa_id', $empresaId)
                ->where('codigo', $codigo)
                ->delete();

            return $padrao;
        }

        $registro = EtiquetaModeloRegistro::query()
            ->where('empresa_id', $empresaId)
            ->where('codigo', $codigo)
            ->where('sistema', false)
            ->first();

        if ($registro === null) {
            return $padrao;
        }

        $layout = EtiquetaLayout::padrao($origem);
        $layout['rotulo'] = (string) $registro->nome;
        $registro->fill([
            'origem' => $layout['origem'],
            'largura_mm' => $layout['largura_mm'],
            'altura_mm' => $layout['altura_mm'],
            'layout' => $layout,
        ]);
        $registro->save();

        return $layout;
    }

    /**
     * @return array<string, mixed>
     */
    private static function doRegistro(EtiquetaModeloRegistro $registro): array
    {
        $bruto = is_array($registro->layout) ? $registro->layout : [];
        $layout = EtiquetaLayout::normalizar($bruto);
        if ($registro->sistema && EtiquetaModelo::valido((string) $registro->codigo)) {
            $layout['rotulo'] = EtiquetaModelo::spec((string) $registro->codigo)['rotulo'];
        } else {
            $layout['rotulo'] = (string) $registro->nome;
        }

        return $layout;
    }

    private static function nome(string $nome): string
    {
        $nome = trim($nome);
        if ($nome === '') {
            throw new \RuntimeException('Informe o nome do modelo.');
        }

        return mb_substr($nome, 0, 80, 'UTF-8');
    }

    private static function codigoNovo(int $empresaId): string
    {
        for ($tentativa = 0; $tentativa < 5; $tentativa++) {
            $codigo = 'm'.bin2hex(random_bytes(4));
            $existe = EtiquetaModeloRegistro::query()
                ->where('empresa_id', $empresaId)
                ->where('codigo', $codigo)
                ->exists();
            if (! $existe) {
                return $codigo;
            }
        }

        throw new \RuntimeException('Não foi possível criar o modelo.');
    }

    private static function exigirTabela(): void
    {
        if (! self::tabelaPronta()) {
            throw new \RuntimeException('A tabela de modelos de etiqueta ainda não existe. Rode a migração do ERP.');
        }
    }

    private static function tabelaPronta(): bool
    {
        try {
            return Schema::hasTable('etiqueta_modelos');
        } catch (Throwable) {
            return false;
        }
    }
}
