<?php

namespace App\Support\Fiscal;

use App\Models\Empresa;
use App\Models\Nfe;
use App\Models\PdvVenda;
use App\Models\PdvVendaNfce;
use App\Models\VendasParametro;
use App\Support\ContadorCloud\ContadorCloudPortalHookService;
use App\Support\Erp\Nfce\NfceScvInconsistenteDesvinculoService;
use App\Support\Erp\Nfce\NfceSubstituicaoPendente;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Unitec\FiscalEngine\Dto\ConsultarNfceResponse;
use Unitec\FiscalEngine\Exception\FiscalEngineException;

final class PdvNfceTransmissaoService
{
    public function __construct(
        private readonly PdvNfceFiscalPayloadBuilder $payloadBuilder = new PdvNfceFiscalPayloadBuilder(),
        private readonly PdvNfceEmissionService $emissionService = new PdvNfceEmissionService(),
        private readonly PdvNfceConsultaService $consultaService = new PdvNfceConsultaService(),
        private readonly ?NfceSubstituicaoService $substituicaoService = null,
    ) {}

    /**
     * @param  (callable(int, string): void)|null  $onProgress
     * @param  bool  $confirmacaoManualConflito539  operador confirmou conflito 539/526 via F5
     */
    public function transmitir(
        PdvVendaNfce $nfce,
        Empresa $empresa,
        ?callable $onProgress = null,
        bool $confirmacaoManualConflito539 = false,
    ): PdvVendaNfce {
        return $this->comTravaFiscal($nfce, function (int $vendaId) use ($nfce, $empresa, $onProgress, $confirmacaoManualConflito539): PdvVendaNfce {
            $this->assertVendaSemNfe($vendaId);

            return $this->transmitirSemTrava($nfce, $empresa, $onProgress, $confirmacaoManualConflito539);
        });
    }

    /**
     * Transmissão automática (agendador do servidor) de uma contingência: reenvia o XML assinado do
     * DANFE, com a mesma chave e número. Não espera trava (F5 em andamento = pula) e não trata 539:
     * qualquer rejeição volta para o operador, sem renumerar, substituir, cancelar ou inutilizar.
     *
     * @return PdvVendaNfce|null null = nota ocupada por outro processo ou já fora da contingência
     */
    public function transmitirContingenciaAutomatica(PdvVendaNfce $nfce, Empresa $empresa): ?PdvVendaNfce
    {
        try {
            return $this->comTravaFiscal($nfce, function (int $vendaId) use ($nfce, $empresa): ?PdvVendaNfce {
                if ($nfce->simulada || $nfce->status !== PdvVendaNfce::STATUS_CONTINGENCIA) {
                    return null;
                }

                $this->assertVendaSemNfe($vendaId);

                if ($bloqueioArquivo = NfceScvInconsistenteDesvinculoService::bloqueiaRetransmissao($nfce)) {
                    throw new FiscalEngineException($bloqueioArquivo);
                }

                $parametros = VendasParametro::forEmpresa((int) $empresa->id);

                if (! $this->payloadBuilder->podeOperarReal($parametros, $empresa)) {
                    throw new FiscalEngineException('Transmissão real de NFC-e não está configurada para esta empresa/UF.');
                }

                return $this->transmitirContingencia($nfce, $empresa, $parametros, avaliarConflito539: false);
            }, espera: 0);
        } catch (FiscalEngineException $exception) {
            if (blank($exception->sefazCodigo) && $exception->getMessage() === VendaFiscalLock::MENSAGEM_OCUPADA) {
                return null;
            }

            throw $exception;
        }
    }

    private function assertVendaSemNfe(int $vendaId): void
    {
        if ($vendaId <= 0) {
            return;
        }

        $temNfe = Nfe::query()
            ->where('venda_id', $vendaId)
            ->whereIn('status', [Nfe::STATUS_TRANSMITIDA, Nfe::STATUS_CONTINGENCIA])
            ->exists();

        if ($temNfe) {
            throw new FiscalEngineException('A venda vinculada já possui NF-e transmitida. Não é possível transmitir a NFC-e.');
        }
    }

