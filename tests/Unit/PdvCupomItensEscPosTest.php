<?php

namespace Tests\Unit;

use App\Models\Terminal;
use App\Support\Erp\Pdv\PdvDavCupomLayout;
use App\Support\Erp\Printing\EscPos\EscPosBobinaLargura;
use App\Support\Erp\Printing\EscPos\EscPosCharset;
use App\Support\Erp\Printing\EscPos\EscPosCupomStyle;
use App\Support\Erp\Printing\EscPos\Mike42EscPosWriter;
use Tests\TestCase;

/**
 * Regressão: área de itens do cupom DAV/NFC-e — Font A, ESC 2, largura 58/80 + colunas opcionais.
 */
class PdvCupomItensEscPosTest extends TestCase
{
    public function test_format_item_lines_80mm_contem_codigo_descricao_e_valores(): void
    {
        $item = (object) [
            'codigo' => '1234',
            'descricao' => 'Café Especial Ação com descrição bem longa para quebrar linha',
            'unidade' => 'UN',
            'quantidade' => 1.5,
            'preco_unitario' => 10.5,
            'desconto' => 1.0,
            'acrescimo' => 0,
            'total' => 14.75,
        ];

        $linhas = PdvDavCupomLayout::formatItemLines($item, EscPosBobinaLargura::CHARS_80, true);

        $this->assertNotEmpty($linhas);
        $this->assertStringContainsString('1234', $linhas[0]);
        $this->assertStringContainsString('1,50', $linhas[0]);
        $this->assertStringContainsString('10,50', $linhas[0]);
        $this->assertStringContainsString('14,75', $linhas[0]);
        $this->assertDoesNotMatchRegularExpression('/[A-ZÁÉÍÓÚÃÕÇ]1,50/u', $linhas[0]);
        $this->assertGreaterThan(1, count($linhas));
    }

    public function test_format_item_lines_42_cols_usa_layout_compacto(): void
    {
        $item = (object) [
            'codigo' => '55',
            'descricao' => 'Item para impressora 80mm com 42 colunas Font A',
            'unidade' => 'UN',
            'quantidade' => 3,
            'preco_unitario' => 1.99,
            'desconto' => 0,
            'acrescimo' => 0,
            'total' => 5.97,
        ];

        $linhas = PdvDavCupomLayout::formatItemLines($item, 42, true);
        $this->assertGreaterThanOrEqual(2, count($linhas));
        foreach ($linhas as $linha) {
            $this->assertLessThanOrEqual(42, mb_strlen($linha));
        }
        $ultima = $linhas[array_key_last($linhas)];
        $this->assertStringContainsString('1,99', $ultima);
        $this->assertStringContainsString('5,97', $ultima);
    }

    public function test_format_item_lines_58mm_valores_em_linha_propria_alinhados(): void
    {
        $item = (object) [
            'codigo' => '99',
            'descricao' => 'Produto estreito com nome longo para 58mm',
            'unidade' => 'KG',
            'quantidade' => 2.25,
            'preco_unitario' => 8.9,
            'desconto' => 0.5,
            'acrescimo' => 0,
            'total' => 19.53,
        ];

        $w = EscPosBobinaLargura::CHARS_58;
        $linhas = PdvDavCupomLayout::formatItemLines($item, $w, true);

        $this->assertGreaterThanOrEqual(2, count($linhas));
        $this->assertStringContainsString('99', $linhas[0]);
        $ultima = $linhas[array_key_last($linhas)];
        $this->assertSame($w, mb_strlen($ultima));
        $this->assertStringContainsString('2,25', $ultima);
        $this->assertStringContainsString('8,90', $ultima);
        $this->assertStringContainsString('19,53', $ultima);
        $this->assertMatchesRegularExpression('/^\s+\S/', $ultima);
    }

    public function test_item_header_cabe_na_largura_fonte_a(): void
    {
        foreach ([32, 42, 48] as $w) {
            foreach (PdvDavCupomLayout::itemHeaderLines($w) as $linha) {
                $this->assertLessThanOrEqual($w, mb_strlen($linha), "header excede {$w}");
            }
        }
    }

