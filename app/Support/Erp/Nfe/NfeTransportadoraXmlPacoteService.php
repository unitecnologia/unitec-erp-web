<?php

namespace App\Support\Erp\Nfe;

use App\Models\Empresa;
use App\Models\Nfe;
use App\Models\Transportadora;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\File;
use RuntimeException;
use ZipArchive;

class NfeTransportadoraXmlPacoteService
{
    public const POR_PAGINA = 25;

    public const LOTE_XML = 50;

    /**
     * @return list<array{id: int, codigo: string, nome: string, cpf_cnpj: string, doc_tipo: string}>
     */
    public function buscarTransportadoras(string $termo): array
    {
        $termo = trim($termo);

        if ($termo === '') {
            return [];
        }

        $digits = preg_replace('/\D/', '', $termo) ?: '';
        $termoUpper = mb_strtoupper($termo, 'UTF-8');
        $likeContains = '%'.$termoUpper.'%';
        $likeStarts = $termoUpper.'%';
        $codigoExato = ltrim($termo, '0') ?: $termo;

        return Transportadora::query()
            ->where(function ($query) use ($likeStarts, $likeContains, $digits): void {
                $query->where('codigo', 'like', $likeStarts)
                    ->orWhereRaw('UPPER(proprietario) LIKE ?', [$likeContains])
                    ->orWhereRaw("UPPER(COALESCE(apelido, '')) LIKE ?", [$likeContains]);

                if ($digits !== '') {
                    $query->orWhere('cnpj_cpf', 'like', '%'.$digits.'%');
                }
            })
            ->orderByRaw(
                'CASE
                    WHEN codigo = ? OR codigo = ? THEN 0
                    WHEN codigo LIKE ? THEN 1
                    WHEN UPPER(proprietario) LIKE ? THEN 2
                    WHEN UPPER(COALESCE(apelido, \'\')) LIKE ? THEN 3
                    WHEN cnpj_cpf LIKE ? THEN 4
                    ELSE 5
                END',
                [
                    $termo,
                    $codigoExato,
                    $likeStarts,
                    $likeStarts,
                    $likeStarts,
                    $digits !== '' ? $digits.'%' : '__never__',
                ]
            )
            ->orderBy('proprietario')
            ->limit(12)
            ->get(['id', 'codigo', 'proprietario', 'apelido', 'cnpj_cpf'])
            ->map(function (Transportadora $transportadora): array {
                $doc = (string) ($transportadora->cnpj_cpf ?? '');
                $digitsOnly = preg_replace('/\D/', '', $doc) ?: '';

                return [
                    'id' => (int) $transportadora->id,
                    'codigo' => (string) ($transportadora->codigo ?? ''),
                    'nome' => mb_strtoupper(trim((string) ($transportadora->proprietario ?: $transportadora->apelido ?: '—')), 'UTF-8'),
                    'cpf_cnpj' => $doc,
                    'doc_tipo' => strlen($digitsOnly) > 11 ? 'cnpj' : (strlen($digitsOnly) >= 11 ? 'cpf' : 'outro'),
                ];
            })
            ->values()
            ->all();
    }

    public function transportadora(int $transportadoraId): ?Transportadora
    {
        if ($transportadoraId <= 0) {
            return null;
        }

        return Transportadora::query()
            ->select(['id', 'codigo', 'proprietario', 'apelido', 'cnpj_cpf', 'whatsapp', 'ativo'])
            ->find($transportadoraId);
    }

    public function listarNotas(
        int $empresaId,
        int $transportadoraId,
        string $de,
        string $ate,
        int $pagina = 1,
        int $porPagina = self::POR_PAGINA,
    ): LengthAwarePaginator {
        $this->assertPeriodo($de, $ate);

        $pagina = max(1, $pagina);
        $porPagina = max(1, min(100, $porPagina));

        return $this->queryAutorizadas($empresaId, $transportadoraId, $de, $ate)
            ->select(['id', 'numero', 'serie', 'data_emissao', 'chave', 'total', 'cliente_id'])
            ->with(['cliente' => static fn ($query) => $query->select(['id', 'nome_razao'])])
            ->orderBy('numero')
            ->orderBy('id')
            ->paginate($porPagina, ['*'], 'page', $pagina);
    }

    /**
     * @param  list<int>  $ids
     * @param  list<int>  $excluidas
     * @return list<int>
     */
    public function resolverIdsSelecionados(
        int $empresaId,
        int $transportadoraId,
        string $de,
        string $ate,
        bool $todas,
        array $ids,
        array $excluidas,
    ): array {
        $this->assertEmpresa($empresaId);
        $this->assertTransportadora($transportadoraId);
        $this->assertPeriodo($de, $ate);

        $autorizados = $this->queryAutorizadas($empresaId, $transportadoraId, $de, $ate)
            ->orderBy('id')
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();

        $autorizadosMap = array_fill_keys($autorizados, true);

        if ($todas) {
            $excluidasMap = array_fill_keys($this->normalizarIds($excluidas), true);
            $selecionados = [];

            foreach ($autorizados as $id) {
                if (! isset($excluidasMap[$id])) {
                    $selecionados[] = $id;
                }
            }
        } else {
            $selecionados = [];

            foreach ($this->normalizarIds($ids) as $id) {
                if (! isset($autorizadosMap[$id])) {
                    throw new RuntimeException('Há NF-e selecionada que não pertence à empresa, à transportadora, ao período ou não está autorizada.');
                }

                $selecionados[] = $id;
            }
        }

        if ($selecionados === []) {
            throw new RuntimeException('Selecione ao menos uma NF-e autorizada para gerar o ZIP.');
        }

        return $selecionados;
    }

    /**
     * @param  list<int>  $ids
     * @return array{path: string, name: string, workDir: string, totalNotas: int, totalXml: int}
     */
    public function buildZip(
        Empresa $empresa,
        Transportadora $transportadora,
        string $de,
        string $ate,
        array $ids,
    ): array {
        $this->assertPeriodo($de, $ate);

        $ids = $this->normalizarIds($ids);

        if ($ids === []) {
            throw new RuntimeException('Selecione ao menos uma NF-e autorizada para gerar o ZIP.');
        }

        $baseDir = storage_path('app/temp/nfe-transportadora');
        $workDir = $baseDir.DIRECTORY_SEPARATOR.uniqid('pacote-', true);
        $xmlDir = $workDir.DIRECTORY_SEPARATOR.'xml';
        $zipPath = $baseDir.DIRECTORY_SEPARATOR.uniqid('zip-', true).'.zip';
        $zipName = $this->zipFileName($empresa, $transportadora, $de, $ate);

        try {
            if (! is_dir($baseDir) && ! mkdir($baseDir, 0755, true) && ! is_dir($baseDir)) {
                throw new RuntimeException('Não foi possível criar a pasta temporária do pacote.');
            }

            if (! mkdir($xmlDir, 0755, true) && ! is_dir($xmlDir)) {
                throw new RuntimeException('Não foi possível criar a pasta de XML do pacote.');
            }

            $totalXml = 0;
            $vistos = [];

            foreach (array_chunk($ids, self::LOTE_XML) as $lote) {
                $notas = Nfe::query()
                    ->select(['id', 'empresa_id', 'transportadora_id', 'status', 'chave', 'xml'])
                    ->whereIn('id', $lote)
                    ->get()
                    ->keyBy('id');

                foreach ($lote as $id) {
                    $nfe = $notas->get($id);

                    if (! $nfe) {
                        throw new RuntimeException('NF-e selecionada não encontrada.');
                    }

                    $this->assertNotaAutorizada($nfe, (int) $empresa->id, (int) $transportadora->id);

                    $chave = preg_replace('/\D/', '', (string) ($nfe->chave ?? '')) ?? '';
                    $xml = trim((string) ($nfe->xml ?? ''));

                    if ($chave === '' || $xml === '') {
                        throw new RuntimeException('Há NF-e selecionada sem XML autorizado armazenado.');
                    }

                    if (isset($vistos[$chave])) {
                        continue;
                    }

                    file_put_contents($xmlDir.DIRECTORY_SEPARATOR.$chave.'.xml', $xml);
                    $vistos[$chave] = true;
                    $totalXml++;
                }

                unset($notas);
            }

            if ($totalXml === 0) {
                throw new RuntimeException('Nenhum XML autorizado foi encontrado nas notas selecionadas.');
            }

            $zip = new ZipArchive;

            if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
                throw new RuntimeException('Não foi possível criar o arquivo ZIP.');
            }

            $this->addDirectoryToZip($zip, $workDir, '');
            $zip->close();

            File::deleteDirectory($workDir);

            return [
                'path' => $zipPath,
                'name' => $zipName,
                'workDir' => $workDir,
                'totalNotas' => count($ids),
                'totalXml' => $totalXml,
            ];
        } catch (\Throwable $exception) {
            $this->limparTemporarios($zipPath, $workDir);

            throw $exception;
        }
    }

    public function zipFileName(Empresa $empresa, Transportadora $transportadora, string $de, string $ate): string
    {
        $cnpjEmpresa = preg_replace('/\D/', '', (string) ($empresa->cnpj ?? '')) ?: 'empresa';
        $docTransp = preg_replace('/\D/', '', (string) ($transportadora->cnpj_cpf ?? '')) ?: ('T'.$transportadora->id);
        $deNome = str_replace('-', '', $de);
        $ateNome = str_replace('-', '', $ate);

        return 'NFE_XML_'.$cnpjEmpresa.'_'.$docTransp.'_'.$deNome.'_'.$ateNome.'.zip';
    }

    public function defaultEmailSubject(Transportadora $transportadora, string $de, string $ate): string
    {
        return 'XML NFE '.$this->nomeTransportadora($transportadora).' '.$this->periodoLabel($de, $ate);
    }

    public function defaultEmailMessage(Transportadora $transportadora, string $de, string $ate): string
    {
        return 'SEGUE EM ANEXO XML DAS NF-E DA TRANSPORTADORA '.$this->nomeTransportadora($transportadora).' NO PERIODO '.$this->periodoLabel($de, $ate);
    }

    public function nomeTransportadora(Transportadora $transportadora): string
    {
        return mb_strtoupper(trim((string) ($transportadora->proprietario ?: $transportadora->apelido ?: 'TRANSPORTADORA')), 'UTF-8');
    }

    public function periodoLabel(string $de, string $ate): string
    {
        return $this->formatarDataBr($de).' A '.$this->formatarDataBr($ate);
    }

    public function limparTemporarios(?string $zipPath, ?string $workDir = null): void
    {
        if (is_string($workDir) && $workDir !== '' && is_dir($workDir)) {
            File::deleteDirectory($workDir);
        }

        if (is_string($zipPath) && $zipPath !== '' && is_file($zipPath)) {
            @unlink($zipPath);
        }
    }

    /**
     * @return Builder<Nfe>
     */
    protected function queryAutorizadas(int $empresaId, int $transportadoraId, string $de, string $ate): Builder
    {
        return Nfe::query()
            ->where('empresa_id', $empresaId)
            ->where('transportadora_id', $transportadoraId)
            ->where('status', Nfe::STATUS_TRANSMITIDA)
            ->where('data_emissao', '>=', $de)
            ->where('data_emissao', '<=', $ate)
            ->whereNotNull('chave')
            ->where('chave', '<>', '')
            ->whereNotNull('xml')
            ->where('xml', '<>', '');
    }

    protected function assertEmpresa(int $empresaId): void
    {
        if ($empresaId <= 0 || ! Empresa::query()->whereKey($empresaId)->exists()) {
            throw new RuntimeException('Empresa não identificada na sessão.');
        }
    }

    protected function assertTransportadora(int $transportadoraId): void
    {
        if ($transportadoraId <= 0 || ! Transportadora::query()->whereKey($transportadoraId)->exists()) {
            throw new RuntimeException('Selecione uma transportadora cadastrada.');
        }
    }

    protected function assertPeriodo(string $de, string $ate): void
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $de) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $ate)) {
            throw new RuntimeException('Informe o período com data inicial e final.');
        }

        if ($de > $ate) {
            throw new RuntimeException('A data inicial não pode ser maior que a data final.');
        }
    }

    protected function assertNotaAutorizada(Nfe $nfe, int $empresaId, int $transportadoraId): void
    {
        if ((int) $nfe->empresa_id !== $empresaId) {
            throw new RuntimeException('Há NF-e selecionada de outra empresa.');
        }

        if ((int) $nfe->transportadora_id !== $transportadoraId) {
            throw new RuntimeException('Há NF-e selecionada de outra transportadora.');
        }

        if ((string) $nfe->status !== Nfe::STATUS_TRANSMITIDA) {
            throw new RuntimeException('Somente NF-e autorizada pode entrar no ZIP.');
        }
    }

    /**
     * @param  list<int|string>  $ids
     * @return list<int>
     */
    protected function normalizarIds(array $ids): array
    {
        $normalizados = [];

        foreach ($ids as $id) {
            $id = (int) $id;

            if ($id > 0) {
                $normalizados[$id] = $id;
            }
        }

        return array_values($normalizados);
    }

    protected function formatarDataBr(string $data): string
    {
        $partes = explode('-', $data);

        if (count($partes) !== 3) {
            return $data;
        }

        return $partes[2].'/'.$partes[1].'/'.$partes[0];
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