    /**
     * Confirmação explícita do operador para a original de uma substituição antiga: reconsulta a SEFAZ
     * e só então cancela (110112) ou inutiliza, sob a mesma trava fiscal do F5.
     *
     * @return array{situacao: string, numero: int, retorno: string}|null
     */
    public function confirmarRegularizacaoOriginal(PdvVendaNfce $nfce, Empresa $empresa): ?array
    {
        return $this->comTravaFiscal($nfce, function () use ($nfce, $empresa): ?array {
            $parametros = VendasParametro::forEmpresa((int) $empresa->id);

            if (! $this->payloadBuilder->podeOperarReal($parametros, $empresa)) {
                throw new FiscalEngineException('Transmissão real de NFC-e não está configurada para esta empresa/UF.');
            }

            if (! in_array($nfce->status, [PdvVendaNfce::STATUS_AUTORIZADA, PdvVendaNfce::STATUS_CANCELADA], true)
                || ! NfceSubstituicaoPendente::existe((int) $nfce->id)) {
                return null;
            }

            return ($this->substituicaoService ?? new NfceSubstituicaoService())->regularizar($nfce, confirmado: true);
        });
    }

    /**
     * Trava da NFC-e (cache + MySQL) e da venda: F5 e confirmações nunca agem na mesma nota ao mesmo tempo.
     *
     * @template T
     *
     * @param  callable(int): T  $acao  recebe o id da venda de retaguarda (0 = sem venda vinculada)
     * @param  int  $espera  segundos de espera por cada trava (0 = não espera)
     * @return T
     */
    private function comTravaFiscal(PdvVendaNfce $nfce, callable $acao, int $espera = VendaFiscalLock::ESPERA_SEGUNDOS): mixed
    {
        $lockNfce = Cache::lock('erp:fiscal:nfce:'.$nfce->id, VendaFiscalLock::TTL_SEGUNDOS);

        try {
            $lockNfce->block($espera);
        } catch (LockTimeoutException) {
            throw new FiscalEngineException(VendaFiscalLock::MENSAGEM_OCUPADA);
        }

        $travaBanco = null;

        try {
            $travaBanco = $this->travarNoBanco((int) $nfce->id, $espera);
            // Outro processo (F5 em outra estação) pode ter mudado a nota durante a espera.
            $nfce->refresh();

            $vendaId = (int) (PdvVenda::query()->whereKey($nfce->pdv_venda_id)->value('venda_id') ?? 0);

            if ($vendaId <= 0) {
                return $acao(0);
            }

            return VendaFiscalLock::executar($vendaId, function () use ($nfce, $acao, $vendaId): mixed {
                $nfce->refresh();

                return $acao($vendaId);
            }, $espera);
        } finally {
            $this->liberarNoBanco($travaBanco);
            $lockNfce->release();
        }
    }

    /**
     * Trava no MySQL/MariaDB: vale entre servidor e estações (o cache de arquivo é local de cada
     * máquina), então F5 e agendador nunca transmitem a mesma NFC-e ao mesmo tempo.
     */
    private function travarNoBanco(int $nfceId, int $espera = VendaFiscalLock::ESPERA_SEGUNDOS): ?string
    {
        $conexao = DB::connection();

        if (! in_array($conexao->getDriverName(), ['mysql', 'mariadb'], true)) {
            return null;
        }

        $nome = 'unitec_nfce_'.substr(md5((string) $conexao->getDatabaseName()), 0, 8).'_'.$nfceId;
        $obtida = (int) ($conexao->selectOne('SELECT GET_LOCK(?, ?) AS l', [$nome, max(0, $espera)])->l ?? 0);

        if ($obtida !== 1) {
            throw new FiscalEngineException(VendaFiscalLock::MENSAGEM_OCUPADA);
        }

        return $nome;
    }

