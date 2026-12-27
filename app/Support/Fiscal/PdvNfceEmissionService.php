<?php

namespace App\Support\Fiscal;

use App\Models\Empresa;
use App\Models\PdvVenda;
use App\Models\PdvVendaNfce;
use App\Models\Terminal;
use App\Models\VendasParametro;
use App\Support\ContadorCloud\ContadorCloudPortalHookService;
use App\Support\Erp\ErpTimezone;
use App\Support\Erp\Nfce\NfceTentativaHistorico;
use App\Support\Erp\Pdv\PdvFinalizarOperacao;
use App\Support\Erp\Pdv\TerminalResolver;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Log;
use Throwable;
use Unitec\FiscalEngine\Certificate\Certificate;
use Unitec\FiscalEngine\Dto\ConsultarNfceResponse;
use Unitec\FiscalEngine\Dto\EmitirNfceRequest;
use Unitec\FiscalEngine\Dto\EmitirNfceResponse;
use Unitec\FiscalEngine\Exception\FiscalEngineException;
use Unitec\FiscalEngine\FiscalEngine;
use Unitec\FiscalEngine\Util\CaBundleResolver;

/**
 * Emissão NFC-e com integridade fiscal: número, chave e XML assinado são gravados (status pendente)
 * ANTES do envio. Sem retorno conclusivo da SEFAZ, a chave é consultada antes de qualquer decisão;
 * situação desconhecida mantém a nota em Gravados e bloqueia nova emissão.
 */
final class PdvNfceEmissionService
{
    /**
     * Espera máxima da autorização no fechamento do PDV. Esgotada antes de a nota sair inteira, vira
     * contingência com o mesmo número; depois do envio, a chave original é consultada e, sem
     * autorização confirmada, a nota fica pendente com a mesma chave (nunca outro número, substituição,
     * cancelamento ou inutilização automáticos). Configurável em `vendas_parametros.aguardar`.
     */
    public const LIMITE_ESPERA_PDV_SEGUNDOS = 7;

    public const LIMITE_ESPERA_PDV_MAXIMO_SEGUNDOS = 30;

    /** Consulta da chave original logo após o timeout do PDV: curta para não prender o caixa. */
    public const LIMITE_CONSULTA_PDV_SEGUNDOS = 5;

    /** Valor vazio ou fora da faixa usa o padrão, para nunca travar o caixa nem forçar contingência. */
    public static function limiteEsperaPdv(VendasParametro $parametros): int
    {
        $segundos = (int) ($parametros->aguardar ?? 0);

        return $segundos >= self::LIMITE_ESPERA_PDV_SEGUNDOS && $segundos <= self::LIMITE_ESPERA_PDV_MAXIMO_SEGUNDOS
            ? $segundos
            : self::LIMITE_ESPERA_PDV_SEGUNDOS;
    }

    public function __construct(
        private readonly PdvNfceFiscalPayloadBuilder $payloadBuilder = new PdvNfceFiscalPayloadBuilder(),
        private readonly FiscalEngine $engine = new FiscalEngine(),
        private readonly PdvNfceConsultaService $consultaService = new PdvNfceConsultaService(),
        private readonly NfcePrepararAssinadaService $prepararAssinada = new NfcePrepararAssinadaService(),
    ) {}

    /**
     * @param  (callable(int, string): void)|null  $onProgress
     * @param  CarbonInterface|null  $dataEmissao  dhEmi; padrão = fechamento da venda
     * @param  bool  $permitirContingencia  false: SEFAZ indisponível vira erro (sem NFC-e offline)
     * @param  int|null  $limiteEsperaSegundos  só o fechamento do PDV informa (ver LIMITE_ESPERA_PDV_SEGUNDOS)
     */
    public function emitir(
        PdvVenda $venda,
        Empresa $empresa,
        VendasParametro $parametros,
        string $operacao,
        ?callable $onProgress = null,
        ?CarbonInterface $dataEmissao = null,
        bool $permitirContingencia = true,
        ?int $limiteEsperaSegundos = null,
    ): PdvVendaNfce {
        CaBundleResolver::setProjectRoot(base_path());

        FiscalTransmitProgress::report($onProgress, FiscalTransmitProgress::STEP_VALIDAR, 'nfce');

        $registro = $this->registroReaproveitavel($venda);
        $terminal = TerminalResolver::make()->current();
        $this->garantirTerminalEmiteNfce($terminal);
        $serieNfce = NfceTerminalSequencia::serieEfetivaInt($terminal, $parametros);
        $numeroNfce = null;

        try {
            $numeroNfce = NfceTerminalSequencia::consume($terminal, $parametros);

            FiscalTransmitProgress::report($onProgress, FiscalTransmitProgress::STEP_XML, 'nfce');

            $request = $this->payloadBuilder->build(
                $venda,
                $empresa,
                $parametros,
                $operacao,
                $numeroNfce,
                serieNfce: $serieNfce,
                dataEmissao: $dataEmissao,
            );

            FiscalTransmitProgress::report($onProgress, FiscalTransmitProgress::STEP_ASSINAR, 'nfce');

            $prepared = $this->prepararAssinada->preparar($request);
            $nfce = $this->gravarAntesDoEnvio($registro, $venda, $empresa, $operacao, $request, $prepared, $parametros, $dataEmissao);

            return $this->enviarRegistro($nfce, $empresa, $parametros, $onProgress, $permitirContingencia, $request->certificate, $limiteEsperaSegundos);
        } catch (Throwable $exception) {
            $this->gravarPendenciaPreTransmissao(
                $venda,
                $empresa,
                $parametros,
                $operacao,
                $serieNfce,
                $numeroNfce,
                $exception,
                $registro,
            );

            throw $exception;
        }
    }

