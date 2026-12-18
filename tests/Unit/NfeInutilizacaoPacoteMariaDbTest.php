<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Empresa;
use App\Models\Nfe;
use App\Models\VendasParametro;
use App\Support\ContadorCloud\ContadorCloudConfig;
use App\Support\ContadorCloud\ContadorCloudDocumentPayloadBuilder;
use App\Support\Erp\Nfe\NfeContadorPacoteService;
use App\Support\Fiscal\NfeInutilizacaoService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use Unitec\FiscalEngine\Dto\InutilizarNfeResponse;
use ZipArchive;

/**
 * MariaDB de DEV (unitec_erp), com transação e rollback.
 * Não consulta a SEFAZ, não envia e-mail e não publica.
 */
final class NfeInutilizacaoPacoteMariaDbTest extends TestCase
{
    use DatabaseTransactions;

    private const COMPETENCIA_SO_INUT = '2020-03';

    private const COMPETENCIA_NOTAS = '2020-04';

    private const COMPETENCIA_MISTA = '2020-05';

    private const PROTOCOLO = '135209903000001';

    private const XML_INUT = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?><procInutNFe versao="4.00"><inutNFe><infInut Id="ID4220991234567800015555001000000010000000012"><nNFIni>10</nNFIni><nNFFin>12</nNFFin><nProt>135209903000001</nProt><cStat>102</cStat></infInut></inutNFe></procInutNFe>
XML;

    private const XML_AUTORIZADA = '<nfeProc>AUTORIZADA-MARCADOR-209904</nfeProc>';

    private const XML_CANCELADA = '<nfeProc>CANCELADA-MARCADOR-209904</nfeProc>';

    private const XML_CANCEL_EVENTO = '<procEventoNFe>CANCEL-EVENTO-209904</procEventoNFe>';

    protected function setUp(): void
    {
        if (! $this->app) {
            $this->refreshApplication();
        }

        config([
            'database.default' => 'mysql',
            'database.connections.mysql.database' => 'unitec_erp',
            'database.connections.mysql.url' => null,
        ]);
        DB::purge('mysql');

        parent::setUp();

        $conexao = DB::connection();

        if (! in_array($conexao->getDriverName(), ['mysql', 'mariadb'], true)
            || $conexao->getDatabaseName() !== 'unitec_erp'
            || $conexao->transactionLevel() < 1) {
            $this->fail('Este teste usa o MariaDB unitec_erp dentro de uma transação.');
        }
    }

    public function test_mes_somente_inutilizacao_grava_e_empacota_o_xml_real(): void
    {
        $empresa = $this->novaEmpresa();
        $this->parametrosHomologacao($empresa);

        $id = (new NfeInutilizacaoService())->persistirRetorno(
            $empresa,
            1,
            10,
            12,
            'Inutilizacao de numeracao nao utilizada no periodo',
            new InutilizarNfeResponse(
                inutilizada: true,
                protocolo: self::PROTOCOLO,
                xml: self::XML_INUT,
                statusCodigo: '102',
                statusMotivo: 'Inutilizacao de numero homologado',
                numeroInicial: 10,
                numeroFinal: 12,
                serie: 1,
            ),
            2,
        );

        $this->assertNotNull($id);
        $this->assertSame(0, Nfe::query()->where('empresa_id', $empresa->id)->count());

        $row = DB::table('nfe_inutilizacoes')->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertSame(self::PROTOCOLO, (string) $row->protocolo);
        $this->assertSame(10, (int) $row->numero_inicial);
        $this->assertSame(12, (int) $row->numero_final);
        $this->assertSame(1, (int) $row->serie);
        $this->assertSame(self::XML_INUT, (string) $row->xml);
        $this->assertStringContainsString('<nNFIni>10</nNFIni>', (string) $row->xml);
        $this->assertStringContainsString('<nNFFin>12</nNFFin>', (string) $row->xml);
        $this->assertStringContainsString('<nProt>'.self::PROTOCOLO.'</nProt>', (string) $row->xml);

        DB::table('nfe_inutilizacoes')->where('id', $id)->update([
            'created_at' => '2020-03-15 10:00:00',
            'updated_at' => '2020-03-15 10:00:00',
        ]);

        $pacote = (new NfeContadorPacoteService())->buildPacoteMensal($empresa, self::COMPETENCIA_SO_INUT);

        $this->assertSame(0, $pacote['totalNotas']);
        $this->assertSame(1, $pacote['totalInutilizacoes']);
        $this->assertSame(1, $pacote['totalXml']);

        $xmls = $this->xmlsDoZip($pacote['path']);
        $this->assertCount(1, $xmls);
        $nome = (string) array_key_first($xmls);
        $this->assertSame('xml/INUT-S001-000000010-000000012-'.self::PROTOCOLO.'.xml', $nome);
        $this->assertSame(self::XML_INUT, $xmls[$nome]);

        $documento = (new ContadorCloudDocumentPayloadBuilder())->fromInutilizacao(
            DB::table('nfe_inutilizacoes')->where('id', $id)->first(),
            $empresa,
            '55',
        );
        $this->assertNotNull($documento);
        $envelope = (new ContadorCloudDocumentPayloadBuilder())->buildEnvelope(
            ContadorCloudConfig::fromEmpresa($empresa),
            $documento,
        );
        $this->assertSame('NF_INUTILIZADA', $envelope['tipo']);
        $this->assertSame('10-12', $envelope['numero']);
        $this->assertSame(self::PROTOCOLO, $envelope['protocolo']);
        $this->assertSame(self::XML_INUT, $envelope['xmlContent']);
        $this->assertSame('ID4220991234567800015555001000000010000000012', $envelope['chaveAcesso']);

        @unlink($pacote['path']);
    }

