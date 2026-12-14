<?php

namespace App\Support\TikTokShop;

use Illuminate\Support\Str;

/**
 * Nomes de atributos da TikTok Shop em português, só para exibição.
 *
 * O identificador do atributo/valor exigido pela API nunca muda; o nome original fica guardado ao lado.
 * O que não está na lista continua com o nome que a TikTok devolveu.
 */
final class TiktokAtributosPt
{
    public const TIPO_CODIGO_BARRAS = 'codigo_barras';

    public const TIPO_MARCA = 'marca';

    public const TIPO_INGREDIENTES = 'ingredientes';

    /** @var array<string, string> nome normalizado (inglês) => português */
    private const NOMES = [
        'upc number' => 'Código de barras',
        'upc' => 'Código de barras',
        'upc code' => 'Código de barras',
        'ean' => 'Código de barras',
        'ean number' => 'Código de barras',
        'gtin' => 'Código de barras',
        'barcode' => 'Código de barras',
        'ingredient list' => 'Lista de ingredientes',
        'ingredients' => 'Lista de ingredientes',
        'brand' => 'Marca',
        'color' => 'Cor',
        'colour' => 'Cor',
        'size' => 'Tamanho',
        'material' => 'Material',
        'volume' => 'Volume',
        'net content' => 'Conteúdo líquido',
        'net weight' => 'Peso líquido',
        'net volume' => 'Volume líquido',
        'capacity' => 'Capacidade',
        'weight' => 'Peso',
        'model' => 'Modelo',
        'model number' => 'Número do modelo',
        'flavor' => 'Sabor',
        'flavour' => 'Sabor',
        'scent' => 'Fragrância',
        'fragrance' => 'Fragrância',
        'skin type' => 'Tipo de pele',
        'hair type' => 'Tipo de cabelo',
        'country of origin' => 'País de origem',
        'manufacturer' => 'Fabricante',
        'expiration date' => 'Data de validade',
        'shelf life' => 'Prazo de validade',
        'warranty period' => 'Período de garantia',
        'warranty type' => 'Tipo de garantia',
        'power source' => 'Fonte de energia',
        'age group' => 'Faixa etária',
        'gender' => 'Gênero',
        'style' => 'Estilo',
        'pattern' => 'Estampa',
        'quantity' => 'Quantidade',
        'package type' => 'Tipo de embalagem',
        'packaging type' => 'Tipo de embalagem',
        'type' => 'Tipo',
        'product type' => 'Tipo de produto',
        'form' => 'Forma',
        'features' => 'Características',
        'feature' => 'Característica',
        'usage' => 'Uso',
        'occasion' => 'Ocasião',
        'season' => 'Estação',
        'fit' => 'Caimento',
        'length' => 'Comprimento',
        'width' => 'Largura',
        'height' => 'Altura',
        'storage instructions' => 'Instruções de armazenamento',
        'dietary needs' => 'Necessidades alimentares',
        'allergen information' => 'Informação sobre alérgenos',
        'allergens' => 'Alérgenos',
        'number of pieces' => 'Número de peças',
        'piece count' => 'Número de peças',
        'unit count' => 'Quantidade de unidades',
        'item form' => 'Forma do item',
        'spf' => 'FPS',
        'battery type' => 'Tipo de bateria',
        'compatible models' => 'Modelos compatíveis',
        'is it electric' => 'É elétrico',
    ];

    /** @var array<string, string> valor normalizado => português */
    private const VALORES = [
        'yes' => 'Sim',
        'no' => 'Não',
        'none' => 'Nenhum',
        'other' => 'Outro',
        'others' => 'Outros',
        'multicolor' => 'Multicolorido',
        'multi-color' => 'Multicolorido',
        'black' => 'Preto',
        'white' => 'Branco',
        'red' => 'Vermelho',
        'blue' => 'Azul',
        'green' => 'Verde',
        'yellow' => 'Amarelo',
        'orange' => 'Laranja',
        'pink' => 'Rosa',
        'purple' => 'Roxo',
        'brown' => 'Marrom',
        'gray' => 'Cinza',
        'grey' => 'Cinza',
        'beige' => 'Bege',
        'gold' => 'Dourado',
        'silver' => 'Prata',
        'transparent' => 'Transparente',
        'male' => 'Masculino',
        'female' => 'Feminino',
        'unisex' => 'Unissex',
        'men' => 'Masculino',
        'women' => 'Feminino',
        'kids' => 'Infantil',
        'adult' => 'Adulto',
        'adults' => 'Adulto',
        'plastic' => 'Plástico',
        'metal' => 'Metal',
        'glass' => 'Vidro',
        'cotton' => 'Algodão',
        'leather' => 'Couro',
        'wood' => 'Madeira',
        'paper' => 'Papel',
        'rubber' => 'Borracha',
        'silicone' => 'Silicone',
        'stainless steel' => 'Aço inoxidável',
        'polyester' => 'Poliéster',
        'oily skin' => 'Pele oleosa',
        'dry skin' => 'Pele seca',
        'normal skin' => 'Pele normal',
        'combination skin' => 'Pele mista',
        'sensitive skin' => 'Pele sensível',
        'all skin types' => 'Todos os tipos de pele',
        'all hair types' => 'Todos os tipos de cabelo',
        'oily hair' => 'Cabelo oleoso',
        'dry hair' => 'Cabelo seco',
        'normal hair' => 'Cabelo normal',
        'liquid' => 'Líquido',
        'cream' => 'Creme',
        'gel' => 'Gel',
        'powder' => 'Pó',
        'spray' => 'Spray',
        'solid' => 'Sólido',
        'tablet' => 'Comprimido',
        'capsule' => 'Cápsula',
        'oil' => 'Óleo',
        'battery' => 'Bateria',
        'rechargeable' => 'Recarregável',
        'electric' => 'Elétrico',
        'manual' => 'Manual',
        'small' => 'Pequeno',
        'medium' => 'Médio',
        'large' => 'Grande',
        'extra large' => 'Extra grande',
    ];

    public static function nome(string $original): string
    {
        return self::NOMES[self::normalizar($original)] ?? $original;
    }

    public static function valor(string $original): string
    {
        return self::VALORES[self::normalizar($original)] ?? $original;
    }

    /** upc | marca | ingredientes | null — a partir do nome ORIGINAL do atributo. */
    public static function tipo(string $original): ?string
    {
        return match (true) {
            in_array(self::normalizar($original), ['upc number', 'upc', 'upc code', 'ean', 'ean number', 'gtin', 'barcode'], true) => self::TIPO_CODIGO_BARRAS,
            in_array(self::normalizar($original), ['brand', 'marca'], true) => self::TIPO_MARCA,
            in_array(self::normalizar($original), ['ingredient list', 'ingredients'], true) => self::TIPO_INGREDIENTES,
            default => null,
        };
    }

    public static function normalizar(string $texto): string
    {
        $texto = Str::lower(Str::ascii(trim($texto)));
        $texto = (string) preg_replace('/[\s_*:]+/', ' ', $texto);

        return trim($texto);
    }
}