    /**
     * Envia o XML assinado já gravado no registro (mesma chave). Usado na emissão e na retransmissão
     * de nota pendente, para que um reenvio nunca gere chave diferente da já recebida pela SEFAZ.
     *
     * @param  (callable(int, string): void)|null  $onProgress
     */
    public function enviarRegistro(
        PdvVendaNfce $nfce,
        Empresa $empresa,
        VendasParametro $parametros,
        ?callable $onProgress = null,
        bool $permitirContingencia = false,
        ?Certificate $certificate = null,
        ?int $limiteEsperaSegundos = null,
    ): PdvVendaNfce {
        CaBundleResolver::setProjectRoot(base_path());

        $nfeXml = NfceXmlProtocolo::nfe($nfce->xml);

        if ($nfeXml === null || blank($nfce->chave)) {
            throw new FiscalEngineException('NFC-e sem XML assinado gravado para envio.');
        }

        $certificate ??= NfceFiscalCertificateResolver::resolve($empresa, $parametros);

        FiscalTransmitProgress::report($onProgress, FiscalTransmitProgress::STEP_SEFAZ, 'nfce');

        try {
            $response = $this->engine->autorizarNfceAssinada(
                nfeXml: $nfeXml,
                certificate: $certificate,
                tpAmb: NfceFiscalCertificateResolver::tpAmb($parametros),
                chave: (string) $nfce->chave,
                qrCodeUrl: (string) $nfce->qr_code_conteudo,
                numero: (int) $nfce->numero,
                serie: self::serieInt($nfce),
                cNf: (int) ltrim((string) $nfce->cnf, '0'),
                limiteEsperaSegundos: $limiteEsperaSegundos,
            );
        } catch (FiscalEngineException $exception) {
            return $this->tratarFalhaEnvio($nfce, $empresa, $parametros, $certificate, $exception, $permitirContingencia, $limiteEsperaSegundos);
        }

        FiscalTransmitProgress::report($onProgress, FiscalTransmitProgress::STEP_AUTORIZACAO, 'nfce');

        return $this->marcarAutorizada($nfce, $empresa, $response);
    }

    /**
     * Remonta e reenvia nota pendente/rejeitada: mesmo número e cNF (mesma chave no mês da emissão),
     * ou novo número quando o anterior já está em uso na SEFAZ (539).
     *
     * @param  (callable(int, string): void)|null  $onProgress
     */
    public function reemitirRegistro(
        PdvVendaNfce $nfce,
        Empresa $empresa,
        VendasParametro $parametros,
        bool $novoNumero,
        ?callable $onProgress = null,
        bool $preservarDataEmissao = false,
    ): PdvVendaNfce {
        CaBundleResolver::setProjectRoot(base_path());

        $nfce->loadMissing('pdvVenda');
        $venda = $nfce->pdvVenda;

        if (! $venda instanceof PdvVenda) {
            throw new FiscalEngineException('NFC-e sem venda vinculada para transmissão.');
        }

        $novoNumero = $novoNumero || blank($nfce->numero);
        $operacao = (string) ($nfce->operacao ?: PdvFinalizarOperacao::NFCE_TRANSMITIR);

        FiscalTransmitProgress::report($onProgress, FiscalTransmitProgress::STEP_XML, 'nfce');

        if ($novoNumero) {
            $terminal = TerminalResolver::make()->current();
            $this->garantirTerminalEmiteNfce($terminal);
            $serie = NfceTerminalSequencia::serieEfetivaInt($terminal, $parametros);
            $numero = NfceTerminalSequencia::consume($terminal, $parametros);
            $cNf = null;
        } else {
            $serie = self::serieInt($nfce);
            $numero = (int) $nfce->numero;
            $cNf = ((int) ltrim((string) $nfce->cnf, '0')) ?: null;
        }

        // 537: preserva dhEmi da venda/XML original. Demais remontagens: agora (evita 704).
        $dataEmissao = $preservarDataEmissao
            ? $this->dataEmissaoOriginalDaVenda($nfce, $venda)
            : ErpTimezone::nowLocal();

        try {
            $request = $this->payloadBuilder->build(
                $venda,
                $empresa,
                $parametros,
                $operacao,
                $numero,
                $cNf,
                serieNfce: $serie,
                dataEmissao: $dataEmissao,
                preservarDataEmissao: $preservarDataEmissao,
            );

            FiscalTransmitProgress::report($onProgress, FiscalTransmitProgress::STEP_ASSINAR, 'nfce');

            // Sanitiza ICMSSN500 antes de assinar — não reaproveita XML rejeitado por schema.
            $prepared = $this->prepararAssinada->preparar($request);
            $nfce = $this->gravarAntesDoEnvio($nfce, $venda, $empresa, $operacao, $request, $prepared, $parametros, $dataEmissao);
        } catch (Throwable $exception) {
            $atual = $nfce->fresh() ?? $nfce;
            if (blank($atual->chave) && blank($atual->xml)) {
                $this->marcar($atual, PdvVendaNfce::STATUS_PENDENTE, $this->mensagemFalhaPreTransmissao($exception));
            }

            throw $exception;
        }

        return $this->enviarRegistro($nfce, $empresa, $parametros, $onProgress, false, $request->certificate);
    }

    private function dataEmissaoOriginalDaVenda(PdvVendaNfce $nfce, PdvVenda $venda): CarbonInterface
    {
        $dhEmi = NfceXmlProtocolo::dhEmi($nfce->xml);

        if ($dhEmi !== '') {
            return ErpTimezone::toLocal($dhEmi);
        }

        return ErpTimezone::toLocal($venda->fechado_em ?? now());
    }

    public function emitirContingencia(
        PdvVenda $venda,
        Empresa $empresa,
        VendasParametro $parametros,
        string $operacao,
        ?int $numeroNfce = null,
        ?string $motivoContingencia = null,
        ?PdvVendaNfce $registro = null,
        ?int $serieNfce = null,
    ): PdvVendaNfce {
        CaBundleResolver::setProjectRoot(base_path());

        $registro ??= $this->registroReaproveitavel($venda);
        $terminalAtual = TerminalResolver::make()->current();
        $this->garantirTerminalEmiteNfce($terminalAtual);
        $serieNfce ??= NfceTerminalSequencia::serieEfetivaInt($terminalAtual, $parametros);

        try {
            $numeroNfce ??= NfceTerminalSequencia::consume($terminalAtual, $parametros);
            $justificativa = NfceContingenciaJustificativa::normalize($motivoContingencia);
            $request = $this->payloadBuilder->build(
                $venda,
                $empresa,
                $parametros,
                PdvFinalizarOperacao::NFCE_CONTINGENCIA,
                $numeroNfce,
                justificativaContingencia: $justificativa,
                serieNfce: $serieNfce,
            );
            $response = $this->engine->prepararNfceContingencia($request);
            $ambiente = NfceFiscalCertificateResolver::ambienteNfce($parametros);

            $attrs = [
                'empresa_id' => $empresa->id,
                'operacao' => $operacao,
                'modelo' => '65',
                'serie' => (string) $response->serie,
                'numero' => $response->numero,
                'cnf' => str_pad((string) $response->cNf, 8, '0', STR_PAD_LEFT),
                'chave' => $response->chave,
                'protocolo' => null,
                'status' => PdvVendaNfce::STATUS_CONTINGENCIA,
                'ambiente' => $ambiente,
                'tipo_emissao' => '9',
                'simulada' => false,
                'qr_code_conteudo' => $response->qrCodeUrl,
                'xml' => $response->xml,
                'motivo_rejeicao' => null,
                'motivo_contingencia' => $motivoContingencia ?? $justificativa,
                'autorizada_em' => $venda->fechado_em ?? now(),
            ];

            $nfce = $this->gravarRegistroFiscal($registro, $venda, $attrs, 'Convertida em contingência offline');

            (new ContadorCloudPortalHookService())->onNfceContingencia($nfce, $empresa);

            return $nfce;
        } catch (Throwable $exception) {
            $this->gravarPendenciaPreTransmissao(
                $venda,
                $empresa,
                $parametros,
                $operacao,
                $serieNfce,
                $numeroNfce,
                $exception,
                $registro,
            );

            throw $exception;
        }
    }

