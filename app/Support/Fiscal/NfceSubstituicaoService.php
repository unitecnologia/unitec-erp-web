<?php

namespace App\Support\Fiscal;

use App\Models\Empresa;
use App\Models\PdvVendaNfce;
use App\Models\VendasParametro;
use App\Support\ContadorCloud\ContadorCloudPortalHookService;
use App\Support\Erp\Audit\ErpOperacaoLogService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Throwable;
use Unitec\FiscalEngine\Dto\CancelarNfceRequest;
use Unitec\FiscalEngine\Dto\CancelarNfceResponse;
use Unitec\FiscalEngine\Dto\ConsultarNfceResponse;
use Unitec\FiscalEngine\Dto\InutilizarNfceResponse;
use Unitec\FiscalEngine\Exception\FiscalEngineException;
use Unitec\FiscalEngine\FiscalEngine;

/**
 * Histórico: NFC-e originais que ficaram sem resposta no fechamento do PDV e foram substituídas por
 * contingência com outro número. O PDV não cria mais substituições (a original fica pendente com a
 * mesma chave); esta classe só regulariza registros antigos de nfce_substituicoes.
 *
 * Sem agendador: no F5 a substituta é transmitida primeiro e a chave original só é consultada. O
 * cancelamento por substituição (110112, original autorizada) ou a inutilização (original não recebida)
 * exige confirmação explícita do operador, que reconsulta a SEFAZ antes do evento. Sem confirmação ou
 * sem resposta conclusiva, continua pendente e a substituta permanece na aba Contingência. A venda tem
 * um único registro fiscal (a substituta); estoque, financeiro, caixa e pagamentos não são tocados.
 */
class NfceSubstituicaoService
{
    public const TABELA = 'nfce_substituicoes';

    public const PENDENTE = 'pendente';

    public const CANCELADA = 'cancelada';

    public const INUTILIZADA = 'inutilizada';

    public const ENCERRADA = 'encerrada';

    /** "Não consta" logo após o envio pode ser a SEFAZ ainda processando: só inutiliza depois disso. */
    private const MINUTOS_ANTES_DE_INUTILIZAR = 10;

    private const JUSTIFICATIVA_SUBSTITUICAO = 'NFC-e substituida por contingencia emitida sem resposta da SEFAZ';

    private const JUSTIFICATIVA_VENDA_CANCELADA = 'Venda cancelada; NFC-e enviada sem resposta da SEFAZ e substituida';

    private const JUSTIFICATIVA_INUTILIZACAO = 'NFC-e nao recebida pela SEFAZ, substituida por contingencia com outro numero';

    public function __construct(
        private readonly PdvNfceEmissionService $emissionService = new PdvNfceEmissionService(),
        private readonly PdvNfceInutilizacaoService $inutilizacaoService = new PdvNfceInutilizacaoService(),
        private readonly FiscalEngine $engine = new FiscalEngine(),
    ) {}

    /** Início do retorno gravado quando a original exige cancelamento/inutilização: só com confirmação. */
    public const AGUARDANDO_CONFIRMACAO = 'Aguardando confirmação do operador: ';

    public static function aguardaConfirmacao(?string $ultimoRetorno): bool
    {
        return str_starts_with((string) $ultimoRetorno, self::AGUARDANDO_CONFIRMACAO);
    }

    /**
     * F5 da substituta (já sob a trava fiscal da NFC-e/venda): consulta a original pendente. Cancelamento
     * ou inutilização só com $confirmado (confirmação explícita do operador, que reconsulta a SEFAZ).
     * Sem pendência, nada é consultado.
     *
     * @return array{situacao: string, numero: int, retorno: string}|null
     */
    public function regularizar(PdvVendaNfce $substituta, bool $confirmado = false): ?array
    {
        $linha = DB::table(self::TABELA)
            ->where('pdv_venda_nfce_id', (int) $substituta->id)
            ->where('situacao', self::PENDENTE)
            ->orderBy('id')
            ->first();

        if ($linha === null) {
            return null;
        }

        $situacao = $this->processar($linha, $confirmado);

        return [
            'situacao' => $situacao,
            'numero' => (int) $linha->numero,
            'retorno' => (string) DB::table(self::TABELA)->where('id', $linha->id)->value('ultimo_retorno'),
        ];
    }

