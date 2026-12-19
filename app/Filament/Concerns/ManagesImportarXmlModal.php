<?php

namespace App\Filament\Concerns;

use App\Filament\Resources\ProductResource;
use App\Filament\Resources\ProductResource\Pages\Concerns\ErpProductFormPage;
use App\Filament\Resources\CompraResource;
use App\Models\Cfop;
use App\Models\Compra;
use App\Models\Empresa;
use App\Models\Grupo;
use App\Models\NotaFornecedor;
use App\Models\Person;
use App\Models\Product;
use App\Support\Erp\BrDecimal;
use App\Support\Erp\ProductPayloadSanitizer;
use App\Support\Erp\Compra\GerarCompraFromNotaService;
use App\Support\Erp\ErpContext;
use App\Support\Erp\ErpScreen;
use App\Support\Erp\Fiscal\CfopEntradaResolver;
use App\Support\Erp\NotaFornecedor\ItemXmlValorComercial;
use App\Support\Erp\NotaFornecedor\NotaFornecedorDanfeReportService;
use App\Support\Erp\NotaFornecedor\NotaFornecedorFornecedorCadastro;
use App\Support\Erp\NotaFornecedor\NotaFornecedorProductPrefill;
use App\Support\Erp\NotaFornecedor\NotaFornecedorXmlProdutoMatcher;
use App\Support\Fiscal\NotaFornecedorImportService;
use App\Support\Fiscal\NotaFornecedorXmlDownloadService;
use DomainException;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Renderless;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Unitec\FiscalEngine\Exception\FiscalEngineException;

trait ManagesImportarXmlModal
{
    use WithFileUploads;

    public bool $importarXmlModalOpen = false;

    public ?int $importarXmlNotaId = null;

    /** @var array<string, mixed> */
    public array $importarXmlHeader = [];

    /** @var list<array<string, mixed>> */
    public array $importarXmlItens = [];

    /** @var array<string, mixed> */
    public array $importarXmlTotais = [];

    public ?int $importarXmlItemIndex = null;

    public ?int $importarXmlDescricaoEditIndex = null;

    public string $importarXmlDescricaoEditValor = '';

    public string $importarXmlTab = 'detalhes';

    public bool $overlayProductOpen = false;

    public $importarXmlUpload = null;

    public bool $importarXmlPesquisarOpen = false;

    public string $importarXmlPesquisarTermo = '';

    /** @var list<array<string, mixed>> */
    public array $importarXmlPesquisarResultados = [];

    public ?int $importarXmlPesquisarIndex = null;

    public bool $importarXmlCadastroProgressOpen = false;

    public int $importarXmlCadastroProgressCurrent = 0;

    public int $importarXmlCadastroProgressTotal = 0;

    public int $importarXmlCadastroProgressPercent = 0;

    public string $importarXmlCadastroProgressLabel = '';

    public string $importarXmlCadastroProgressDetail = '';

    /** @var list<int> */
    public array $importarXmlCadastroProgressFila = [];

    public int $importarXmlCadastroProgressCadastrados = 0;

    public int $importarXmlCadastroProgressJaExistentes = 0;

    /** @var list<string> */
    public array $importarXmlCadastroProgressAvisos = [];

    public bool $importarXmlAvisoOpen = false;

    public string $importarXmlAvisoTitulo = '';

    public string $importarXmlAvisoMensagem = '';

    public string $importarXmlAvisoTone = 'info';

    public bool $importarXmlImportProgressOpen = false;

    public int $importarXmlImportProgressPercent = 0;

    public int $importarXmlImportProgressStep = 0;

    public string $importarXmlImportProgressLabel = '';

    public string $importarXmlImportProgressDetail = '';

    public bool $importarXmlFecharConfirmOpen = false;

    public bool $importarXmlEmpresaConfirmOpen = false;

    public string $importarXmlEmpresaConfirmNome = '';

    public string $importarXmlEmpresaConfirmCnpj = '';

    #[Computed]
    public function importarXmlGruposOptions(): array
    {
        return Grupo::query()
            ->where('ativo', true)
            ->orderBy('nome')
            ->pluck('nome', 'nome')
            ->all();
    }

    /**
     * Unidades ativas do cadastro (sigla => descrição) para o combo Und.
     *
     * @return array<string, string>
     */
    #[Computed]
    public function importarXmlUnidadesOptions(): array
    {
        $unidades = Product::unidades();

        if (! array_key_exists('UN', $unidades)) {
            return $unidades;
        }

        $un = ['UN' => $unidades['UN']];
        unset($unidades['UN']);

        return $un + $unidades;
    }

    /**
     * CFOPs de entrada ativos (1/2/3) para o combo da tela de importação.
     *
     * @return list<string>
     */
    #[Computed]
    public function importarXmlCfopOptions(): array
    {
        return Cfop::query()
            ->ativos()
            ->where('tipo', Cfop::TIPO_ENTRADA)
            ->orderBy('codigo')
            ->pluck('codigo')
            ->map(static fn ($codigo): string => (string) $codigo)
            ->values()
            ->all();
    }

    public function openLerXmlSelecionada(): void
    {
        if (method_exists($this, 'lerXmlSelecionadaDesabilitada') && $this->lerXmlSelecionadaDesabilitada()) {
            return;
        }

        $id = $this->highlightedRecordId ?? null;

        if ($id) {
            $this->openLerXml((int) $id);

            return;
        }

        // Sem nota na lista (ex.: XML recebido por e-mail): abre tela para buscar arquivo.
        $this->openImportarXmlModalVazio();
    }

    public function openLerXmlFromCompraSelecionada(): void
    {
        // Em Compras, F6 sempre abre importação manual (XML do e-mail/pasta).
        // Compra já listada = entrada concluída; para refazer, use Cancelar (F4).
        $this->openImportarXmlModalVazio();
    }

    public function openImportarXmlModalVazio(): void
    {
        $this->importarXmlNotaId = null;
        $this->importarXmlHeader = [
            'chave' => '',
            'data_entrada' => now()->format('d/m/Y'),
            'data_emissao' => '—',
            'cfop' => '—',
            'fornecedor' => '—',
            'cnpj' => '—',
            'uf' => '—',
            'numero' => '—',
            'fornecedor_status' => '',
            'fornecedor_status_label' => '',
            'tem_st' => false,
        ];
        $this->importarXmlItens = [];
        $this->importarXmlTotais = [];
        $this->importarXmlItemIndex = null;
        $this->importarXmlTab = 'detalhes';
        $this->importarXmlUpload = null;
        $this->importarXmlFecharConfirmOpen = false;
        $this->importarXmlModalOpen = true;
    }

    public function updatedImportarXmlUpload(): void
    {
        if (! $this->importarXmlUpload instanceof TemporaryUploadedFile) {
            return;
        }

        if ($this->importarXmlImportProgressOpen || $this->importarXmlCadastroProgressOpen) {
            $this->importarXmlUpload = null;

            return;
        }

        $extension = strtolower((string) $this->importarXmlUpload->getClientOriginalExtension());
        $mime = strtolower((string) ($this->importarXmlUpload->getMimeType() ?? ''));
        $mimeOk = $mime === ''
            || str_contains($mime, 'xml')
            || $mime === 'text/plain'
            || $mime === 'application/octet-stream';

        if ($extension !== 'xml' || ! $mimeOk) {
            $this->importarXmlUpload = null;
            $this->showImportarXmlAviso(
                'Somente arquivo XML',
                'Selecione um arquivo com extensão .xml.',
                'warning',
            );

            return;
        }

        try {
            $xml = $this->importarXmlUpload->get();

            if (! is_string($xml) || trim($xml) === '') {
                $this->importarXmlUpload = null;
                $this->showImportarXmlAviso(
                    'Arquivo XML inválido',
                    'Não foi possível ler o conteúdo do arquivo.',
                    'error',
                );

                return;
            }

            $nomeArquivo = (string) $this->importarXmlUpload->getClientOriginalName();
            $this->importarXmlUpload = null;

            session([
                'erp_importar_xml_pending' => $xml,
                'erp_importar_xml_pending_name' => $nomeArquivo,
            ]);

            if ($this->precisaConfirmarEmpresaDoXml($xml)) {
                return;
            }

            $this->iniciarProgressoImportXml();
        } catch (\Throwable $exception) {
            $this->importarXmlUpload = null;
            $this->showImportarXmlAviso(
                'Falha ao ler XML',
                $exception->getMessage(),
                'error',
            );
        }
    }

    /**
     * Se o destinatário do XML não for a empresa logada, abre confirmação e retorna true.
     */
    protected function precisaConfirmarEmpresaDoXml(string $xml): bool
    {
        $parsed = (new NotaFornecedorDanfeReportService())->parseXml($xml);

        if ($parsed === null) {
            return false;
        }

        $destinatario = is_array($parsed['destinatario'] ?? null) ? $parsed['destinatario'] : [];
        $cnpjXml = preg_replace('/\D/', '', (string) ($destinatario['cnpj'] ?? '')) ?? '';

        if (strlen($cnpjXml) !== 14 && strlen($cnpjXml) !== 11) {
            return false;
        }

        $empresa = $this->resolveEmpresaAtivaForImportarXml();
        $cnpjEmpresa = preg_replace('/\D/', '', (string) ($empresa?->cnpj ?? '')) ?? '';

        if ($cnpjEmpresa === '' || $cnpjEmpresa === $cnpjXml) {
            return false;
        }

        $nomeXml = trim((string) ($destinatario['nome'] ?? ''));
        if ($nomeXml === '') {
            $nomeXml = trim((string) ($destinatario['fantasia'] ?? ''));
        }
        if ($nomeXml === '') {
            $nomeXml = 'Empresa não identificada';
        }

        $this->importarXmlEmpresaConfirmNome = $nomeXml;
        $this->importarXmlEmpresaConfirmCnpj = $this->formatCnpjDisplayForImportarXml($cnpjXml);
        $this->importarXmlEmpresaConfirmOpen = true;

        return true;
    }