    /**
     * Venda já concluída e emissão falhou antes de gravar chave/XML: deixa a NFC-e em Gravados
     * com o número já consumido e o erro real, para consulta e F5 sem nova venda nem novo número.
     */
    public function gravarPendenciaPreTransmissao(
        PdvVenda $venda,
        Empresa $empresa,
        VendasParametro $parametros,
        string $operacao,
        ?int $serieNfce,
        ?int $numeroNfce,
        Throwable $exception,
        ?PdvVendaNfce $registro = null,
    ): void {
        try {
            $existente = PdvVendaNfce::query()->where('pdv_venda_id', $venda->id)->first();
            $simulada = $existente !== null
                && ($existente->simulada || (string) $existente->status === PdvVendaNfce::STATUS_SIMULADA);

            if ($existente !== null && ! $simulada && (filled($existente->chave) || filled($existente->xml))) {
                return;
            }

            if ($existente !== null && ! $simulada && (string) $existente->status !== PdvVendaNfce::STATUS_PENDENTE) {
                return;
            }

            $alvo = $existente ?? $registro;
            $serie = $serieNfce ?? NfceNumeracao::serieInt($parametros->serie);
            $ambiente = NfceFiscalCertificateResolver::ambienteNfce($parametros);
            $motivo = $this->mensagemFalhaPreTransmissao($exception);
            $contingencia = $operacao === PdvFinalizarOperacao::NFCE_CONTINGENCIA;

            $attrs = [
                'empresa_id' => $empresa->id,
                'operacao' => $operacao,
                'modelo' => '65',
                'serie' => (string) $serie,
                'numero' => $numeroNfce,
                'cnf' => $alvo?->cnf,
                'chave' => null,
                'protocolo' => null,
                'status' => PdvVendaNfce::STATUS_PENDENTE,
                'ambiente' => $ambiente,
                'tipo_emissao' => $contingencia ? '9' : '1',
                'simulada' => false,
                'qr_code_conteudo' => null,
                'xml' => null,
                'motivo_rejeicao' => $motivo,
                'motivo_contingencia' => $contingencia ? NfceContingenciaJustificativa::normalize(null) : null,
                'autorizada_em' => $venda->fechado_em ?? now(),
            ];

            if ($numeroNfce !== null && $numeroNfce > 0) {
                NfceNumeracao::assegurarLivre(
                    (int) $empresa->id,
                    $serie,
                    $ambiente,
                    $numeroNfce,
                    $alvo?->id !== null ? (int) $alvo->id : null,
                );
            }

            if ($alvo !== null) {
                $alvo->update($attrs);
                $nfce = $alvo->fresh() ?? $alvo;
            } else {
                $nfce = PdvVendaNfce::query()->create($attrs + ['pdv_venda_id' => $venda->id]);
            }

            if ($numeroNfce !== null && $numeroNfce > 0) {
                NfceNumeracao::vincular($nfce);
            }
        } catch (Throwable $persistError) {
            Log::warning('NFC-e: falha ao gravar pendência pré-transmissão', [
                'pdv_venda_id' => $venda->id,
                'numero' => $numeroNfce,
                'erro_emissao' => $exception->getMessage(),
                'erro_gravacao' => $persistError->getMessage(),
            ]);
        }
    }

    private function mensagemFalhaPreTransmissao(Throwable $exception): string
    {
        $mensagem = trim($exception->getMessage());

        return mb_substr($mensagem !== '' ? $mensagem : $exception::class, 0, 2000, 'UTF-8');
    }

    public function emitirComNumero(
        PdvVenda $venda,
        Empresa $empresa,
        VendasParametro $parametros,
        string $operacao,
        int $numeroNfce,
        ?int $cNfFixo = null,
        ?string $justificativaContingencia = null,
        ?int $serieNfce = null,
    ): EmitirNfceResponse {
        CaBundleResolver::setProjectRoot(base_path());

        $request = $this->payloadBuilder->build(
            $venda,
            $empresa,
            $parametros,
            $operacao,
            $numeroNfce,
            $cNfFixo,
            $justificativaContingencia,
            serieNfce: $serieNfce,
        );

        return $this->engine->emitirNfce($request);
    }

