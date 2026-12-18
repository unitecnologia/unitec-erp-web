<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Models\Nfe;
use App\Support\ContadorCloud\ContadorCloudConfig;
use App\Support\ContadorCloud\ContadorCloudDocumentPayloadBuilder;
use App\Support\Erp\Nfe\NfeContadorPacoteService;
use App\Support\Erp\Nfce\NfceContadorPacoteService;
use App\Support\Fiscal\NfeInutilizacaoService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;
use Unitec\FiscalEngine\Dto\InutilizarNfeResponse;
use ZipArchive;

/**
 * Schema mínimo em SQLite :memory:. Sem SEFAZ, sem e-mail e sem o banco unitec_erp.
 */
class NfeInutilizacaoArmazenamentoPacoteTest extends TestCase
{
    private const XML_PROC = '<?xml version="1.0" encoding="UTF-8"?><procInutNFe versao="4.00"><inutNFe><infInut Id="ID422412345678000155001000000010000000010"><tpAmb>2</tpAmb><cStat>102</cStat><nProt>135260000000001</nProt></infInut></inutNFe></procInutNFe>';

    protected function setUp(): void
    {
        parent::setUp();
        $this->criarSchemaMinimo();
        $this->semearEmpresa();
    }

    public function test_grava_xml_protocolo_serie_faixa_ambiente_e_data_sem_nfe_local(): void
    {
        $this->assertSame(0, DB::table('nfes')->count());

        $id = (new NfeInutilizacaoService())->persistirRetorno(
            $this->empresa(),
            1,
            10,
            12,
            'Inutilizacao de numeracao nao utilizada no periodo',
            $this->resposta('102', '135260000000001', self::XML_PROC),
            2,
        );

        $this->assertNotNull($id);

        $row = DB::table('nfe_inutilizacoes')->where('id', $id)->first();
        $this->assertNotNull($row);
        $this->assertSame(1, (int) $row->empresa_id);
        $this->assertSame('55', (string) $row->modelo);
        $this->assertSame(1, (int) $row->serie);
        $this->assertSame(2, (int) $row->ambiente);
        $this->assertSame(10, (int) $row->numero_inicial);
        $this->assertSame(12, (int) $row->numero_final);
        $this->assertSame('135260000000001', (string) $row->protocolo);
        $this->assertSame('102', (string) $row->status_codigo);
        $this->assertStringContainsString('<procInutNFe', (string) $row->xml);
        $this->assertNotEmpty($row->created_at);
        $this->assertSame(0, DB::table('nfes')->count());
    }

    public function test_nao_inventa_xml_quando_retorno_vem_sem_confirmacao(): void
    {
        $service = new NfeInutilizacaoService();
        $empresa = $this->empresa();

        $this->assertNull($service->persistirRetorno(
            $empresa,
            1,
            20,
            20,
            'Justificativa valida para inutilizar',
            $this->resposta('102', '135260000000002', ''),
            2,
        ));
        $this->assertNull($service->persistirRetorno(
            $empresa,
            1,
            21,
            21,
            'Justificativa valida para inutilizar',
            $this->resposta('102', '', self::XML_PROC),
            2,
        ));
        $this->assertNull($service->persistirRetorno(
            $empresa,
            1,
            22,
            22,
            'Justificativa valida para inutilizar',
            $this->resposta('241', '135260000000003', self::XML_PROC),
            2,
        ));

        $this->assertSame(0, DB::table('nfe_inutilizacoes')->count());
    }

    public function test_inutilizacao_antiga_sem_registro_nao_ganha_xml(): void
    {
        DB::table('nfes')->insert([
            'id' => 7,
            'empresa_id' => 1,
            'status' => Nfe::STATUS_INUTILIZADA,
            'situacao' => Nfe::SITUACAO_INUTILIZADA,
            'serie' => '1',
            'numero' => '48',
            'chave' => null,
            'xml' => '<NFe>rascunho antigo</NFe>',
            'protocolo' => null,
            'data_emissao' => '2026-11-10',
        ]);

        $pacote = (new NfeContadorPacoteService())->buildPacoteMensal($this->empresa(), '2026-11');

        $this->assertSame(0, $pacote['totalNotas']);
        $this->assertSame(0, $pacote['totalInutilizacoes']);
        $this->assertSame(0, $pacote['totalXml']);
        $this->assertSame([], $this->xmlsDoZip($pacote['path']));
        $this->assertSame('<NFe>rascunho antigo</NFe>', (string) DB::table('nfes')->where('id', 7)->value('xml'));
        $this->assertNull(DB::table('nfes')->where('id', 7)->value('protocolo'));

        @unlink($pacote['path']);
    }