    public function confirmarImportXmlOutraEmpresa(): void
    {
        if (! $this->importarXmlEmpresaConfirmOpen) {
            return;
        }

        $this->importarXmlEmpresaConfirmOpen = false;
        $this->importarXmlEmpresaConfirmNome = '';
        $this->importarXmlEmpresaConfirmCnpj = '';

        if (! is_string(session('erp_importar_xml_pending')) || trim((string) session('erp_importar_xml_pending')) === '') {
            $this->showImportarXmlAviso(
                'Arquivo XML inválido',
                'O conteúdo do XML não está mais disponível. Selecione o arquivo novamente.',
                'warning',
            );

            return;
        }

        $this->iniciarProgressoImportXml();
    }

    public function cancelarImportXmlOutraEmpresa(): void
    {
        $this->importarXmlEmpresaConfirmOpen = false;
        $this->importarXmlEmpresaConfirmNome = '';
        $this->importarXmlEmpresaConfirmCnpj = '';
        $this->limparSessaoImportXmlPendente();
    }

    protected function iniciarProgressoImportXml(): void
    {
        $nome = (string) session('erp_importar_xml_pending_name', 'arquivo.xml');

        $this->importarXmlImportProgressStep = 0;
        $this->importarXmlImportProgressPercent = 5;
        $this->importarXmlImportProgressLabel = 'Importando XML…';
        $this->importarXmlImportProgressDetail = $nome;
        $this->importarXmlImportProgressOpen = true;

        $this->js(<<<'JS'
            (async () => {
                const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
                try {
                    while (await $wire.processarProximoImportXml()) {
                        await wait(70);
                    }
                } catch (e) {
                    console.error(e);
                }
            })();
        JS);
    }

    public function processarProximoImportXml(): bool
    {
        if (! $this->importarXmlImportProgressOpen) {
            return false;
        }

        $xml = session('erp_importar_xml_pending');

        if (! is_string($xml) || trim($xml) === '') {
            $this->falharProgressoImportXml('Arquivo XML inválido', 'O conteúdo do XML não está mais disponível. Selecione o arquivo novamente.');

            return false;
        }

        try {
            return match ($this->importarXmlImportProgressStep) {
                0 => $this->stepImportXmlValidar($xml),
                1 => $this->stepImportXmlSalvarNota($xml),
                2 => $this->stepImportXmlPopularModal(),
                default => $this->concluirProgressoImportXml(),
            };
        } catch (\Throwable $exception) {
            $this->falharProgressoImportXml(
                'Falha ao importar XML',
                $this->mensagemAmigavelErroImportarXml($exception, 'importar o XML'),
            );

            return false;
        }
    }

    protected function stepImportXmlValidar(string $xml): bool
    {
        $this->importarXmlImportProgressStep = 1;
        $this->importarXmlImportProgressPercent = 25;
        $this->importarXmlImportProgressLabel = 'Validando NF-e…';
        $this->importarXmlImportProgressDetail = 'Lendo estrutura e itens do XML';

        $parsed = (new NotaFornecedorDanfeReportService())->parseXml($xml);

        if ($parsed === null || ($parsed['itens'] ?? []) === []) {
            $this->falharProgressoImportXml(
                'XML sem itens para leitura',
                'O arquivo selecionado não contém uma NF-e válida com itens (procNFe).',
                'warning',
            );

            return false;
        }

        $recusa = $this->motivoRecusaXmlImportacao($xml);
        if ($recusa !== null) {
            $this->falharProgressoImportXml('NF-e não pode ser importada', $recusa, 'warning');

            return false;
        }

        $chaveInvalida = (new NotaFornecedorDanfeReportService())->motivoChaveInvalida($xml, $parsed);
        if ($chaveInvalida !== null) {
            $this->falharProgressoImportXml('Chave de acesso inválida', $chaveInvalida, 'warning');

            return false;
        }

        session(['erp_importar_xml_parsed_ok' => true]);

        return true;
    }

    /**
     * Uma importação por NF-e e empresa por vez: duplo clique/dois terminais não criam a nota duas vezes.
     */
    protected function stepImportXmlSalvarNota(string $xml): bool
    {
        $chaveLock = preg_match('/Id=["\']NFe(\d{44})["\']/', $xml, $m) === 1 ? $m[1] : md5($xml);
        $empresaId = (int) ($this->resolveEmpresaAtivaForImportarXml()?->id ?? 0);
        $lock = Cache::lock('nf-forn-import:'.$empresaId.':'.$chaveLock, 20);

        try {
            $lock->block(5);
        } catch (LockTimeoutException) {
            $this->falharProgressoImportXml(
                'Importação em andamento',
                'Esta NF-e já está sendo importada. Aguarde alguns segundos e tente novamente.',
                'warning',
            );

            return false;
        }

        try {
            return $this->stepImportXmlSalvarNotaComTrava($xml);
        } finally {
            $lock->release();
        }
    }

    protected function stepImportXmlSalvarNotaComTrava(string $xml): bool
    {
        $this->importarXmlImportProgressStep = 2;
        $this->importarXmlImportProgressPercent = 55;
        $this->importarXmlImportProgressLabel = 'Importando XML para o sistema…';
        $this->importarXmlImportProgressDetail = 'Gravando nota e dados do fornecedor';

        $danfe = new NotaFornecedorDanfeReportService();
        $parsed = $danfe->parseXml($xml);

        if ($parsed === null || ($parsed['itens'] ?? []) === []) {
            $this->falharProgressoImportXml(
                'XML sem itens para leitura',
                'O arquivo selecionado não contém uma NF-e válida com itens (procNFe).',
                'warning',
            );

            return false;
        }

        $emitente = $parsed['emitente'] ?? [];
        $chave = preg_replace('/\D/', '', (string) ($parsed['chave'] ?? '')) ?? '';

        if ($chave === '' && preg_match('/Id=["\']NFe(\d{44})["\']/', $xml, $m) === 1) {
            $chave = $m[1];
        }

        if ($chave === '' && preg_match('/<chNFe>(\d{44})<\/chNFe>/', $xml, $m) === 1) {
            $chave = $m[1];
        }

        // Nunca grava nota sem chave válida (impediria detectar duplicidade).
        $chaveInvalida = $danfe->motivoChaveInvalida($xml, [...$parsed, 'chave' => $chave]);

        if ($chaveInvalida !== null) {
            $this->falharProgressoImportXml('Chave de acesso inválida', $chaveInvalida, 'warning');

            return false;
        }

        $empresa = $this->resolveEmpresaAtivaForImportarXml();

        // Sem empresa ativa não se grava nota (ficaria sem empresa e visível para outras).
        if (! $empresa) {
            $this->falharProgressoImportXml(
                'Empresa não identificada',
                'Selecione uma empresa ativa antes de importar o XML.',
                'warning',
            );

            return false;
        }

        $cnpj = preg_replace('/\D/', '', (string) ($emitente['cnpj'] ?? '')) ?? '';
        $numero = (string) ($parsed['numero'] ?? '');

        $nota = $this->findNotaFornecedorPorChaveNoEscopo($chave, $empresa?->id ? (int) $empresa->id : null);

        // Nota que o usuário marcou como desconhecida não volta a aceita por importação de XML.
        if ($nota && $nota->status === NotaFornecedor::STATUS_DESCONHECIDA) {
            $this->falharProgressoImportXml(
                'Nota marcada como desconhecida',
                'Esta NF-e foi marcada como desconhecida e não pode ser importada por XML.',
                'warning',
            );

            return false;
        }

        $dataEmissao = $this->parseImportarXmlDate($parsed['data_emissao'] ?? null);
        $rawEmissao = is_string($parsed['data_emissao'] ?? null) ? trim((string) $parsed['data_emissao']) : '';

        if ($rawEmissao !== '' && $rawEmissao !== '—' && $dataEmissao === null) {
            $this->falharProgressoImportXml(
                'Data de emissão inválida no XML',
                'Não foi possível interpretar a data de emissão "'.$rawEmissao.'".',
                'warning',
            );

            return false;
        }

        $rawTotal = $parsed['totais']['total'] ?? $parsed['totais']['total_nota'] ?? null;
        $total = $this->parseImportarXmlMoney($rawTotal);

        if ($total === null) {
            $this->falharProgressoImportXml(
                'Total inválido no XML',
                'O valor total da NF-e não pôde ser interpretado.',
                'warning',
            );

            return false;
        }

        $payload = [
            'empresa_id' => $empresa?->id,
            'data_entrada' => now()->toDateString(),
            'data_emissao' => $dataEmissao,
            'numero' => $numero !== '' ? $numero : null,
            'chave' => $chave,
            'cnpj' => $cnpj !== '' ? $cnpj : null,
            'nome' => (string) ($emitente['nome'] ?? ''),
            'total' => $total,
            'xml' => $xml,
            'status' => NotaFornecedor::STATUS_ACEITA,
        ];

        if ($nota) {
            $payload['xml'] = (new NotaFornecedorImportService())->preservarXmlCompleto($nota->xml, $xml);

            // Não rebaixa nota que já gerou compra/estoque; a data de entrada original é mantida.
            if ($nota->status === NotaFornecedor::STATUS_GEROU_COMPRAS) {
                unset($payload['status']);
            }

            unset($payload['data_entrada']);

            $nota->forceFill($payload)->save();
        } else {
            $nota = NotaFornecedor::query()->create($payload);
        }

        session(['erp_importar_xml_nota_id' => (int) $nota->id]);

        return true;
    }

    protected function stepImportXmlPopularModal(): bool
    {
        $this->importarXmlImportProgressStep = 3;
        $this->importarXmlImportProgressPercent = 85;
        $this->importarXmlImportProgressLabel = 'Carregando itens na grade…';
        $this->importarXmlImportProgressDetail = 'Vinculando produtos e montando a tela';

        $notaId = (int) session('erp_importar_xml_nota_id', 0);
        $nota = $notaId > 0 ? $this->findNotaFornecedorParaLeitura($notaId) : null;

        if (! $nota) {
            $this->falharProgressoImportXml(
                'Falha ao importar XML',
                'A nota foi gravada, mas não foi possível montar a tela de importação.',
                'error',
            );

            return false;
        }

        $this->populateImportarXmlModal($nota);

        if ($this->importarXmlItens === [] || ! $this->importarXmlModalOpen) {
            $this->falharProgressoImportXml(
                'XML sem itens para leitura',
                'Não foi possível carregar os itens do XML na grade.',
                'warning',
            );

            return false;
        }

        return true;
    }