    /**
     * Transmite a contingência usando o XML assinado gravado (o mesmo do DANFE impresso, com digVal
     * no QR Code). Só remonta quando o registro não tem XML de contingência.
     */
    public function autorizarContingencia(
        PdvVendaNfce $nfce,
        PdvVenda $venda,
        Empresa $empresa,
        VendasParametro $parametros,
    ): EmitirNfceResponse {
        CaBundleResolver::setProjectRoot(base_path());

        $tpAmb = NfceFiscalCertificateResolver::tpAmb($parametros);
        $nfeGravada = NfceXmlProtocolo::nfe($nfce->xml);

        if ($nfeGravada !== null) {
            $inconsistencia = NfceContingenciaConsistencia::motivo($nfce);

            if ($inconsistencia !== null) {
                throw new FiscalEngineException(
                    'Contingência inconsistente: '.$inconsistencia.'. Transmissão bloqueada para não divergir do DANFE emitido; nada foi enviado.'
                );
            }

            return $this->engine->autorizarNfceAssinada(
                nfeXml: $nfeGravada,
                certificate: NfceFiscalCertificateResolver::resolve($empresa, $parametros),
                tpAmb: $tpAmb,
                chave: (string) $nfce->chave,
                qrCodeUrl: (string) $nfce->qr_code_conteudo,
                numero: (int) $nfce->numero,
                serie: self::serieInt($nfce),
                cNf: (int) ltrim((string) $nfce->cnf, '0'),
            );
        }

        $cNf = (int) ltrim((string) $nfce->cnf, '0');
        $justificativa = NfceContingenciaJustificativa::normalize((string) $nfce->motivo_contingencia);
        $dataContingencia = $nfce->autorizada_em ?? $venda->fechado_em ?? now();

        $request = $this->payloadBuilder->build(
            $venda,
            $empresa,
            $parametros,
            PdvFinalizarOperacao::NFCE_CONTINGENCIA,
            (int) $nfce->numero,
            $cNf,
            $justificativa,
            $dataContingencia,
            serieNfce: self::serieInt($nfce),
        );

        $prepared = $this->prepararAssinada->preparar($request);

        if (filled($nfce->chave) && $prepared['chave'] !== (string) $nfce->chave) {
            throw new FiscalEngineException(
                'Contingência sem XML gravado: a remontagem gerou chave '.$prepared['chave'].' diferente da chave emitida '
                .$nfce->chave.'. Transmissão bloqueada; nada foi enviado.'
            );
        }

        return $this->engine->autorizarNfceAssinada(
            nfeXml: $prepared['nfeXml'],
            certificate: $request->certificate,
            tpAmb: $tpAmb,
            chave: $prepared['chave'],
            qrCodeUrl: $prepared['qrUrl'],
            numero: $request->ide->numero,
            serie: $request->ide->serie,
            cNf: $request->ide->cNf,
        );
    }

    /**
     * Consulta a chave sem propagar falha de comunicação (null = situação desconhecida).
     */
    public function consultarSemFalhar(
        ?string $chave,
        Empresa $empresa,
        VendasParametro $parametros,
        ?Certificate $certificate = null,
        ?int $limiteSegundos = null,
    ): ?ConsultarNfceResponse {
        if (blank($chave)) {
            return null;
        }

        try {
            return $this->consultaService->consultarChave((string) $chave, $empresa, $parametros, $certificate, $limiteSegundos);
        } catch (Throwable) {
            return null;
        }
    }

    public function operacaoSuportaEmissaoReal(string $operacao): bool
    {
        return in_array($operacao, [
            PdvFinalizarOperacao::NFCE_TRANSMITIR,
            PdvFinalizarOperacao::FINALIZAR,
            PdvFinalizarOperacao::NFCE_CONTINGENCIA,
        ], true);
    }

    public static function serieInt(PdvVendaNfce $nfce): int
    {
        $serie = trim((string) ($nfce->serie ?? ''));

        return NfceNumeracao::serieInt($serie === '' ? '1' : $serie);
    }

    private function garantirTerminalEmiteNfce(?Terminal $terminal): void
    {
        if ($terminal === null || $terminal->emiteNfce()) {
            return;
        }

        throw new FiscalEngineException(
            'O terminal '.$terminal->nome.' não emite NFC-e. Use um caixa emissor (PDV ou Controle de Caixa).'
        );
    }

    /**
     * Registro existente que pode receber nova emissão (só simulada). Rejeitada/duplicidade/pendente
     * são resolvidas na tela NFC-e (F4/F5), que preserva a tentativa anterior.
     */
    private function registroReaproveitavel(PdvVenda $venda): ?PdvVendaNfce
    {
        $existente = PdvVendaNfce::query()->where('pdv_venda_id', $venda->id)->first();

        if ($existente === null) {
            return null;
        }

        if ($existente->simulada || (string) $existente->status === PdvVendaNfce::STATUS_SIMULADA) {
            return $existente;
        }

        throw new FiscalEngineException(
            'Esta venda já possui NFC-e ('.$existente->status.') nº '.($existente->numero ?: '—')
            .'. Consulte (F4) ou transmita (F5) na tela NFC-e; nova emissão bloqueada.'
        );
    }

    /**
     * @param  array{nfeXml: string, chave: string, qrUrl: string, enviNfe: string}  $prepared
     */
    private function gravarAntesDoEnvio(
        ?PdvVendaNfce $registro,
        PdvVenda $venda,
        Empresa $empresa,
        string $operacao,
        EmitirNfceRequest $request,
        array $prepared,
        VendasParametro $parametros,
        ?CarbonInterface $dataEmissao,
    ): PdvVendaNfce {
        $attrs = [
            'empresa_id' => $empresa->id,
            'operacao' => $operacao,
            'modelo' => '65',
            'serie' => (string) $request->ide->serie,
            'numero' => $request->ide->numero,
            'cnf' => str_pad((string) $request->ide->cNf, 8, '0', STR_PAD_LEFT),
            'chave' => $prepared['chave'],
            'protocolo' => null,
            'status' => PdvVendaNfce::STATUS_PENDENTE,
            'ambiente' => NfceFiscalCertificateResolver::ambienteNfce($parametros),
            'tipo_emissao' => '1',
            'simulada' => false,
            'qr_code_conteudo' => $prepared['qrUrl'],
            'xml' => $prepared['nfeXml'],
            'motivo_rejeicao' => 'Enviada à SEFAZ em '.now()->format('d/m/Y H:i:s').' — aguardando retorno.',
            'motivo_contingencia' => null,
            'autorizada_em' => $dataEmissao ?? $venda->fechado_em ?? now(),
        ];

        return $this->gravarRegistroFiscal($registro, $venda, $attrs, 'Substituída por nova tentativa de envio');
    }

    /**
     * Grava número/chave/XML com a numeração conferida no livro (número de outra NFC-e bloqueia)
     * e a tentativa anterior arquivada.
     *
     * @param  array<string, mixed>  $attrs
     */
    private function gravarRegistroFiscal(?PdvVendaNfce $registro, PdvVenda $venda, array $attrs, string $motivoArquivo): PdvVendaNfce
    {
        NfceNumeracao::assegurarLivre(
            (int) $attrs['empresa_id'],
            $attrs['serie'],
            (int) $attrs['ambiente'],
            (int) $attrs['numero'],
            $registro?->id !== null ? (int) $registro->id : null,
        );

        if ($registro !== null) {
            $this->arquivarSeSubstituida($registro, $attrs, $motivoArquivo);
            $registro->update($attrs);
            $nfce = $registro->fresh() ?? $registro;
        } else {
            $nfce = PdvVendaNfce::query()->create($attrs + ['pdv_venda_id' => $venda->id]);
        }

        $conflito = NfceNumeracao::vincular($nfce);

        if ($conflito !== null) {
            $this->marcar($nfce, PdvVendaNfce::STATUS_REJEITADA, 'Número '.$nfce->numero.' já registrado para outra NFC-e (id '.$conflito.'). Não enviada à SEFAZ.');

            throw new FiscalEngineException('NFC-e nº '.$nfce->numero.' já pertence a outro documento no livro de numeração. Não enviada à SEFAZ; no F5 confira o conflito e confirme para emitir com novo número.');
        }

        return $nfce;
    }