    public function test_pacote_mensal_inclui_xml_de_inutilizacao_mesmo_sem_nfe(): void
    {
        (new NfeInutilizacaoService())->persistirRetorno(
            $this->empresa(),
            1,
            10,
            10,
            'Inutilizacao de numeracao nao utilizada no periodo',
            $this->resposta('563', '135260000000563', self::XML_PROC),
            2,
        );

        $pacote = (new NfeContadorPacoteService())->buildPacoteMensal($this->empresa(), now()->format('Y-m'));

        $this->assertSame(0, $pacote['totalNotas']);
        $this->assertSame(1, $pacote['totalInutilizacoes']);
        $this->assertSame(1, $pacote['totalXml']);

        $xmls = $this->xmlsDoZip($pacote['path']);
        $this->assertCount(1, $xmls);
        $nome = array_key_first($xmls);
        $this->assertNotNull($nome);
        $this->assertStringStartsWith('xml/INUT-S001-', $nome);
        $this->assertStringContainsString('<procInutNFe', $xmls[$nome]);
        $this->assertStringNotContainsString('<NFe', $xmls[$nome]);

        @unlink($pacote['path']);
    }

    public function test_nfce_inclui_confirmacao_102_e_563_e_exclui_sem_xml_ou_outro_codigo(): void
    {
        $agora = now()->format('Y-m-d H:i:s');
        $base = [
            'empresa_id' => 1,
            'modelo' => '65',
            'serie' => 1,
            'ambiente' => 2,
            'justificativa' => 'Inutilizacao NFC-e',
            'created_at' => $agora,
            'updated_at' => $agora,
        ];

        DB::table('nfce_inutilizacoes')->insert([
            array_merge($base, [
                'numero_inicial' => 1,
                'numero_final' => 1,
                'protocolo' => '111',
                'status_codigo' => '102',
                'xml' => self::XML_PROC,
            ]),
            array_merge($base, [
                'numero_inicial' => 2,
                'numero_final' => 2,
                'protocolo' => '222',
                'status_codigo' => '563',
                'xml' => self::XML_PROC,
            ]),
            array_merge($base, [
                'numero_inicial' => 3,
                'numero_final' => 3,
                'protocolo' => '333',
                'status_codigo' => '241',
                'xml' => self::XML_PROC,
            ]),
            array_merge($base, [
                'numero_inicial' => 4,
                'numero_final' => 4,
                'protocolo' => '444',
                'status_codigo' => '102',
                'xml' => '',
            ]),
            array_merge($base, [
                'numero_inicial' => 5,
                'numero_final' => 5,
                'protocolo' => '',
                'status_codigo' => '102',
                'xml' => self::XML_PROC,
            ]),
        ]);

        $rows = (new NfceContadorPacoteService())->inutilizacoesForCompetencia($this->empresa(), now()->format('Y-m'));
        $protocolos = $rows->map(fn ($row): string => (string) $row->protocolo)->all();

        $this->assertEqualsCanonicalizing(['111', '222'], $protocolos);
    }

    public function test_portal_envia_procinut_como_inutilizada_e_nao_como_emitida(): void
    {
        $row = (object) [
            'id' => 9,
            'serie' => 1,
            'numero_inicial' => 10,
            'numero_final' => 12,
            'protocolo' => '135260000000001',
            'status_codigo' => '102',
            'xml' => self::XML_PROC,
            'created_at' => '2026-12-18 01:00:00',
        ];

        $builder = new ContadorCloudDocumentPayloadBuilder();
        $documento = $builder->fromInutilizacao($row, $this->empresa(), '55');

        $this->assertNotNull($documento);
        $this->assertSame(ContadorCloudDocumentPayloadBuilder::TIPO_NFE_INUTILIZACAO, $documento['tipo']);
        $this->assertSame(ContadorCloudDocumentPayloadBuilder::EVENTO_INUTILIZADO, $documento['evento']);
        $this->assertSame('inutilizada', $documento['status']);

        $config = ContadorCloudConfig::fromFormData([]);
        $envelope = $builder->buildEnvelope($config, $documento);

        $this->assertSame('NF_INUTILIZADA', $envelope['tipo']);
        $this->assertNotSame('NF_EMITIDA', $envelope['tipo']);
        $this->assertSame('55', $envelope['modelo']);
        $this->assertSame('inutilizada', $envelope['status']);
        $this->assertSame('10-12', $envelope['numero']);
        $this->assertSame('2026-12-18', $envelope['dataEmissao']);
        $this->assertSame('ID422412345678000155001000000010000000010', $envelope['chaveAcesso']);
        $this->assertStringContainsString('<procInutNFe', $envelope['xmlContent']);
        $this->assertArrayNotHasKey('valorTotal', $envelope);
        $this->assertSame('135260000000001', $envelope['protocolo']);
        $this->assertStringStartsWith('INUT-S001-', $envelope['nomeArquivo']);
    }

