<?php

namespace Tests\Unit;

use App\Models\PdvVendaNfce;
use App\Support\Erp\Nfce\NfceListAvisoRodape;
use App\Support\Erp\Pdv\PdvNfceFiscalMensagens;
use App\Support\Fiscal\NfceConflito539ConfirmacaoPendenteException;
use App\Support\Fiscal\NfceXmlProtocolo;
use App\Support\Fiscal\PdvNfceEmissionService;
use App\Support\Fiscal\PdvNfceTransmissaoService;
use PHPUnit\Framework\TestCase;

class NfceConflito539Cstat526Test extends TestCase
{
    public function test_chave_de_2022_esta_fora_do_prazo_de_consulta_em_2026(): void
    {
        // cUF 42 + AAMM 2212 (dez/2022) + CNPJ/mod/série/nNF/tpEmis/cNF/DV (preenchimento fictício)
        $chave = '42221212345678000155650010000110961234567890';

        $this->assertTrue(
            NfceXmlProtocolo::chaveForaPrazoConsultaSituacao($chave, new \DateTimeImmutable('2026-12-03')),
        );
    }

    public function test_chave_recente_permanece_dentro_do_prazo(): void
    {
        $chave = '42261112345678000155650010000110961234567890';

        $this->assertFalse(
            NfceXmlProtocolo::chaveForaPrazoConsultaSituacao($chave, new \DateTimeImmutable('2026-12-03')),
        );
    }

    public function test_motivo539_orienta_confirmacao_manual_quando_exige(): void
    {
        $service = new PdvNfceEmissionService();
        $motivo = $service->motivo539(
            'cStat 539: número já utilizado',
            '42221212345678000155650010000110961234567890',
            [
                'confirmado' => null,
                'detalhe' => 'chave fora do prazo (cStat 526)',
                'exige_confirmacao_manual' => true,
            ],
        );

        $this->assertStringContainsString('42221212345678000155650010000110961234567890', $motivo);
        $this->assertStringContainsString('confirmação manual', $motivo);
        $this->assertStringContainsString('526', $motivo);
    }

    public function test_aviso_rodape_duplicidade_526_pede_f5_com_confirmacao(): void
    {
        $nfce = new PdvVendaNfce([
            'status' => PdvVendaNfce::STATUS_DUPLICIDADE,
            'numero' => 11096,
            'motivo_rejeicao' => 'cStat 539: número já utilizado [chave conflitante 42221212345678000155650010000110961234567890] '
                .'— conflito não confirmado: fora do prazo de consulta SEFAZ (cStat 526). '
                .'Número mantido; F5 pedirá confirmação manual.',
        ]);

        $aviso = NfceListAvisoRodape::fromRecord($nfce, PdvVendaNfce::TAB_DUPLICIDADE);

        $this->assertNotNull($aviso);
        $this->assertStringContainsString('11096', $aviso['titulo']);
        $this->assertStringContainsString('portal público', $aviso['ajuda']);
        $this->assertStringContainsString('F5', $aviso['ajuda']);
    }

    public function test_excecao_confirmacao_pendente_carrega_cstat_526(): void
    {
        $exception = new NfceConflito539ConfirmacaoPendenteException(
            99,
            '42221212345678000155650010000110961234567890',
            'chave fora do prazo de consulta',
        );

        $this->assertSame('526', $exception->sefazCodigo);
        $this->assertSame(99, $exception->nfceId);
        $this->assertStringContainsString('confirmação manual', mb_strtolower($exception->getMessage(), 'UTF-8'));
        $this->assertStringContainsString('42221212345678000155650010000110961234567890', $exception->getMessage());
    }

    public function test_mensagem_fiscal_526_orienta_portal_e_f5(): void
    {
        $exception = new \Unitec\FiscalEngine\Exception\FiscalEngineException(
            'Rejeição: Ano-Mês da Chave de Acesso com atraso superior a 6 meses [cStat 526]',
            '526',
            'Ano-Mês da Chave de Acesso com atraso superior a 6 meses',
        );

        $resolvido = PdvNfceFiscalMensagens::resolver($exception, 'nfce', 'SC');

        $this->assertStringContainsString('526', $resolvido['titulo']);
        $this->assertStringContainsString('F5', (string) $resolvido['corpo']);
        $this->assertStringContainsString('portal', mb_strtolower((string) $resolvido['corpo'], 'UTF-8'));
    }

    public function test_wiring_f5_confirmacao_manual_e_servicos(): void
    {
        $root = dirname(__DIR__, 2);
        $actions = file_get_contents($root.'/app/Filament/Resources/NfceResource/Pages/Concerns/ManagesNfceFiscalActions.php');
        $blade = file_get_contents($root.'/resources/views/filament/components/erp/nfce/fiscal-modals.blade.php');
        $transmissao = file_get_contents($root.'/app/Support/Fiscal/PdvNfceTransmissaoService.php');
        $emissao = file_get_contents($root.'/app/Support/Fiscal/PdvNfceEmissionService.php');

        $this->assertStringContainsString('NfceConflito539ConfirmacaoPendenteException', $actions);
        $this->assertStringContainsString('confirmarConflito539ETransmitir', $actions);
        $this->assertStringContainsString('confirmacaoManualConflito539: true', $actions);
        $this->assertStringContainsString("nfceFiscalModal = 'conflito539'", $actions);

        $this->assertStringContainsString("nfceFiscalModal === 'conflito539'", $blade);
        $this->assertStringContainsString('confirmarConflito539ETransmitir', $blade);

        $this->assertStringContainsString('assertVendaSemAutorizacaoFiscalParaRenumerar', $transmissao);
        $this->assertStringContainsString('exige_confirmacao_manual', $transmissao);
        $this->assertStringContainsString('CSTAT_CHAVE_ANTIGA', $emissao);
        $this->assertStringContainsString('registrarConfirmacaoManualConflito539', $emissao);
        $this->assertStringContainsString('ensureNumeroPeloMenos', $emissao);

        $this->assertTrue(class_exists(PdvNfceTransmissaoService::class));
        $this->assertTrue(defined(PdvNfceEmissionService::class.'::MARCADOR_CONFLITO_CONFIRMADO_MANUAL'));
    }
}