    /**
     * Arquiva a tentativa fiscal (chave/XML) antes de o registro receber outra chave ou outro XML.
     *
     * @param  array<string, mixed>  $attrs
     */
    private function arquivarSeSubstituida(PdvVendaNfce $registro, array $attrs, string $motivo): void
    {
        if ($registro->simulada || (string) $registro->getRawOriginal('status') === PdvVendaNfce::STATUS_SIMULADA) {
            return;
        }

        $chaveAtual = (string) $registro->getRawOriginal('chave');
        $xmlAtual = (string) $registro->getRawOriginal('xml');

        if ($chaveAtual === '' && $xmlAtual === '') {
            return;
        }

        if ($chaveAtual === (string) ($attrs['chave'] ?? '') && $xmlAtual === (string) ($attrs['xml'] ?? '')) {
            return;
        }

        NfceTentativaHistorico::arquivar(
            $registro,
            $motivo.($chaveAtual !== (string) ($attrs['chave'] ?? '') ? ' (nova chave '.($attrs['chave'] ?? '—').')' : ' (mesma chave, XML remontado)'),
        );
    }

    private function marcarAutorizada(PdvVendaNfce $nfce, Empresa $empresa, EmitirNfceResponse $response): PdvVendaNfce
    {
        $nfce->update([
            'status' => PdvVendaNfce::STATUS_AUTORIZADA,
            'protocolo' => $response->protocolo,
            'xml' => $response->xml,
            'motivo_rejeicao' => null,
        ]);

        $nfce = $nfce->fresh() ?? $nfce;

        (new ContadorCloudPortalHookService())->onNfceAutorizada($nfce, $empresa);

        return $nfce;
    }

    private function tratarFalhaEnvio(
        PdvVendaNfce $nfce,
        Empresa $empresa,
        VendasParametro $parametros,
        Certificate $certificate,
        FiscalEngineException $exception,
        bool $permitirContingencia,
        ?int $limiteEsperaSegundos = null,
    ): PdvVendaNfce {
        if (filled($exception->sefazCodigo)) {
            return $this->tratarRejeicao($nfce, $empresa, $parametros, $certificate, $exception);
        }

        $falha = trim($exception->getMessage());

        if (NfceFiscalComunicacao::naoEnviada($exception)) {
            if ($permitirContingencia) {
                $motivo = $limiteEsperaSegundos !== null && NfceFiscalComunicacao::tempoEsgotado($exception)
                    ? 'SEFAZ sem resposta em '.$limiteEsperaSegundos.' s, NFC-e não enviada: '.$falha
                    : 'SEFAZ indisponível: '.$falha;

                return $this->converterEmContingencia($nfce, $empresa, $parametros, $motivo);
            }

            $this->marcar($nfce, PdvVendaNfce::STATUS_PENDENTE, 'SEFAZ indisponível, NFC-e não enviada ('.$falha.'). Transmita novamente (F5).');

            throw $exception;
        }

        // Fechamento do PDV: a nota saiu e a SEFAZ não respondeu. "Não consta" logo após o envio pode ser
        // a SEFAZ ainda processando, então sem autorização confirmada a nota fica pendente com a mesma chave.
        if ($limiteEsperaSegundos !== null) {
            $consulta = $this->consultarSemFalhar(
                $nfce->chave,
                $empresa,
                $parametros,
                $certificate,
                self::LIMITE_CONSULTA_PDV_SEGUNDOS,
            );

            if ($this->consultaConclusiva($consulta)) {
                return $this->aplicarConsultaConclusiva($nfce, $empresa, $consulta);
            }

            $mensagem = 'NFC-e enviada à SEFAZ sem resposta'
                .(NfceFiscalComunicacao::tempoEsgotado($exception) ? ' em '.$limiteEsperaSegundos.' s' : '')
                .' ('.$falha.'); '
                .($consulta === null
                    ? 'consulta da chave sem resposta.'
                    : 'consulta da chave: cStat '.$consulta->statusCodigo.' '.trim($consulta->statusMotivo).'.')
                .' Pendente de confirmação com a mesma chave: consulte (F4) ou transmita (F5) em Gravados. '
                .'Não emita outro documento para esta venda.';

            $this->marcar($nfce, PdvVendaNfce::STATUS_PENDENTE, $mensagem);

            throw new FiscalEngineException($mensagem);
        }

        // Timeout/resposta inválida: a SEFAZ pode ter autorizado. Consulta antes de decidir.
        $consulta = $this->consultarSemFalhar($nfce->chave, $empresa, $parametros, $certificate);

        if ($this->consultaConclusiva($consulta)) {
            return $this->aplicarConsultaConclusiva($nfce, $empresa, $consulta);
        }

        if ($consulta !== null && $consulta->statusCodigo === PdvNfceConsultaService::CSTAT_NAO_CONSTA) {
            if ($permitirContingencia) {
                return $this->converterEmContingencia(
                    $nfce,
                    $empresa,
                    $parametros,
                    'SEFAZ sem retorno ('.$falha.'); nota não recebida (cStat 217).',
                );
            }

            $this->marcar($nfce, PdvVendaNfce::STATUS_PENDENTE, 'SEFAZ sem retorno e a nota não consta na consulta (cStat 217). Transmita novamente (F5).');

            throw $exception;
        }

        $mensagem = 'Situação da NFC-e desconhecida na SEFAZ ('.$falha.'). A nota ficou em Gravados com a mesma chave: '
            .'consulte (F4) ou transmita (F5) para confirmar antes de qualquer nova emissão.';

        $this->marcar($nfce, PdvVendaNfce::STATUS_PENDENTE, $mensagem);

        throw new FiscalEngineException($mensagem);
    }

