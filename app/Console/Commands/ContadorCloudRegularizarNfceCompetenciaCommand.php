<?php

namespace App\Console\Commands;

use App\Models\Empresa;
use App\Support\ContadorCloud\ContadorCloudConfig;
use App\Support\ContadorCloud\ContadorCloudNfceCompetenciaRegularizacaoService;
use Illuminate\Console\Command;
use RuntimeException;

class ContadorCloudRegularizarNfceCompetenciaCommand extends Command
{
    protected $signature = 'contador-cloud:regularizar-nfce-competencia
                            {--empresa=1 : ID da empresa EDEMIR MOSER}
                            {--teste-controlado : Mostra o par de NFC-e do teste, sem enviar}
                            {--enviar : Reservado; o envio ao portal exige autorização explícita}';

    protected $description = 'Prepara a regularização exclusiva das NFC-e do EDEMIR MOSER, sem enviar ao portal';

    public function handle(ContadorCloudNfceCompetenciaRegularizacaoService $service): int
    {
        if ((bool) $this->option('enviar')) {
            $this->error('Envio remoto não autorizado. Rode sem --enviar para apenas preparar a regularização.');

            return self::FAILURE;
        }

        $empresaId = (int) $this->option('empresa');
        $empresa = Empresa::query()->find($empresaId);

        if (! $empresa) {
            $this->error('Empresa não encontrada.');

            return self::FAILURE;
        }

        try {
            $service->garantirEmpresaExclusiva($empresa);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        if (ContadorCloudConfig::envioExternoBloqueado()) {
            $this->warn('DEV: envio externo ao Portal do Contador bloqueado. Esta análise não grava fila e não posta documento.');
        }

        if ((bool) $this->option('teste-controlado')) {
            return $this->exibirTesteControlado($service, $empresa);
        }

        $relatorio = $service->analisar($empresa);
        $this->info('Empresa #'.$empresa->id.' — EDEMIR MOSER — '.$relatorio['modo']);
        $this->line('NFC-e migradas SCV: '.$relatorio['scv_migradas']);
        $this->line('NFC-e com autorizada_em nula: '.$relatorio['scv_autorizada_em_nula']);
        $this->line('Envios SCV com data vazia (competência 2026-12): '.$relatorio['scv_data_enviada_vazia']);
        $this->line('Documentos a reposicionar: '.$relatorio['documentos_a_reposicionar']);
        $this->line('Sem data fiscal: '.$relatorio['sem_data_fiscal']);
        $this->line('Substituições canceladas preservadas: '.count($relatorio['substituicoes_canceladas']));
        $this->line('Autorizadas fora da fila: '.count($relatorio['autorizadas_fora_da_fila']));
        $this->line('Autorizadas após contingência (mesma chave, sem flag): '.count($relatorio['autorizadas_apos_contingencia']));
        $this->line('Contingências abertas: '.count($relatorio['contingencias_abertas']));

        foreach ($relatorio['por_competencia'] as $competencia => $totais) {
            $this->line(sprintf(
                '  %s: %d nota(s), %d SCV, R$ %s',
                $competencia,
                $totais['qtd'],
                $totais['scv'],
                number_format((float) $totais['valor'], 2, ',', '.'),
            ));
        }

        foreach ($relatorio['autorizadas_fora_da_fila'] as $item) {
            $this->line(sprintf(
                '  fora da fila: nº %s série %s R$ %s competência %s',
                $item['numero'],
                $item['serie'],
                number_format((float) $item['valor'], 2, ',', '.'),
                $item['competencia'] ?? '—',
            ));
        }

        foreach ($relatorio['contingencias_abertas'] as $item) {
            $this->line(sprintf(
                '  contingência: nº %s série %s R$ %s competência %s tipo %s aut_em %s',
                $item['numero'],
                $item['serie'],
                number_format((float) $item['valor'], 2, ',', '.'),
                $item['competencia'] ?: '—',
                $item['tipo'],
                $item['autorizada_em'] ?: 'nulo',
            ));
        }

        $this->newLine();
        $this->info('Teste controlado preparado (sem envio):');
        $this->exibirItensTeste($relatorio['teste_controlado']);

        return self::SUCCESS;
    }

    private function exibirTesteControlado(
        ContadorCloudNfceCompetenciaRegularizacaoService $service,
        Empresa $empresa,
    ): int {
        $this->info('Teste controlado EDEMIR MOSER — dry-run, nenhum documento será enviado.');
        $this->exibirItensTeste($service->prepararTesteControlado($empresa));
        $this->line('Conferir no portal, após autorização de envio: competência anterior 2026-12 e competência nova de cada chave.');

        return self::SUCCESS;
    }

    /**
     * @param  list<array<string, mixed>>  $itens
     */
    private function exibirItensTeste(array $itens): void
    {
        foreach ($itens as $item) {
            $this->line(sprintf(
                '  %s nº %s série %s R$ %s | competência anterior %s → nova %s | data anterior %s → nova %s | tipo %s | chave %s | portal_id %s',
                $item['status'],
                $item['numero'],
                $item['serie'],
                number_format((float) $item['valor'], 2, ',', '.'),
                $item['competencia_anterior'] ?? '—',
                $item['competencia_correta'] ?: '—',
                $item['data_enviada'] ?: 'vazia',
                $item['data_correta'] ?: '—',
                $item['tipo_novo'],
                $item['chave'],
                $item['portal_id'] ?: '—',
            ));
        }
    }
}
