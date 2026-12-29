<?php

namespace App\Support\Erp\Nfe;

use App\Models\Empresa;
use App\Models\Nfe;
use App\Models\NfeEvento;
use App\Support\Fiscal\NfeConsultaService;
use App\Support\Fiscal\NfeCstatSituacao;
use RuntimeException;
use Throwable;
use Unitec\FiscalEngine\Exception\FiscalEngineException;

/**
 * Descarta o rascunho da NF-e aberta pelo PDV quando o operador sai sem transmitir.
 * O número fiscal permanece consumido (status descartada) para inutilização posterior.
 */
final class NfePdvRascunhoDescarteService
{
    public const RESULTADO_DESCARTADA = 'descartada';

    public const RESULTADO_AUTORIZADA = 'autorizada';

    public const RESULTADO_AUSENTE = 'ausente';

    public const RESULTADO_PENDENTE = 'pendente';

    private const EVENTOS_DE_RASCUNHO = [
        NfeEvento::TIPO_CRIADA,
        NfeEvento::TIPO_EDITADA,
        NfeEvento::TIPO_IMPRESSAO,
        NfeEvento::TIPO_ERRO_TRANSMISSAO,
    ];

    public function __construct(
        private readonly NfeConsultaService $consulta = new NfeConsultaService(),
    ) {}

    /**
     * @return self::RESULTADO_*
     */
    public function descartarAoSairDoPdv(?Nfe $nfe): string
    {
        if ($nfe === null) {
            return self::RESULTADO_AUSENTE;
        }

        $nfe->refresh();

        if (in_array((string) $nfe->status, [Nfe::STATUS_TRANSMITIDA, 'autorizada'], true)) {
            return self::RESULTADO_AUTORIZADA;
        }

        if ($nfe->status !== Nfe::STATUS_ABERTA) {
            return self::RESULTADO_PENDENTE;
        }

        if (! (bool) ($nfe->origem_pdv ?? false) && (int) ($nfe->pdv_venda_id ?? 0) <= 0) {
            throw new RuntimeException('Esta NF-e não foi aberta pelo PDV.');
        }

        if ($this->precisaConsultarAntesDeDescartar($nfe)) {
            $consulta = $this->consultarSituacao($nfe);

            if ($consulta === self::RESULTADO_AUTORIZADA) {
                return self::RESULTADO_AUTORIZADA;
            }

            if ($consulta === self::RESULTADO_PENDENTE) {
                return self::RESULTADO_PENDENTE;
            }
        }

        $this->descartarLocalmente($nfe);

        return self::RESULTADO_DESCARTADA;
    }

    public function precisaConsultarAntesDeDescartar(Nfe $nfe): bool
    {
        foreach (['chave', 'protocolo', 'protocolo_cancelamento', 'xml', 'xml_cancelamento'] as $campo) {
            if (filled($nfe->{$campo})) {
                return true;
            }
        }

        return NfeEvento::query()
            ->where('nfe_id', $nfe->id)
            ->whereNotIn('tipo', self::EVENTOS_DE_RASCUNHO)
            ->exists();
    }

    /**
     * A última tentativa de transmissão já voltou rejeição definitiva da SEFAZ.
     * Timeout, duplicidade, lote em processamento e falha sem cStat ficam de fora.
     */
    public function ultimaTransmissaoFoiRejeicaoDefinitiva(Nfe $nfe): bool
    {
        return NfeCstatSituacao::rejeicaoDefinitivaTransmissao(
            $this->cStatUltimaFalhaTransmissao($nfe),
        );
    }

