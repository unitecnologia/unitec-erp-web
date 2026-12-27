<?php

namespace App\Support\Erp\Nfce;

use App\Models\Empresa;
use App\Models\PdvVendaNfce;
use App\Models\VendasParametro;
use App\Support\ContadorCloud\ContadorCloudConfig;
use App\Support\Erp\ErpTimezone;
use App\Support\Erp\Queries\NfceListQueryBuilder;
use App\Support\Erp\Reports\NfceRelatorioReportService;
use App\Support\Fiscal\InutilizacaoFiscalConfirmacao;
use App\Support\Fiscal\NfceNumeracao;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use ZipArchive;

class NfceContadorPacoteService
{
    public function __construct(
        protected NfceRelatorioReportService $relatorioReportService = new NfceRelatorioReportService,
    ) {}

    /**
     * @return array{
     *     path: string,
     *     name: string,
     *     competencia: string,
     *     totalNotas: int,
     *     totalXml: int,
     *     totalInutilizacoes: int,
     *     divergenciasDhEmi: int,
     *     periodo: array{de: string, ate: string, label: string, labelShort: string}
     * }
     */
    public function buildPacoteMensal(Empresa $empresa, string $competencia): array
    {
        $periodo = NfceRelatorioReportService::competenciaPeriod($competencia);
        $config = ContadorCloudConfig::fromEmpresa($empresa);

        $workDir = storage_path('app/temp/nfce-contador/'.uniqid('pacote-', true));

        if (! is_dir($workDir) && ! mkdir($workDir, 0755, true) && ! is_dir($workDir)) {
            throw new RuntimeException('Não foi possível criar a pasta temporária do pacote.');
        }

        $xmlDir = $workDir.DIRECTORY_SEPARATOR.'xml';

        if (! mkdir($xmlDir, 0755, true) && ! is_dir($xmlDir)) {
            throw new RuntimeException('Não foi possível criar a pasta de XML do pacote.');
        }

        $exportacao = $this->exportarXmlsEmLotes($empresa, $competencia, $config->enviarCanceladas, $xmlDir);
        $this->gravarAvisoDivergenciasDhEmi($workDir, $exportacao['divergencias']);

        if ($config->enviarCanceladas) {
            $substituidas = NfceSubstituidasCanceladas::exportarXmls(
                NfceSubstituidasCanceladas::query((int) $empresa->id, $periodo['de'], $periodo['ate']),
                $xmlDir,
            );
            $exportacao['notas'] += $substituidas['notas'];
            $exportacao['xml'] += $substituidas['xml'];
        }

        $inutilizacoes = $this->inutilizacoesForCompetencia($empresa, $competencia);
        $this->exportInutilizacaoXmlFiles($inutilizacoes, $xmlDir);

        $reportData = $this->relatorioReportService->buildViewData(
            empresa: $empresa,
            nfces: $this->relatorioNfcesForCompetencia($empresa, $competencia),
            statusFilter: PdvVendaNfce::TAB_TRANSMITIDOS,
            periodoDe: $periodo['de'],
            periodoAte: $periodo['ate'],
        );
        $reportData['inutilizacoesRows'] = $this->inutilizacoesReportRows($inutilizacoes);

        $reportFileName = 'relatorio-nfce-'.$competencia.'.pdf';
        $report = $this->relatorioReportService->storePdf($reportData, $reportFileName);
        File::copy($report['path'], $workDir.DIRECTORY_SEPARATOR.$reportFileName);

        $zipName = $this->zipFileName($empresa, $competencia);
        $zipPath = storage_path('app/temp/nfce-contador/'.$zipName);

        if (is_file($zipPath)) {
            @unlink($zipPath);
        }

        $zip = new ZipArchive;

        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Não foi possível criar o arquivo ZIP.');
        }

        $this->addDirectoryToZip($zip, $workDir, '');
        $zip->close();

        File::deleteDirectory($workDir);
        @unlink($report['path']);

