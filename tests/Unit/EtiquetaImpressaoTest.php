<?php

namespace Tests\Unit;

use App\Support\Erp\Printing\Etiqueta\EtiquetaBarcode;
use App\Support\Erp\Printing\Etiqueta\EtiquetaComando;
use App\Support\Erp\Printing\Etiqueta\EtiquetaImpressaoService;
use App\Support\Erp\Printing\Etiqueta\EtiquetaLayout;
use App\Support\Erp\Printing\Etiqueta\EtiquetaModelo;
use App\Support\Erp\Printing\Etiqueta\EtiquetaModeloCatalogo;
use App\Support\Erp\Printing\Etiqueta\EtiquetaProtocolo;
use App\Support\Erp\Printing\Etiqueta\EtiquetaSelecao;
use Tests\TestCase;

class EtiquetaImpressaoTest extends TestCase
{
    public function test_contador_considera_somente_produtos_marcados(): void
    {
        $itens = [
            ['descricao' => 'A', 'marcado' => true],
            ['descricao' => 'B', 'marcado' => false],
        ];

        $this->assertSame(1, EtiquetaSelecao::contar($itens));
        $this->assertCount(1, EtiquetaSelecao::filtrar($itens));
        $this->assertSame('A', EtiquetaSelecao::filtrar($itens)[0]['descricao']);
    }

    public function test_linha_sem_marca_explicita_entra_na_impressao(): void
    {
        $this->assertSame(2, EtiquetaSelecao::contar([
            ['descricao' => 'A'],
            ['descricao' => 'B', 'marcado' => true],
        ]));
    }

    public function test_protocolo_nao_usa_escpos_na_laser_e_escolhe_a_termica(): void
    {
        $this->assertSame(EtiquetaProtocolo::GDI, EtiquetaProtocolo::detectar('HP LaserJet Pro M404'));
        $this->assertSame(EtiquetaProtocolo::GDI, EtiquetaProtocolo::detectar('Microsoft Print to PDF'));
        $this->assertSame(EtiquetaProtocolo::GDI, EtiquetaProtocolo::detectar('EPSON TM-T20'));
        $this->assertSame(EtiquetaProtocolo::ZPL, EtiquetaProtocolo::detectar('ZDesigner ZD220-203dpi'));
        $this->assertSame(EtiquetaProtocolo::EPL, EtiquetaProtocolo::detectar('Argox OS-214 plus'));
        $this->assertSame(EtiquetaProtocolo::EPL, EtiquetaProtocolo::detectar('Elgin L42 Pro'));
        $this->assertSame(EtiquetaProtocolo::TSPL, EtiquetaProtocolo::detectar('TSC TE200'));
        $this->assertSame('Driver gráfico', EtiquetaProtocolo::rotulo(EtiquetaProtocolo::GDI));
        $this->assertSame('ZPL', EtiquetaProtocolo::rotulo(EtiquetaProtocolo::ZPL));
    }

    public function test_code128_e_ean13_geram_barras_reais(): void
    {
        $this->assertSame('11010010000', EtiquetaBarcode::pattern(104));
        $this->assertSame('11011001100', EtiquetaBarcode::pattern(0));
        $this->assertSame('1100011101011', EtiquetaBarcode::pattern(106));

        $bits = EtiquetaBarcode::bits('5901234123457');
        $this->assertNotNull($bits);
        $this->assertSame(
            '10100010110100111011001100100110111101001110101010110011011011001000010101110010011101000100101',
            substr($bits, 10, -10),
        );
    }

    public function test_previa_respeita_milimetros_quantidade_e_nao_gera_escpos_na_laser(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('GD indisponível.');
        }

        $itens = [
            $this->item('Arroz', '7891234567895', 2, '10/12/2026'),
            $this->item('Feijão', '7891000315507', 1, ''),
        ];
        $itens[1]['marcado'] = false;

        $previa = app(EtiquetaImpressaoService::class)->preparar(
            EtiquetaSelecao::filtrar($itens),
            'gondola',
            'HP LaserJet Pro M404',
        );

