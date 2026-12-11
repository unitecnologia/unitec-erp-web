<?php

namespace App\Support\Erp\Printing\Etiqueta;

/**
 * Monta a pré-visualização e o envio a partir do mesmo raster do modelo.
 */
final class EtiquetaImpressaoService
{
    public const MAX_ETIQUETAS = 400;

    public function __construct(
        private readonly EtiquetaRaster $raster = new EtiquetaRaster,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $itens
     * @return array{
     *     modelo: string,
     *     largura_mm: float,
     *     altura_mm: float,
     *     protocolo: string,
     *     protocolo_rotulo: string,
     *     total: int,
     *     etiquetas: list<string>
     * }
     */
    /**
     * @param  array<string, mixed>|null  $layout
     */
    public function preparar(array $itens, string $modelo, string $impressora, ?array $layout = null): array
    {
        if ($layout === null) {
            if (! EtiquetaModelo::valido($modelo)) {
                throw new \RuntimeException('Modelo de etiqueta não encontrado.');
            }
            $layout = EtiquetaLayout::padrao($modelo);
        }

        $layout = EtiquetaLayout::normalizar($layout);
        $protocolo = EtiquetaProtocolo::detectar($impressora);
        $etiquetas = [];

        foreach ($this->expandir($itens) as $item) {
            $png = $this->raster->png($item, $layout);
            if ($protocolo !== EtiquetaProtocolo::GDI) {
                $png = EtiquetaComando::monocromatico($png);
            }

            $etiquetas[] = base64_encode($png);

            if (count($etiquetas) > self::MAX_ETIQUETAS) {
                throw new \RuntimeException('A quantidade de etiquetas passa de '.self::MAX_ETIQUETAS.'.');
            }
        }

        return [
            'modelo' => (string) $layout['rotulo'],
            'largura_mm' => (float) $layout['largura_mm'],
            'altura_mm' => (float) $layout['altura_mm'],
            'protocolo' => $protocolo,
            'protocolo_rotulo' => EtiquetaProtocolo::rotulo($protocolo),
            'total' => count($etiquetas),
            'etiquetas' => $etiquetas,
        ];
    }

    /**
     * @param  list<string>  $etiquetasBase64  PNGs exatamente como na pré-visualização
     */
    public function comandoDasEtiquetas(array $etiquetasBase64, string $protocolo, float $larguraMm, float $alturaMm): ?string
    {
        if ($protocolo === EtiquetaProtocolo::GDI) {
            return null;
        }

        $pngs = [];
        foreach ($etiquetasBase64 as $base64) {
            $bin = base64_decode($base64, true);
            if (! is_string($bin) || $bin === '') {
                throw new \RuntimeException('Pré-visualização da etiqueta inválida.');
            }
            $pngs[] = $bin;
        }

        return EtiquetaComando::raw($pngs, $protocolo, $larguraMm, $alturaMm);
    }

    /**
     * @param  list<array<string, mixed>>  $itens
     * @return list<array<string, mixed>>
     */
    private function expandir(array $itens): array
    {
        $saida = [];

        foreach ($itens as $item) {
            $quantidade = max(1, (int) ($item['quantidade'] ?? 1));

            for ($i = 0; $i < $quantidade; $i++) {
                $saida[] = $item;
            }
        }

        return $saida;
    }
}