    public function processar(object $linha, bool $confirmado = false): string
    {
        try {
            $resultado = $this->avancar($linha, $confirmado);
        } catch (Throwable $e) {
            $resultado = ['situacao' => self::PENDENTE, 'retorno' => trim($e->getMessage())];
        }

        $this->gravar($linha, $resultado);

        return $resultado['situacao'];
    }

    /**
     * @return array<string, mixed>
     */
    private function avancar(object $linha, bool $confirmado): array
    {
        $substituta = PdvVendaNfce::query()->find((int) $linha->pdv_venda_nfce_id);
        $empresa = Empresa::query()->find((int) $linha->empresa_id);

        if ($substituta === null || $empresa === null) {
            return $this->pendente('NFC-e substituta ou empresa não encontrada.');
        }

        $status = (string) $substituta->status;

        if (! in_array($status, [PdvVendaNfce::STATUS_AUTORIZADA, PdvVendaNfce::STATUS_CANCELADA], true)) {
            return $this->pendente('Aguardando autorização da NFC-e substituta nº '.$substituta->numero.' ('.$status.').');
        }

        $parametros = $this->parametros($empresa);
        $consulta = $this->consultarOriginal((string) $linha->chave_original, $empresa, $parametros);

        if ($consulta === null) {
            return $this->pendente('Consulta da NFC-e original sem resposta da SEFAZ.');
        }

        if ($consulta->cancelada) {
            return ['situacao' => self::CANCELADA, 'retorno' => 'Original já consta cancelada na SEFAZ.'];
        }

        if ($consulta->denegada) {
            return ['situacao' => self::ENCERRADA, 'retorno' => 'Original com uso denegado: número consumido sem valor fiscal.'];
        }

        if ($consulta->autorizada) {
            if (! $confirmado) {
                return $this->pendente(self::AGUARDANDO_CONFIRMACAO.'a NFC-e original nº '.$linha->numero
                    .' (chave '.$linha->chave_original.') consta AUTORIZADA na SEFAZ. Confirme o '
                    .($status === PdvVendaNfce::STATUS_AUTORIZADA
                        ? 'cancelamento por substituição (110112) referenciando a NFC-e nº '.$substituta->numero.'.'
                        : 'cancelamento (a venda e a NFC-e nº '.$substituta->numero.' foram canceladas).'));
            }

            return $this->cancelarOriginal($linha, $substituta, $empresa, $parametros, $consulta);
        }

        if ($consulta->statusCodigo !== PdvNfceConsultaService::CSTAT_NAO_CONSTA) {
            return $this->pendente('Consulta da original inconclusiva (cStat '.$consulta->statusCodigo.' '.$consulta->statusMotivo.').');
        }

        $liberaInutilizacao = Carbon::parse($linha->created_at)->addMinutes(self::MINUTOS_ANTES_DE_INUTILIZAR);

        if (now()->lt($liberaInutilizacao)) {
            return $this->pendente(
                'Original ainda não consta na SEFAZ. Por segurança o número só é inutilizado '
                .self::MINUTOS_ANTES_DE_INUTILIZAR.' min após o envio: transmita (F5) novamente a partir de '
                .$liberaInutilizacao->format('H:i').'.'
            );
        }

        if (! $confirmado) {
            return $this->pendente(self::AGUARDANDO_CONFIRMACAO.'a NFC-e original nº '.$linha->numero
                .' (chave '.$linha->chave_original.') não consta na SEFAZ. Confirme a inutilização do número '
                .$linha->numero.' (série '.$linha->serie.').');
        }

        return $this->inutilizarOriginal($linha, $empresa);
    }