    private function liberarNoBanco(?string $nome): void
    {
        if ($nome === null) {
            return;
        }

        try {
            DB::connection()->selectOne('SELECT RELEASE_LOCK(?) AS l', [$nome]);
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * @param  (callable(int, string): void)|null  $onProgress
     */
    private function transmitirSemTrava(
        PdvVendaNfce $nfce,
        Empresa $empresa,
        ?callable $onProgress = null,
        bool $confirmacaoManualConflito539 = false,
    ): PdvVendaNfce {
        if ($nfce->simulada) {
            throw new FiscalEngineException('NFC-e simulada não pode ser transmitida à SEFAZ.');
        }

        if ($bloqueioArquivo = NfceScvInconsistenteDesvinculoService::bloqueiaRetransmissao($nfce)) {
            throw new FiscalEngineException($bloqueioArquivo);
        }

        $parametros = VendasParametro::forEmpresa((int) $empresa->id);

        if (! $this->payloadBuilder->podeOperarReal($parametros, $empresa)) {
            throw new FiscalEngineException('Transmissão real de NFC-e não está configurada para esta empresa/UF.');
        }

        // Substituta já transmitida com a original ainda pendente: F5 só conclui a regularização.
        if (in_array($nfce->status, [PdvVendaNfce::STATUS_AUTORIZADA, PdvVendaNfce::STATUS_CANCELADA], true)
            && NfceSubstituicaoPendente::existe((int) $nfce->id)) {
            return $this->regularizarOriginal($nfce);
        }

        return match ($nfce->status) {
            PdvVendaNfce::STATUS_CONTINGENCIA => $this->regularizarOriginal(
                $this->transmitirContingencia($nfce, $empresa, $parametros, $onProgress),
            ),
            PdvVendaNfce::STATUS_PENDENTE,
            PdvVendaNfce::STATUS_REJEITADA,
            PdvVendaNfce::STATUS_DUPLICIDADE => $this->emitirPendente(
                $nfce,
                $empresa,
                $parametros,
                $onProgress,
                $confirmacaoManualConflito539,
            ),
            PdvVendaNfce::STATUS_DENEGADA => throw new FiscalEngineException(
                'NFC-e nº '.$nfce->numero.' com uso denegado pela SEFAZ: o número fica consumido e não pode ser retransmitido nem inutilizado. Regularize o cadastro e emita outro documento.'
            ),
            default => throw new FiscalEngineException('Somente NFC-e em contingência, gravada, rejeitada ou em duplicidade pode ser transmitida.'),
        };
    }

    /**
     * Contingência que substituiu uma original enviada sem resposta (registro antigo): depois da
     * substituta autorizada, só consulta a chave original. Cancelamento ou inutilização dependem de
     * confirmarRegularizacaoOriginal; até lá a substituta permanece na aba Contingência.
     */
    private function regularizarOriginal(PdvVendaNfce $nfce): PdvVendaNfce
    {
        if (! in_array($nfce->status, [PdvVendaNfce::STATUS_AUTORIZADA, PdvVendaNfce::STATUS_CANCELADA], true)
            || ! NfceSubstituicaoPendente::existe((int) $nfce->id)) {
            return $nfce;
        }

        ($this->substituicaoService ?? new NfceSubstituicaoService())->regularizar($nfce);

        return $nfce;
    }

    /**
     * @param  (callable(int, string): void)|null  $onProgress
     */
    private function transmitirContingencia(
        PdvVendaNfce $nfce,
        Empresa $empresa,
        VendasParametro $parametros,
        ?callable $onProgress = null,
        bool $avaliarConflito539 = true,
    ): PdvVendaNfce {
        $nfce->loadMissing('pdvVenda');
        $venda = $nfce->pdvVenda;

        if (! $venda instanceof PdvVenda) {
            throw new FiscalEngineException('NFC-e em contingência sem venda vinculada para transmissão.');
        }

        FiscalTransmitProgress::report($onProgress, FiscalTransmitProgress::STEP_VALIDAR, 'nfce');
        FiscalTransmitProgress::report($onProgress, FiscalTransmitProgress::STEP_XML, 'nfce');
        FiscalTransmitProgress::report($onProgress, FiscalTransmitProgress::STEP_ASSINAR, 'nfce');
        FiscalTransmitProgress::report($onProgress, FiscalTransmitProgress::STEP_SEFAZ, 'nfce');

        try {
            $response = $this->emissionService->autorizarContingencia($nfce, $venda, $empresa, $parametros);
        } catch (FiscalEngineException $exception) {
            // 204: a contingência já foi recebida (reenvio após timeout) — recupera o protocolo.
            if ($exception->sefazCodigo === '204') {
                $consulta = $this->emissionService->consultarSemFalhar($nfce->chave, $empresa, $parametros);

                if ($consulta !== null && $consulta->autorizada) {
                    $nfce = $this->consultaService->aplicarResultado($nfce, $empresa, $consulta);

                    if ($nfce->status === PdvVendaNfce::STATUS_AUTORIZADA) {
                        return $nfce;
                    }
                }
            }

            // 539: o número pode ter sido autorizado pela tentativa normal anterior (antes da contingência).
            if ($avaliarConflito539 && $exception->sefazCodigo === '539') {
                $conflitante = NfceXmlProtocolo::chaveConflitante(
                    $exception->getMessage().' '.$exception->sefazMotivo,
                    (string) $nfce->chave,
                );
                $avaliacao = $this->emissionService->avaliarConflito539($nfce, $conflitante, $empresa, $parametros);

                if ($avaliacao['nfce'] !== null) {
                    return $avaliacao['nfce'];
                }

                $nfce->update([
                    'motivo_rejeicao' => mb_substr(
                        $this->emissionService->motivo539('cStat 539: '.trim((string) $exception->sefazMotivo), $conflitante, $avaliacao),
                        0,
                        2000,
                        'UTF-8',
                    ),
                ]);
            }

            throw $exception;
        }

        FiscalTransmitProgress::report($onProgress, FiscalTransmitProgress::STEP_AUTORIZACAO, 'nfce');

        if ($response->chave !== (string) $nfce->chave) {
            throw new FiscalEngineException(
                'Autorização devolveu chave '.$response->chave.' diferente da contingência '.$nfce->chave.'. Registro não alterado; use F4.'
            );
        }

        $nfce->update([
            'status' => PdvVendaNfce::STATUS_AUTORIZADA,
            'protocolo' => $response->protocolo,
            'xml' => $response->xml,
            'qr_code_conteudo' => $response->qrCodeUrl,
            'tipo_emissao' => '9',
            'motivo_rejeicao' => null,
            'motivo_contingencia' => NfceContingenciaJustificativa::normalize((string) $nfce->motivo_contingencia),
            'autorizada_em' => $nfce->autorizada_em ?? now(),
        ]);

        $nfce = $nfce->fresh() ?? $nfce;

        (new ContadorCloudPortalHookService())->onNfceAutorizada($nfce, $empresa);

        return $nfce;
    }

    /**
     * Antes de reenviar, confirma na SEFAZ a situação da chave já gravada. Autorizada/cancelada/
     * denegada nunca é regenerada. cStat 217 libera remontagem do XML (537) com o mesmo número/cNF.
     * Pendente sem retorno conclusivo reenvia o XML assinado. Após 539, novo número só com conflito
     * confirmado e confirmação explícita do operador (a tentativa anterior é arquivada antes).
     *
     * @param  (callable(int, string): void)|null  $onProgress
     */
    private function emitirPendente(
        PdvVendaNfce $nfce,
        Empresa $empresa,
        VendasParametro $parametros,
        ?callable $onProgress = null,
        bool $confirmacaoManualConflito539 = false,
    ): PdvVendaNfce {
        $nfce->loadMissing('pdvVenda');

        if (! $nfce->pdvVenda instanceof PdvVenda) {
            throw new FiscalEngineException('NFC-e sem venda vinculada para transmissão.');
        }

        FiscalTransmitProgress::report($onProgress, FiscalTransmitProgress::STEP_VALIDAR, 'nfce');

        $novoNumero = $this->decidirNumeracao($nfce, $empresa, $parametros, $confirmacaoManualConflito539);

        if ($novoNumero instanceof PdvVendaNfce) {
            return $novoNumero;
        }

        $consulta = null;

        if (! $novoNumero && filled($nfce->chave)) {
            $consulta = $this->confirmarSituacao($nfce, $empresa, $parametros);

            if ($consulta->autorizada || $consulta->cancelada || $consulta->denegada) {
                $nfce = $this->consultaService->aplicarResultado($nfce, $empresa, $consulta);

                if ($nfce->status === PdvVendaNfce::STATUS_AUTORIZADA) {
                    return $nfce;
                }

                throw new FiscalEngineException('NFC-e consta na SEFAZ como '.$nfce->status.'; não foi reenviada.');
            }
        }

        $xml537 = NfceXmlTotaisConsistencia::descontoInconsistente($nfce->xml);
        if ($xml537) {
            NfceXmlTotaisConsistencia::assertConsultaPermiteRegenerar537($consulta);
        }

        $remontar537 = NfceXmlTotaisConsistencia::deveRemontarPorDesconto537($nfce, $consulta);

        // SuperTEF com XML antigo (tpIntegra=1 / sem CNPJ): remonta para tpIntegra=2 antes de reenviar.
        $forcarRemontagem = $this->payloadBuilder->vendaTemPagamentoCartaoSuperTef($nfce->pdvVenda)
            // ICMSSN500/ICMS60 com vICMSSTRet sem pST: nunca reenviar o XML rejeitado por schema.
            || Icmssn500XmlSanitizer::xmlTemStRetidaSemPst($nfce->xml)
            || ($nfce->status === PdvVendaNfce::STATUS_REJEITADA && ! $xml537)
            || $remontar537;

        if (! $novoNumero
            && ! $forcarRemontagem
            && $nfce->status === PdvVendaNfce::STATUS_PENDENTE
            && filled($nfce->chave)
            && NfceXmlProtocolo::tpEmis(NfceXmlProtocolo::nfe($nfce->xml)) === 1) {
            return $this->emissionService->enviarRegistro($nfce, $empresa, $parametros, $onProgress);
        }

        return $this->emissionService->reemitirRegistro(
            $nfce,
            $empresa,
            $parametros,
            $novoNumero,
            $onProgress,
            preservarDataEmissao: $remontar537,
        );
    }

    /**
     * Só libera reenvio com resposta conclusiva: autorizada/cancelada/denegada,
     * "não consta"/rejeições conhecidas (217, 464, 703, 704), ou qualquer retorno
     * não definitivo quando a NFC-e local já está rejeitada/em duplicidade.
     */
    private function confirmarSituacao(PdvVendaNfce $nfce, Empresa $empresa, VendasParametro $parametros): ConsultarNfceResponse
    {
        try {
            $consulta = $this->consultaService->consultarChave((string) $nfce->chave, $empresa, $parametros);
        } catch (FiscalEngineException $exception) {
            throw new FiscalEngineException(
                'Não foi possível confirmar na SEFAZ a situação da chave '.$nfce->chave
                .' ('.trim($exception->getMessage()).'). Nada foi reenviado; tente novamente.'
            );
        }

        $jaRejeitadaLocal = in_array($nfce->status, [
            PdvVendaNfce::STATUS_REJEITADA,
            PdvVendaNfce::STATUS_DUPLICIDADE,
        ], true);

        if ($consulta->autorizada || $consulta->cancelada || $consulta->denegada
            || in_array($consulta->statusCodigo, PdvNfceConsultaService::CSTAT_LIBERA_REENVIO, true)
            || ($jaRejeitadaLocal && ! $consulta->autorizada && ! $consulta->cancelada && ! $consulta->denegada)) {
            return $consulta;
        }

        throw new FiscalEngineException(
            'Consulta SEFAZ inconclusiva para a chave '.$nfce->chave
            .' ('.trim($consulta->statusMotivo.' cStat '.$consulta->statusCodigo).'). Nada foi reenviado.'
        );
    }

    /**
     * true = novo número (conflito confirmado e aceito pelo operador); false = mesmo número; PdvVendaNfce =
     * a chave citada na 539 era a tentativa original desta venda e foi restaurada. O conflito é verificado
     * de novo agora; renumerar sempre exige a confirmação do F5 (NfceConflito539ConfirmacaoPendenteException),
     * e sem ela nada é reenviado e a tentativa permanece preservada.
     */
    private function decidirNumeracao(
        PdvVendaNfce $nfce,
        Empresa $empresa,
        VendasParametro $parametros,
        bool $confirmacaoManualConflito539 = false,
    ): bool|PdvVendaNfce {
        if (blank($nfce->numero)) {
            return true;
        }

        $motivo = (string) $nfce->motivo_rejeicao;

        if ($this->numeroUsadoNoErp($nfce)) {
            if ($this->conflitoConfirmadoManualmente($motivo)) {
                $this->assertVendaSemAutorizacaoFiscalParaRenumerar($nfce);

                return true;
            }

            return $this->renumerarSoComConfirmacao(
                $nfce,
                $empresa,
                $parametros,
                $confirmacaoManualConflito539,
                null,
                'o número '.$nfce->numero.' (série '.PdvNfceEmissionService::serieInt($nfce).') já pertence a outra NFC-e do ERP',
            );
        }

        $status = (string) $nfce->status;
        $emDuplicidade = $status === PdvVendaNfce::STATUS_DUPLICIDADE;
        // Após F4 o motivo pode virar 613 (chave citada) sem o texto "cStat 539" — ainda é conflito de número.
        $pareceConflitoNumeracao = str_contains($motivo, 'cStat 539')
            || str_contains($motivo, '539')
            || (str_contains($motivo, '613') && NfceXmlProtocolo::chaveConflitante($motivo, (string) $nfce->chave) !== null);

        if (! $emDuplicidade && ! ($status === PdvVendaNfce::STATUS_REJEITADA && $pareceConflitoNumeracao)) {
            return false;
        }

        if ($this->conflitoConfirmadoManualmente($motivo)) {
            $this->assertVendaSemAutorizacaoFiscalParaRenumerar($nfce);

            return true;
        }

        $conflitante = NfceXmlProtocolo::chaveConflitante($motivo, (string) $nfce->chave);
        $avaliacao = $this->emissionService->avaliarConflito539($nfce, $conflitante, $empresa, $parametros);

        if ($avaliacao['nfce'] !== null) {
            return $avaliacao['nfce'];
        }

        $nfce->update([
            'motivo_rejeicao' => mb_substr($this->emissionService->motivo539($motivo, $conflitante, $avaliacao), 0, 2000, 'UTF-8'),
        ]);

        if ($avaliacao['confirmado'] === false) {
            return false;
        }

        if ($avaliacao['confirmado'] === true || ! empty($avaliacao['exige_confirmacao_manual'])) {
            return $this->renumerarSoComConfirmacao(
                $nfce,
                $empresa,
                $parametros,
                $confirmacaoManualConflito539,
                $conflitante,
                $avaliacao['detalhe'],
            );
        }

        throw new FiscalEngineException(
            'Rejeição 539 com conflito de numeração não confirmado: '.$avaliacao['detalhe']
            .'. A tentativa foi preservada e nada foi reenviado; transmita novamente (F5) quando a SEFAZ responder.'
        );
    }

    /**
     * Conflito de numeração: a NFC-e nunca troca de número sozinha. Sem a confirmação do operador
     * (modal do F5), nada é enviado e o conflito é devolvido para a tela.
     */
    private function renumerarSoComConfirmacao(
        PdvVendaNfce $nfce,
        Empresa $empresa,
        VendasParametro $parametros,
        bool $confirmado,
        ?string $conflitante,
        string $detalhe,
    ): bool {
        if (! $confirmado) {
            throw new NfceConflito539ConfirmacaoPendenteException((int) $nfce->id, $conflitante, $detalhe, sefazCodigo: '539');
        }

        $this->assertVendaSemAutorizacaoFiscalParaRenumerar($nfce);
        $this->emissionService->registrarConfirmacaoManualConflito539($nfce, $empresa, $parametros, $conflitante, $detalhe);

        return true;
    }

    private function conflitoConfirmadoManualmente(string $motivo): bool
    {
        return str_contains(
            mb_strtolower($motivo, 'UTF-8'),
            PdvNfceEmissionService::MARCADOR_CONFLITO_CONFIRMADO_MANUAL,
        );
    }

    /**
     * Antes de renumerar por 539: a venda atual não pode ter NFC-e/NF-e já autorizada
     * (nem contingência). Preserva documentos fiscais definitivos e a venda original.
     */
    private function assertVendaSemAutorizacaoFiscalParaRenumerar(PdvVendaNfce $nfce): void
    {
        if (in_array((string) $nfce->status, [
            PdvVendaNfce::STATUS_AUTORIZADA,
            PdvVendaNfce::STATUS_CANCELADA,
            PdvVendaNfce::STATUS_CONTINGENCIA,
            PdvVendaNfce::STATUS_DENEGADA,
        ], true)) {
            throw new FiscalEngineException(
                'NFC-e nº '.$nfce->numero.' está em status "'.$nfce->status.'": renumeração bloqueada para preservar o documento fiscal.'
            );
        }

        $pdvVendaId = (int) $nfce->pdv_venda_id;
        if ($pdvVendaId <= 0) {
            throw new FiscalEngineException('NFC-e sem venda vinculada: renumeração bloqueada.');
        }

        $outraNfceAutorizada = PdvVendaNfce::query()
            ->where('pdv_venda_id', $pdvVendaId)
            ->whereKeyNot($nfce->id)
            ->where('simulada', false)
            ->whereIn('status', [
                PdvVendaNfce::STATUS_AUTORIZADA,
                PdvVendaNfce::STATUS_CONTINGENCIA,
            ])
            ->exists();

        if ($outraNfceAutorizada) {
            throw new FiscalEngineException(
                'A venda já possui outra NFC-e autorizada/em contingência. Renumeração bloqueada para preservar o documento fiscal.'
            );
        }

        $vendaId = (int) (PdvVenda::query()->whereKey($pdvVendaId)->value('venda_id') ?? 0);
        if ($vendaId <= 0) {
            return;
        }

        $temNfe = Nfe::query()
            ->where('venda_id', $vendaId)
            ->whereIn('status', [Nfe::STATUS_TRANSMITIDA, Nfe::STATUS_CONTINGENCIA])
            ->exists();

        if ($temNfe) {
            throw new FiscalEngineException(
                'A venda já possui NF-e transmitida/em contingência. Renumeração da NFC-e bloqueada.'
            );
        }
    }

    /** Mesmo número/série/ambiente em outra NFC-e do ERP que ocupa a numeração na SEFAZ. */
    private function numeroUsadoNoErp(PdvVendaNfce $nfce): bool
    {
        return PdvVendaNfce::query()
            ->whereKeyNot($nfce->id)
            ->where('empresa_id', $nfce->empresa_id)
            ->where('modelo', $nfce->modelo ?: '65')
            ->where('serie', $nfce->serie)
            ->where('numero', $nfce->numero)
            ->where('ambiente', $nfce->ambiente)
            ->where('simulada', false)
            ->whereNotIn('status', [
                PdvVendaNfce::STATUS_REJEITADA,
                PdvVendaNfce::STATUS_SIMULADA,
                PdvVendaNfce::STATUS_DUPLICIDADE,
                'inutilizada',
            ])
            ->exists();
    }
}
