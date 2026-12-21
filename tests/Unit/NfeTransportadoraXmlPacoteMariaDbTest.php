<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Models\Empresa;
use App\Models\Nfe;
use App\Models\Person;
use App\Models\Transportadora;
use App\Support\Erp\Nfe\NfeTransportadoraXmlPacoteService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/**
 * MariaDB de DEV (unitec_erp), com transação e rollback.
 * Não envia e-mail, WhatsApp, nem publica.
 */
final class NfeTransportadoraXmlPacoteMariaDbTest extends TestCase
{
    use DatabaseTransactions;

    private const MARCADOR = 'TESTE-XML-TRANSP-MARCADOR';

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

    public function test_lista_nao_carrega_xml_e_ignora_nao_autorizada(): void
    {
        [$empresa, $cliente, $transp] = $this->cenarioBase();
        $autorizada = $this->inserirNfe($empresa, $cliente, $transp, [
            'numero' => '91001',
            'status' => Nfe::STATUS_TRANSMITIDA,
            'xml' => '<nfeProc>OK-91001</nfeProc>',
        ]);
        $this->inserirNfe($empresa, $cliente, $transp, [
            'numero' => '91002',
            'status' => Nfe::STATUS_CANCELADA,
            'xml' => '<nfeProc>CANC-91002</nfeProc>',
        ]);
        $this->inserirNfe($empresa, $cliente, $transp, [
            'numero' => '91003',
            'status' => Nfe::STATUS_ABERTA,
            'xml' => null,
            'chave' => null,
        ]);

        $lista = app(NfeTransportadoraXmlPacoteService::class)->listarNotas(
            (int) $empresa->id,
            (int) $transp->id,
            '2026-12-01',
            '2026-12-31',
        );

        $this->assertSame(1, $lista->total());
        $nota = $lista->items()[0];
        $this->assertSame($autorizada, (int) $nota->id);
        $this->assertFalse(array_key_exists('xml', $nota->getAttributes()));
    }

    public function test_selecionar_todas_considera_todo_o_filtro_com_paginacao(): void
    {
        [$empresa, $cliente, $transp] = $this->cenarioBase();
        $ids = [];

        for ($i = 1; $i <= 27; $i++) {
            $ids[] = $this->inserirNfe($empresa, $cliente, $transp, [
                'numero' => (string) (92000 + $i),
                'xml' => '<nfeProc>PAG-'.$i.'</nfeProc>',
            ]);
        }

        $service = app(NfeTransportadoraXmlPacoteService::class);
        $pagina1 = $service->listarNotas((int) $empresa->id, (int) $transp->id, '2026-12-01', '2026-12-31', 1);
        $pagina2 = $service->listarNotas((int) $empresa->id, (int) $transp->id, '2026-12-01', '2026-12-31', 2);

        $this->assertSame(27, $pagina1->total());
        $this->assertCount(25, $pagina1->items());
        $this->assertCount(2, $pagina2->items());

        $selecionados = $service->resolverIdsSelecionados(
            (int) $empresa->id,
            (int) $transp->id,
            '2026-12-01',
            '2026-12-31',
            true,
            [],
            [],
        );

        sort($ids);
        $this->assertSame($ids, $selecionados);

        $semUma = $service->resolverIdsSelecionados(
            (int) $empresa->id,
            (int) $transp->id,
            '2026-12-01',
            '2026-12-31',
            true,
            [],
            [$ids[0]],
        );

        $this->assertCount(26, $semUma);
        $this->assertNotContains($ids[0], $semUma);
    }

    public function test_zip_contem_somente_xml_das_notas_selecionadas(): void
    {
        [$empresa, $cliente, $transp] = $this->cenarioBase();
        $idA = $this->inserirNfe($empresa, $cliente, $transp, [
            'numero' => '93001',
            'chave' => $this->chave(93001),
            'xml' => '<nfeProc>XML-A</nfeProc>',
        ]);
        $this->inserirNfe($empresa, $cliente, $transp, [
            'numero' => '93002',
            'chave' => $this->chave(93002),
            'xml' => '<nfeProc>XML-B</nfeProc>',
        ]);

        $service = app(NfeTransportadoraXmlPacoteService::class);
        $pacote = $service->buildZip($empresa, $transp, '2026-12-01', '2026-12-31', [$idA]);

        try {
            $this->assertFileExists($pacote['path']);
            $this->assertDirectoryDoesNotExist($pacote['workDir']);
            $xmls = $this->xmlsDoZip($pacote['path']);
            $this->assertCount(1, $xmls);
            $this->assertSame('<nfeProc>XML-A</nfeProc>', $xmls['xml/'.$this->chave(93001).'.xml']);
            $this->assertArrayNotHasKey('xml/'.$this->chave(93002).'.xml', $xmls);
        } finally {
            $service->limparTemporarios($pacote['path'], $pacote['workDir']);
        }

        $this->assertFileDoesNotExist($pacote['path']);
    }

