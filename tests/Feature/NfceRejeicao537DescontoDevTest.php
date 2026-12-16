<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\PdvVenda;
use App\Models\PdvVendaNfce;
use App\Support\Fiscal\NfceDescontoCabecalhoRateio;
use App\Support\Fiscal\NfceXmlTotaisConsistencia;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Unitec\FiscalEngine\Certificate\Certificate;
use Unitec\FiscalEngine\Dto\EmitenteDto;
use Unitec\FiscalEngine\Dto\EmitirNfceRequest;
use Unitec\FiscalEngine\Dto\IdeDto;
use Unitec\FiscalEngine\Dto\ItemDto;
use Unitec\FiscalEngine\Dto\ItemImpostoDto;
use Unitec\FiscalEngine\Dto\PagamentoDto;
use Unitec\FiscalEngine\Xml\NfceXmlBuilder;

/**
 * NFC-e 537 na base real FEIRA DAS TOALHAS (MySQL DEV, rollback).
 * Não consulta nem transmite à SEFAZ. Não altera venda/caixa/estoque.
 *
 * Rodar: tools\php\php.exe vendor\bin\phpunit -c phpunit.dev-mysql.xml --filter=NfceRejeicao537DescontoDevTest
 */
class NfceRejeicao537DescontoDevTest extends TestCase
{
    use DatabaseTransactions;

    /** @var list<array{serie:int, numero:int}> */
    private const ALVOS = [
        ['serie' => 2, 'numero' => 13284],
        ['serie' => 2, 'numero' => 13283],
        ['serie' => 2, 'numero' => 13281],
        ['serie' => 2, 'numero' => 13279],
        ['serie' => 1, 'numero' => 16558],
        ['serie' => 1, 'numero' => 16557],
    ];

    protected function setUp(): void
    {
        parent::setUp();

        if (DB::getDriverName() !== 'mysql' && DB::getDriverName() !== 'mariadb') {
            $this->markTestSkipped(
                'NfceRejeicao537DescontoDevTest exige MySQL DEV (-c phpunit.dev-mysql.xml). Driver: '.DB::getDriverName()
            );
        }
    }

