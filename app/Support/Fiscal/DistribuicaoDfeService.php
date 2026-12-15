<?php

namespace App\Support\Fiscal;

use App\Jobs\ContadorCloudProcessPendingJob;
use App\Models\DfeDistribuicaoControle;
use App\Models\Empresa;
use App\Models\VendasParametro;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Unitec\FiscalEngine\Dto\ConsultarDistribuicaoDfeRequest;
use Unitec\FiscalEngine\Dto\ConsultarDistribuicaoDfeResponse;
use Unitec\FiscalEngine\Dto\DfeResumoNfe;
use Unitec\FiscalEngine\Exception\FiscalEngineException;
use Unitec\FiscalEngine\FiscalEngine;
use Unitec\FiscalEngine\Nfe\DfeDistribuidor;

final class DistribuicaoDfeService
{
    private const MAX_LOTES_POR_CONSULTA = 12;

    public function __construct(
        private readonly FiscalEngine $engine = new FiscalEngine(),
        private readonly NotaFornecedorImportService $importService = new NotaFornecedorImportService(),
    ) {}

    /**
     * Consulta de lote (distNSU). Sequência do NT 2014.002:
     *  - pede sempre a partir do ultNSU devolvido pela SEFAZ na resposta anterior (guardado por CNPJ + ambiente);
     *  - cStat 137 ou ultNSU = maxNSU: espera de 1 hora (os cliques seguintes não chegam à SEFAZ);
     *  - o NSU só avança depois que os documentos do bloco foram gravados;
     *  - falha ao gravar: o bloco recebido fica guardado e é reprocessado localmente na consulta seguinte,
     *    sem pedir o mesmo NSU de novo à SEFAZ;
     *  - tudo sob a trava do CNPJ, lendo o NSU mais recente depois de obtê-la.
     *
     * @param  int  $maxLotes  limite de blocos nesta chamada (recuperação de XML usa poucos)
     * @return array{importadas: int, atualizadas: int, documentos: int, ultimo_nsu: string, mensagem: string, cstat: string, proxima: string, falhas: list<string>}
     */
    public function consultarLote(Empresa $empresa, ?VendasParametro $parametros = null, int $maxLotes = self::MAX_LOTES_POR_CONSULTA): array
    {
        if (function_exists('set_time_limit')) {
            @set_time_limit(120);
        }

        $parametros ??= VendasParametro::forEmpresa((int) $empresa->id);
        $parametros->refresh();
        DistribuicaoDfeConfig::validarConsulta($parametros, $empresa, DistribuicaoDfeConfig::TIPO_NSU);

        $resultado = DistribuicaoDfeControle::executar(
            $empresa,
            $parametros,
            DistribuicaoDfeConfig::TIPO_NSU,
            fn (DfeDistribuicaoControle $controle): array => $this->consultarLoteComTrava($empresa, $parametros, $controle, $maxLotes),
        );

        if ($resultado['importadas'] > 0 || $resultado['atualizadas'] > 0) {
            ContadorCloudProcessPendingJob::dispatch((int) $empresa->id)->afterResponse();
        }

        return $resultado;
    }

    /**
     * @return array{importadas: int, atualizadas: int, documentos: int, ultimo_nsu: string, mensagem: string, cstat: string, proxima: string, falhas: list<string>}
     */
    private function consultarLoteComTrava(Empresa $empresa, VendasParametro $parametros, DfeDistribuicaoControle $controle, int $maxLotes): array
    {
        $acumulado = ['importadas' => 0, 'atualizadas' => 0, 'documentos' => 0, 'falhas' => []];
        $ultNsu = DistribuicaoDfeConfig::ultimoNsu($controle);
        $ultimoCstat = DistribuicaoDfeMensagens::CSTAT_SEM_DOCUMENTOS;
        $ultimaMensagem = DistribuicaoDfeMensagens::semDocumentosNovos();

        // Bloco recebido antes e não gravado: reprocessa do armazenamento local (sem SEFAZ).
        if (filled($controle->lote_pendente)) {
            $response = $this->engine->reprocessarRetornoDistribuicaoDfe((string) $controle->lote_pendente);
            $this->gravarBloco($response, $empresa, $parametros, $controle, $acumulado, isolar: (int) $controle->lote_pendente_falhas >= 1);

            $ultNsu = $response->ultNsu;
            $ultimoCstat = $response->statusCodigo;
            $ultimaMensagem = DistribuicaoDfeMensagens::formatarMotivo($response->statusCodigo, $response->statusMotivo);

            if ($response->chegouAoFimDaFila()) {
                DistribuicaoDfeConfig::registrarEsperaLocal($controle);
                $maxLotes = 0;
            }
        }

        $certificate = null;
        $iteracoes = 0;

        while ($iteracoes < $maxLotes) {
            $iteracoes++;

            $certificate ??= NfceFiscalCertificateResolver::resolve($empresa, $parametros);

            DistribuicaoDfeControle::renovarTrava($controle);

            $response = $this->engine->consultarDistribuicaoDfe(new ConsultarDistribuicaoDfeRequest(
                certificate: $certificate,
                cnpj: (string) $empresa->cnpj,
                cUfAutor: DistribuicaoDfeConfig::cUfAutor($empresa, $parametros),
                tpAmb: NfceFiscalCertificateResolver::tpAmb($parametros),
                ultNsu: $ultNsu,
            ));

            // Trava ainda é nossa depois da chamada? Senão outro processo pode ter consultado: não grava.
            DistribuicaoDfeControle::renovarTrava($controle);

            $ultimoCstat = $response->statusCodigo;
            $ultimaMensagem = DistribuicaoDfeMensagens::formatarMotivo($response->statusCodigo, $response->statusMotivo);

            $this->gravarBloco($response, $empresa, $parametros, $controle, $acumulado, isolar: false);

            // ultNSU devolvido pela SEFAZ é a verdade; 137 com NSU zerado não apaga o atual.
            if (! $this->nsuVazio($response->ultNsu) || ! $response->semDocumentos()) {
                $ultNsu = $response->ultNsu;
            }

            // Fim da fila (137 ou ultNSU = maxNSU): a SEFAZ só deve ser consultada de novo após 1 hora.
            if ($response->chegouAoFimDaFila()) {
                DistribuicaoDfeConfig::registrarEsperaLocal($controle);

                break;
            }

            DistribuicaoDfeConfig::limparBloqueioSefaz($controle);
        }

        $controle->refresh();

        return [
            'importadas' => $acumulado['importadas'],
            'atualizadas' => $acumulado['atualizadas'],
            'documentos' => $acumulado['documentos'],
            'ultimo_nsu' => DfeDistribuidor::normalizarNsu($ultNsu),
            'mensagem' => $ultimaMensagem,
            'cstat' => $ultimoCstat,
            'proxima' => DistribuicaoDfeMensagens::mensagemProximaTentativa($controle->bloqueado_ate),
            'falhas' => $acumulado['falhas'],
        ];
    }