    protected function concluirProgressoImportXml(): bool
    {
        $this->importarXmlImportProgressPercent = 100;
        $this->importarXmlImportProgressLabel = 'Importação concluída';
        $this->importarXmlImportProgressDetail = 'XML carregado com sucesso';
        $this->limparSessaoImportXmlPendente();
        $this->importarXmlImportProgressOpen = false;
        $this->importarXmlImportProgressStep = 0;

        $qtd = count($this->importarXmlItens);
        $this->showImportarXmlAviso(
            'XML importado com sucesso',
            $qtd > 0
                ? "A nota foi importada para o sistema.\n{$qtd} item(ns) carregado(s) na grade."
                : 'A nota foi importada para o sistema.',
            'success',
        );

        return false;
    }

    protected function falharProgressoImportXml(string $titulo, string $mensagem, string $tone = 'error'): void
    {
        $this->limparSessaoImportXmlPendente();
        $this->importarXmlImportProgressOpen = false;
        $this->importarXmlImportProgressStep = 0;
        $this->importarXmlImportProgressPercent = 0;
        $this->showImportarXmlAviso($titulo, $mensagem, $tone);
    }

    protected function limparSessaoImportXmlPendente(): void
    {
        session()->forget([
            'erp_importar_xml_pending',
            'erp_importar_xml_pending_name',
            'erp_importar_xml_parsed_ok',
            'erp_importar_xml_nota_id',
        ]);
    }

    public function carregarXmlImportacao(string $xml): void
    {
        session([
            'erp_importar_xml_pending' => $xml,
            'erp_importar_xml_pending_name' => 'xml-importado.xml',
        ]);

        $this->iniciarProgressoImportXml();
    }

    /**
     * Empresa atual ou nota legada sem empresa. A página de notas usa o mesmo recorte.
     */
    protected function findNotaFornecedorParaLeitura(int $notaId): ?NotaFornecedor
    {
        return NotaFornecedor::query()->whereKey($notaId)->daEmpresa(ErpContext::currentEmpresaId())->first();
    }

    protected function findNotaFornecedorPorChaveNoEscopo(string $chave, ?int $empresaId): ?NotaFornecedor
    {
        if (strlen($chave) !== 44) {
            return null;
        }

        return NotaFornecedor::query()
            ->where('chave', $chave)
            ->daEmpresa($empresaId ?: null)
            ->orderByRaw('empresa_id IS NULL')
            ->first();
    }

    protected function motivoRecusaXmlImportacao(?string $xml): ?string
    {
        $xml = is_string($xml) ? trim($xml) : '';

        if ($xml === '') {
            return null;
        }

        return (new NotaFornecedorDanfeReportService())->motivoRecusaImportacao($xml);
    }

    public function openLerXml(int $notaId, bool $requireAceita = true): void
    {
        $nota = $this->findNotaFornecedorParaLeitura($notaId);

        if (! $nota) {
            $this->flashImportarXml('Nota não encontrada.', '', 'error');

            return;
        }

        if ($requireAceita && ! in_array($nota->status, [NotaFornecedor::STATUS_ACEITA, NotaFornecedor::STATUS_GEROU_COMPRAS], true)) {
            $this->flashImportarXml(
                'Ler XML disponível apenas para notas aceitas',
                'Confirme a nota com F4 | Confirmar (Ciência da Operação) antes de ler o XML.',
                'warning',
            );

            return;
        }

        $empresa = $this->resolveEmpresaAtivaForImportarXml();

        if ($empresa) {
            try {
                if (function_exists('set_time_limit')) {
                    @set_time_limit(120);
                }

                $nota = (new NotaFornecedorXmlDownloadService())->ensureProcNfe($nota, $empresa);
            } catch (FiscalEngineException $exception) {
                if ($exception->sefazCodigo === '596' || str_contains(mb_strtolower($exception->getMessage(), 'UTF-8'), 'prazo de 10 dias')) {
                    $this->notifyImportarXml(
                        'XML completo indisponível (prazo de 10 dias)',
                        $exception->getMessage(),
                        $exception->sefazCodigo,
                        'warning',
                    );
                } else {
                    $this->notifyImportarXml(
                        'Falha ao obter XML da NF-e',
                        $exception->getMessage(),
                        $exception->sefazCodigo,
                    );
                }

                return;
            } catch (\Throwable $exception) {
                $this->notifyImportarXml(
                    'Não foi possível baixar o XML completo',
                    $exception->getMessage(),
                );

                return;
            }
        }

        $recusa = $this->motivoRecusaXmlImportacao($nota->xml);
        if ($recusa !== null) {
            $this->flashImportarXml('NF-e não pode ser importada', $recusa, 'warning');

            return;
        }

        $this->populateImportarXmlModal($nota);
    }

    public function closeImportarXmlModal(): void
    {
        $this->importarXmlFecharConfirmOpen = false;
        $this->importarXmlEmpresaConfirmOpen = false;
        $this->importarXmlEmpresaConfirmNome = '';
        $this->importarXmlEmpresaConfirmCnpj = '';
        $this->importarXmlModalOpen = false;
        $this->importarXmlNotaId = null;
        $this->importarXmlHeader = [];
        $this->importarXmlItens = [];
        $this->importarXmlTotais = [];
        $this->importarXmlItemIndex = null;
        $this->importarXmlTab = 'detalhes';
        $this->importarXmlUpload = null;
        $this->importarXmlCadastroProgressOpen = false;
        $this->importarXmlCadastroProgressFila = [];
        $this->importarXmlImportProgressOpen = false;
        $this->importarXmlImportProgressStep = 0;
        $this->limparSessaoImportXmlPendente();
        $this->closeImportarXmlAviso();
        $this->closePesquisarProdutoXml();
    }

    public function requestCloseImportarXmlModal(): void
    {
        if ($this->importarXmlImportProgressOpen || $this->importarXmlCadastroProgressOpen) {
            return;
        }

        if ($this->importarXmlEmpresaConfirmOpen) {
            $this->cancelarImportXmlOutraEmpresa();

            return;
        }

        if ($this->importarXmlFecharConfirmOpen) {
            $this->importarXmlFecharConfirmOpen = false;

            return;
        }

        if ($this->importarXmlPesquisarOpen) {
            $this->closePesquisarProdutoXml();

            return;
        }

        if ($this->importarXmlItens !== [] && $this->importarXmlNotaId) {
            $this->importarXmlFecharConfirmOpen = true;

            return;
        }

        $this->closeImportarXmlModal();
    }

    public function cancelCloseImportarXmlModal(): void
    {
        $this->importarXmlFecharConfirmOpen = false;
    }

    /**
     * Finaliza a leitura do XML: gera Compra + itens e abre o Lançamento.
     * Se a nota já tiver compra ativa, reabre o Lançamento dessa compra.
     */
    public function finalizarImportarXml(): void
    {
        if (! $this->importarXmlNotaId) {
            $this->flashImportarXml('Nenhuma nota carregada no modal.', '', 'warning');

            return;
        }

        $nota = $this->findNotaFornecedorParaLeitura((int) $this->importarXmlNotaId);

        if (! $nota) {
            $this->closeImportarXmlModal();
            $this->flashImportarXml('Nota não encontrada.', '', 'error');

            return;
        }

        // Nota já gerou compra: segue o fluxo e abre o Lançamento existente.
        if ($nota->status === NotaFornecedor::STATUS_GEROU_COMPRAS) {
            $compraExistente = $nota->compra_id
                ? Compra::query()->find($nota->compra_id)
                : null;

            if ($compraExistente && $compraExistente->status !== Compra::STATUS_CANCELADA) {
                $this->abrirLancamentoAposImportarXml((int) $compraExistente->id);

                return;
            }
        }

        $recusa = $this->motivoRecusaXmlImportacao($nota->xml);
        if ($recusa !== null) {
            $this->flashImportarXml('NF-e não pode ser importada', $recusa, 'warning');

            return;
        }

        if ($this->importarXmlItens === []) {
            $this->flashImportarXml('Não há itens do XML para gerar a compra.', '', 'warning');

            return;
        }

        $cfopInvalido = $this->normalizarTodosCfopImportarXml();

        if ($cfopInvalido !== null) {
            $this->flashImportarXml('CFOP de entrada inválido.', $cfopInvalido, 'warning');

            return;
        }

        foreach (array_keys($this->importarXmlItens) as $index) {
            $this->recalcularLinhaItemXml((int) $index);
        }

        try {
            $compra = (new GerarCompraFromNotaService())->gerar(
                $nota,
                $this->importarXmlItens,
                fn (array $itens): array => $this->materializarCadastrosPendentesXml($itens),
            );
        } catch (DomainException $exception) {
            // Se já existia compra, ainda assim abre o Lançamento.
            $compraExistente = $nota->compra_id
                ? Compra::query()->find($nota->compra_id)
                : null;

            if ($compraExistente && $compraExistente->status !== Compra::STATUS_CANCELADA) {
                $this->abrirLancamentoAposImportarXml((int) $compraExistente->id);

                return;
            }

            $this->flashImportarXml('Não foi possível gerar a compra.', $exception->getMessage(), 'warning');

            return;
        } catch (\Throwable $exception) {
            $tecnico = $exception instanceof \Illuminate\Database\QueryException
                || str_contains($exception->getMessage(), 'SQLSTATE[');

            if (! $tecnico) {
                report($exception);
            }

            $this->flashImportarXml(
                'Erro ao gerar a compra.',
                $this->mensagemAmigavelErroImportarXml($exception, 'gerar a compra e cadastrar os produtos'),
                'error',
            );

            return;
        }

        $this->abrirLancamentoAposImportarXml((int) $compra->id);
    }