    public function test_portal_nao_monta_envio_sem_xml_gravado(): void
    {
        $row = (object) [
            'id' => 3,
            'serie' => 1,
            'numero_inicial' => 8,
            'numero_final' => 8,
            'protocolo' => '135260000000008',
            'status_codigo' => '102',
            'xml' => '',
            'created_at' => '2026-12-18 01:00:00',
        ];

        $this->assertNull((new ContadorCloudDocumentPayloadBuilder())->fromInutilizacao($row, $this->empresa(), '55'));
    }

    public function test_f9_continua_restrito_a_nfe_transmitida(): void
    {
        $fonte = (string) file_get_contents(app_path('Filament/Resources/NfeResource/Pages/Concerns/ManagesNfeDanfeEmail.php'));

        $this->assertStringContainsString('if ($nfe->status !== Nfe::STATUS_TRANSMITIDA)', $fonte);
        $this->assertStringContainsString('Somente NF-e transmitida pode ser enviada.', $fonte);
        $this->assertStringNotContainsString('STATUS_INUTILIZADA', $fonte);
    }

    private function resposta(string $codigo, string $protocolo, string $xml): InutilizarNfeResponse
    {
        return new InutilizarNfeResponse(
            inutilizada: in_array($codigo, ['102', '563'], true),
            protocolo: $protocolo,
            xml: $xml,
            statusCodigo: $codigo,
            statusMotivo: 'teste',
            numeroInicial: 10,
            numeroFinal: 10,
            serie: 1,
        );
    }

    private function empresa(): Empresa
    {
        return Empresa::query()->findOrFail(1);
    }

    /**
     * @return array<string, string>
     */
    private function xmlsDoZip(string $path): array
    {
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($path) === true);

        $xmls = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $nome = (string) $zip->getNameIndex($i);
            if (str_ends_with(strtolower($nome), '.xml')) {
                $xmls[$nome] = (string) $zip->getFromIndex($i);
            }
        }
        $zip->close();

        return $xmls;
    }

    private function criarSchemaMinimo(): void
    {
        Schema::create('empresas', function (Blueprint $table): void {
            $table->id();
            $table->string('nome')->nullable();
            $table->string('cnpj')->nullable();
            $table->string('email')->nullable();
            $table->string('telefone')->nullable();
            $table->string('endereco')->nullable();
            $table->string('numero')->nullable();
            $table->string('bairro')->nullable();
            $table->string('logo_path')->nullable();
            $table->string('responsavel')->nullable();
            $table->boolean('ativo')->default(true);
            $table->timestamps();
        });

        Schema::create('vendas_parametros', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->unsignedTinyInteger('ambiente')->default(1);
            $table->unsignedInteger('numero')->default(1);
            $table->string('serie')->nullable();
            $table->unsignedInteger('serie_nfe')->default(1);
            $table->unsignedInteger('numero_nfe')->default(1);
            $table->timestamps();
        });

        Schema::create('nfes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('empresa_id')->nullable();
            $table->unsignedBigInteger('cliente_id')->nullable();
            $table->string('status')->nullable();
            $table->unsignedTinyInteger('situacao')->nullable();
            $table->string('serie')->nullable();
            $table->string('numero')->nullable();
            $table->string('chave')->nullable();
            $table->longText('xml')->nullable();
            $table->string('protocolo')->nullable();
            $table->date('data_emissao')->nullable();
            $table->timestamps();
        });

        Schema::create('nfe_inutilizacoes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->string('modelo', 2)->default('55');
            $table->unsignedSmallInteger('serie');
            $table->unsignedTinyInteger('ambiente');
            $table->unsignedInteger('numero_inicial');
            $table->unsignedInteger('numero_final');
            $table->string('protocolo', 30)->nullable();
            $table->string('status_codigo', 5)->nullable();
            $table->string('justificativa', 255)->nullable();
            $table->longText('xml')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
        });

        Schema::create('nfce_inutilizacoes', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('empresa_id');
            $table->string('modelo', 2)->default('65');
            $table->unsignedSmallInteger('serie');
            $table->unsignedTinyInteger('ambiente');
            $table->unsignedInteger('numero_inicial');
            $table->unsignedInteger('numero_final');
            $table->string('protocolo', 30)->nullable();
            $table->string('status_codigo', 5)->nullable();
            $table->string('justificativa', 255)->nullable();
            $table->longText('xml')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
        });
    }

    private function semearEmpresa(): void
    {
        DB::table('empresas')->insert([
            'id' => 1,
            'nome' => 'EMPRESA TESTE',
            'cnpj' => '12345678000155',
            'ativo' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        DB::table('vendas_parametros')->insert([
            'empresa_id' => 1,
            'ambiente' => 1,
            'numero' => 1,
            'serie' => '1',
            'serie_nfe' => 1,
            'numero_nfe' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