    /**
     * 204: a própria chave já foi recebida — recupera o protocolo, nunca marca rejeitada.
     * 539: número já usado com outra chave — a tentativa fica preservada em Duplicidade; nova
     * numeração só quando o conflito é confirmado (ver avaliarConflito539).
     */
    private function tratarRejeicao(
        PdvVendaNfce $nfce,
        Empresa $empresa,
        VendasParametro $parametros,
        Certificate $certificate,
        FiscalEngineException $exception,
    ): PdvVendaNfce {
        $codigo = (string) $exception->sefazCodigo;
        $motivo = $this->motivoRejeicao($exception);
        $chaveCitada = NfceXmlProtocolo::chaveCitada($exception->getMessage().' '.$exception->sefazMotivo);

        if ($codigo === '204' || ($codigo === '539' && $chaveCitada === (string) $nfce->chave)) {
            $consulta = $this->consultarSemFalhar($nfce->chave, $empresa, $parametros, $certificate);

            if ($consulta !== null && $consulta->autorizada) {
                $nfce = $this->consultaService->aplicarResultado($nfce, $empresa, $consulta);

                if ($nfce->status === PdvVendaNfce::STATUS_AUTORIZADA) {
                    return $nfce;
                }
            }

            $mensagem = 'A SEFAZ já recebeu esta chave (cStat '.$codigo.'), mas o protocolo não foi obtido agora. '
                .'A nota ficou em Gravados: use F4 Recuperar; não emita outra nota.';
            $this->marcar($nfce, PdvVendaNfce::STATUS_PENDENTE, $mensagem);

            throw new FiscalEngineException($mensagem, '204', $exception->sefazMotivo);
        }

        if ($codigo === '539') {
            $conflitante = NfceXmlProtocolo::chaveConflitante(
                $exception->getMessage().' '.$exception->sefazMotivo,
                (string) $nfce->chave,
            );
            $avaliacao = $this->avaliarConflito539($nfce, $conflitante, $empresa, $parametros, $certificate);

            if ($avaliacao['nfce'] !== null) {
                return $avaliacao['nfce'];
            }

            $this->marcar($nfce, PdvVendaNfce::STATUS_DUPLICIDADE, $this->motivo539($motivo, $conflitante, $avaliacao));

            throw $exception;
        }

        $this->marcar(
            $nfce,
            in_array($codigo, PdvVendaNfce::CSTAT_DENEGACAO, true) ? PdvVendaNfce::STATUS_DENEGADA : PdvVendaNfce::STATUS_REJEITADA,
            $motivo,
        );

        throw $exception;
    }

    /**
     * Rejeição 539 (número já usado com outra chave). Conflito confirmado = a chave citada pertence a
     * outra NFC-e do ERP, ou consta na SEFAZ e comprovadamente não é tentativa desta venda.
     * Quando a chave citada é tentativa anterior desta própria venda (histórico arquivado ou XML
     * reconstruído com o mesmo digVal), ela é restaurada como a NFC-e da venda — nunca renumera.
     * cStat 526 / chave > 6 meses: webservice não confirma; exige_confirmacao_manual libera F5
     * com confirmação do operador (consulta pública) antes da renumeração.
     *
     * @return array{confirmado: bool|null, detalhe: string, nfce: PdvVendaNfce|null, exige_confirmacao_manual: bool}
     */
    public function avaliarConflito539(
        PdvVendaNfce $nfce,
        ?string $chaveConflitante,
        Empresa $empresa,
        VendasParametro $parametros,
        ?Certificate $certificate = null,
    ): array {
        $resultado = fn (
            ?bool $confirmado,
            string $detalhe,
            ?PdvVendaNfce $restaurada = null,
            bool $exigeConfirmacaoManual = false,
        ): array => [
            'confirmado' => $confirmado,
            'detalhe' => $detalhe,
            'nfce' => $restaurada,
            'exige_confirmacao_manual' => $exigeConfirmacaoManual,
        ];

        if ($chaveConflitante === null) {
            return $resultado(null, 'a SEFAZ não informou a chave conflitante');
        }

        if ($chaveConflitante === (string) $nfce->chave) {
            return $resultado(false, 'a chave citada é a da própria nota');
        }

        if ((int) substr($chaveConflitante, 25, 9) !== (int) $nfce->numero
            || (int) substr($chaveConflitante, 22, 3) !== self::serieInt($nfce)) {
            return $resultado(null, 'a chave citada '.$chaveConflitante.' não corresponde à série/número desta nota');
        }

        $local = PdvVendaNfce::query()
            ->where('chave', $chaveConflitante)
            ->whereKeyNot($nfce->id)
            ->first(['id', 'pdv_venda_id', 'status']);

        if ($local !== null) {
            return $resultado(true, 'número já usado pela NFC-e da venda PDV #'.$local->pdv_venda_id.' ('.$local->status.')');
        }

        $chaveAntiga = NfceXmlProtocolo::chaveForaPrazoConsultaSituacao($chaveConflitante);

        // Chave > 6 meses: webservice responde 526 sem protocolo. Só então antecipamos
        // histórico/reconstrução para não renumerar se a chave for tentativa desta venda.
        if ($chaveAntiga) {
            $tentativaAntiga = NfceTentativaHistorico::localizar($nfce, $chaveConflitante);
            $reconstruidaAntiga = $this->reconstruirTentativa($nfce, $chaveConflitante, $empresa, $parametros);

            if ($tentativaAntiga !== null || $reconstruidaAntiga !== null) {
                return $resultado(
                    null,
                    'a chave '.$chaveConflitante.' parece ser tentativa anterior desta venda, mas está fora do prazo de consulta SEFAZ (cStat 526); obtenha o protocolo no portal público — renumeração bloqueada para preservar a autorização',
                );
            }

            return $resultado(
                null,
                'a chave conflitante '.$chaveConflitante.' está fora do prazo de consulta SEFAZ (cStat 526: Ano-Mês com atraso superior a 6 meses); confirme na consulta pública e use F5',
                exigeConfirmacaoManual: true,
            );
        }

        $consulta = $this->consultarSemFalhar($chaveConflitante, $empresa, $parametros, $certificate);

        if ($consulta === null) {
            return $resultado(null, 'a consulta da chave '.$chaveConflitante.' não obteve resposta da SEFAZ');
        }

        if ($consulta->statusCodigo === PdvNfceConsultaService::CSTAT_NAO_CONSTA) {
            return $resultado(false, 'a chave '.$chaveConflitante.' não consta na SEFAZ (cStat 217)');
        }

        if ($consulta->statusCodigo === PdvNfceConsultaService::CSTAT_CHAVE_ANTIGA) {
            $tentativa526 = NfceTentativaHistorico::localizar($nfce, $chaveConflitante);
            $reconstruida526 = $this->reconstruirTentativa($nfce, $chaveConflitante, $empresa, $parametros);

            if ($tentativa526 !== null || $reconstruida526 !== null) {
                return $resultado(
                    null,
                    'consulta da chave '.$chaveConflitante.' retornou cStat 526 e a chave parece tentativa desta venda; obtenha o protocolo no portal público — renumeração bloqueada',
                );
            }

            return $resultado(
                null,
                'consulta da chave '.$chaveConflitante.' retornou cStat 526 (chave muito antiga); confirme na consulta pública e use F5',
                exigeConfirmacaoManual: true,
            );
        }

        if (! $consulta->autorizada && ! $consulta->cancelada && ! $consulta->denegada) {
            return $resultado(null, 'consulta da chave '.$chaveConflitante.' inconclusiva (cStat '.$consulta->statusCodigo.')');
        }

        $tentativa = NfceTentativaHistorico::localizar($nfce, $chaveConflitante);

        if ($tentativa !== null) {
            $nfeArquivada = NfceXmlProtocolo::nfe((string) $tentativa['xml']);
            $restaurada = $nfeArquivada !== null
                ? $this->restaurarTentativa($nfce, $chaveConflitante, $nfeArquivada, (string) ($tentativa['qr_code_conteudo'] ?? ''), $consulta, $empresa, 'histórico arquivado')
                : null;

            return $restaurada !== null
                ? $resultado(false, 'a chave '.$chaveConflitante.' é a tentativa original desta venda, restaurada', $restaurada)
                : $resultado(null, 'a chave '.$chaveConflitante.' é tentativa anterior desta venda, mas o XML arquivado não confere com o protocolo da SEFAZ');
        }

        $reconstruida = $this->reconstruirTentativa($nfce, $chaveConflitante, $empresa, $parametros);

        if ($reconstruida !== null) {
            $restaurada = $this->restaurarTentativa($nfce, $chaveConflitante, $reconstruida['nfeXml'], $reconstruida['qrUrl'], $consulta, $empresa, 'XML reconstruído com o mesmo digVal');

            if ($restaurada !== null) {
                return $resultado(false, 'a chave '.$chaveConflitante.' é a tentativa original desta venda, restaurada', $restaurada);
            }
        }

        return $resultado(
            true,
            'a chave '.$chaveConflitante.' consta na SEFAZ (cStat '.$consulta->statusCodigo.') com conteúdo diferente desta venda e não pertence a outra NFC-e do ERP',
        );
    }