    /**
     * Fecha o Importar XML e abre o Lançamento de Compras (sempre).
     */
    protected function abrirLancamentoAposImportarXml(int $compraId): void
    {
        $this->closeImportarXmlModal();

        if (method_exists($this, 'resetTable')) {
            $this->resetTable();
        }

        if (method_exists($this, 'openCompraLancamento')) {
            $this->openCompraLancamento($compraId, 'alterando');

            return;
        }

        $this->redirect(
            CompraResource::getUrl('index').'?abrir_lancamento='.$compraId.'&modo_lancamento=alterando',
            navigate: true,
        );
    }

    public function selectImportarXmlItem(int $index): void
    {
        if ($index < 0 || $index >= count($this->importarXmlItens)) {
            return;
        }

        if ($this->importarXmlDescricaoEditIndex !== null && $this->importarXmlDescricaoEditIndex !== $index) {
            $this->cancelarEdicaoDescricaoXml();
        }

        $this->importarXmlItemIndex = $index;
    }

    public function iniciarEdicaoDescricaoXml(int $index): void
    {
        if ($index < 0 || $index >= count($this->importarXmlItens)) {
            return;
        }

        $item = $this->importarXmlItens[$index] ?? null;

        if (! is_array($item)) {
            return;
        }

        $descricaoSistema = trim((string) ($item['produto_descricao'] ?? ''));
        $descricaoXml = trim((string) ($item['descricao'] ?? ''));
        $descricaoExibir = $descricaoSistema !== '' ? $descricaoSistema : $descricaoXml;

        $this->importarXmlItemIndex = $index;
        $this->importarXmlDescricaoEditIndex = $index;
        $this->importarXmlDescricaoEditValor = $descricaoExibir;
    }

    public function salvarDescricaoItemXml(int $index): void
    {
        if ($this->importarXmlDescricaoEditIndex !== $index) {
            return;
        }

        if ($index < 0 || $index >= count($this->importarXmlItens)) {
            $this->cancelarEdicaoDescricaoXml();

            return;
        }

        $nova = mb_strtoupper(trim($this->importarXmlDescricaoEditValor), 'UTF-8');

        if ($nova === '' || $nova === '—') {
            $this->flashImportarXml(
                'Descrição inválida',
                'Informe uma descrição para o produto.',
                'warning',
            );

            return;
        }

        $itens = $this->importarXmlItens;
        $item = $itens[$index] ?? null;

        if (! is_array($item)) {
            $this->cancelarEdicaoDescricaoXml();

            return;
        }

        $itens[$index]['descricao'] = $nova;

        if (! empty($item['vinculado']) || ! empty($item['product_id'])) {
            $itens[$index]['produto_descricao'] = $nova;
        }

        $this->importarXmlItens = $itens;
        $this->importarXmlDescricaoEditIndex = null;
        $this->importarXmlDescricaoEditValor = '';
    }

    public function cancelarEdicaoDescricaoXml(): void
    {
        $this->importarXmlDescricaoEditIndex = null;
        $this->importarXmlDescricaoEditValor = '';
    }

    public function cadastrarProdutoXmlSelecionado(): void
    {
        $this->atualizarLinhasImportarXml();

        if ($this->importarXmlItemIndex === null) {
            $this->flashImportarXml(
                'Selecione um item da grade',
                'Clique no produto em vermelho antes de cadastrar.',
                'warning',
            );

            return;
        }

        $index = $this->importarXmlItemIndex;
        $item = $this->importarXmlItens[$index] ?? null;

        if (! is_array($item)) {
            $this->flashImportarXml('Item não encontrado.', '', 'error');

            return;
        }

        if (($item['vinculado'] ?? false) === true) {
            $this->flashImportarXml(
                'Produto já vinculado',
                'Este item já possui cadastro/vínculo. Use Desvincular se precisar alterar.',
                'warning',
            );

            return;
        }

        $cnpj = preg_replace('/\D/', '', (string) ($this->importarXmlHeader['cnpj'] ?? '')) ?? '';
        $matcher = new NotaFornecedorXmlProdutoMatcher();
        $existente = $matcher->findExistingForItem($item, $cnpj);

        if ($existente instanceof Product) {
            $this->aplicarProdutoNoItemXml($index, $existente);
            $this->atualizarLinhasImportarXml([$index]);

            $this->flashImportarXml(
                'Produto já cadastrado',
                'O item foi vinculado ao produto '.$existente->codigo.' — '.$existente->descricao.'.',
                'success',
            );

            return;
        }

        $fornecedor = $matcher->resolveFornecedorByCnpj($cnpj);
        $preco = $this->custoUnitarioItemXml($item);

        NotaFornecedorProductPrefill::store([
            'item_index' => $index,
            'cnpj' => $cnpj,
            'person_id' => $fornecedor?->id,
            'codigo_fornecedor' => (string) ($item['codigo'] ?? ''),
            'ean' => (string) ($item['ean'] ?? ''),
            'descricao' => (string) ($item['descricao'] ?? ''),
            'ncm' => (string) ($item['ncm'] ?? ''),
            'unidade' => (string) ($item['und'] ?? 'UN'),
            'preco' => $preco,
        ]);

        ErpScreen::set('Cadastro de Produtos');
        $this->overlayProductOpen = true;
    }

    public function cadastrarTodosProdutosXml(): void
    {
        $this->atualizarLinhasImportarXml();

        if ($this->importarXmlCadastroProgressOpen) {
            return;
        }

        if ($this->importarXmlItens === []) {
            $this->showImportarXmlAviso(
                'Nenhum item para cadastrar',
                'Carregue um XML com itens antes de usar Cadastrar Todos.',
                'warning',
            );

            return;
        }

        $fila = [];

        foreach ($this->importarXmlItens as $index => $item) {
            if (is_array($item) && ($item['vinculado'] ?? false) !== true) {
                $fila[] = (int) $index;
            }
        }

        if ($fila === []) {
            $total = count($this->importarXmlItens);
            $vinculados = collect($this->importarXmlItens)
                ->filter(fn ($row) => is_array($row) && ($row['vinculado'] ?? false) === true)
                ->count();

            $this->showImportarXmlAviso(
                'Todos os itens já estão vinculados',
                $vinculados > 0
                    ? "{$vinculados} de {$total} item(ns) já possuem produto.\nNada novo será cadastrado."
                    : 'Não há itens pendentes de vínculo.',
                'info',
            );

            return;
        }

        $cnpj = preg_replace('/\D/', '', (string) ($this->importarXmlHeader['cnpj'] ?? '')) ?? '';

        try {
            $existentes = (new NotaFornecedorXmlProdutoMatcher())->findExistingForIndices(
                $this->importarXmlItens,
                $fila,
                $cnpj,
            );
        } catch (\Throwable $exception) {
            $this->flashImportarXml(
                'Falha ao cadastrar os itens',
                $this->mensagemAmigavelErroImportarXml($exception, 'verificar os produtos'),
                'error',
            );

            return;
        }

        $itens = $this->importarXmlItens;
        $unidades = Product::unidades();
        $cadastrados = 0;
        $jaExistentes = 0;
        $avisos = [];

        foreach ($fila as $index) {
            $item = $itens[$index] ?? null;

            if (! is_array($item) || ($item['vinculado'] ?? false) === true) {
                continue;
            }

            $existente = $existentes[$index] ?? null;

            if ($existente instanceof Product) {
                $itens[$index] = $this->vincularItemXmlAoProduto($item, $existente, $unidades);
                $jaExistentes++;
                $avisos[] = $existente->codigo.' — '.$existente->descricao;

                continue;
            }

            $itens[$index] = $this->marcarItemXmlParaCadastro($item);
            $cadastrados++;
        }

        $this->importarXmlItens = $itens;
        $this->atualizarLinhasImportarXml($fila);
        $this->importarXmlCadastroProgressCadastrados = $cadastrados;
        $this->importarXmlCadastroProgressJaExistentes = $jaExistentes;
        $this->importarXmlCadastroProgressAvisos = $avisos;
        $this->finalizarCadastroTodosProgresso();
    }

    protected function finalizarCadastroTodosProgresso(): void
    {
        $cadastrados = $this->importarXmlCadastroProgressCadastrados;
        $jaExistentes = $this->importarXmlCadastroProgressJaExistentes;
        $avisos = $this->importarXmlCadastroProgressAvisos;

        $this->importarXmlCadastroProgressPercent = 100;
        $this->importarXmlCadastroProgressLabel = 'Concluído';
        $this->importarXmlCadastroProgressDetail = "{$cadastrados} para cadastrar, {$jaExistentes} já existia(m)";
        $this->importarXmlCadastroProgressOpen = false;
        $this->importarXmlCadastroProgressFila = [];

        $linhas = [];

        if ($cadastrados > 0) {
            $linhas[] = "{$cadastrados} produto(s) serão cadastrados ao finalizar.";
        }

        if ($jaExistentes > 0) {
            $linhas[] = "{$jaExistentes} produto(s) já existia(m) e foram associados:";
            foreach (array_slice($avisos, 0, 8) as $aviso) {
                $linhas[] = '• '.$aviso;
            }
            if (count($avisos) > 8) {
                $linhas[] = '…';
            }
        }

        if ($linhas === []) {
            $this->showImportarXmlAviso(
                'Nada a cadastrar',
                'Não há itens pendentes de vínculo.',
                'info',
            );

            return;
        }

        $tone = $jaExistentes > 0 && $cadastrados === 0 ? 'warning' : 'info';
        $titulo = $cadastrados > 0
            ? 'Cadastro automático concluído'
            : 'Produtos já cadastrados';

        $this->showImportarXmlAviso($titulo, implode("\n", $linhas), $tone);
    }

    public function showImportarXmlAviso(string $titulo, string $mensagem, string $tone = 'info'): void
    {
        $this->importarXmlAvisoTitulo = $titulo;
        $this->importarXmlAvisoMensagem = $mensagem;
        $this->importarXmlAvisoTone = in_array($tone, ['info', 'warning', 'success', 'error'], true) ? $tone : 'info';
        $this->importarXmlAvisoOpen = true;
    }

