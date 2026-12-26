<?php

namespace App\Support\ContadorCloud;

use App\Models\ContadorCloudSyncLog;
use App\Models\Empresa;
use App\Models\PdvVendaNfce;
use App\Support\Erp\Nfce\NfceListDavNumero;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Prepara o reposicionamento das NFC-e na competência fiscal original.
 * O modo padrão só analisa: não grava fila e não envia ao portal.
 * Regularização exclusiva do cliente EDEMIR MOSER.
 */
final class ContadorCloudNfceCompetenciaRegularizacaoService
{
    public const CNPJ_EDEMIR_MOSER = '85165504000114';

    public const TESTE_CHAVE_AUTORIZADA = '42251085165504000114650010000126281000005279';

    public const TESTE_CHAVE_CANCELADA = '42251085165504000114650010000127461000001668';

    public function __construct(
        private readonly ContadorCloudDocumentPayloadBuilder $payloadBuilder = new ContadorCloudDocumentPayloadBuilder(),
    ) {}

    public function garantirEmpresaExclusiva(Empresa $empresa): void
    {
        $cnpj = preg_replace('/\D/', '', (string) $empresa->cnpj) ?? '';

        if ($cnpj !== self::CNPJ_EDEMIR_MOSER) {
            throw new RuntimeException(
                'Regularização exclusiva do EDEMIR MOSER (CNPJ 85.165.504/0001-14). Empresa recusada: '.$empresa->id
            );
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function analisar(Empresa $empresa): array
    {
        $this->garantirEmpresaExclusiva($empresa);

        $porCompetencia = [];
        $scv = 0;
        $scvAutorizadaEmNula = 0;
        $reposicionar = 0;
        $semData = 0;
        $exemplos = [];
        $ultimosEnvios = $this->ultimosEnviosPorChave((int) $empresa->id);

        PdvVendaNfce::query()
            ->where('empresa_id', $empresa->id)
            ->where(function ($inner): void {
                $inner->where('simulada', false)->orWhereNull('simulada');
            })
            ->whereNotNull('chave')
            ->where('chave', '!=', '')
            ->whereIn('status', [
                PdvVendaNfce::STATUS_AUTORIZADA,
                PdvVendaNfce::STATUS_CANCELADA,
                PdvVendaNfce::STATUS_CONTINGENCIA,
            ])
            ->with(['pdvVenda:id,fechado_em,total'])
            ->orderBy('id')
            ->cursor()
            ->each(function (PdvVendaNfce $nfce) use ($ultimosEnvios, &$porCompetencia, &$scv, &$scvAutorizadaEmNula, &$reposicionar, &$semData, &$exemplos): void {
                $migradaScv = (string) ($nfce->operacao ?? '') === NfceListDavNumero::OPERACAO_SCV_HIST;
                if ($migradaScv) {
                    $scv++;
                }
                if ($nfce->autorizada_em === null) {
                    $scvAutorizadaEmNula++;
                }

                $competencia = ContadorCloudNfceDataFiscal::competencia($nfce);
                if ($competencia === null) {
                    $semData++;

                    return;
                }

                $porCompetencia[$competencia] ??= ['qtd' => 0, 'valor' => 0.0, 'scv' => 0];
                $porCompetencia[$competencia]['qtd']++;
                $porCompetencia[$competencia]['valor'] += (float) ($nfce->pdvVenda?->total ?? 0);
                if ($migradaScv) {
                    $porCompetencia[$competencia]['scv']++;
                }

                $competenciaEnviada = $ultimosEnvios[(string) $nfce->chave] ?? null;
                $precisa = $competenciaEnviada === null || $competenciaEnviada !== $competencia;

                if ($precisa) {
                    $reposicionar++;
                    if (count($exemplos) < 12) {
                        $exemplos[] = [
                            'numero' => $nfce->numero,
                            'serie' => $nfce->serie,
                            'status' => $nfce->status,
                            'chave' => $nfce->chave,
                            'competencia_correta' => $competencia,
                            'competencia_enviada' => $competenciaEnviada,
                            'scv' => $migradaScv,
                        ];
                    }
                }
            });

        ksort($porCompetencia);

        $substituicoes = $this->substituicoesCanceladas($empresa);
        $foraDaFila = $this->autorizadasForaDaFila($empresa);
        $aposContingencia = $this->autorizadasAposContingencia($empresa);

        $contingencias = $this->contingenciasAbertas($empresa);

        return [
            'empresa_id' => $empresa->id,
            'cnpj' => self::CNPJ_EDEMIR_MOSER,
            'envio_externo_bloqueado' => ContadorCloudConfig::envioExternoBloqueado(),
            'scv_migradas' => $scv,
            'scv_autorizada_em_nula' => $scvAutorizadaEmNula,
            'scv_data_enviada_vazia' => $this->contarEnviosComDataVazia((int) $empresa->id),
            'documentos_a_reposicionar' => $reposicionar,
            'sem_data_fiscal' => $semData,
            'por_competencia' => $porCompetencia,
            'substituicoes_canceladas' => $substituicoes,
            'autorizadas_fora_da_fila' => $foraDaFila,
            'autorizadas_apos_contingencia' => $aposContingencia,
            'contingencias_abertas' => $contingencias,
            'teste_controlado' => $this->prepararTesteControlado($empresa),
            'exemplos' => $exemplos,
            'modo' => 'dry-run',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function prepararTesteControlado(Empresa $empresa): array
    {
        $this->garantirEmpresaExclusiva($empresa);

        return [
            $this->montarItemTeste($empresa, self::TESTE_CHAVE_AUTORIZADA, PdvVendaNfce::STATUS_AUTORIZADA),
            $this->montarItemTeste($empresa, self::TESTE_CHAVE_CANCELADA, PdvVendaNfce::STATUS_CANCELADA),
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function substituicoesCanceladas(Empresa $empresa): array
    {
        if (! Schema::hasTable('nfce_substituicoes')) {
            return [];
        }

        $itens = [];

        DB::table('nfce_substituicoes')
            ->where('empresa_id', $empresa->id)
            ->where('situacao', 'cancelada')
            ->orderBy('id')
            ->cursor()
            ->each(function ($linha) use ($empresa, &$itens): void {
                $documento = $this->payloadBuilder->fromNfceOriginalSubstituida($linha, $empresa);
                $itens[] = [
                    'id' => (int) $linha->id,
                    'numero' => (int) $linha->numero,
                    'chave_original' => (string) $linha->chave_original,
                    'chave_substituta' => (string) ($linha->chave_substituta ?? ''),
                    'competencia' => is_array($documento) ? substr((string) ($documento['data_emissao'] ?? ''), 0, 7) : null,
                    'valor' => is_array($documento) ? (float) ($documento['valor_total'] ?? 0) : 0,
                    'xml_original_preservado' => filled($linha->xml_original ?? null),
                ];
            });

        return $itens;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function autorizadasForaDaFila(Empresa $empresa): array
    {
        $itens = [];

        PdvVendaNfce::query()
            ->where('empresa_id', $empresa->id)
            ->where('status', PdvVendaNfce::STATUS_AUTORIZADA)
            ->where(function ($inner): void {
                $inner->where('simulada', false)->orWhereNull('simulada');
            })
            ->whereNotNull('chave')
            ->where('chave', '!=', '')
            ->whereNotIn('chave', function ($log) use ($empresa): void {
                $log->select('chave')
                    ->from('contador_cloud_sync_logs')
                    ->where('empresa_id', $empresa->id)
                    ->where('tipo_documento', ContadorCloudDocumentPayloadBuilder::TIPO_NFCE_SAIDA)
                    ->whereNotNull('chave');
            })
            ->with(['pdvVenda:id,fechado_em,total'])
            ->orderBy('id')
            ->get(['id', 'numero', 'serie', 'chave', 'autorizada_em', 'pdv_venda_id', 'empresa_id', 'xml', 'xml_cancelamento', 'cancelada_em', 'status', 'operacao'])
            ->each(function (PdvVendaNfce $nfce) use (&$itens): void {
                $itens[] = [
                    'id' => $nfce->id,
                    'numero' => $nfce->numero,
                    'serie' => $nfce->serie,
                    'chave' => $nfce->chave,
                    'autorizada_em' => optional($nfce->autorizada_em)?->toDateTimeString(),
                    'competencia' => ContadorCloudNfceDataFiscal::competencia($nfce),
                    'valor' => (float) ($nfce->pdvVenda?->total ?? 0),
                ];
            });

        return $itens;
    }

    /**
     * Autorizadas com tpEmis=9: o portal precisa receber NF_EMITIDA na mesma chave, sem flag de contingência.
     *
     * @return list<array<string, mixed>>
     */
    private function autorizadasAposContingencia(Empresa $empresa): array
    {
        $itens = [];

        PdvVendaNfce::query()
            ->where('empresa_id', $empresa->id)
            ->where('status', PdvVendaNfce::STATUS_AUTORIZADA)
            ->where('tipo_emissao', '9')
            ->where(function ($inner): void {
                $inner->where('simulada', false)->orWhereNull('simulada');
            })
            ->with(['pdvVenda:id,fechado_em,total'])
            ->orderBy('id')
            ->get(['id', 'numero', 'serie', 'chave', 'autorizada_em', 'pdv_venda_id', 'empresa_id', 'xml', 'xml_cancelamento', 'cancelada_em', 'status', 'tipo_emissao'])
            ->each(function (PdvVendaNfce $nfce) use (&$itens): void {
                $itens[] = [
                    'numero' => $nfce->numero,
                    'serie' => $nfce->serie,
                    'chave' => $nfce->chave,
                    'competencia' => ContadorCloudNfceDataFiscal::competencia($nfce),
                    'valor' => (float) ($nfce->pdvVenda?->total ?? 0),
                ];
            });

        return $itens;
    }

    /**
     * @return array<string, string|null>
     */
    private function ultimosEnviosPorChave(int $empresaId): array
    {
        $mapa = [];

        $ids = DB::table('contador_cloud_sync_logs')
            ->selectRaw('MAX(id) as max_id')
            ->where('empresa_id', $empresaId)
            ->where('tipo_documento', ContadorCloudDocumentPayloadBuilder::TIPO_NFCE_SAIDA)
            ->where('status', ContadorCloudSyncLog::STATUS_SENT)
            ->whereNotNull('chave')
            ->groupBy('chave')
            ->pluck('max_id');

        if ($ids->isEmpty()) {
            return $mapa;
        }

        $rows = DB::table('contador_cloud_sync_logs')
            ->whereIn('id', $ids->all())
            ->get([
                'chave',
                'sent_at',
                DB::raw("JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.data_emissao')) as data_emissao"),
            ]);

        foreach ($rows as $row) {
            $data = trim((string) ($row->data_emissao ?? ''));
            if ($data !== '' && preg_match('/^(\d{4}-\d{2})/', $data, $m) === 1) {
                $mapa[(string) $row->chave] = $m[1];
                continue;
            }

            $mapa[(string) $row->chave] = $row->sent_at
                ? substr((string) $row->sent_at, 0, 7)
                : null;
        }

        return $mapa;
    }

    /**
     * @return array<string, mixed>
     */
    private function montarItemTeste(Empresa $empresa, string $chave, string $statusEsperado): array
    {
        $nfce = PdvVendaNfce::query()
            ->where('empresa_id', $empresa->id)
            ->where('chave', $chave)
            ->with(['pdvVenda:id,fechado_em,total'])
            ->first();

        if (! $nfce || (string) $nfce->status !== $statusEsperado) {
            throw new RuntimeException('NFC-e do teste controlado não encontrada ou com situação diferente: '.$chave);
        }

        $evento = $statusEsperado === PdvVendaNfce::STATUS_CANCELADA
            ? ContadorCloudDocumentPayloadBuilder::EVENTO_CANCELADO
            : ContadorCloudDocumentPayloadBuilder::EVENTO_AUTORIZADO;

        $documento = $this->payloadBuilder->fromNfce($nfce, $empresa, $evento);
        $envelope = $this->payloadBuilder->buildEnvelope(ContadorCloudConfig::fromEmpresa($empresa), $documento);
        $log = DB::table('contador_cloud_sync_logs')
            ->where('empresa_id', $empresa->id)
            ->where('chave', $chave)
            ->where('tipo_documento', ContadorCloudDocumentPayloadBuilder::TIPO_NFCE_SAIDA)
            ->where('status', ContadorCloudSyncLog::STATUS_SENT)
            ->orderByDesc('id')
            ->first(['id', 'evento', 'sent_at', 'payload_json', 'response_body']);

        $payload = $log ? json_decode((string) $log->payload_json, true) : null;
        $resp = $log ? json_decode((string) $log->response_body, true) : null;
        $dataEnviada = is_array($payload) ? trim((string) ($payload['data_emissao'] ?? '')) : '';
        $competenciaEnviada = $dataEnviada !== '' && preg_match('/^(\d{4}-\d{2})/', $dataEnviada, $m) === 1
            ? $m[1]
            : ($log?->sent_at ? substr((string) $log->sent_at, 0, 7) : null);

        return [
            'id' => (int) $nfce->id,
            'numero' => (int) $nfce->numero,
            'serie' => (string) $nfce->serie,
            'chave' => $chave,
            'status' => (string) $nfce->status,
            'autorizada_em' => optional($nfce->autorizada_em)?->toDateTimeString(),
            'data_correta' => (string) ($envelope['dataEmissao'] ?? ''),
            'competencia_correta' => (string) ($envelope['competencia'] ?? ''),
            'tipo_novo' => (string) ($envelope['tipo'] ?? ''),
            'status_novo' => (string) ($envelope['status'] ?? ''),
            'valor' => (float) ($envelope['valorTotal'] ?? 0),
            'log_id' => $log?->id,
            'enviada_em' => $log?->sent_at,
            'data_enviada' => $dataEnviada !== '' ? $dataEnviada : null,
            'competencia_anterior' => $competenciaEnviada,
            'evento_enviado' => $log?->evento,
            'portal_id' => is_array($resp) ? (string) ($resp['id'] ?? '') : '',
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function contingenciasAbertas(Empresa $empresa): array
    {
        $itens = [];

        PdvVendaNfce::query()
            ->where('empresa_id', $empresa->id)
            ->where('status', PdvVendaNfce::STATUS_CONTINGENCIA)
            ->where(function ($inner): void {
                $inner->where('simulada', false)->orWhereNull('simulada');
            })
            ->with(['pdvVenda:id,fechado_em,total'])
            ->orderBy('id')
            ->get(['id', 'numero', 'serie', 'chave', 'autorizada_em', 'pdv_venda_id', 'empresa_id', 'xml', 'xml_cancelamento', 'cancelada_em', 'status'])
            ->each(function (PdvVendaNfce $nfce) use ($empresa, &$itens): void {
                $documento = $this->payloadBuilder->fromNfce(
                    $nfce,
                    $empresa,
                    ContadorCloudDocumentPayloadBuilder::EVENTO_CONTINGENCIA,
                );
                $envelope = $this->payloadBuilder->buildEnvelope(ContadorCloudConfig::fromEmpresa($empresa), $documento);
                $itens[] = [
                    'numero' => $nfce->numero,
                    'serie' => $nfce->serie,
                    'chave' => $nfce->chave,
                    'autorizada_em' => optional($nfce->autorizada_em)?->toDateTimeString(),
                    'competencia' => (string) ($envelope['competencia'] ?? ''),
                    'tipo' => (string) ($envelope['tipo'] ?? ''),
                    'contingencia' => (bool) ($envelope['contingencia'] ?? false),
                    'valor' => (float) ($nfce->pdvVenda?->total ?? 0),
                ];
            });

        return $itens;
    }

    private function contarEnviosComDataVazia(int $empresaId): int
    {
        return (int) DB::table('contador_cloud_sync_logs')
            ->where('empresa_id', $empresaId)
            ->where('tipo_documento', ContadorCloudDocumentPayloadBuilder::TIPO_NFCE_SAIDA)
            ->where('status', ContadorCloudSyncLog::STATUS_SENT)
            ->where(function ($query): void {
                $query->whereNull(DB::raw("JSON_EXTRACT(payload_json, '$.data_emissao')"))
                    ->orWhereRaw("JSON_UNQUOTE(JSON_EXTRACT(payload_json, '$.data_emissao')) IN ('', 'null')");
            })
            ->selectRaw('COUNT(DISTINCT chave) as q')
            ->value('q');
    }
}
