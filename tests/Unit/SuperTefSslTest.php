<?php

namespace Tests\Unit;

use App\Support\Erp\Tef\SuperTefSsl;
use Tests\TestCase;

class SuperTefSslTest extends TestCase
{
    public function test_validacao_ssl_permanece_ligada_com_bundle(): void
    {
        $opcoes = SuperTefSsl::opcoes();

        $this->assertNotFalse($opcoes['verify'] ?? null);
        $this->assertIsString($opcoes['verify']);
        $this->assertFileExists($opcoes['verify']);
        $this->assertStringEndsWith('cacert.pem', str_replace('\\', '/', $opcoes['verify']));
        $this->assertStringContainsString('BEGIN CERTIFICATE', (string) file_get_contents($opcoes['verify']));

        if (defined('CURLOPT_CAINFO_BLOB')) {
            $this->assertArrayHasKey('curl', $opcoes);
            $this->assertStringContainsString('BEGIN CERTIFICATE', (string) $opcoes['curl'][CURLOPT_CAINFO_BLOB]);
        }
    }
}