    /**
     * Encerra a requisição sem redesenhar a grade: o navegador atualiza só as linhas indicadas.
     *
     * @param  list<int>  $indices
     */
    protected function atualizarLinhasImportarXml(array $indices = []): void
    {
        $this->skipRender();

        if ($indices !== []) {
            $this->dispatch('erp-nf-xml-linhas', indices: array_values(array_unique(array_map('intval', $indices))));
        }
    }

    public function closeImportarXmlAviso(): void
    {
        $this->importarXmlAvisoOpen = false;
        $this->importarXmlAvisoTitulo = '';
        $this->importarXmlAvisoMensagem = '';
        $this->importarXmlAvisoTone = 'info';
    }

    /**
     * Custo por unidade de estoque (vUnCom ÷ Qtd. Unid.), com o vUnCom original do XML.
     * Sem vUnCom (grade antiga): vProd ÷ Qtd. Emb., pois o Pr. Unitário da grade tem só 3 casas.
     *
     * @param  array<string, mixed>  $item
     */
    protected function custoUnitarioItemXml(array $item): float
    {
        $unid = BrDecimal::parse((string) ($item['qtd_unid'] ?? '1'), 3);
        if ($unid <= 0) {
            $unid = 1.0;
        }

        $emb = BrDecimal::parse((string) ($item['qtd_emb'] ?? '0'), 3);
        $valorTotal = BrDecimal::parse((string) ($item['valor_total'] ?? '0'), 2);

        $valores = ItemXmlValorComercial::resolver(
            $emb,
            $unid,
            (float) ($item['v_un_com'] ?? 0),
            (float) ($item['q_com'] ?? 0),
            BrDecimal::parse((string) ($item['v_prod'] ?? $item['valor_total'] ?? '0'), 2),
        );

        if ($valores !== null) {
            return round($valores['custo'], 4);
        }

        $precoEmb = $emb > 0 && $valorTotal > 0
            ? $valorTotal / $emb
            : BrDecimal::parse((string) ($item['prc_unitario'] ?? '0'), 4);

        return round($precoEmb / $unid, 4);
    }

    /**
     * @param  array<string, mixed>  $item
     */
    protected function criarProdutoAutomaticoDoItemXml(array $item, ?Person $fornecedor, ?Empresa $empresa): Product
    {
        $defaults = ErpProductFormPage::defaultProductFormData($empresa);
        $preco = $this->custoUnitarioItemXml($item);
        $precoVenda = BrDecimal::parse((string) ($item['pr_venda'] ?? '0'), 3);
        $ean = preg_replace('/\D/', '', (string) ($item['ean'] ?? '')) ?? '';
        $ncm = preg_replace('/\D/', '', (string) ($item['ncm'] ?? '')) ?? '';
        $cest = preg_replace('/\D/', '', (string) ($item['cest'] ?? '')) ?? '';
        $unidade = mb_strtoupper(trim((string) ($item['und'] ?? 'UN')), 'UTF-8');
        $descricao = mb_strtoupper(trim((string) ($item['descricao'] ?? '')), 'UTF-8');
        $referencia = trim((string) ($item['codigo'] ?? ''));
        $grupo = trim((string) ($item['grupo'] ?? ''));

        if ($unidade === '' || $unidade === 'UND') {
            $unidade = 'UN';
        }

        if ($descricao === '' || $descricao === '—') {
            $descricao = 'PRODUTO XML '.($referencia !== '' && $referencia !== '—' ? $referencia : Product::nextCodigo());
        }

        if ($grupo === '') {
            $grupo = trim((string) ($defaults['grupo'] ?? ''));

            if ($grupo === '') {
                $grupo = 'DIVERSOS';
            }
        }

        $payload = array_merge($defaults, [
            'codigo' => Product::nextCodigo(),
            'descricao' => $descricao,
            'grupo' => $grupo,
            'unidade' => $unidade,
            'referencia' => $referencia !== '' && $referencia !== '—' ? $referencia : null,
            'codigo_barras' => strlen($ean) >= 8 ? $ean : null,
            'ncm' => strlen($ncm) >= 8 ? substr($ncm, 0, 8) : ($defaults['ncm'] ?? '00000000'),
            'cest' => strlen($cest) >= 7 ? substr($cest, 0, 7) : ($defaults['cest'] ?? null),
            'preco_compra' => $preco,
            'preco_custo' => $preco,
            'ult_compra' => $preco,
            'preco_venda' => $precoVenda,
            'ult_fornecedor_id' => $fornecedor?->id,
            'ativo' => true,
        ]);

        if (($item['tem_st'] ?? false) === true) {
            $cfopXml = (new CfopEntradaResolver())->normalize((string) ($item['cfop_xml'] ?? ''));
            $cfopInternoDefault = trim((string) ($empresa?->param_imp_cfop_venda ?? ($defaults['cfop_interno'] ?? '5102')));
            $cfopExternoDefault = trim((string) ($empresa?->param_imp_cfop_externo ?? ($defaults['cfop_externo'] ?? '6102')));

            if (strlen($cfopXml) === 4 && str_starts_with($cfopXml, '5')) {
                $payload['cfop_interno'] = $cfopXml;
            } else {
                $payload['cfop_interno'] = $cfopInternoDefault !== '' ? $cfopInternoDefault : '5102';
            }

            if (strlen($cfopXml) === 4 && str_starts_with($cfopXml, '6')) {
                $payload['cfop_externo'] = $cfopXml;
            } else {
                $payload['cfop_externo'] = $cfopExternoDefault !== '' ? $cfopExternoDefault : '6102';
            }
        }

        // Campos vazios do formulário-padrão (ex.: dimensões '') viram NULL/default da coluna.
        return Product::query()->create(ProductPayloadSanitizer::paraBanco($payload));
    }

    /**
     * Mensagem curta para o usuário; o detalhe técnico (SQL) fica só no log.
     */
    protected function mensagemAmigavelErroImportarXml(\Throwable $exception, string $acao): string
    {
        $tecnico = $exception instanceof \Illuminate\Database\QueryException
            || str_contains($exception->getMessage(), 'SQLSTATE[');

        if (! $tecnico) {
            return $exception->getMessage();
        }

        report($exception);

        return "Não foi possível {$acao} por um erro nos dados. Nada foi gravado; "
            .'confira os dados do XML e tente novamente. O detalhe técnico foi registrado no log do sistema.';
    }

    public function openPesquisarProdutoXml(): void
    {
        if ($this->importarXmlItemIndex === null) {
            $this->flashImportarXml(
                'Selecione um item da grade',
                'Clique no item antes de pesquisar o produto.',
                'warning',
            );

            return;
        }

        $item = $this->importarXmlItens[$this->importarXmlItemIndex] ?? null;
        $termo = is_array($item)
            ? trim((string) ($item['descricao'] ?? $item['codigo'] ?? ''))
            : '';

        $this->importarXmlPesquisarOpen = true;
        $this->importarXmlPesquisarTermo = $termo;
        $this->importarXmlPesquisarIndex = null;
        $this->refreshPesquisarProdutoXml();
    }

    public function closePesquisarProdutoXml(): void
    {
        $this->importarXmlPesquisarOpen = false;
        $this->importarXmlPesquisarTermo = '';
        $this->importarXmlPesquisarResultados = [];
        $this->importarXmlPesquisarIndex = null;
    }

    public function updatedImportarXmlPesquisarTermo(): void
    {
        $this->refreshPesquisarProdutoXml();
    }

    public function refreshPesquisarProdutoXml(): void
    {
        $this->importarXmlPesquisarResultados = $this->consultarProdutosPesquisaXml($this->importarXmlPesquisarTermo);
        $this->importarXmlPesquisarIndex = $this->importarXmlPesquisarResultados !== [] ? 0 : null;
    }

    /**
     * Pesquisa de produtos sem re-renderizar a grade do modal (resultado vai direto ao navegador).
     *
     * @return list<array<string, mixed>>
     */
    #[Renderless]
    public function buscarProdutosPesquisaXml(string $termo): array
    {
        if (! $this->importarXmlModalOpen) {
            return [];
        }

        return $this->consultarProdutosPesquisaXml($termo);
    }

    public function vincularProdutoPesquisaXml(int $productId, ?int $itemIndex = null): bool
    {
        $this->atualizarLinhasImportarXml();
        $itemIndex ??= $this->importarXmlItemIndex;

        if ($itemIndex === null || ! is_array($this->importarXmlItens[$itemIndex] ?? null)) {
            $this->flashImportarXml('Selecione um item da grade', 'Clique no item antes de pesquisar o produto.', 'warning');

            return false;
        }

        $product = Product::query()->where('ativo', true)->find($productId);

        if (! $product) {
            $this->flashImportarXml('Produto não encontrado.', '', 'error');

            return false;
        }

        $this->aplicarProdutoNoItemXml($itemIndex, $product);
        $this->atualizarLinhasImportarXml([$itemIndex]);

        $this->flashImportarXml(
            'Produto vinculado',
            $product->codigo.' — '.$product->descricao,
            'success',
        );

        return true;
    }

    /**
     * @return list<array<string, mixed>>
     */
    protected function consultarProdutosPesquisaXml(string $termo): array
    {
        $termo = trim($termo);

        if (mb_strlen($termo) < 2) {
            return [];
        }

        $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $termo).'%';