    private function consultarSituacao(Nfe $nfe): string
    {
        $empresa = $nfe->empresa_id
            ? Empresa::query()->find((int) $nfe->empresa_id)
            : null;

        if ($empresa === null) {
            return $this->resultadoAposConsultaInconclusiva($nfe);
        }

        try {
            $response = $this->consulta->consultarNfe($nfe, $empresa);
        } catch (FiscalEngineException|Throwable) {
            return $this->resultadoAposConsultaInconclusiva($nfe);
        }

        if ($response->autorizada) {
            $this->consulta->aplicarAutorizacao($nfe, $response);

            NfeEventoLogger::registrar(
                (int) $nfe->id,
                NfeEvento::TIPO_TRANSMITIDA,
                'NF-e autorizada confirmada na consulta',
                trim('Protocolo: '.$response->protocolo.'. Chave: '.$response->chave.'.'),
            );

            return self::RESULTADO_AUTORIZADA;
        }

        if ($response->cancelada || $response->denegada) {
            return self::RESULTADO_PENDENTE;
        }

        $codigo = trim((string) $response->statusCodigo);

        if (NfeCstatSituacao::naoConsta($codigo) || $codigo === NfeConsultaService::CSTAT_NAO_CONSTA) {
            return self::RESULTADO_DESCARTADA;
        }

        if (NfeCstatSituacao::processando($codigo) || NfeCstatSituacao::duplicidade($codigo)) {
            return self::RESULTADO_PENDENTE;
        }

        return $this->resultadoAposConsultaInconclusiva($nfe);
    }

    /**
     * Consulta falhou ou não confirmou a nota. Rejeição definitiva da transmissão
     * já define que não houve autorização; os demais casos permanecem pendentes.
     */
    private function resultadoAposConsultaInconclusiva(Nfe $nfe): string
    {
        return $this->ultimaTransmissaoFoiRejeicaoDefinitiva($nfe)
            ? self::RESULTADO_DESCARTADA
            : self::RESULTADO_PENDENTE;
    }

    private function cStatUltimaFalhaTransmissao(Nfe $nfe): string
    {
        $evento = NfeEvento::query()
            ->where('nfe_id', $nfe->id)
            ->where('tipo', NfeEvento::TIPO_ERRO_TRANSMISSAO)
            ->orderByDesc('id')
            ->first();

        if ($evento === null) {
            return '';
        }

        $metadata = $evento->metadata;
        $codigo = is_array($metadata) ? trim((string) ($metadata['cStat'] ?? '')) : '';

        if ($codigo === '' && preg_match('/cStat\s+(\d{3})/i', (string) $evento->descricao, $matches) === 1) {
            $codigo = $matches[1];
        }

        return NfeCstatSituacao::normalizar($codigo);
    }

    private function descartarLocalmente(Nfe $nfe): void
    {
        $numero = ltrim((string) $nfe->numero, '0') ?: (string) $nfe->numero;
        $rejeitada = $this->ultimaTransmissaoFoiRejeicaoDefinitiva($nfe);

        $nfe->itens()->delete();
        $nfe->faturas()->delete();
        $nfe->referencias()->delete();

        $nfe->update([
            'subtotal' => 0,
            'desconto' => 0,
            'frete' => 0,
            'seguro' => 0,
            'despesas' => 0,
            'outros' => 0,
            'troco' => 0,
            'total' => 0,
            'base_icms' => 0,
            'total_icms' => 0,
            'base_icms_st' => 0,
            'valor_icms_st' => 0,
            'base_ipi' => 0,
            'total_ipi' => 0,
            'base_icms_pis' => 0,
            'total_icms_pis' => 0,
            'base_icms_cofins' => 0,
            'total_icms_cofins' => 0,
            'total_desoneracao' => 0,
            'cliente_id' => null,
            'obs_fisco' => null,
            'obs_contribuinte' => null,
            'status' => Nfe::STATUS_DESCARTADA,
            'situacao' => Nfe::SITUACAO_DESCARTADA,
        ]);

        $destino = $rejeitada
            ? 'foi rejeitado pela SEFAZ e não autorizado'
            : 'não foi transmitido';

        NfeEventoLogger::registrar(
            (int) $nfe->id,
            NfeEvento::TIPO_EDITADA,
            'Rascunho da NF-e do PDV descartado',
            'Saída sem autorização. O número '.$numero.' (série '.($nfe->serie ?: '1')
                .') '.$destino.' e deve ser inutilizado depois.',
        );
    }
}
