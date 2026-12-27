<?php

namespace App\Support\Erp\Nfe;

use App\Models\Empresa;
use App\Models\Nfe;
use App\Models\NfeEvento;
use App\Support\Fiscal\NfeConsultaService;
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

    private const EVENTOS_DE_RASCUNHO = [
        NfeEvento::TIPO_CRIADA,
        NfeEvento::TIPO_EDITADA,
        NfeEvento::TIPO_IMPRESSAO,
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
            throw new RuntimeException('Somente rascunho aberto da NF-e do PDV pode ser descartado.');
        }

        if (! (bool) ($nfe->origem_pdv ?? false) && (int) ($nfe->pdv_venda_id ?? 0) <= 0) {
            throw new RuntimeException('Esta NF-e não foi aberta pelo PDV.');
        }

        if ($this->precisaConsultarAntesDeDescartar($nfe)) {
            $consulta = $this->consultarSituacao($nfe);

            if ($consulta === self::RESULTADO_AUTORIZADA) {
                return self::RESULTADO_AUTORIZADA;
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

    private function consultarSituacao(Nfe $nfe): string
    {
        $empresa = $nfe->empresa_id
            ? Empresa::query()->find((int) $nfe->empresa_id)
            : null;

        if ($empresa === null) {
            throw new RuntimeException('Empresa da NF-e não encontrada para consultar a situação fiscal.');
        }

        try {
            $response = $this->consulta->consultarNfe($nfe, $empresa);
        } catch (FiscalEngineException $exception) {
            throw new RuntimeException(
                'Não foi possível consultar a situação da NF-e na SEFAZ antes de sair: '.$exception->getMessage(),
                0,
                $exception,
            );
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Não foi possível consultar a situação da NF-e na SEFAZ antes de sair.',
                0,
                $exception,
            );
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
            throw new RuntimeException(
                'A SEFAZ informou situação '.$response->statusCodigo.' ('.$response->statusMotivo.'). '
                .'A NF-e não pode ser descartada. Regularize a nota antes de sair.',
            );
        }

        $codigo = trim((string) $response->statusCodigo);

        if ($codigo !== '' && $codigo !== NfeConsultaService::CSTAT_NAO_CONSTA) {
            throw new RuntimeException(
                'Consulta SEFAZ inconclusiva (cStat '.$codigo
                .($response->statusMotivo !== '' ? ' — '.$response->statusMotivo : '')
                .'). A NF-e não foi descartada.',
            );
        }

        return self::RESULTADO_DESCARTADA;
    }

    private function descartarLocalmente(Nfe $nfe): void
    {
        $numero = ltrim((string) $nfe->numero, '0') ?: (string) $nfe->numero;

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

        NfeEventoLogger::registrar(
            (int) $nfe->id,
            NfeEvento::TIPO_EDITADA,
            'Rascunho da NF-e do PDV descartado',
            'Saída sem transmissão. O número '.$numero.' (série '.($nfe->serie ?: '1')
                .') não foi transmitido e deve ser inutilizado depois.',
        );
    }
}