    public function test_escpos_itens_usam_fonte_a_esc2_e_conteudo_no_payload(): void
    {
        $item = (object) [
            'codigo' => '9876',
            'descricao' => 'PRODUTO TESTE ACAO',
            'unidade' => 'KG',
            'quantidade' => 2.25,
            'preco_unitario' => 8.9,
            'desconto' => 0.5,
            'acrescimo' => 0,
            'total' => 19.53,
        ];

        $writer = new Mike42EscPosWriter;
        $p = $writer->printer();
        $p->selectCharacterTable(EscPosCharset::TABLE_PC850);
        EscPosCupomStyle::reset($p);
        $p->textRaw(EscPosCharset::encode('CABECALHO')."\n");
        EscPosCupomStyle::beforeItems($p);
        foreach (PdvDavCupomLayout::itemHeaderLines(EscPosBobinaLargura::CHARS_80) as $hdr) {
            $p->textRaw(EscPosCharset::encode($hdr)."\n");
        }
        foreach (PdvDavCupomLayout::formatItemLines($item, EscPosBobinaLargura::CHARS_80, true) as $linha) {
            $p->textRaw(EscPosCharset::encode($linha)."\n");
        }
        $p->textRaw(EscPosCharset::encode('TOTAL NFC-e')."\n");
        $p->cut();

        $data = $writer->getData();

        $this->assertSame(0, preg_match('/\x1bM\x01/', $data));
        $this->assertMatchesRegularExpression('/\x1bM\x00/', $data);
        $this->assertMatchesRegularExpression('/\x1b!\x00/', $data);
        $this->assertMatchesRegularExpression('/\x1b2/', $data);
        $this->assertSame(0, preg_match('/\x1b3/', $data));

        $ascii = preg_replace('/[^\x20-\x7E\n]/', '?', $data) ?? '';
        $this->assertStringContainsString('9876', $ascii);
        $this->assertStringContainsString('PRODUTO', $ascii);
        $this->assertStringContainsString('2,25', $ascii);
        $this->assertStringContainsString('TOTAL NFC-e', $ascii);
    }

    public function test_prioridade_colunas_explicitas_sobre_mm_e_nome_impressora(): void
    {
        $terminal = new Terminal([
            'largura_bobina' => 80,
            'tamanho_fonte' => 42,
            'impressora_nome' => 'POS-58C',
            'porta' => 'RAW:POS-58C',
        ]);

        // Colunas (42) vencem mm (80→48) e o nome com 58.
        $this->assertSame(42, EscPosBobinaLargura::chars($terminal, 'RAW:POS-58C'));
        $this->assertSame(80, EscPosBobinaLargura::mm($terminal, 'RAW:POS-58C'));
    }

    public function test_prioridade_mm_terminal_sobre_nome_impressora(): void
    {
        $terminal = new Terminal([
            'largura_bobina' => 80,
            'tamanho_fonte' => null,
            'impressora_nome' => 'POS-58C',
            'porta' => 'RAW:POS-58C',
        ]);

        $this->assertSame(48, EscPosBobinaLargura::chars($terminal, 'RAW:POS-58C'));
        $this->assertSame(80, EscPosBobinaLargura::mm($terminal, 'RAW:POS-58C'));
    }

    public function test_terminais_sem_config_usam_heuristica_ou_padrao_80(): void
    {
        $vazio = new Terminal([]);
        $this->assertSame(48, EscPosBobinaLargura::chars($vazio, null));
        $this->assertSame(32, EscPosBobinaLargura::chars($vazio, 'RAW:POS-58C'));
        $this->assertSame(48, EscPosBobinaLargura::chars(null, null));
    }

    public function test_bobina_largura_resolve_58_e_80_e_colunas(): void
    {
        $this->assertSame(32, EscPosBobinaLargura::fromBobina(58));
        $this->assertSame(48, EscPosBobinaLargura::fromBobina(80));
        $this->assertSame(42, EscPosBobinaLargura::fromColunas(42));
        $this->assertNull(EscPosBobinaLargura::fromColunas(58), '58 em tamanho_fonte não é coluna');
        $this->assertNull(EscPosBobinaLargura::fromColunas(null));
        $this->assertSame(32, EscPosBobinaLargura::fromPrinterName('RAW:POS-58C'));
        $this->assertSame(48, EscPosBobinaLargura::fromPrinterName('RAW:EPSON-TM-T20-80'));
    }

    public function test_width_items_segue_padrao_80(): void
    {
        $this->assertSame(PdvDavCupomLayout::WIDTH, PdvDavCupomLayout::WIDTH_ITEMS);
        $this->assertSame(EscPosBobinaLargura::CHARS_80, PdvDavCupomLayout::WIDTH);
    }
}