    public function test_notas_autorizada_e_cancelada_permanecem_no_pacote(): void
    {
        $empresa = $this->novaEmpresa();
        $this->parametrosHomologacao($empresa);

        $this->inserirNfe($empresa, [
            'numero' => '9001',
            'serie' => '1',
            'data_emissao' => '2020-04-10',
            'chave' => '42209912345678000155550010000090011234567890',
            'protocolo' => '135209904000901',
            'status' => Nfe::STATUS_TRANSMITIDA,
            'xml' => self::XML_AUTORIZADA,
            'total' => 15.50,
        ]);
        $this->inserirNfe($empresa, [
            'numero' => '9002',
            'serie' => '1',
            'data_emissao' => '2020-04-11',
            'chave' => '42209912345678000155550010000090021234567890',
            'protocolo' => '135209904000902',
            'status' => Nfe::STATUS_CANCELADA,
            'xml' => self::XML_CANCELADA,
            'xml_cancelamento' => self::XML_CANCEL_EVENTO,
            'total' => 8.00,
        ]);

        $pacote = (new NfeContadorPacoteService())->buildPacoteMensal($empresa, self::COMPETENCIA_NOTAS);
        $xmls = $this->xmlsDoZip($pacote['path']);

        $this->assertSame(2, $pacote['totalNotas']);
        $this->assertSame(0, $pacote['totalInutilizacoes']);
        $this->assertSame(3, $pacote['totalXml']);
        $this->assertSame(self::XML_AUTORIZADA, $xmls['xml/42209912345678000155550010000090011234567890.xml']);
        $this->assertSame(self::XML_CANCELADA, $xmls['xml/42209912345678000155550010000090021234567890.xml']);
        $this->assertSame(self::XML_CANCEL_EVENTO, $xmls['xml/42209912345678000155550010000090021234567890-cancel.xml']);

        $autorizada = Nfe::query()->where('empresa_id', $empresa->id)->where('status', Nfe::STATUS_TRANSMITIDA)->first();
        $cancelada = Nfe::query()->where('empresa_id', $empresa->id)->where('status', Nfe::STATUS_CANCELADA)->first();
        $builder = new ContadorCloudDocumentPayloadBuilder();
        $emitida = $builder->buildEnvelope(
            ContadorCloudConfig::fromEmpresa($empresa),
            $builder->fromNfe($autorizada, $empresa, ContadorCloudDocumentPayloadBuilder::EVENTO_AUTORIZADO),
        );
        $cancel = $builder->buildEnvelope(
            ContadorCloudConfig::fromEmpresa($empresa),
            $builder->fromNfe($cancelada, $empresa, ContadorCloudDocumentPayloadBuilder::EVENTO_CANCELADO),
        );

        $this->assertSame('NF_EMITIDA', $emitida['tipo']);
        $this->assertSame(self::XML_AUTORIZADA, $emitida['xmlContent']);
        $this->assertSame('NF_CANCELADA', $cancel['tipo']);
        $this->assertSame(self::XML_CANCELADA, $cancel['xmlContent']);
        $this->assertSame(self::XML_CANCEL_EVENTO, $cancel['xmlCancelamento']);

        @unlink($pacote['path']);
    }