        $this->assertSame(EtiquetaProtocolo::GDI, $previa['protocolo']);
        $this->assertSame(89.0, $previa['largura_mm']);
        $this->assertSame(30.0, $previa['altura_mm']);
        $this->assertSame(2, $previa['total']);
        $this->assertNull(app(EtiquetaImpressaoService::class)->comandoDasEtiquetas(
            $previa['etiquetas'],
            $previa['protocolo'],
            $previa['largura_mm'],
            $previa['altura_mm'],
        ));

        $png = base64_decode($previa['etiquetas'][0], true);
        $this->assertIsString($png);
        $this->assertStringStartsWith("\x89PNG", $png);
        $im = imagecreatefromstring($png);
        $this->assertNotFalse($im);
        $this->assertSame(EtiquetaModelo::px(89), imagesx($im));
        $this->assertSame(EtiquetaModelo::px(30), imagesy($im));
        imagedestroy($im);
    }

    public function test_zebra_recebe_zpl_do_mesmo_bitmap_sem_escpos(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('GD indisponível.');
        }

        $previa = app(EtiquetaImpressaoService::class)->preparar(
            [$this->item('Açúcar', '7891234567895', 1, '01/01/2027')],
            'gondola_50x30',
            'ZDesigner ZD220',
        );

        $this->assertSame(EtiquetaProtocolo::ZPL, $previa['protocolo']);
        $this->assertSame(50.0, $previa['largura_mm']);
        $this->assertSame(1, $previa['total']);

        $raw = app(EtiquetaImpressaoService::class)->comandoDasEtiquetas(
            $previa['etiquetas'],
            $previa['protocolo'],
            $previa['largura_mm'],
            $previa['altura_mm'],
        );

        $this->assertIsString($raw);
        $this->assertStringStartsWith('^XA', $raw);
        $this->assertStringContainsString('^GFA,', $raw);
        $this->assertStringNotContainsString("\x1b", $raw);

        $im = imagecreatefromstring(base64_decode($previa['etiquetas'][0], true) ?: '');
        $this->assertNotFalse($im);
        $this->assertSame(EtiquetaModelo::px(50), imagesx($im));
        $this->assertSame(EtiquetaModelo::px(30), imagesy($im));
        imagedestroy($im);
    }

    public function test_epl_e_tspl_nao_usam_escpos(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('GD indisponível.');
        }

        $service = app(EtiquetaImpressaoService::class);
        $item = [$this->item('Óleo', '7891234567895', 1, '')];

        $eplPrevia = $service->preparar($item, 'gondola', 'Argox OS-214 plus');
        $epl = $service->comandoDasEtiquetas($eplPrevia['etiquetas'], EtiquetaProtocolo::EPL, 89, 30);
        $this->assertIsString($epl);
        $this->assertStringStartsWith("N\r\n", $epl);
        $this->assertStringEndsWith("P1\r\n", $epl);
        $this->assertStringNotContainsString("\x1b", substr($epl, 0, 24));

        $tsplPrevia = $service->preparar($item, 'gondola', 'TSC TE200');
        $tspl = $service->comandoDasEtiquetas($tsplPrevia['etiquetas'], EtiquetaProtocolo::TSPL, 89, 30);
        $this->assertIsString($tspl);
        $this->assertStringStartsWith('SIZE 89 mm, 30 mm', $tspl);
        $this->assertStringContainsString('BITMAP ', substr($tspl, 0, 80));
        $this->assertStringEndsWith("PRINT 1,1\r\n", $tspl);
        $this->assertStringNotContainsString("\x1b", substr($tspl, 0, 40));
    }

    public function test_rodape_por_medida_so_muda_o_desenho_com_dado_valido(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('GD indisponível.');
        }

        $service = app(EtiquetaImpressaoService::class);
        $comMedida = $service->preparar([$this->item('Arroz tipo 1 5kg', '7891234567895', 1, '')], 'gondola', 'HP LaserJet');
        $semMedida = $service->preparar([$this->item('Arroz tipo 1', '7891234567895', 1, '')], 'gondola', 'HP LaserJet');
        $comValidade = $service->preparar([$this->item('Arroz tipo 1', '7891234567895', 1, '15/08/2026')], 'gondola', 'HP LaserJet');

        $this->assertNotSame($comMedida['etiquetas'][0], $semMedida['etiquetas'][0]);
        $this->assertSame($semMedida['etiquetas'][0], $comValidade['etiquetas'][0]);
        $this->assertSame(EtiquetaModelo::px(30), $this->altura($comMedida['etiquetas'][0]));
        $this->assertSame(EtiquetaModelo::px(89), $this->largura($comMedida['etiquetas'][0]));

        $estreita = $service->preparar([$this->item('Arroz tipo 1 5kg', '7891234567895', 1, '')], 'gondola_50x30', 'HP LaserJet');
        $this->assertSame(EtiquetaModelo::px(30), $this->altura($estreita['etiquetas'][0]));
        $this->assertSame(EtiquetaModelo::px(50), $this->largura($estreita['etiquetas'][0]));
    }

    public function test_layout_json_altera_medida_posicao_e_visibilidade_no_mesmo_raster(): void
    {
        if (! extension_loaded('gd')) {
            $this->markTestSkipped('GD indisponível.');
        }

        $service = app(EtiquetaImpressaoService::class);
        $item = [$this->item('Arroz tipo 1', '7891234567895', 1, '')];
        $padrao = $service->preparar($item, 'gondola', 'HP LaserJet');

        $layout = EtiquetaLayout::padrao('gondola');
        $layout['largura_mm'] = 60;
        $layout['campos']['descricao']['visivel'] = false;
        $layout['campos']['preco']['x'] = 20;
        $personalizado = $service->preparar($item, 'gondola', 'HP LaserJet', $layout);

        $this->assertSame(60.0, $personalizado['largura_mm']);
        $this->assertSame(30.0, $personalizado['altura_mm']);
        $this->assertSame(EtiquetaModelo::px(60), $this->largura($personalizado['etiquetas'][0]));
        $this->assertNotSame($padrao['etiquetas'][0], $personalizado['etiquetas'][0]);

        $limpo = EtiquetaLayout::normalizar([
            'origem' => 'gondola',
            'largura_mm' => 500,
            'altura_mm' => 2,
            'campos' => [],
        ]);
        $this->assertSame(120.0, $limpo['largura_mm']);
        $this->assertSame(10.0, $limpo['altura_mm']);
        $this->assertTrue($limpo['campos']['preco']['visivel']);
        $this->assertSame(89.0, EtiquetaLayout::padrao('gondola')['largura_mm']);
        $this->assertSame(50.0, EtiquetaLayout::padrao('gondola_50x30')['largura_mm']);
    }

    public function test_catalogo_sem_empresa_so_expoe_os_dois_modelos_de_fabrica(): void
    {
        $lista = EtiquetaModeloCatalogo::listar(null);

        $this->assertSame(['gondola', 'gondola_50x30'], array_column($lista, 'codigo'));
        $this->assertSame(89.0, EtiquetaModeloCatalogo::paraImpressao(null, 'gondola')['largura_mm']);
        $this->assertSame(50.0, EtiquetaModeloCatalogo::paraImpressao(null, 'gondola_50x30')['largura_mm']);
        $this->assertNull(EtiquetaModeloCatalogo::paraImpressao(null, 'm1234abcd'));
    }

    private function largura(string $base64): int
    {
        $im = imagecreatefromstring(base64_decode($base64, true) ?: '');
        $this->assertNotFalse($im);
        $valor = imagesx($im);
        imagedestroy($im);

        return $valor;
    }

    private function altura(string $base64): int
    {
        $im = imagecreatefromstring(base64_decode($base64, true) ?: '');
        $this->assertNotFalse($im);
        $valor = imagesy($im);
        imagedestroy($im);

        return $valor;
    }

    /**
     * @return array<string, mixed>
     */
    private function item(string $descricao, string $barras, int $quantidade, string $validade): array
    {
        return [
            'codigo' => '123',
            'codigo_barras' => $barras,
            'descricao' => $descricao,
            'preco' => '12,90',
            'unidade' => 'UN',
            'validade' => $validade,
            'quantidade' => $quantidade,
            'marcado' => true,
        ];
    }
}