    public function test_seis_nfce_rateio_fecha_537_e_preserva_venda(): void
    {
        $empresa = Empresa::query()
            ->where('cnpj', '18892361000155')
            ->orWhereRaw("REPLACE(REPLACE(REPLACE(cnpj,'.',''),'/',''),'-','') = '18892361000155'")
            ->first();

        if ($empresa === null) {
            $this->markTestSkipped('Empresa FEIRA DAS TOALHAS BALNEARIO não encontrada nesta base.');
        }

        $relatorio = [];

        foreach (self::ALVOS as $alvo) {
            $nfce = PdvVendaNfce::query()
                ->where('empresa_id', $empresa->id)
                ->where('numero', $alvo['numero'])
                ->whereRaw('CAST(serie AS UNSIGNED) = ?', [$alvo['serie']])
                ->orderByDesc('id')
                ->first();

            $this->assertNotNull($nfce, 'NFC-e '.$alvo['serie'].'/'.$alvo['numero'].' não encontrada.');

            $venda = PdvVenda::query()->with(['itens', 'pagamentos'])->find($nfce->pdv_venda_id);
            $this->assertNotNull($venda, 'Venda da NFC-e '.$alvo['numero'].' não encontrada.');

            $antesXml = (string) $nfce->xml;
            $antes = NfceXmlTotaisConsistencia::extrair($antesXml);
            $hashXml = hash('sha256', $antesXml);
            $descontoVenda = round((float) $venda->desconto, 2);
            $totalVenda = round((float) $venda->total, 2);
            $itensSnapshot = $venda->itens->map(fn ($item) => [
                'id' => $item->id,
                'desconto' => (string) $item->desconto,
                'total' => (string) $item->total,
            ])->all();

            $linhas = [];
            foreach ($venda->itens as $item) {
                $qtd = (float) $item->quantidade;
                $descontoUnit = max(0.0, (float) ($item->desconto ?? 0));
                $acrescimoUnit = max(0.0, (float) ($item->acrescimo ?? 0));
                $precoLiquido = (float) $item->preco_unitario;
                $precoBruto = round($precoLiquido + $descontoUnit - $acrescimoUnit, 4);
                if ($precoBruto < 0) {
                    $precoBruto = 0.0;
                }
                $linhas[] = [
                    'valor_bruto' => round($qtd * $precoBruto, 2),
                    'desconto_item' => round($descontoUnit * $qtd, 2),
                    'acrescimo_item' => round($acrescimoUnit * $qtd, 2),
                    'liquido' => round((float) $item->total, 2),
                    'preco_bruto' => $precoBruto,
                    'qtd' => $qtd,
                    'descricao' => (string) $item->descricao,
                ];
            }

            $rateio = NfceDescontoCabecalhoRateio::aplicar(
                $linhas,
                (float) $venda->desconto,
                (float) $venda->acrescimo,
                (float) $venda->total,
            );

            $pagamentos = [];
            foreach ($venda->pagamentos as $pagamento) {
                $valor = (float) $pagamento->valor;
                if ($valor <= 0) {
                    continue;
                }
                $pagamentos[] = new PagamentoDto('99', $valor, descricao: 'TESTE');
            }
            if ($pagamentos === []) {
                $pagamentos[] = new PagamentoDto('01', $rateio['valor_nota']);
            }

            $somaPag = round(array_sum(array_map(fn (PagamentoDto $p) => $p->valor, $pagamentos)), 2);
            $valorTroco = NfceDescontoCabecalhoRateio::valorTrocoXml(
                $somaPag,
                $rateio['valor_nota'],
                (float) ($venda->troco ?? 0),
            );

            $itensDto = [];
            foreach ($rateio['linhas'] as $i => $fiscal) {
                $itensDto[] = new ItemDto(
                    numero: $i + 1,
                    codigo: (string) ($i + 1),
                    descricao: $linhas[$i]['descricao'] !== '' ? $linhas[$i]['descricao'] : 'ITEM',
                    ncm: '63026000',
                    cfop: '5102',
                    unidade: 'UN',
                    quantidade: $linhas[$i]['qtd'],
                    valorUnitario: $linhas[$i]['preco_bruto'],
                    valorTotal: $fiscal['valor_bruto'],
                    imposto: new ItemImpostoDto(origem: 0, csosn: '102', cstPis: '07', cstCofins: '07', crt: 1),
                    desconto: $fiscal['desconto_xml'],
                    acrescimo: $fiscal['acrescimo_xml'],
                );
            }

            $xmlNovo = (new NfceXmlBuilder())->build(new EmitirNfceRequest(
                certificate: new Certificate('key', 'cert', '18892361000155'),
                emitente: new EmitenteDto(
                    cnpj: '18892361000155',
                    razaoSocial: 'EMPRESA TESTE LTDA',
                    nomeFantasia: 'TESTE',
                    ie: '255000000',
                    crt: 1,
                    logradouro: 'RUA TESTE',
                    numero: '100',
                    bairro: 'CENTRO',
                    codigoMunicipio: '4205407',
                    municipio: 'FLORIANOPOLIS',
                    uf: 'SC',
                    cep: '88000000',
                ),
                ide: new IdeDto(
                    serie: $alvo['serie'],
                    numero: $alvo['numero'],
                    cNf: ((int) ltrim((string) $nfce->cnf, '0')) ?: 1,
                    tpAmb: 2,
                    tpEmis: 1,
                    natOp: 'VENDA',
                    codigoMunicipioFg: '4205407',
                    dataEmissao: new \DateTimeImmutable('2026-12-16T12:00:00-03:00'),
                ),
                itens: $itensDto,
                pagamentos: $pagamentos,
                valorProdutos: $rateio['valor_produtos'],
                valorNota: $rateio['valor_nota'],
                valorDesconto: $rateio['valor_desconto'],
                valorAcrescimo: $rateio['valor_acrescimo'],
                valorTroco: $valorTroco,
                homologacao: true,
            ))['dom']->saveXML() ?: '';

            $depois = NfceXmlTotaisConsistencia::extrair($xmlNovo);
            NfceXmlTotaisConsistencia::validarOuFalhar($xmlNovo);

            $this->assertEqualsWithDelta(0.0, $depois['diff_desc'], 0.001, '537 persistiu em '.$alvo['numero']);
            $this->assertEqualsWithDelta($totalVenda, $depois['v_nf'], 0.001);
            $this->assertEqualsWithDelta($totalVenda, round((float) $venda->fresh()->total, 2), 0.001);
            $this->assertEqualsWithDelta($descontoVenda, round((float) $venda->fresh()->desconto, 2), 0.001);
            $this->assertSame($hashXml, hash('sha256', (string) $nfce->fresh()->xml), 'XML original da NFC-e foi alterado.');
            $this->assertSame(
                $itensSnapshot,
                $venda->fresh()->itens->map(fn ($item) => [
                    'id' => $item->id,
                    'desconto' => (string) $item->desconto,
                    'total' => (string) $item->total,
                ])->all(),
            );

            if ($alvo['numero'] === 13279) {
                $this->assertEqualsWithDelta(5.0, $depois['v_troco'], 0.001);
                $this->assertEqualsWithDelta(99.90, $depois['soma_v_pag'], 0.001);
            }

            $relatorio[] = [
                'serie' => $alvo['serie'],
                'numero' => $alvo['numero'],
                'status' => $nfce->status,
                'desconto_venda' => $descontoVenda,
                'antes_v_desc' => $antes['v_desc'],
                'antes_soma_itens' => $antes['soma_v_desc_itens'],
                'antes_diff' => $antes['diff_desc'],
                'depois_v_desc' => $depois['v_desc'],
                'depois_soma_itens' => $depois['soma_v_desc_itens'],
                'depois_diff' => $depois['diff_desc'],
                'v_nf' => $depois['v_nf'],
                'v_troco' => $depois['v_troco'],
                'remontar_537' => NfceXmlTotaisConsistencia::deveRemontarPorDesconto537($nfce),
            ];
        }

        $this->assertCount(6, $relatorio);
        fwrite(STDERR, PHP_EOL.json_encode($relatorio, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE).PHP_EOL);
    }