    /**
     * Substituta autorizada: 110112 referenciando a chave impressa. Venda cancelada (substituta
     * cancelada): cancelamento comum, pois não há documento válido que substitua a original.
     *
     * @return array<string, mixed>
     */
    private function cancelarOriginal(
        object $linha,
        PdvVendaNfce $substituta,
        Empresa $empresa,
        VendasParametro $parametros,
        ConsultarNfceResponse $consulta,
    ): array {
        $porSubstituicao = $substituta->status === PdvVendaNfce::STATUS_AUTORIZADA;
        $protocolo = $consulta->protocolo !== '' ? $consulta->protocolo : $this->protocoloDoXml($consulta->xml);

        $response = $this->enviarCancelamento(new CancelarNfceRequest(
            certificate: NfceFiscalCertificateResolver::resolve($empresa, $parametros),
            cnpj: (string) $empresa->cnpj,
            chave: (string) $linha->chave_original,
            protocoloAutorizacao: $protocolo,
            justificativa: $porSubstituicao ? self::JUSTIFICATIVA_SUBSTITUICAO : self::JUSTIFICATIVA_VENDA_CANCELADA,
            tpAmb: NfceFiscalCertificateResolver::tpAmb($parametros),
            chaveSubstituta: $porSubstituicao ? (string) $substituta->chave : null,
            verAplic: 'UNITEC '.config('unitec.versao'),
        ));

        try {
            $this->notificarPortal($this->originalCancelada($linha, $substituta, $consulta, $protocolo, $response), $empresa);
        } catch (Throwable $e) {
            report($e);
        }

        return [
            'situacao' => self::CANCELADA,
            'retorno' => ($porSubstituicao
                ? 'Original cancelada por substituição pela NFC-e nº '.$substituta->numero
                : 'Original cancelada (venda cancelada)')
                .' — cStat '.$response->statusCodigo.' '.$response->statusMotivo,
            'chave_substituta' => (string) $substituta->chave,
            'protocolo_original' => $protocolo,
            'protocolo_regularizacao' => $response->protocoloEvento,
            'xml_regularizacao' => $response->xml,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function inutilizarOriginal(object $linha, Empresa $empresa): array
    {
        try {
            $response = $this->enviarInutilizacao($empresa, (int) $linha->serie, (int) $linha->numero, self::JUSTIFICATIVA_INUTILIZACAO);
        } catch (FiscalEngineException $e) {
            if ($e->sefazCodigo === '256') {
                return ['situacao' => self::INUTILIZADA, 'retorno' => 'Número '.$linha->numero.' já estava inutilizado na SEFAZ.'];
            }

            throw $e;
        }

        return [
            'situacao' => self::INUTILIZADA,
            'retorno' => 'Original não recebida pela SEFAZ: número '.$linha->numero.' inutilizado.',
            'protocolo_regularizacao' => $response->protocolo,
            'xml_regularizacao' => $response->xml,
        ];
    }

    /**
     * @param  array<string, mixed>  $resultado
     */
    private function gravar(object $linha, array $resultado): void
    {
        $situacao = (string) $resultado['situacao'];
        $tentativas = (int) $linha->tentativas + 1;
        $final = $situacao !== self::PENDENTE;

        $dados = [
            'situacao' => $situacao,
            'tentativas' => $tentativas,
            'proxima_tentativa_em' => null,
            'ultimo_retorno' => mb_substr(trim((string) $resultado['retorno']), 0, 500, 'UTF-8'),
            'regularizada_em' => $final ? now() : null,
            'updated_at' => now(),
        ];

        foreach (['chave_substituta', 'protocolo_original', 'protocolo_regularizacao', 'xml_regularizacao'] as $campo) {
            if (filled($resultado[$campo] ?? null)) {
                $dados[$campo] = $campo === 'xml_regularizacao'
                    ? (string) $resultado[$campo]
                    : mb_substr((string) $resultado[$campo], 0, $campo === 'chave_substituta' ? 44 : 30, 'UTF-8');
            }
        }

        DB::table(self::TABELA)->where('id', $linha->id)->update($dados);

        if (! $final) {
            return;
        }

        try {
            app(ErpOperacaoLogService::class)->registrar(
                operacao: 'NFCE_SUBSTITUICAO_REGULARIZADA',
                resumo: 'NFC-e nº '.$linha->numero.' (original sem resposta): '.$dados['ultimo_retorno'],
                origem: 'nfce',
                documentoTipo: 'pdv_venda_nfce',
                documentoId: (int) $linha->pdv_venda_nfce_id,
                documentoNumero: (string) $linha->numero,
                detalhes: [
                    'chave_original' => $linha->chave_original,
                    'chave_substituta' => $dados['chave_substituta'] ?? $linha->chave_substituta,
                    'situacao' => $situacao,
                    'protocolo_regularizacao' => $dados['protocolo_regularizacao'] ?? null,
                ],
                empresaId: (int) $linha->empresa_id,
            );
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * Original como NFC-e cancelada (não gravada): o portal recebe XML autorizado + evento com a
     * chave da original, separada da substituta, então o faturamento conta só a substituta.
     */
    private function originalCancelada(
        object $linha,
        PdvVendaNfce $substituta,
        ConsultarNfceResponse $consulta,
        string $protocolo,
        CancelarNfceResponse $response,
    ): PdvVendaNfce {
        $nfe = NfceXmlProtocolo::nfe((string) $linha->xml_original);
        $protNFe = NfceXmlProtocolo::protNFe($consulta->xml);
        $xml = $nfe !== null && $protNFe !== null && NfceXmlProtocolo::digestConfere($nfe, $protNFe)
            ? NfceXmlProtocolo::montarNfeProc($nfe, $protNFe)
            : (string) $linha->xml_original;

        $original = (new PdvVendaNfce())->forceFill([
            'pdv_venda_id' => $substituta->pdv_venda_id,
            'empresa_id' => $substituta->empresa_id,
            'modelo' => '65',
            'serie' => (string) $linha->serie,
            'numero' => (int) $linha->numero,
            'chave' => (string) $linha->chave_original,
            'ambiente' => (int) $linha->ambiente,
            'tipo_emissao' => '1',
            'simulada' => false,
            'status' => PdvVendaNfce::STATUS_CANCELADA,
            'protocolo' => $protocolo,
            'protocolo_cancelamento' => $response->protocoloEvento !== '' ? $response->protocoloEvento : null,
            'xml' => $xml,
            'xml_cancelamento' => $response->xml,
            'autorizada_em' => $substituta->autorizada_em,
            'cancelada_em' => now(),
        ]);
        $original->setRelation('pdvVenda', $substituta->pdvVenda()->with('person')->first());

        return $original;
    }

    protected function notificarPortal(PdvVendaNfce $originalCancelada, Empresa $empresa): void
    {
        (new ContadorCloudPortalHookService())->onNfceCancelada($originalCancelada, $empresa);
    }

    protected function parametros(Empresa $empresa): VendasParametro
    {
        return VendasParametro::forEmpresa((int) $empresa->id);
    }

    protected function consultarOriginal(string $chave, Empresa $empresa, VendasParametro $parametros): ?ConsultarNfceResponse
    {
        return $this->emissionService->consultarSemFalhar($chave, $empresa, $parametros);
    }

    protected function enviarCancelamento(CancelarNfceRequest $request): CancelarNfceResponse
    {
        return $this->engine->cancelarNfce($request);
    }

    protected function enviarInutilizacao(Empresa $empresa, int $serie, int $numero, string $justificativa): InutilizarNfceResponse
    {
        return $this->inutilizacaoService->inutilizar($empresa, $serie, $numero, $numero, $justificativa);
    }

    /**
     * @return array{situacao: string, retorno: string}
     */
    private function pendente(string $retorno): array
    {
        return ['situacao' => self::PENDENTE, 'retorno' => $retorno];
    }

    private function protocoloDoXml(string $xml): string
    {
        return preg_match('/<nProt>(\d+)<\/nProt>/', $xml, $m) === 1 ? $m[1] : '';
    }
}