        return Product::query()
            ->where('ativo', true)
            ->where(function ($query) use ($like, $termo): void {
                $query->where('codigo', 'like', $like)
                    ->orWhere('descricao', 'like', $like)
                    ->orWhere('referencia', 'like', $like)
                    ->orWhere('codigo_barras', 'like', $like)
                    ->orWhere('codigo_barras_caixa', 'like', $like);

                if (ctype_digit(preg_replace('/\D/', '', $termo) ?? '')) {
                    $digits = preg_replace('/\D/', '', $termo) ?? '';
                    if (strlen($digits) >= 8) {
                        $query->orWhere('codigo_barras', $digits)
                            ->orWhere('codigo_barras_caixa', $digits);
                    }
                }
            })
            ->orderBy('descricao')
            ->limit(50)
            ->get(['id', 'codigo', 'descricao', 'referencia', 'preco_venda', 'estoque', 'grupo'])
            ->map(static fn (Product $p): array => [
                'id' => (int) $p->id,
                'codigo' => (string) $p->codigo,
                'descricao' => (string) $p->descricao,
                'referencia' => (string) ($p->referencia ?? ''),
                'preco_venda' => number_format((float) ($p->preco_venda ?? 0), 3, ',', '.'),
                'estoque' => (string) ($p->estoque ?? '0'),
                'grupo' => (string) ($p->grupo ?? ''),
            ])
            ->all();
    }

    public function selectPesquisarProdutoXml(int $index): void
    {
        if ($index < 0 || $index >= count($this->importarXmlPesquisarResultados)) {
            return;
        }

        $this->importarXmlPesquisarIndex = $index;
    }

    public function confirmPesquisarProdutoXml(): void
    {
        $index = $this->importarXmlPesquisarIndex;
        $itemIndex = $this->importarXmlItemIndex;

        if ($index === null || $itemIndex === null) {
            $this->flashImportarXml('Selecione um produto na lista.', '', 'warning');

            return;
        }

        $row = $this->importarXmlPesquisarResultados[$index] ?? null;
        $product = isset($row['id']) ? Product::query()->find((int) $row['id']) : null;

        if (! $product) {
            $this->flashImportarXml('Produto não encontrado.', '', 'error');

            return;
        }

        $this->aplicarProdutoNoItemXml($itemIndex, $product);
        $this->closePesquisarProdutoXml();

        $this->flashImportarXml(
            'Produto vinculado',
            $product->codigo.' — '.$product->descricao,
            'success',
        );
    }

    public function desvincularProdutoXmlSelecionado(): void
    {
        $this->atualizarLinhasImportarXml();

        if ($this->importarXmlItemIndex === null) {
            $this->flashImportarXml('Selecione um item da grade', '', 'warning');

            return;
        }

        $this->limparVinculoItemXml($this->importarXmlItemIndex);
        $this->atualizarLinhasImportarXml([$this->importarXmlItemIndex]);

        $this->flashImportarXml('Item desvinculado', '', 'success');
    }

    public function desvincularTodosProdutosXml(): void
    {
        $qtd = 0;
        $afetados = [];

        foreach (array_keys($this->importarXmlItens) as $index) {
            if (($this->importarXmlItens[$index]['vinculado'] ?? false) === true) {
                $this->limparVinculoItemXml((int) $index);
                $afetados[] = (int) $index;
                $qtd++;
            }
        }

        $this->atualizarLinhasImportarXml($afetados);

        $this->flashImportarXml(
            $qtd > 0 ? "{$qtd} item(ns) desvinculado(s)" : 'Nenhum vínculo para remover',
            '',
            'success',
        );
    }

    public function aplicarGrupoXmlSelecionado(): void
    {
        if ($this->importarXmlItemIndex === null) {
            $this->flashImportarXml(
                'Selecione um item da grade',
                'Escolha o item com o grupo desejado e clique em Grupo para aplicar a todos.',
                'warning',
            );

            return;
        }

        $grupo = trim((string) ($this->importarXmlItens[$this->importarXmlItemIndex]['grupo'] ?? ''));

        if ($grupo === '') {
            $this->flashImportarXml(
                'Informe o grupo no item selecionado',
                'Selecione um grupo na coluna Grupo e depois clique em Grupo para replicar.',
                'warning',
            );

            return;
        }

        $itens = $this->importarXmlItens;

        foreach ($itens as $index => $item) {
            $itens[$index]['grupo'] = $grupo;
        }

        $this->importarXmlItens = $itens;

        $this->flashImportarXml('Grupo aplicado a todos os itens', $grupo, 'success');
    }

    protected function limparVinculoItemXml(int $index): void
    {
        $item = $this->importarXmlItens[$index] ?? null;

        if (! is_array($item)) {
            return;
        }

        $itens = $this->importarXmlItens;
        $itens[$index]['vinculado'] = false;
        $itens[$index]['cadastro_pendente'] = false;
        $itens[$index]['product_id'] = null;
        $itens[$index]['produto_codigo'] = null;
        $itens[$index]['produto_descricao'] = null;
        $this->importarXmlItens = $itens;
    }

    public function closeProductOverlay(): void
    {
        $this->atualizarLinhasImportarXml();

        if (! $this->overlayProductOpen) {
            return;
        }

        $this->overlayProductOpen = false;
        NotaFornecedorProductPrefill::forget();
        ErpScreen::set($this->importarXmlScreenTitle());
    }

    public function applyOverlayProdutoXmlSaved(
        int $itemIndex,
        int $produtoId,
        string $produtoCodigo = '',
        string $produtoDescricao = '',
        string $produtoGrupo = '',
        string $produtoPrecoVenda = '',
    ): void {
        $this->atualizarLinhasImportarXml();
        $this->overlayProductOpen = false;
        ErpScreen::set($this->importarXmlScreenTitle());

        if ($itemIndex < 0 || $itemIndex >= count($this->importarXmlItens) || $produtoId <= 0) {
            return;
        }

        $this->atualizarLinhasImportarXml([$itemIndex]);

        $product = Product::query()->find($produtoId);

        if ($product) {
            $this->aplicarProdutoNoItemXml($itemIndex, $product);

            return;
        }

        $itens = $this->importarXmlItens;
        $itens[$itemIndex]['vinculado'] = true;
        $itens[$itemIndex]['product_id'] = $produtoId;
        $itens[$itemIndex]['produto_codigo'] = $produtoCodigo;
        $itens[$itemIndex]['produto_descricao'] = $produtoDescricao;
        $itens[$itemIndex]['grupo'] = $produtoGrupo;
        if ($produtoPrecoVenda !== '') {
            $itens[$itemIndex]['pr_venda'] = number_format(BrDecimal::parse($produtoPrecoVenda, 3), 3, ',', '.');
        }
        $this->importarXmlItens = $itens;
        $this->importarXmlItemIndex = $itemIndex;
    }

    public function setImportarXmlTab(string $tab): void
    {
        $this->importarXmlTab = in_array($tab, ['detalhes', 'totais'], true) ? $tab : 'detalhes';
    }

    public function normalizarCfopItemXml(int $index): void
    {
        if (! isset($this->importarXmlItens[$index])) {
            return;
        }

        $resolver = new CfopEntradaResolver();
        $fallback = trim((string) ($this->resolveEmpresaAtivaForImportarXml()?->param_imp_cfop_compra ?? '1102'));
        $temSt = ($this->importarXmlItens[$index]['tem_st'] ?? false) === true;
        $origem = (string) ($this->importarXmlItens[$index]['cfop_xml'] ?? $this->importarXmlItens[$index]['cfop'] ?? '');
        $entrada = $resolver->resolveParaItem($origem, $fallback, $temSt);

        $this->importarXmlItens[$index]['cfop'] = $entrada;

        if ($index === 0 || ($this->importarXmlHeader['cfop'] ?? '') === '—') {
            $this->importarXmlHeader['cfop'] = $entrada !== '' ? $entrada : '—';
        }
    }

    public function selecionarCfopXml(string $codigo, ?int $itemIndex = null): void
    {
        $this->aplicarCfopCodigoXml($codigo, $itemIndex);
    }

    public function selecionarCampoItemXml(string $campo, string $valor, int $itemIndex): void
    {
        if (! isset($this->importarXmlItens[$itemIndex])) {
            return;
        }

        if (! in_array($campo, ['grupo', 'und'], true)) {
            return;
        }

        $this->importarXmlItens[$itemIndex][$campo] = trim($valor);
    }

    public function recalcularQtdTotalItemXml(int $index): void
    {
        $this->recalcularLinhaItemXml($index);
    }

    public function recalcularLinhaItemXml(int $index): void
    {
        if (! isset($this->importarXmlItens[$index])) {
            return;
        }

        $emb = BrDecimal::parse((string) ($this->importarXmlItens[$index]['qtd_emb'] ?? '0'), 3);
        $unid = BrDecimal::parse((string) ($this->importarXmlItens[$index]['qtd_unid'] ?? '0'), 3);
        $preco = BrDecimal::parse((string) ($this->importarXmlItens[$index]['prc_unitario'] ?? '0'), 4);

        if ($emb < 0) {
            $emb = 0.0;
        }

        if ($unid <= 0) {
            $unid = 1.0;
        }

        if ($preco < 0) {
            $preco = 0.0;
        }

        $totalQtd = round($emb * $unid, 3);

        $this->importarXmlItens[$index]['qtd_emb'] = number_format($emb, 3, ',', '.');
        $this->importarXmlItens[$index]['qtd_unid'] = number_format($unid, 3, ',', '.');
        $this->importarXmlItens[$index]['qtd_total'] = number_format($totalQtd, 3, ',', '.');
        $this->importarXmlItens[$index]['prc_unitario'] = number_format($preco, 3, ',', '.');

        $valores = ItemXmlValorComercial::resolver(
            $emb,
            $unid,
            (float) ($this->importarXmlItens[$index]['v_un_com'] ?? 0),
            (float) ($this->importarXmlItens[$index]['q_com'] ?? 0),
            BrDecimal::parse((string) ($this->importarXmlItens[$index]['v_prod'] ?? $this->importarXmlItens[$index]['valor_total'] ?? '0'), 2),
        );
        if ($valores !== null) {
            $this->importarXmlItens[$index]['valor_total'] = number_format($valores['total'], 2, ',', '.');
        }
        // Pr. Venda não é recalculado aqui (custo unitário = prc ÷ qtd_unid fica no custo ao gerar/cadastrar).
    }

    public function aplicarCfopXmlSelecionado(): void
    {
        if ($this->importarXmlItemIndex === null) {
            $this->showImportarXmlAviso(
                'Selecione um item da grade',
                'Escolha o item com o CFOP desejado e clique em Aplicar CFOP.',
                'warning',
            );

            return;
        }

        $resolver = new CfopEntradaResolver();
        $cfop = $resolver->normalize(trim((string) ($this->importarXmlItens[$this->importarXmlItemIndex]['cfop'] ?? '')));

        if (! $resolver->isEntrada($cfop)) {
            $this->showImportarXmlAviso(
                'CFOP de entrada inválido no item selecionado',
                'Informe um CFOP iniciado em 1, 2 ou 3 antes de aplicar a todos.',
                'warning',
            );

            return;
        }

        $this->aplicarCfopCodigoXml($cfop, null, aplicarTodos: true);

        $this->showImportarXmlAviso(
            'CFOP aplicado a todos os itens',
            $cfop,
            'success',
        );
    }

    public function aplicarCfopHeaderEmTodosXml(): void
    {
        $resolver = new CfopEntradaResolver();
        $cfop = $resolver->normalize(trim((string) ($this->importarXmlHeader['cfop'] ?? '')));

        if (! $resolver->isEntrada($cfop) || $this->importarXmlItens === []) {
            $this->showImportarXmlAviso(
                'Informe um CFOP de entrada',
                'Escolha um CFOP na lista e depois aplique a todos.',
                'warning',
            );

            return;
        }

        $this->aplicarCfopCodigoXml($cfop, null, aplicarTodos: true);

        $this->showImportarXmlAviso(
            'CFOP aplicado a todos os itens',
            $cfop,
            'success',
        );
    }

    protected function aplicarCfopCodigoXml(string $codigo, ?int $itemIndex = null, bool $aplicarTodos = false): void
    {
        $resolver = new CfopEntradaResolver();
        $codigo = $resolver->normalize($codigo);

        if (! $resolver->isEntrada($codigo)) {
            return;
        }

        if ($aplicarTodos) {
            $itens = $this->importarXmlItens;

            foreach ($itens as $i => $item) {
                $itens[$i]['cfop'] = $codigo;
            }

            $this->importarXmlItens = $itens;
            $this->importarXmlHeader['cfop'] = $codigo;

            return;
        }

        if ($itemIndex !== null && isset($this->importarXmlItens[$itemIndex])) {
            $this->importarXmlItens[$itemIndex]['cfop'] = $codigo;
            $this->importarXmlItemIndex = $itemIndex;

            // Cabeçalho só acompanha o 1º item (ou quando ainda vazio).
            if ($itemIndex === 0 || ($this->importarXmlHeader['cfop'] ?? '') === '—') {
                $this->importarXmlHeader['cfop'] = $codigo;
            }

            return;
        }

        $this->importarXmlHeader['cfop'] = $codigo;
    }

    /**
     * Normaliza CFOPs dos itens para entrada (1/2/3). Retorna mensagem de erro ou null.
     */
    protected function normalizarTodosCfopImportarXml(): ?string
    {
        $resolver = new CfopEntradaResolver();
        $itens = $this->importarXmlItens;

        foreach ($itens as $index => $item) {
            $entrada = $resolver->normalize((string) ($item['cfop'] ?? ''));
            $itens[$index]['cfop'] = $entrada;

            if (! $resolver->isEntrada($entrada)) {
                $linha = $index + 1;
                $informado = trim((string) ($item['cfop'] ?? ''));

                return "Item {$linha}: informe um CFOP de entrada (iniciado em 1, 2 ou 3)"
                    .($informado !== '' ? " — informado: {$informado}." : '.');
            }
        }

        $this->importarXmlItens = $itens;

        if ($itens !== []) {
            $primeiro = (string) ($itens[0]['cfop'] ?? '');
            $this->importarXmlHeader['cfop'] = $primeiro !== '' ? $primeiro : '—';
        }

        return null;
    }

    #[Computed]
    public function productOverlayUrl(): string
    {
        return ProductResource::getUrl('create').'?nota_fornecedor=1';
    }

    protected function aplicarProdutoNoItemXml(int $index, Product $product): void
    {
        $item = $this->importarXmlItens[$index] ?? null;

        if (! is_array($item)) {
            return;
        }

        $itens = $this->importarXmlItens;
        $itens[$index] = $this->vincularItemXmlAoProduto($item, $product, Product::unidades());
        $this->importarXmlItens = $itens;
        $this->importarXmlItemIndex = $index;
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string, string>  $unidadesCadastradas
     * @return array<string, mixed>
     */
    protected function vincularItemXmlAoProduto(array $item, Product $product, array $unidadesCadastradas): array
    {
        $item['vinculado'] = true;
        $item['cadastro_pendente'] = false;
        $item['product_id'] = (int) $product->id;
        $item['produto_codigo'] = (string) $product->codigo;
        $item['produto_descricao'] = (string) $product->descricao;
        $item['grupo'] = filled($product->grupo) ? (string) $product->grupo : '';
        $item['pr_venda'] = '0,000';
        $unidadeProduto = mb_strtoupper(trim((string) ($product->unidade ?? '')), 'UTF-8');

        if ($unidadeProduto !== '' && array_key_exists($unidadeProduto, $unidadesCadastradas)) {
            $item['und'] = $unidadeProduto;
        } else {
            $undXml = mb_strtoupper(trim((string) ($item['und'] ?? '')), 'UTF-8');
            $item['und'] = ($undXml !== '' && array_key_exists($undXml, $unidadesCadastradas))
                ? $undXml
                : '';
        }

        return $item;
    }

    protected function marcarItemParaCadastroXml(int $index): void
    {
        $item = $this->importarXmlItens[$index] ?? null;

        if (! is_array($item)) {
            return;
        }

        $itens = $this->importarXmlItens;
        $itens[$index] = $this->marcarItemXmlParaCadastro($item);
        $this->importarXmlItens = $itens;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    protected function marcarItemXmlParaCadastro(array $item): array
    {
        $descricao = trim((string) ($item['descricao'] ?? ''));
        $grupo = trim((string) ($item['grupo'] ?? ''));
        $item['vinculado'] = true;
        $item['cadastro_pendente'] = true;
        $item['product_id'] = null;
        $item['produto_codigo'] = null;
        $item['produto_descricao'] = $descricao !== '' && $descricao !== '—' ? $descricao : null;

        if ($grupo === '') {
            $item['grupo'] = 'DIVERSOS';
        }

        return $item;
    }

    /**
     * @param  list<array<string, mixed>>  $itens
     * @return list<array<string, mixed>>
     */
    protected function materializarCadastrosPendentesXml(array $itens): array
    {
        $cnpj = preg_replace('/\D/', '', (string) ($this->importarXmlHeader['cnpj'] ?? '')) ?? '';
        $fornecedor = (new NotaFornecedorXmlProdutoMatcher())->resolveFornecedorByCnpj($cnpj);
        $empresa = $this->resolveEmpresaAtivaForImportarXml();
        $matcher = new NotaFornecedorXmlProdutoMatcher();

        foreach ($itens as $index => $item) {
            if (empty($item['cadastro_pendente']) || ! empty($item['product_id'])) {
                continue;
            }

            // Item repetido no mesmo XML (mesmo EAN/código) reaproveita o produto recém-criado:
            // evita cadastro duplicado. Roda dentro da transação da compra (tudo ou nada).
            $produto = $matcher->findExistingForItem($item, $cnpj)
                ?? $this->criarProdutoAutomaticoDoItemXml($item, $fornecedor, $empresa);
            $itens[$index]['vinculado'] = true;
            $itens[$index]['cadastro_pendente'] = false;
            $itens[$index]['product_id'] = (int) $produto->id;
            $itens[$index]['produto_codigo'] = (string) $produto->codigo;
            $itens[$index]['produto_descricao'] = (string) $produto->descricao;
        }

        return $itens;
    }

    protected function populateImportarXmlModal(NotaFornecedor $nota): void
    {
        $nota->refresh();
        $xml = (new NotaFornecedorDanfeReportService())->resolveXml($nota);
        $parsed = filled($xml) ? (new NotaFornecedorDanfeReportService())->parseXml((string) $xml) : null;

        if ($parsed === null || ($parsed['itens'] ?? []) === []) {
            $this->notifyImportarXml(
                'XML sem itens para leitura',
                'O XML completo desta NF-e ainda não está disponível. '
                .'Confirme a nota (F4) dentro do prazo de 10 dias, solicite o procNFe ao fornecedor '
                .'ou use Buscar XML para carregar o arquivo.',
                null,
                'warning',
            );

            return;
        }

        $emitente = $parsed['emitente'] ?? [];
        $cfopResolver = new CfopEntradaResolver();
        $cfopFallback = trim((string) ($this->resolveEmpresaAtivaForImportarXml()?->param_imp_cfop_compra ?? '1102'));
        $primeiroItem = $parsed['itens'][0] ?? [];
        $primeiroTemSt = ($primeiroItem['tem_st'] ?? false) === true;
        $cfop = $cfopResolver->resolveParaItem(
            (string) (($primeiroItem['cfop'] ?? '') ?: ''),
            $cfopFallback,
            $primeiroTemSt,
        );
        $cnpjFornecedor = (string) ($nota->cnpj ?: ($emitente['cnpj'] ?? ''));

        $cadastro = (new NotaFornecedorFornecedorCadastro())->preview([...$emitente, 'cnpj' => $cnpjFornecedor]);

        $this->importarXmlNotaId = (int) $nota->id;
        $chaveNota = preg_replace('/\D/', '', (string) $nota->chave) ?? '';
        if (strlen($chaveNota) !== 44) {
            $chaveNota = preg_replace('/\D/', '', (string) ($parsed['chave'] ?? '')) ?? '';
        }

        $totaisParsed = $parsed['totais'] ?? [];
        $notaTemSt = $primeiroTemSt
            || collect($parsed['itens'] ?? [])->contains(fn ($row) => ($row['tem_st'] ?? false) === true)
            || BrDecimal::parse((string) ($totaisParsed['total_st'] ?? '0'), 2) > 0
            || BrDecimal::parse((string) ($totaisParsed['base_st'] ?? '0'), 2) > 0;

        $this->importarXmlHeader = [
            'chave' => $chaveNota,
            'data_entrada' => $nota->data_entrada?->format('d/m/Y') ?? ($parsed['data_entrada'] ?? '—'),
            'data_emissao' => $nota->data_emissao?->format('d/m/Y') ?? ($parsed['data_emissao'] ?? '—'),
            'cfop' => $cfop !== '' ? $cfop : '—',
            'fornecedor' => $nota->nome ?: ($emitente['nome'] ?? '—'),
            'cnpj' => $this->formatCnpjDisplayForImportarXml($cnpjFornecedor),
            'uf' => (string) ($emitente['uf'] ?? '—'),
            'numero' => (string) ($nota->numero ?: ($parsed['numero'] ?? '—')),
            'fornecedor_status' => $cadastro['status'],
            'fornecedor_status_label' => $cadastro['label'],
            'tem_st' => $notaTemSt,
        ];

        $unidadesCadastradas = Product::unidades();

        $itensBase = array_values(array_map(static function (array $item) use ($cfopResolver, $cfopFallback, $unidadesCadastradas): array {
            $preco = number_format(BrDecimal::parse((string) ($item['valor_unit'] ?? '0'), 3), 3, ',', '.');
            // qCom do XML = quantidade comercial da nota → Qtd. Emb.
            $qtdEmbNum = BrDecimal::parse((string) ($item['quant'] ?? '0'), 3);
            $precoNum = BrDecimal::parse((string) ($item['valor_unit'] ?? '0'), 4);
            $qtdUnidNum = 1.0;
            $qtdEmb = number_format($qtdEmbNum, 3, ',', '.');
            $qtdUnid = number_format($qtdUnidNum, 3, ',', '.');
            $qtdTotal = $qtdEmb;
            $cfopXml = (string) ($item['cfop'] ?? '');
            $temSt = ($item['tem_st'] ?? false) === true;
            $valorProdXml = trim((string) ($item['valor_total'] ?? ''));
            $valorTotal = ($valorProdXml !== '' && $valorProdXml !== '—')
                ? $valorProdXml
                : number_format(round($qtdEmbNum * $precoNum, 2), 2, ',', '.');
            $prVenda = '0,000';
            $undXml = mb_strtoupper(trim((string) ($item['un'] ?? '')), 'UTF-8');
            // Só aceita unidade existente no cadastro; senão fica em branco.
            $und = ($undXml !== '' && array_key_exists($undXml, $unidadesCadastradas)) ? $undXml : '';

            return [
                'n_item' => (int) ($item['item'] ?? 0),
                'q_com' => (string) ($item['quant_num'] ?? ''),
                'v_un_com' => (string) ($item['valor_unit_num'] ?? ''),
                'codigo' => (string) ($item['codigo'] ?? '—'),
                'ean' => (string) ($item['ean'] ?? ''),
                'descricao' => (string) ($item['descricao'] ?? '—'),
                'grupo' => '',
                'qtd_emb' => $qtdEmb,
                'qtd_unid' => $qtdUnid,
                'qtd_total' => $qtdTotal,
                'und' => $und,
                'prc_unitario' => $preco,
                'pr_venda' => $prVenda,
                'cfop_xml' => $cfopXml,
                'cfop' => $cfopResolver->resolveParaItem($cfopXml, $cfopFallback, $temSt),
                'ncm' => (string) ($item['ncm'] ?? ''),
                'cest' => (string) ($item['cest'] ?? ''),
                'cst' => (string) ($item['cst'] ?? ''),
                'tipo_icms' => (string) ($item['tipo_icms'] ?? ($temSt ? 'st' : 'normal')),
                'base_icms_st' => (string) ($item['base_icms_st'] ?? '0,00'),
                'valor_icms_st' => (string) ($item['valor_icms_st'] ?? '0,00'),
                'valor_ipi' => (string) ($item['valor_ipi'] ?? '0,00'),
                'valor_pis' => (string) ($item['valor_pis'] ?? '0,00'),
                'valor_cofins' => (string) ($item['valor_cofins'] ?? '0,00'),
                'base_ibs_cbs' => (string) ($item['base_ibs_cbs'] ?? '0,00'),
                'valor_ibs' => (string) ($item['valor_ibs'] ?? '0,00'),
                'valor_cbs' => (string) ($item['valor_cbs'] ?? '0,00'),
                'tem_st' => $temSt,
                'valor_total' => $valorTotal,
                'v_prod' => $valorTotal,
                'vinculado' => false,
                'cadastro_pendente' => false,
                'product_id' => null,
                'produto_codigo' => null,
                'produto_descricao' => null,
            ];
        }, $parsed['itens']));

        $this->importarXmlItens = (new NotaFornecedorXmlProdutoMatcher())->matchItens($itensBase, $cnpjFornecedor);

        if ($nota->id) {
            (new \App\Support\Erp\NotaFornecedor\NotaFornecedorItensSyncService())->sync($nota);
        }

        $this->importarXmlTotais = $parsed['totais'] ?? [];
        $this->importarXmlItemIndex = null;
        $this->importarXmlTab = 'detalhes';
        $this->importarXmlFecharConfirmOpen = false;
        $this->importarXmlModalOpen = true;
    }

    protected function resolveNotaFornecedorFromCompra(Compra $compra): ?NotaFornecedor
    {
        $chave = preg_replace('/\D/', '', (string) $compra->chave_nfe) ?? '';

        $nota = NotaFornecedor::query()
            ->where('compra_id', $compra->id)
            ->first();

        if (! $nota && strlen($chave) === 44) {
            $empresaId = $compra->empresa_id ? (int) $compra->empresa_id : ErpContext::currentEmpresaId();
            $nota = $this->findNotaFornecedorPorChaveNoEscopo($chave, $empresaId);
        }

        if ($nota) {
            if ((int) ($nota->compra_id ?? 0) !== (int) $compra->id) {
                $nota->forceFill(['compra_id' => $compra->id])->saveQuietly();
            }

            if ($nota->status === NotaFornecedor::STATUS_PENDENTE) {
                $nota->forceFill(['status' => NotaFornecedor::STATUS_ACEITA])->saveQuietly();
            }

            return $nota->fresh() ?? $nota;
        }

        if (strlen($chave) !== 44) {
            return null;
        }

        $empresa = $this->resolveEmpresaAtivaForImportarXml();
        $fornecedor = $compra->fornecedor;
        $cnpj = preg_replace('/\D/', '', (string) ($fornecedor?->cpf_cnpj ?? '')) ?? '';

        return NotaFornecedor::query()->create([
            'empresa_id' => $empresa?->id,
            'data_entrada' => $compra->data_entrada ?? $compra->data_emissao,
            'data_emissao' => $compra->data_emissao,
            'numero' => (string) ($compra->numero_nota ?: $compra->numero),
            'chave' => $chave,
            'cnpj' => $cnpj !== '' ? $cnpj : null,
            'nome' => $fornecedor?->nome_razao ?: $fornecedor?->apelido_fantasia,
            'total' => $compra->total,
            'status' => NotaFornecedor::STATUS_ACEITA,
            'compra_id' => $compra->id,
        ]);
    }

    protected function formatCnpjDisplayForImportarXml(string $cnpj): string
    {
        $digits = preg_replace('/\D/', '', $cnpj) ?? '';

        if (strlen($digits) === 14) {
            return substr($digits, 0, 2).'.'
                .substr($digits, 2, 3).'.'
                .substr($digits, 5, 3).'/'
                .substr($digits, 8, 4).'-'
                .substr($digits, 12, 2);
        }

        if (strlen($digits) === 11) {
            return substr($digits, 0, 3).'.'
                .substr($digits, 3, 3).'.'
                .substr($digits, 6, 3).'-'
                .substr($digits, 9, 2);
        }

        return $cnpj !== '' ? $cnpj : '—';
    }

    protected function resolveEmpresaAtivaForImportarXml(): ?Empresa
    {
        if (method_exists($this, 'resolveEmpresaAtiva')) {
            /** @var Empresa|null $empresa */
            $empresa = $this->resolveEmpresaAtiva();

            return $empresa;
        }

        $empresaId = ErpContext::currentEmpresaId();

        return $empresaId
            ? Empresa::query()->whereKey($empresaId)->where('ativo', true)->first()
            : null;
    }

    protected function importarXmlScreenTitle(): string
    {
        return 'Notas de Fornecedores';
    }

    protected function flashImportarXml(string $titulo, string $mensagem = '', string $tone = 'info'): void
    {
        if ($this->importarXmlModalOpen) {
            $this->showImportarXmlAviso($titulo, $mensagem, $tone);

            return;
        }

        $notification = Notification::make()->title($titulo);

        if ($mensagem !== '') {
            $notification->body($mensagem);
        }

        match ($tone) {
            'warning' => $notification->warning()->send(),
            'success' => $notification->success()->send(),
            'error' => $notification->danger()->send(),
            default => $notification->info()->send(),
        };
    }

    protected function notifyImportarXml(
        string $titulo,
        string $mensagem,
        ?string $codigo = null,
        string $tone = 'error',
    ): void {
        if ($this->importarXmlModalOpen) {
            $this->showImportarXmlAviso(
                $titulo,
                filled($codigo) ? "[{$codigo}] {$mensagem}" : $mensagem,
                match ($tone) {
                    'warning' => 'warning',
                    'info' => 'info',
                    'success' => 'success',
                    default => 'error',
                },
            );

            return;
        }

        if (method_exists($this, 'showNfFornFiscalOverlay')) {
            $this->showNfFornFiscalOverlay(
                $titulo,
                $mensagem,
                $codigo,
                'Ler XML',
                $tone,
            );

            return;
        }

        $notification = Notification::make()
            ->title($titulo)
            ->body($mensagem);

        match ($tone) {
            'warning' => $notification->warning()->send(),
            'info' => $notification->info()->send(),
            default => $notification->danger()->send(),
        };
    }

    protected function parseImportarXmlDate(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '' || $value === '—') {
            return null;
        }

        if (preg_match('/^(\d{2})\/(\d{2})\/(\d{4})$/', trim($value), $m) === 1) {
            return $m[3].'-'.$m[2].'-'.$m[1];
        }

        try {
            return \Carbon\Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    protected function parseImportarXmlMoney(mixed $value): ?float
    {
        if ($value === null || $value === '' || $value === '—') {
            return 0.0;
        }

        if (is_numeric($value)) {
            return round((float) $value, 2);
        }

        return BrDecimal::tryParse((string) $value, 2);
    }
}