    /**
     * Após F4 (ou consulta) em Duplicidade: tenta restaurar a chave conflitante autorizada na SEFAZ.
     * Se o conflito for de outra nota, preserva a tentativa e garante que o próximo número do caixa
     * fique acima deste (não reutiliza o número queimado nas próximas emissões).
     */
    public function tentarResolverDuplicidade(PdvVendaNfce $nfce, Empresa $empresa, VendasParametro $parametros): PdvVendaNfce
    {
        if ($nfce->status !== PdvVendaNfce::STATUS_DUPLICIDADE) {
            return $nfce;
        }

        $motivoAtual = (string) ($nfce->motivo_rejeicao ?? '');
        $conflitante = NfceXmlProtocolo::chaveConflitante($motivoAtual, (string) $nfce->chave);
        $avaliacao = $this->avaliarConflito539($nfce, $conflitante, $empresa, $parametros);

        if ($avaliacao['nfce'] instanceof PdvVendaNfce) {
            return $avaliacao['nfce'];
        }

        $base = 'cStat 539: número já utilizado na SEFAZ com outra chave';
        if ($conflitante !== null && ! str_contains($motivoAtual, $conflitante)) {
            $base .= ' [chave conflitante '.$conflitante.']';
        } elseif (str_contains($motivoAtual, '613') || str_contains($motivoAtual, '539')) {
            $trecho = trim(explode('Status local', $motivoAtual)[0]);
            if ($trecho !== '') {
                $base .= ' — '.$trecho;
            }
        }

        $this->marcar($nfce, PdvVendaNfce::STATUS_DUPLICIDADE, $this->motivo539($base, $conflitante, $avaliacao));

        // Conflito confirmado: o número desta tentativa já está ocupado na SEFAZ — próximas emissões
        // devem partir de numero+1 (não quebra a sequência das notas 60/61 já emitidas).
        if ($avaliacao['confirmado'] === true && NfceNumeracao::disponivel() && filled($nfce->numero)) {
            NfceNumeracao::garantirPeloMenos(
                (int) $empresa->id,
                self::serieInt($nfce),
                $parametros,
                (int) $nfce->numero + 1,
            );
        }

        return $nfce->fresh() ?? $nfce;
    }

    public const MARCADOR_CONFLITO_CONFIRMADO_MANUAL = 'conflito confirmado manualmente';

    /**
     * Motivo da 539 com a chave conflitante e o resultado da verificação (substitui verificação anterior).
     *
     * @param  array{confirmado: bool|null, detalhe: string, exige_confirmacao_manual?: bool}  $avaliacao
     */
    public function motivo539(string $motivoBase, ?string $chaveConflitante, array $avaliacao): string
    {
        $base = trim(explode(' — conflito ', $motivoBase)[0]);

        if ($chaveConflitante !== null && ! str_contains($base, $chaveConflitante)) {
            $base .= ' [chave conflitante '.$chaveConflitante.']';
        }

        $prefixo = ' — conflito '.($avaliacao['confirmado'] === true ? 'confirmado' : 'não confirmado')
            .' ('.now()->format('d/m/Y H:i').'): '.$avaliacao['detalhe'].'. ';

        return $base.$prefixo.match ($avaliacao['confirmado']) {
            true => 'Tentativa preservada e número mantido; novo número só com a confirmação do operador no F5.',
            false => 'F5 reenviará com o mesmo número.',
            default => ! empty($avaliacao['exige_confirmacao_manual'])
                ? 'Número mantido; F5 pedirá confirmação manual (consulta pública / cStat 526) antes de emitir com novo número.'
                : 'Número mantido; F5 verifica novamente antes de qualquer renumeração.',
        };
    }