    public function test_nfce_13279_pos_troco_e_financeiro_inalterados(): void
    {
        $empresa = Empresa::query()
            ->whereRaw("REPLACE(REPLACE(REPLACE(cnpj,'.',''),'/',''),'-','') = '18892361000155'")
            ->first();
        if ($empresa === null) {
            $this->markTestSkipped('Empresa FEIRA DAS TOALHAS BALNEARIO não encontrada nesta base.');
        }

        $nfce = PdvVendaNfce::query()
            ->where('empresa_id', $empresa->id)
            ->where('numero', 13279)
            ->whereRaw('CAST(serie AS UNSIGNED) = 2')
            ->orderByDesc('id')
            ->first();
        $this->assertNotNull($nfce);
        $venda = PdvVenda::query()->with('pagamentos')->find($nfce->pdv_venda_id);
        $this->assertNotNull($venda);

        $this->assertEqualsWithDelta(94.90, (float) $venda->total, 0.001);
        $this->assertEqualsWithDelta(5.00, (float) $venda->desconto, 0.001);
        $this->assertEqualsWithDelta(5.00, (float) $venda->troco, 0.001);
        $this->assertCount(1, $venda->pagamentos);
        $pagamento = $venda->pagamentos->first();
        $this->assertEqualsWithDelta(99.90, (float) $pagamento->valor, 0.001);
        $this->assertTrue(str_contains(mb_strtoupper((string) $pagamento->forma, 'UTF-8'), 'POS')
            || str_contains(mb_strtoupper((string) $pagamento->forma, 'UTF-8'), 'DEBITO')
            || str_contains(mb_strtoupper((string) $pagamento->forma, 'UTF-8'), 'DÉBITO'));

        $antes = NfceXmlTotaisConsistencia::extrair($nfce->xml);
        $this->assertEqualsWithDelta(99.90, $antes['soma_v_pag'], 0.001);
        $this->assertEqualsWithDelta(0.0, $antes['v_troco'], 0.001);
        $this->assertEqualsWithDelta(5.00, NfceDescontoCabecalhoRateio::valorTrocoXml(
            $antes['soma_v_pag'],
            (float) $venda->total,
            (float) $venda->troco,
        ), 0.001);

        $vendaHash = [
            'total' => (string) $venda->total,
            'desconto' => (string) $venda->desconto,
            'troco' => (string) $venda->troco,
            'pag' => (string) $pagamento->valor,
        ];
        $this->assertSame($vendaHash, [
            'total' => (string) $venda->fresh()->total,
            'desconto' => (string) $venda->fresh()->desconto,
            'troco' => (string) $venda->fresh()->troco,
            'pag' => (string) $venda->fresh()->pagamentos->first()->valor,
        ]);
    }

    public function test_autorizada_com_desconto_nao_entra_na_remontagem_f5(): void
    {
        $nfce = PdvVendaNfce::query()
            ->where('status', PdvVendaNfce::STATUS_AUTORIZADA)
            ->whereNotNull('xml')
            ->where('xml', 'like', '%<vDesc>%')
            ->orderByDesc('id')
            ->first();

        if ($nfce === null) {
            $this->markTestSkipped('Nenhuma NFC-e autorizada com vDesc nesta base.');
        }

        $this->assertFalse(NfceXmlTotaisConsistencia::deveRemontarPorDesconto537($nfce));
    }
}
