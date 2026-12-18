<?php

namespace Tests\Unit;

use App\Support\Erp\Tef\SuperTefLog;
use Tests\TestCase;

class SuperTefLogTest extends TestCase
{
    private string $dir = '';

    protected function tearDown(): void
    {
        SuperTefLog::usarArquivoDeTeste(null);
        if ($this->dir !== '' && is_dir($this->dir)) {
            foreach (glob($this->dir.DIRECTORY_SEPARATOR.'*') ?: [] as $arquivo) {
                @unlink($arquivo);
            }
            @rmdir($this->dir);
        }

        parent::tearDown();
    }

    public function test_limpa_url_cartao_e_chave(): void
    {
        $texto = SuperTefLog::limpar(
            'falha cliente_chave=segredo-super-123 4111111111111111 https://api.supertef.com.br/api/pos?cliente_chave=segredo-super-123'
        );

        $this->assertStringNotContainsString('segredo-super-123', $texto);
        $this->assertStringNotContainsString('4111111111111111', $texto);
        $this->assertStringNotContainsString('api.supertef.com.br', $texto);
        $this->assertStringContainsString('[cartao]', $texto);
        $this->assertStringContainsString('[url]', $texto);
    }

    public function test_rotacao_por_tamanho_mantem_arquivo_atual(): void
    {
        $this->dir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'supertef-rot-'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $arquivo = $this->dir.DIRECTORY_SEPARATOR.'supertef.log';
        SuperTefLog::usarArquivoDeTeste($arquivo, 180);

        for ($i = 0; $i < 6; $i++) {
            SuperTefLog::com([
                'operacao' => 'consulta',
                'empresa' => 1,
                'terminal' => 2,
                'pos' => 3,
                'intencao' => $i + 1,
            ], function (): void {
                SuperTefLog::ok('consulta', 'GET', '/pagamentos/by-uniqueid/10', 200, 12);
            });
        }

        $this->assertFileExists($arquivo);
        $this->assertLessThan(180 + 400, (int) filesize($arquivo));
        $girados = glob($this->dir.DIRECTORY_SEPARATOR.'supertef-*.log') ?: [];
        $this->assertNotEmpty($girados);
        $this->assertLessThanOrEqual(7, count($girados));
        $tudo = (string) file_get_contents($arquivo);
        foreach ($girados as $girado) {
            $tudo .= (string) file_get_contents($girado);
        }
        $this->assertStringNotContainsString('token', $tudo);
        $this->assertStringContainsString('GET /pagamentos/by-uniqueid/10', $tudo);
    }
}