        return [
            'path' => $zipPath,
            'name' => $zipName,
            'competencia' => $competencia,
            'totalNotas' => $exportacao['notas'],
            'totalXml' => $exportacao['xml'],
            'totalInutilizacoes' => $inutilizacoes->count(),
            'divergenciasDhEmi' => count($exportacao['divergencias']),
            'periodo' => $periodo,
        ];
    }

    public function resolveContadorEmail(Empresa $empresa): string
    {
        $contador = \App\Models\Contador::paraEnvioEmail();

        return trim((string) ($contador?->email ?? ''));
    }

    public function resolveContadorPhone(Empresa $empresa): string
    {
        $contador = \App\Models\Contador::paraEnvioEmail();

        return trim((string) ($contador?->fone ?? ''));
    }

    public function defaultEmailSubject(Empresa $empresa, array $periodo): string
    {
        return 'PACOTE NFCE '.$periodo['labelShort'];
    }

    public function defaultEmailMessage(Empresa $empresa, array $periodo, int $totalNotas, int $totalXml): string
    {
        return 'SEGUE EM ANEXO PACOTE NFCE REFERENTE A '.$periodo['labelShort'];
    }

    public function defaultWhatsAppMessage(array $periodo): string
    {
        return 'SEGUE EM ANEXO PACOTE NFCE REFERENTE A '.$periodo['labelShort'];
    }

    /**
     * Competência do F11: fechamento da venda no mês, com o mesmo escopo de empresa da listagem.
     *
     * @return Builder<PdvVendaNfce>
     */
    private function queryDaCompetencia(Empresa $empresa, string $competencia, bool $includeCanceladas): Builder
    {
        $periodo = NfceRelatorioReportService::competenciaPeriod($competencia);
        $tabela = (new PdvVendaNfce)->getTable();
        $statuses = [PdvVendaNfce::STATUS_AUTORIZADA];

        if ($includeCanceladas) {
            $statuses[] = PdvVendaNfce::STATUS_CANCELADA;
        }

        $inicio = Carbon::parse($periodo['de'])->startOfDay();
        $fimExclusivo = Carbon::parse($periodo['ate'])->addDay()->startOfDay();

        $query = PdvVendaNfce::query()->whereIn("{$tabela}.status", $statuses);
        NfceEmpresaEscopo::aplicarNaListagem($query, (int) $empresa->id);

        return $query->whereHas('pdvVenda', fn (Builder $venda): Builder => $venda
            ->where('fechado_em', '>=', $inicio)
            ->where('fechado_em', '<', $fimExclusivo));
    }

    /**
     * Grava os XMLs em lotes de 100 e solta cada lote antes do próximo.
     *
     * @return array{notas: int, xml: int, divergencias: list<string>}
     */
    private function exportarXmlsEmLotes(Empresa $empresa, string $competencia, bool $includeCanceladas, string $xmlDir): array
    {
        $tabela = (new PdvVendaNfce)->getTable();
        $notas = (int) $this->queryDaCompetencia($empresa, $competencia, $includeCanceladas)->count();
        $xml = 0;
        $divergencias = [];
        $ultimoId = 0;

        do {
            $lote = $this->queryDaCompetencia($empresa, $competencia, $includeCanceladas)
                ->select([
                    "{$tabela}.id",
                    "{$tabela}.pdv_venda_id",
                    "{$tabela}.serie",
                    "{$tabela}.numero",
                    "{$tabela}.status",
                    "{$tabela}.chave",
                    "{$tabela}.xml",
                    "{$tabela}.xml_cancelamento",
                ])
                ->with(['pdvVenda' => static fn ($venda) => $venda->select(['id', 'fechado_em'])])
                ->where("{$tabela}.id", '>', $ultimoId)
                ->orderBy("{$tabela}.id")
                ->limit(100)
                ->get();

            if ($lote->isEmpty()) {
                break;
            }

            foreach ($lote as $nfce) {
                $aviso = $this->linhaDivergenciaDhEmi($nfce);
                if ($aviso !== null) {
                    $divergencias[] = $aviso;
                }
            }

            $xml += $this->exportXmlFiles($lote, $xmlDir, $includeCanceladas);
            $ultimoId = (int) $lote->last()->id;
            unset($lote);
            gc_collect_cycles();
        } while (true);

        return [
            'notas' => $notas,
            'xml' => $xml,
            'divergencias' => $divergencias,
        ];
    }

    private function linhaDivergenciaDhEmi(PdvVendaNfce $nfce): ?string
    {
        $fechado = $nfce->pdvVenda?->fechado_em;
        $xml = (string) ($nfce->xml ?? '');

        if ($fechado === null || ! preg_match('/<dhEmi>(\d{4}-\d{2}-\d{2})(?:T([^<]*))?/', $xml, $encontrado)) {
            return null;
        }

        $mesFechado = ErpTimezone::toLocal($fechado)->format('Y-m');
        $mesXml = $encontrado[1] !== '' ? substr($encontrado[1], 0, 7) : '';

        if ($mesXml === '' || $mesXml === $mesFechado) {
            return null;
        }

        $dhEmi = $encontrado[1].(isset($encontrado[2]) && $encontrado[2] !== '' ? 'T'.$encontrado[2] : '');

        return sprintf(
            'NFC-e %s série %s — fechamento %s — dhEmi %s',
            (string) (int) $nfce->numero,
            (string) (int) $nfce->serie,
            ErpTimezone::toLocal($fechado)->format('d/m/Y H:i'),
            $dhEmi,
        );
    }

    /**
     * @param  list<string>  $divergencias
     */
    private function gravarAvisoDivergenciasDhEmi(string $workDir, array $divergencias): void
    {
        if ($divergencias === []) {
            return;
        }

        $linhas = [
            'Notas em que o mês do fechamento da venda difere do mês de emissão (dhEmi) do XML.',
            'Os XMLs originais não foram alterados.',
            '',
            ...$divergencias,
            '',
        ];

        file_put_contents(
            $workDir.DIRECTORY_SEPARATOR.'divergencias-dhemi.txt',
            implode(PHP_EOL, $linhas),
        );
    }

    /**
     * Mesmas notas do F7 (aba Transmitidos, período = 1º ao último dia da competência, empresa da sessão),
     * sem cupons simulados — não têm valor fiscal nem XML para o contador.
     *
     * @return EloquentCollection<int, PdvVendaNfce>
     */
    public function relatorioNfcesForCompetencia(Empresa $empresa, string $competencia): EloquentCollection
    {
        $periodo = NfceRelatorioReportService::competenciaPeriod($competencia);
        $tabela = (new PdvVendaNfce)->getTable();

        return (new NfceListQueryBuilder(
            statusFilter: PdvVendaNfce::TAB_TRANSMITIDOS,
            periodoDe: $periodo['de'],
            periodoAte: $periodo['ate'],
            empresaId: (int) $empresa->id,
        ))
            ->build()
            ->where($tabela.'.status', '<>', PdvVendaNfce::STATUS_SIMULADA)
            ->where(fn (Builder $query): Builder => $query
                ->where($tabela.'.simulada', false)
                ->orWhereNull($tabela.'.simulada'))
            ->get();
    }

    protected function exportXmlFiles(EloquentCollection $nfces, string $xmlDir, bool $includeCanceladas): int
    {
        $count = 0;

        foreach ($nfces as $nfce) {
            $chave = preg_replace('/\D/', '', (string) ($nfce->chave ?? '')) ?? '';

            if ($chave === '') {
                continue;
            }

            $xml = trim((string) ($nfce->xml ?? ''));

            if ($xml !== '') {
                file_put_contents($xmlDir.DIRECTORY_SEPARATOR.$chave.'.xml', $xml);
                $count++;
            }

            if ($includeCanceladas && $nfce->status === PdvVendaNfce::STATUS_CANCELADA) {
                $xmlCancelamento = trim((string) ($nfce->xml_cancelamento ?? ''));

                if ($xmlCancelamento !== '') {
                    file_put_contents($xmlDir.DIRECTORY_SEPARATOR.$chave.'-cancel.xml', $xmlCancelamento);
                    $count++;
                }
            }
        }

        return $count;
    }

    /**
     * Inutilizações com confirmação fiscal válida (cStat 102 ou 563, protocolo e XML) da empresa,
     * no ambiente fiscal atual, gravadas dentro da competência. Uma por série+faixa (a mais recente),
     * sem repetir protocolo. Não reconstrói XML ausente.
     *
     * @return Collection<int, object>
     */
    public function inutilizacoesForCompetencia(Empresa $empresa, string $competencia): Collection
    {
        if (! Schema::hasTable('nfce_inutilizacoes')) {
            return collect();
        }

        $periodo = NfceRelatorioReportService::competenciaPeriod($competencia);
        $ambiente = NfceNumeracao::ambiente(VendasParametro::forEmpresa((int) $empresa->id));

        return DB::table('nfce_inutilizacoes')
            ->where('empresa_id', (int) $empresa->id)
            ->where('modelo', NfceNumeracao::MODELO)
            ->where('ambiente', $ambiente)
            ->whereNotNull('protocolo')
            ->where('protocolo', '<>', '')
            ->whereNotNull('xml')
            ->where('xml', '<>', '')
            ->where(fn ($q) => $q->whereIn('status_codigo', InutilizacaoFiscalConfirmacao::CODIGOS)
                ->orWhereNull('status_codigo')
                ->orWhere('status_codigo', ''))
            ->whereBetween('created_at', [
                Carbon::parse($periodo['de'])->startOfDay(),
                Carbon::parse($periodo['ate'])->endOfDay(),
            ])
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get(['id', 'serie', 'numero_inicial', 'numero_final', 'protocolo', 'status_codigo', 'justificativa', 'xml', 'created_at'])
            ->filter(fn ($row): bool => InutilizacaoFiscalConfirmacao::confirmacaoValida(
                (string) ($row->xml ?? ''),
                (string) ($row->protocolo ?? ''),
                (string) ($row->status_codigo ?? ''),
            ))
            ->unique(fn ($row): string => (int) $row->serie.'|'.(int) $row->numero_inicial.'|'.(int) $row->numero_final)
            ->unique(fn ($row): string => trim((string) $row->protocolo))
            ->sortBy(fn ($row): string => sprintf('%05d-%09d', (int) $row->serie, (int) $row->numero_inicial))
            ->values();
    }

    /**
     * @param  Collection<int, object>  $inutilizacoes
     */
    protected function exportInutilizacaoXmlFiles(Collection $inutilizacoes, string $xmlDir): int
    {
        $count = 0;

        foreach ($inutilizacoes as $row) {
            $xml = trim((string) ($row->xml ?? ''));

            if (! InutilizacaoFiscalConfirmacao::xmlDeInutilizacao($xml)) {
                continue;
            }

            $protocolo = preg_replace('/\D/', '', (string) $row->protocolo) ?: 'sem-protocolo';
            $nome = sprintf('INUT-S%03d-%09d-%09d-%s.xml', (int) $row->serie, (int) $row->numero_inicial, (int) $row->numero_final, $protocolo);

            file_put_contents($xmlDir.DIRECTORY_SEPARATOR.$nome, $xml);
            $count++;
        }

        return $count;
    }

    /**
     * @param  Collection<int, object>  $inutilizacoes
     * @return list<array{serie: string, faixa: string, data: string, protocolo: string, justificativa: string}>
     */
    protected function inutilizacoesReportRows(Collection $inutilizacoes): array
    {
        return $inutilizacoes->map(function ($row): array {
            $ini = (int) $row->numero_inicial;
            $fim = (int) $row->numero_final;

            return [
                'serie' => (string) (int) $row->serie,
                'faixa' => $ini === $fim ? (string) $ini : $ini.' a '.$fim,
                'data' => $row->created_at ? Carbon::parse($row->created_at)->format('d/m/Y H:i') : '',
                'protocolo' => trim((string) $row->protocolo),
                'justificativa' => mb_strtoupper(trim((string) $row->justificativa), 'UTF-8'),
            ];
        })->all();
    }

    public function expectedZipFileName(Empresa $empresa, string $competencia): string
    {
        return $this->zipFileName($empresa, $competencia);
    }

    protected function zipFileName(Empresa $empresa, string $competencia): string
    {
        $cnpj = preg_replace('/\D/', '', (string) ($empresa->cnpj ?? '')) ?? '';
        $suffix = $cnpj !== '' ? $cnpj.'_' : '';

        return 'NFCE_'.$suffix.$competencia.'.zip';
    }

    protected function addDirectoryToZip(ZipArchive $zip, string $directory, string $relativePrefix): void
    {
        $items = scandir($directory) ?: [];

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }

            $fullPath = $directory.DIRECTORY_SEPARATOR.$item;
            $zipPath = ltrim($relativePrefix.'/'.$item, '/');

            if (is_dir($fullPath)) {
                $zip->addEmptyDir($zipPath);
                $this->addDirectoryToZip($zip, $fullPath, $zipPath);

                continue;
            }

            $zip->addFile($fullPath, $zipPath);
        }
    }
}