    /**
     * Grava os documentos do bloco e só então avança o NSU.
     *
     * Primeira tentativa: tudo ou nada (transação). Se falhar, o NSU não avança e o bloco recebido fica
     * guardado em lote_pendente, para ser reprocessado localmente (sem repetir o NSU na SEFAZ).
     * Reprocessamento ($isolar): cada documento em sua transação; o que ainda falhar vai para a
     * quarentena (log + arquivo do bloco, recuperável por chave no F2) e o NSU avança, para um
     * documento defeituoso nunca travar a fila.
     *
     * @param  array{importadas: int, atualizadas: int, documentos: int, falhas: list<string>}  $acumulado
     */
    private function gravarBloco(
        ConsultarDistribuicaoDfeResponse $response,
        Empresa $empresa,
        VendasParametro $parametros,
        DfeDistribuicaoControle $controle,
        array &$acumulado,
        bool $isolar,
    ): void {
        $persistirNsu = function () use ($response, $parametros, $controle): void {
            $dados = ['lote_pendente' => null, 'lote_pendente_falhas' => 0];

            if (! $this->nsuVazio($response->ultNsu) || ! $response->semDocumentos()) {
                $dados['ultimo_nsu'] = $response->ultNsu;
                // Espelho legado do ambiente em uso (tela de Configurações Fiscais).
                $parametros->update(['dfe_ultimo_nsu' => $response->ultNsu]);
            }

            $controle->update($dados);
        };

        if ($isolar) {
            foreach ($response->documentos as $documento) {
                $acumulado['documentos']++;

                try {
                    $resultado = DB::transaction(fn (): string => $this->importarDocumento($documento, $empresa));
                    $acumulado[$resultado === 'importada' ? 'importadas' : 'atualizadas'] += in_array($resultado, ['importada', 'atualizada'], true) ? 1 : 0;
                } catch (\Throwable $exception) {
                    $acumulado['falhas'][] = $documento->chave;
                    Log::error('Distribuição DF-e: documento não gravado, enviado à quarentena.', [
                        'chave' => $documento->chave,
                        'nsu' => $documento->nsu,
                        'erro' => $exception->getMessage(),
                    ]);
                }
            }

            if ($acumulado['falhas'] !== []) {
                Storage::disk('local')->put(
                    'dfe-quarentena/'.$controle->cnpj.'-'.$controle->tp_amb.'-'.$response->ultNsu.'.xml',
                    $response->xml,
                );
            }

            DB::transaction($persistirNsu);

            return;
        }

        try {
            DB::transaction(function () use ($response, $empresa, &$acumulado, $persistirNsu): void {
                foreach ($response->documentos as $documento) {
                    $acumulado['documentos']++;
                    $resultado = $this->importarDocumento($documento, $empresa);

                    if ($resultado === 'importada') {
                        $acumulado['importadas']++;
                    } elseif ($resultado === 'atualizada') {
                        $acumulado['atualizadas']++;
                    }
                }

                $persistirNsu();
            });
        } catch (\Throwable $exception) {
            $controle->update(['lote_pendente' => $response->xml, 'lote_pendente_falhas' => 1]);

            Log::warning('Distribuição DF-e: falha ao gravar o bloco; guardado para reprocessar sem nova consulta.', [
                'cnpj' => $controle->cnpj,
                'ult_nsu' => $response->ultNsu,
                'erro' => $exception->getMessage(),
            ]);

            throw new FiscalEngineException(
                'Não foi possível gravar os documentos recebidos da SEFAZ. '
                .'O NSU não foi avançado e o bloco recebido foi guardado: a próxima Consulta Lote o grava '
                .'novamente sem consultar a SEFAZ. ('.mb_substr($exception->getMessage(), 0, 200).')',
                null,
                null,
                $exception,
            );
        }
    }

    private function nsuVazio(string $nsu): bool
    {
        return trim($nsu, '0') === '';
    }

    private function importarDocumento(DfeResumoNfe $documento, Empresa $empresa): string
    {
        if (blank($documento->chave)) {
            return 'ignorada';
        }

        // Portal do Contador em lote: só grava pendente; HTTP vai após a resposta (evita timeout 30s).
        $importado = $this->importService->importarResumo($documento, $empresa, syncImmediate: false);

        return $importado['criada'] ? 'importada' : 'atualizada';
    }
}