    /**
     * Persiste a confirmação manual do conflito 539 (após cStat 526) e sobe a numeração
     * do terminal/contador para não reutilizar o número queimado.
     */
    public function registrarConfirmacaoManualConflito539(
        PdvVendaNfce $nfce,
        Empresa $empresa,
        VendasParametro $parametros,
        ?string $chaveConflitante,
        string $detalhe,
    ): PdvVendaNfce {
        $base = 'cStat 539: número já utilizado na SEFAZ com outra chave';
        if ($chaveConflitante !== null && $chaveConflitante !== '') {
            $base .= ' [chave conflitante '.$chaveConflitante.']';
        }

        $motivo = $base
            .' — '.self::MARCADOR_CONFLITO_CONFIRMADO_MANUAL
            .' ('.now()->format('d/m/Y H:i').'): '.$detalhe
            .'. Tentativa preservada; F5 emitirá com novo número.';

        $this->marcar($nfce, PdvVendaNfce::STATUS_DUPLICIDADE, $motivo);

        if (NfceNumeracao::disponivel() && filled($nfce->numero)) {
            $terminal = TerminalResolver::make()->current();
            NfceTerminalSequencia::ensureNumeroPeloMenos(
                $terminal,
                (int) $nfce->numero + 1,
                $parametros,
                self::serieInt($nfce),
            );
        }

        return $nfce->fresh() ?? $nfce;
    }

    /**
     * Tentativa anterior desta venda autorizada na SEFAZ: volta a ser o documento do registro
     * (a tentativa rejeitada é arquivada). Só com digVal do protocolo igual ao DigestValue do XML.
     */
    private function restaurarTentativa(
        PdvVendaNfce $nfce,
        string $chave,
        string $nfeXml,
        string $qrCodeUrl,
        ConsultarNfceResponse $consulta,
        Empresa $empresa,
        string $origem,
    ): ?PdvVendaNfce {
        $protNFe = NfceXmlProtocolo::protNFe($consulta->xml);

        if ($protNFe === null
            || NfceXmlProtocolo::chaveDoProtocolo($protNFe) !== $chave
            || ! str_contains($nfeXml, 'Id="NFe'.$chave.'"')
            || ! NfceXmlProtocolo::digestConfere($nfeXml, $protNFe)) {
            return null;
        }

        NfceTentativaHistorico::arquivar(
            $nfce,
            'Tentativa rejeitada (539) substituída pela tentativa original '.$chave.' encontrada na SEFAZ ('.$origem.')',
        );

        $nfce->update([
            'serie' => (string) ((int) substr($chave, 22, 3)),
            'numero' => (int) substr($chave, 25, 9),
            'cnf' => substr($chave, 35, 8),
            'chave' => $chave,
            'tipo_emissao' => $chave[34],
            'qr_code_conteudo' => $qrCodeUrl !== '' ? $qrCodeUrl : NfceXmlProtocolo::qrCodeDoXml($nfeXml),
            'xml' => $nfeXml,
            'protocolo' => null,
            'status' => PdvVendaNfce::STATUS_PENDENTE,
            'motivo_rejeicao' => 'Tentativa original '.$chave.' recuperada após rejeição 539 ('.$origem.').',
        ]);

        $nfce = $this->consultaService->aplicarResultado($nfce->fresh() ?? $nfce, $empresa, $consulta);
        NfceNumeracao::vincular($nfce);

        return $nfce;
    }

    /**
     * Remonta o XML desta venda com número/série/cNF da chave citada (emissão normal). Mesma chave
     * e, depois, mesmo digVal do protocolo comprovam que a chave é tentativa desta venda.
     *
     * @return array{nfeXml: string, chave: string, qrUrl: string, enviNfe: string}|null
     */
    private function reconstruirTentativa(
        PdvVendaNfce $nfce,
        string $chave,
        Empresa $empresa,
        VendasParametro $parametros,
    ): ?array {
        if ($chave[34] !== '1') {
            return null;
        }

        $nfce->loadMissing('pdvVenda');
        $venda = $nfce->pdvVenda;

        if (! $venda instanceof PdvVenda) {
            return null;
        }

        try {
            $request = $this->payloadBuilder->build(
                $venda,
                $empresa,
                $parametros,
                (string) ($nfce->operacao ?: PdvFinalizarOperacao::NFCE_TRANSMITIR),
                (int) substr($chave, 25, 9),
                (int) substr($chave, 35, 8),
                serieNfce: (int) substr($chave, 22, 3),
            );
            $prepared = $this->prepararAssinada->preparar($request);
        } catch (Throwable) {
            return null;
        }

        return $prepared['chave'] === $chave ? $prepared : null;
    }

    private function converterEmContingencia(
        PdvVendaNfce $nfce,
        Empresa $empresa,
        VendasParametro $parametros,
        string $motivo,
    ): PdvVendaNfce {
        $nfce->loadMissing('pdvVenda');
        $venda = $nfce->pdvVenda;

        if (! $venda instanceof PdvVenda) {
            throw new FiscalEngineException('NFC-e sem venda vinculada para contingência.');
        }

        return $this->emitirContingencia(
            venda: $venda,
            empresa: $empresa,
            parametros: $parametros,
            operacao: (string) $nfce->operacao,
            numeroNfce: (int) $nfce->numero,
            motivoContingencia: NfceContingenciaJustificativa::normalize($motivo),
            registro: $nfce,
            serieNfce: self::serieInt($nfce),
        );
    }

    private function consultaConclusiva(?ConsultarNfceResponse $consulta): bool
    {
        return $consulta !== null && ($consulta->autorizada || $consulta->cancelada || $consulta->denegada);
    }

    private function aplicarConsultaConclusiva(PdvVendaNfce $nfce, Empresa $empresa, ConsultarNfceResponse $consulta): PdvVendaNfce
    {
        $nfce = $this->consultaService->aplicarResultado($nfce, $empresa, $consulta);

        if ($nfce->status === PdvVendaNfce::STATUS_AUTORIZADA) {
            return $nfce;
        }

        throw new FiscalEngineException(
            'NFC-e consta na SEFAZ como '.$nfce->status.'. '.trim((string) $nfce->motivo_rejeicao)
        );
    }

    private function marcar(PdvVendaNfce $nfce, string $status, string $motivo): void
    {
        $nfce->update([
            'status' => $status,
            'motivo_rejeicao' => mb_substr(trim($motivo), 0, 2000, 'UTF-8'),
        ]);
    }

    private function motivoRejeicao(FiscalEngineException $exception): string
    {
        return trim(
            ($exception->sefazCodigo !== null && $exception->sefazCodigo !== ''
                ? 'cStat '.$exception->sefazCodigo.': '
                : '')
            .($exception->sefazMotivo ?? $exception->getMessage()),
        );
    }
}