    public function test_revalida_empresa_transportadora_e_situacao_antes_do_zip(): void
    {
        [$empresa, $cliente, $transp] = $this->cenarioBase();
        $outraEmpresa = $this->novaEmpresa();
        $outraTransp = $this->novaTransportadora();
        $idOk = $this->inserirNfe($empresa, $cliente, $transp, [
            'numero' => '94001',
            'xml' => '<nfeProc>OK</nfeProc>',
        ]);
        $idCancelada = $this->inserirNfe($empresa, $cliente, $transp, [
            'numero' => '94002',
            'status' => Nfe::STATUS_CANCELADA,
            'xml' => '<nfeProc>CANC</nfeProc>',
        ]);
        $idOutraTransp = $this->inserirNfe($empresa, $cliente, $outraTransp, [
            'numero' => '94003',
            'xml' => '<nfeProc>OUTRA-TRANSP</nfeProc>',
        ]);
        $idOutraEmpresa = $this->inserirNfe($outraEmpresa, $cliente, $transp, [
            'numero' => '94004',
            'xml' => '<nfeProc>OUTRA-EMP</nfeProc>',
        ]);

        $service = app(NfeTransportadoraXmlPacoteService::class);

        try {
            $service->resolverIdsSelecionados(
                (int) $empresa->id,
                (int) $transp->id,
                '2026-12-01',
                '2026-12-31',
                false,
                [$idOk, $idCancelada],
                [],
            );
            $this->fail('Cancelada não pode entrar na seleção.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('não está autorizada', $exception->getMessage());
        }

        try {
            $service->resolverIdsSelecionados(
                (int) $empresa->id,
                (int) $transp->id,
                '2026-12-01',
                '2026-12-31',
                false,
                [$idOutraTransp],
                [],
            );
            $this->fail('Nota de outra transportadora não pode entrar na seleção.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('transportadora', $exception->getMessage());
        }

        try {
            $service->resolverIdsSelecionados(
                (int) $empresa->id,
                (int) $transp->id,
                '2026-12-01',
                '2026-12-31',
                false,
                [$idOutraEmpresa],
                [],
            );
            $this->fail('Nota de outra empresa não pode entrar na seleção.');
        } catch (RuntimeException $exception) {
            $this->assertNotSame('', $exception->getMessage());
        }

        $antes = $this->arquivosTemporarios();

        try {
            $service->buildZip($empresa, $transp, '2026-12-01', '2026-12-31', [$idCancelada]);
            $this->fail('ZIP não pode incluir NF-e cancelada.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('autorizada', $exception->getMessage());
        }

        $this->assertSame($antes, $this->arquivosTemporarios());
    }

    public function test_envio_ao_contador_permanece_no_servico_original(): void
    {
        $this->assertTrue(method_exists(\App\Support\Erp\Nfe\NfeContadorPacoteService::class, 'buildPacoteMensal'));
        $this->assertTrue(method_exists(\App\Filament\Resources\NfeResource\Pages\Concerns\ManagesNfeContadorEmail::class, 'openNfeContadorEmailModal'));
    }

    /**
     * @return array{0: Empresa, 1: Person, 2: Transportadora}
     */
    private function cenarioBase(): array
    {
        return [$this->novaEmpresa(), $this->novoCliente(), $this->novaTransportadora()];
    }

    private function novaEmpresa(): Empresa
    {
        return Empresa::query()->create([
            'codigo' => random_int(700000, 799999),
            'nome' => 'EMPRESA XML TRANSP '.random_int(1000, 9999),
            'cnpj' => '12345678000155',
            'ativo' => true,
        ]);
    }

    private function novoCliente(): Person
    {
        return Person::query()->create([
            'codigo' => 'TX'.random_int(100000, 999999),
            'pessoa_tipo' => 'juridica',
            'nome_razao' => 'CLIENTE XML TRANSP',
            'is_cliente' => true,
            'ativo' => true,
        ]);
    }

    private function novaTransportadora(): Transportadora
    {
        return Transportadora::query()->create([
            'codigo' => 'TX'.random_int(100000, 999999),
            'tipo_pessoa' => 'J',
            'proprietario' => 'TRANSP TESTE XML',
            'cnpj_cpf' => '11222333000181',
            'whatsapp' => '47999990000',
            'ativo' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $dados
     */
    private function inserirNfe(Empresa $empresa, Person $cliente, Transportadora $transportadora, array $dados): int
    {
        $numero = (string) ($dados['numero'] ?? random_int(90000, 99999));

        return (int) DB::table('nfes')->insertGetId(array_merge([
            'empresa_id' => $empresa->id,
            'cliente_id' => $cliente->id,
            'transportadora_id' => $transportadora->id,
            'numero' => $numero,
            'serie' => '1',
            'modelo' => '55',
            'data_emissao' => '2026-12-10',
            'chave' => $this->chave((int) $numero),
            'status' => Nfe::STATUS_TRANSMITIDA,
            'situacao' => Nfe::SITUACAO_TRANSMITIDA,
            'total' => 10,
            'xml' => '<nfeProc>XML</nfeProc>',
            'obs_contribuinte' => self::MARCADOR,
            'created_at' => now(),
            'updated_at' => now(),
        ], $dados));
    }

    private function chave(int $numero): string
    {
        return str_pad((string) $numero, 44, '4', STR_PAD_LEFT);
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

    /**
     * @return list<string>
     */
    private function arquivosTemporarios(): array
    {
        $dir = storage_path('app/temp/nfe-transportadora');

        if (! is_dir($dir)) {
            return [];
        }

        $itens = [];
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST,
        );

        foreach ($iterator as $item) {
            $itens[] = str_replace('\\', '/', $item->getPathname());
        }

        sort($itens);

        return $itens;
    }
}