    public function test_mes_misto_nao_troca_xml_de_nota_com_xml_de_inutilizacao(): void
    {
        $empresa = $this->novaEmpresa();
        $this->parametrosHomologacao($empresa);

        $this->inserirNfe($empresa, [
            'numero' => '9101',
            'serie' => '1',
            'data_emissao' => '2020-05-02',
            'chave' => '42209912345678000155550010000091011234567890',
            'protocolo' => '135209905000101',
            'status' => Nfe::STATUS_TRANSMITIDA,
            'xml' => self::XML_AUTORIZADA,
            'total' => 20,
        ]);

        $id = (new NfeInutilizacaoService())->persistirRetorno(
            $empresa,
            3,
            40,
            41,
            'Inutilizacao de numeracao nao utilizada no periodo',
            new InutilizarNfeResponse(
                inutilizada: true,
                protocolo: '135209905000563',
                xml: str_replace(
                    ['<nNFIni>10</nNFIni>', '<nNFFin>12</nNFFin>', '<nProt>'.self::PROTOCOLO.'</nProt>', 'cStat>102'],
                    ['<nNFIni>40</nNFIni>', '<nNFFin>41</nNFFin>', '<nProt>135209905000563</nProt>', 'cStat>563'],
                    self::XML_INUT,
                ),
                statusCodigo: '563',
                statusMotivo: 'Ja inutilizada',
                numeroInicial: 40,
                numeroFinal: 41,
                serie: 3,
            ),
            2,
        );
        DB::table('nfe_inutilizacoes')->where('id', $id)->update([
            'created_at' => '2020-05-20 11:00:00',
            'updated_at' => '2020-05-20 11:00:00',
        ]);

        $pacote = (new NfeContadorPacoteService())->buildPacoteMensal($empresa, self::COMPETENCIA_MISTA);
        $xmls = $this->xmlsDoZip($pacote['path']);

        $this->assertSame(1, $pacote['totalNotas']);
        $this->assertSame(1, $pacote['totalInutilizacoes']);
        $this->assertArrayHasKey('xml/42209912345678000155550010000091011234567890.xml', $xmls);
        $this->assertSame(self::XML_AUTORIZADA, $xmls['xml/42209912345678000155550010000091011234567890.xml']);
        $this->assertSame(
            DB::table('nfe_inutilizacoes')->where('id', $id)->value('xml'),
            $xmls['xml/INUT-S003-000000040-000000041-135209905000563.xml'],
        );
        $this->assertStringContainsString('<nNFIni>40</nNFIni>', $xmls['xml/INUT-S003-000000040-000000041-135209905000563.xml']);
        $this->assertStringNotContainsString('procInutNFe', $xmls['xml/42209912345678000155550010000091011234567890.xml']);

        @unlink($pacote['path']);
    }

    private function novaEmpresa(): Empresa
    {
        return Empresa::query()->create([
            'codigo' => random_int(800000, 899999),
            'nome' => 'EMPRESA INUT TESTE '.random_int(1000, 9999),
            'cnpj' => '12345678000155',
            'ativo' => true,
        ]);
    }

    private function parametrosHomologacao(Empresa $empresa): void
    {
        VendasParametro::query()->create([
            'empresa_id' => $empresa->id,
            'ambiente' => VendasParametro::AMBIENTE_HOMOLOGACAO,
            'numero' => 1,
            'serie' => '1',
            'serie_nfe' => 1,
            'numero_nfe' => 1,
        ]);
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function inserirNfe(Empresa $empresa, array $dados): void
    {
        DB::table('nfes')->insert(array_merge([
            'empresa_id' => $empresa->id,
            'serie' => '1',
            'total' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ], $dados));
    }

    /**
     * @return array<string, string>
     */
    private function xmlsDoZip(string $path): array
    {
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($path) === true);

        $xmls = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $nome = str_replace('\\', '/', (string) $zip->getNameIndex($i));
            if (str_ends_with(strtolower($nome), '.xml')) {
                $xmls[$nome] = (string) $zip->getFromIndex($i);
            }
        }
        $zip->close();

        return $xmls;
    }
}
