<?php

namespace Tests\Unit;

use App\Support\Erp\WhatsApp\GatewayDepsUpgrader;
use App\Support\Erp\WhatsApp\GatewayUpdateLayout;
use App\Support\Erp\WhatsApp\WhatsAppGatewayManager;
use Tests\TestCase;
use ZipArchive;

class WhatsAppGatewayUpgradeTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();

        $this->root = sys_get_temp_dir().DIRECTORY_SEPARATOR.'unitec-gw-'.bin2hex(random_bytes(4));
        mkdir($this->root, 0775, true);
    }

    protected function tearDown(): void
    {
        $this->deleteTree($this->root);
        parent::tearDown();
    }

    public function test_layout_preserva_codigo_vivo_em_instalacao_existente(): void
    {
        $target = $this->root.DIRECTORY_SEPARATOR.'app';
        $gateway = $target.DIRECTORY_SEPARATOR.'services'.DIRECTORY_SEPARATOR.'erp-whatsapp-gateway';
        mkdir($gateway, 0775, true);
        file_put_contents($gateway.DIRECTORY_SEPARATOR.'index.js', 'old');

        $this->assertTrue(GatewayUpdateLayout::devePreservarCodigoVivo(
            'services/erp-whatsapp-gateway/index.js',
            $target,
        ));
        $this->assertSame(
            'services/erp-whatsapp-gateway/.incoming/index.js',
            GatewayUpdateLayout::incomingRelative('index.js'),
        );
        $this->assertFalse(GatewayUpdateLayout::devePreservarCodigoVivo(
            'services/erp-whatsapp-gateway/gateway-deps.json',
            $target,
        ));
    }

    public function test_atualiza_6_7_22_para_7_2_2_com_troca_conjunta_e_preserva_sessao(): void
    {
        $sandbox = $this->montarSandbox('6.7.22');
        $alive = false;
        $upgrader = $this->upgrader($sandbox, $alive, healthBaileys: '7.2.2');

        $r = $upgrader->executar();

        $this->assertSame('atualizado', $r['resultado'], $r['mensagem']);
        $this->assertSame('7.2.2', $this->baileysInstalado($sandbox['gateway']));
        $this->assertStringContainsString('NOVO', (string) file_get_contents($sandbox['gateway'].DIRECTORY_SEPARATOR.'index.js'));
        $this->assertFileExists($sandbox['whatsapp'].DIRECTORY_SEPARATOR.'sessions'.DIRECTORY_SEPARATOR.'1'.DIRECTORY_SEPARATOR.'creds.json');
        $this->assertFileDoesNotExist($sandbox['gateway'].DIRECTORY_SEPARATOR.'.incoming'.DIRECTORY_SEPARATOR.'index.js');
        $this->assertStringContainsString('QUARENTENA_NAO_APAGAR', (string) file_get_contents($sandbox['gateway'].DIRECTORY_SEPARATOR.'index.js'));
    }

    public function test_nao_troca_se_processo_antigo_nao_encerra(): void
    {
        $sandbox = $this->montarSandbox('6.7.22');
        $alive = true;
        $upgrader = $this->upgrader($sandbox, $alive, healthBaileys: '6.7.22', stopFails: true);

        $r = $upgrader->executar();

        $this->assertSame('adiado', $r['resultado'], $r['mensagem']);
        $this->assertSame('6.7.22', $this->baileysInstalado($sandbox['gateway']));
        $this->assertStringContainsString('ANTIGO', (string) file_get_contents($sandbox['gateway'].DIRECTORY_SEPARATOR.'index.js'));
        $this->assertFileExists($sandbox['whatsapp'].DIRECTORY_SEPARATOR.'sessions'.DIRECTORY_SEPARATOR.'1'.DIRECTORY_SEPARATOR.'creds.json');
        $this->assertFileExists($sandbox['gateway'].DIRECTORY_SEPARATOR.'.incoming'.DIRECTORY_SEPARATOR.'index.js');
    }

    public function test_node_incompativel_nao_altera_disco(): void
    {
        $sandbox = $this->montarSandbox('6.7.22');
        $alive = false;
        $upgrader = $this->upgrader($sandbox, $alive, healthBaileys: '7.2.2', nodeVersao: 'v18.19.0');

        $r = $upgrader->executar();

        $this->assertSame('node_incompativel', $r['resultado'], $r['mensagem']);
        $this->assertSame('6.7.22', $this->baileysInstalado($sandbox['gateway']));
        $this->assertFileExists($sandbox['whatsapp'].DIRECTORY_SEPARATOR.'sessions'.DIRECTORY_SEPARATOR.'1'.DIRECTORY_SEPARATOR.'creds.json');
    }

    public function test_falha_na_inicializacao_faz_rollback_completo(): void
    {
        $sandbox = $this->montarSandbox('6.7.22');
        $alive = true;
        $upgrader = $this->upgrader($sandbox, $alive, healthBaileys: '7.2.2', startFails: true);

        $r = $upgrader->executar();

        $this->assertSame('revertido', $r['resultado'], $r['mensagem']);
        $this->assertSame('6.7.22', $this->baileysInstalado($sandbox['gateway']));
        $this->assertStringContainsString('ANTIGO', (string) file_get_contents($sandbox['gateway'].DIRECTORY_SEPARATOR.'index.js'));
        $this->assertFileExists($sandbox['whatsapp'].DIRECTORY_SEPARATOR.'sessions'.DIRECTORY_SEPARATOR.'1'.DIRECTORY_SEPARATOR.'creds.json');
    }

    public function test_backoff_6h_mesmo_zip_e_libera_apos_nova_versao_erp_ou_apply(): void
    {
        $sandbox = $this->montarSandbox('6.7.22');
        $estado = [
            'falha' => [
                'zip_sha256' => hash_file('sha256', $sandbox['gateway'].DIRECTORY_SEPARATOR.'gateway-deps.zip'),
                'ts' => time(),
                'motivo' => 'Node.js incompatível',
                'resultado' => 'node_incompativel',
                'erp_versao' => '6.4.1.293',
            ],
        ];
        file_put_contents($sandbox['whatsapp'].DIRECTORY_SEPARATOR.'gateway-upgrade.json', json_encode($estado));

        $alive = false;
        $upgrader = $this->upgrader($sandbox, $alive, healthBaileys: '7.2.2', erpVersao: '6.4.1.293');
        $r = $upgrader->executar();
        $this->assertSame('aguardando', $r['resultado'], $r['mensagem']);
        $this->assertSame('6.7.22', $this->baileysInstalado($sandbox['gateway']));

        $apply = $this->upgrader($sandbox, $alive, healthBaileys: '7.2.2', erpVersao: '6.4.1.293', ignorarEspera: true);
        $this->assertSame('atualizado', $apply->executar()['resultado']);

        $sandbox2 = $this->montarSandbox('6.7.22', 'b');
        file_put_contents($sandbox2['whatsapp'].DIRECTORY_SEPARATOR.'gateway-upgrade.json', json_encode($estado));
        $alive2 = false;
        $nova = $this->upgrader($sandbox2, $alive2, healthBaileys: '7.2.2', erpVersao: '6.4.1.294');
        $this->assertSame('atualizado', $nova->executar()['resultado']);
    }

    public function test_nao_marca_atualizado_se_health_nao_reporta_baileys_esperado(): void
    {
        $sandbox = $this->montarSandbox('6.7.22');
        $alive = false;
        $upgrader = $this->upgrader($sandbox, $alive, healthBaileys: '6.7.22');

        $r = $upgrader->executar();

        $this->assertSame('revertido', $r['resultado'], $r['mensagem']);
        $this->assertSame('6.7.22', $this->baileysInstalado($sandbox['gateway']));
    }

    public function test_node_21_nao_e_compativel(): void
    {
        $this->assertFalse(GatewayDepsUpgrader::nodeCompativel('v21.7.3', '20.0.0'));
        $this->assertTrue(GatewayDepsUpgrader::nodeCompativel('v20.19.2', '20.0.0'));
        $this->assertTrue(GatewayDepsUpgrader::nodeCompativel('v22.11.0', '20.0.0'));
        $this->assertFalse(GatewayDepsUpgrader::nodeCompativel('v18.20.0', '20.0.0'));
    }

    /**
     * @return array{gateway: string, whatsapp: string}
     */
    private function montarSandbox(string $baileysAtual, string $sufixo = 'a'): array
    {
        $gateway = $this->root.DIRECTORY_SEPARATOR.'gw-'.$sufixo;
        $whatsapp = $this->root.DIRECTORY_SEPARATOR.'wa-'.$sufixo;
        mkdir($gateway.DIRECTORY_SEPARATOR.'.incoming', 0775, true);
        mkdir($whatsapp.DIRECTORY_SEPARATOR.'sessions'.DIRECTORY_SEPARATOR.'1', 0775, true);
        mkdir($gateway.DIRECTORY_SEPARATOR.'node_modules'.DIRECTORY_SEPARATOR.'@whiskeysockets'.DIRECTORY_SEPARATOR.'baileys', 0775, true);

        file_put_contents(
            $gateway.DIRECTORY_SEPARATOR.'node_modules'.DIRECTORY_SEPARATOR.'@whiskeysockets'.DIRECTORY_SEPARATOR.'baileys'.DIRECTORY_SEPARATOR.'package.json',
            json_encode(['version' => $baileysAtual]),
        );
        file_put_contents($gateway.DIRECTORY_SEPARATOR.'index.js', "// ANTIGO baileys $baileysAtual\n");
        file_put_contents($gateway.DIRECTORY_SEPARATOR.'package.json', json_encode(['name' => 'erp-whatsapp-gateway', 'version' => '1.0.0']));
        file_put_contents(
            $gateway.DIRECTORY_SEPARATOR.'.incoming'.DIRECTORY_SEPARATOR.'index.js',
            "// NOVO QUARENTENA_NAO_APAGAR\n",
        );
        file_put_contents(
            $gateway.DIRECTORY_SEPARATOR.'.incoming'.DIRECTORY_SEPARATOR.'package.json',
            json_encode(['name' => 'erp-whatsapp-gateway', 'version' => '1.0.0']),
        );
        file_put_contents($whatsapp.DIRECTORY_SEPARATOR.'sessions'.DIRECTORY_SEPARATOR.'1'.DIRECTORY_SEPARATOR.'creds.json', '{"noiseKey":true}');
        file_put_contents($whatsapp.DIRECTORY_SEPARATOR.'gateway-config.json', json_encode([
            'port' => 18091,
            'key' => 'k',
            'sessionsPath' => $whatsapp.DIRECTORY_SEPARATOR.'sessions',
            'host' => '127.0.0.1',
        ]));

        $this->gravarPacote($gateway, '7.2.2');

        return ['gateway' => $gateway, 'whatsapp' => $whatsapp];
    }

    private function gravarPacote(string $gateway, string $baileys): void
    {
        $zipPath = $gateway.DIRECTORY_SEPARATOR.'gateway-deps.zip';
        $zip = new ZipArchive;
        $this->assertTrue($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true);
        $zip->addFromString('node_modules/@whiskeysockets/baileys/package.json', json_encode(['version' => $baileys]));
        $zip->close();

        file_put_contents($gateway.DIRECTORY_SEPARATOR.'gateway-deps.json', json_encode([
            'tipo' => 'unitec-gateway-deps',
            'baileys' => $baileys,
            'node_min' => '20.0.0',
            'zip' => 'gateway-deps.zip',
            'zip_sha256' => hash_file('sha256', $zipPath),
            'zip_size' => filesize($zipPath),
        ]));
    }

    /**
     * @param  array{gateway: string, whatsapp: string}  $sandbox
     */
    private function upgrader(
        array $sandbox,
        bool &$alive,
        string $healthBaileys,
        bool $stopFails = false,
        bool $startFails = false,
        string $nodeVersao = 'v20.19.2',
        string $erpVersao = '6.4.1.300',
        bool $ignorarEspera = false,
    ): GatewayDepsUpgrader {
        $node = $this->escreverNodeFake($nodeVersao);
        $started = false;

        return new GatewayDepsUpgrader(new WhatsAppGatewayManager, [
            'gatewayRoot' => $sandbox['gateway'],
            'whatsappRoot' => $sandbox['whatsapp'],
            'configPath' => $sandbox['whatsapp'].DIRECTORY_SEPARATOR.'gateway-config.json',
            'logPath' => $sandbox['whatsapp'].DIRECTORY_SEPARATOR.'upgrade.log',
            'nodeExecutable' => $node,
            'semInstalarNode' => true,
            'pularTeste' => true,
            'esperaSessao' => 0,
            'ignorarEspera' => $ignorarEspera,
            'erpVersao' => $erpVersao,
            'stop' => function () use (&$alive, $stopFails): void {
                if (! $stopFails) {
                    $alive = false;
                }
            },
            'start' => function () use (&$alive, &$started, $startFails): bool {
                if ($startFails && ! $started) {
                    $started = true;

                    return false;
                }

                $alive = true;
                $started = true;

                return true;
            },
            'isHealthy' => function () use (&$alive): bool {
                return $alive;
            },
            'healthInfo' => function () use (&$alive, $healthBaileys): array {
                if (! $alive) {
                    return [];
                }

                return [
                    'ok' => true,
                    'service' => 'erp-whatsapp-gateway',
                    'gateway' => '1.0.0',
                    'baileys' => $healthBaileys,
                    'node' => 'v20.19.2',
                ];
            },
            'sessionStatus' => fn () => 'conectado',
        ]);
    }

    private function escreverNodeFake(string $versao): string
    {
        $path = $this->root.DIRECTORY_SEPARATOR.'node-'.preg_replace('/[^0-9]+/', '', $versao).'.cmd';
        file_put_contents($path, "@echo off\r\nif \"%~1\"==\"-v\" echo $versao\r\nexit /b 0\r\n");

        return $path;
    }

    private function baileysInstalado(string $gateway): ?string
    {
        $pkg = $gateway.DIRECTORY_SEPARATOR.'node_modules'.DIRECTORY_SEPARATOR.'@whiskeysockets'.DIRECTORY_SEPARATOR.'baileys'.DIRECTORY_SEPARATOR.'package.json';
        if (! is_file($pkg)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($pkg), true);

        return is_array($data) ? (string) ($data['version'] ?? '') : null;
    }

    private function deleteTree(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }

        $it = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($it as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($dir);
    }
}
