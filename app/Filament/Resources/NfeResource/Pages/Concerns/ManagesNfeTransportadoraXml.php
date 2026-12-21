<?php

namespace App\Filament\Resources\NfeResource\Pages\Concerns;

use App\Models\Empresa;
use App\Models\Transportadora;
use App\Rules\CelularBrasileiroValido;
use App\Support\Erp\ErpTimezone;
use App\Support\Erp\Mail\FiscalMailService;
use App\Support\Erp\Nfe\NfeTransportadoraXmlPacoteService;
use App\Support\Erp\WhatsApp\WhatsAppMessageHelper;
use App\Support\Erp\WhatsApp\WhatsAppPhone;
use App\Support\Erp\WhatsApp\WhatsAppSender;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Throwable;

trait ManagesNfeTransportadoraXml
{
    public bool $nfeTranspXmlModalOpen = false;

    public string $nfeTranspXmlBusca = '';

    public ?int $nfeTranspXmlTransportadoraId = null;

    public string $nfeTranspXmlTransportadoraNome = '';

    /** @var list<array{id: int, codigo: string, nome: string, cpf_cnpj: string, doc_tipo: string}> */
    public array $nfeTranspXmlSugestoes = [];

    public bool $nfeTranspXmlSugestoesOpen = false;

    public string $nfeTranspXmlDe = '';

    public string $nfeTranspXmlAte = '';

    public int $nfeTranspXmlPagina = 1;

    public bool $nfeTranspXmlTodas = true;

    /** @var list<int> */
    public array $nfeTranspXmlSelecionadas = [];

    /** @var list<int> */
    public array $nfeTranspXmlExcluidas = [];

    public string $nfeTranspXmlEmailTo = '';

    public string $nfeTranspXmlWhatsAppTo = '';

    public string $nfeTranspXmlEmailSubject = '';

    public string $nfeTranspXmlEmailMessage = '';

    public function openNfeTransportadoraXmlModal(): void
    {
        if (! $this->erpAuthorizeOrNotify('nfe.access')) {
            return;
        }

        $empresa = $this->currentNfeTranspXmlEmpresa();

        if (! $empresa) {
            Notification::make()
                ->title('Empresa não identificada na sessão.')
                ->warning()
                ->send();

            return;
        }

        $hoje = ErpTimezone::toLocal();

        $this->resetNfeTranspXmlForm();
        $this->nfeTranspXmlDe = $hoje->copy()->startOfMonth()->toDateString();
        $this->nfeTranspXmlAte = $hoje->copy()->endOfMonth()->toDateString();
        $this->nfeTranspXmlModalOpen = true;
    }

    public function closeNfeTransportadoraXmlModal(): void
    {
        $this->nfeTranspXmlModalOpen = false;
        $this->resetNfeTranspXmlForm();
    }

    public function updatedNfeTranspXmlBusca(string $value): void
    {
        $termo = trim($value);

        if ($this->nfeTranspXmlTransportadoraId && $this->nfeTranspXmlTransportadoraNome !== '' && mb_strtoupper($termo, 'UTF-8') === $this->nfeTranspXmlTransportadoraNome) {
            $this->nfeTranspXmlSugestoes = [];
            $this->nfeTranspXmlSugestoesOpen = false;

            return;
        }

        $this->nfeTranspXmlTransportadoraId = null;
        $this->nfeTranspXmlTransportadoraNome = '';
        $this->nfeTranspXmlWhatsAppTo = '';
        $this->resetNfeTranspXmlSelecao();

        if ($termo === '') {
            $this->nfeTranspXmlSugestoes = [];
            $this->nfeTranspXmlSugestoesOpen = false;

            return;
        }

        $this->nfeTranspXmlSugestoes = app(NfeTransportadoraXmlPacoteService::class)->buscarTransportadoras($termo);
        $this->nfeTranspXmlSugestoesOpen = true;
    }

    public function selecionarNfeTranspXmlTransportadora(int $transportadoraId): void
    {
        $transportadora = app(NfeTransportadoraXmlPacoteService::class)->transportadora($transportadoraId);

        if (! $transportadora) {
            Notification::make()
                ->title('Transportadora não encontrada.')
                ->warning()
                ->send();

            return;
        }

        $service = app(NfeTransportadoraXmlPacoteService::class);
        $nome = $service->nomeTransportadora($transportadora);

        $this->nfeTranspXmlTransportadoraId = (int) $transportadora->id;
        $this->nfeTranspXmlTransportadoraNome = $nome;
        $this->nfeTranspXmlBusca = $nome;
        $this->nfeTranspXmlSugestoes = [];
        $this->nfeTranspXmlSugestoesOpen = false;
        $this->nfeTranspXmlWhatsAppTo = $this->formatNfeTranspXmlWhatsAppDisplay((string) ($transportadora->whatsapp ?? ''));
        $this->nfeTranspXmlPagina = 1;
        $this->resetNfeTranspXmlSelecao();
        $this->atualizarNfeTranspXmlTextos($transportadora);
    }

    public function updatedNfeTranspXmlDe(): void
    {
        $this->nfeTranspXmlPagina = 1;
        $this->resetNfeTranspXmlSelecao();
        $this->atualizarNfeTranspXmlTextos();
    }

    public function updatedNfeTranspXmlAte(): void
    {
        $this->nfeTranspXmlPagina = 1;
        $this->resetNfeTranspXmlSelecao();
        $this->atualizarNfeTranspXmlTextos();
    }

    public function nfeTranspXmlPaginaAnterior(): void
    {
        $this->nfeTranspXmlPagina = max(1, $this->nfeTranspXmlPagina - 1);
    }

    public function nfeTranspXmlPaginaProxima(): void
    {
        $lista = $this->nfeTranspXmlListaPagina();
        $this->nfeTranspXmlPagina = min($lista['paginas'], $this->nfeTranspXmlPagina + 1);
    }

    public function toggleNfeTranspXmlTodas(): void
    {
        if ($this->nfeTranspXmlTodas && $this->nfeTranspXmlExcluidas === []) {
            $this->nfeTranspXmlTodas = false;
            $this->nfeTranspXmlSelecionadas = [];
            $this->nfeTranspXmlExcluidas = [];

            return;
        }

        $this->nfeTranspXmlTodas = true;
        $this->nfeTranspXmlSelecionadas = [];
        $this->nfeTranspXmlExcluidas = [];
    }

    public function toggleNfeTranspXmlNota(int $nfeId): void
    {
        if ($nfeId <= 0) {
            return;
        }

        if ($this->nfeTranspXmlTodas) {
            if (in_array($nfeId, $this->nfeTranspXmlExcluidas, true)) {
                $this->nfeTranspXmlExcluidas = array_values(array_filter(
                    $this->nfeTranspXmlExcluidas,
                    static fn (int $id): bool => $id !== $nfeId,
                ));
            } else {
                $this->nfeTranspXmlExcluidas[] = $nfeId;
            }

            return;
        }

        if (in_array($nfeId, $this->nfeTranspXmlSelecionadas, true)) {
            $this->nfeTranspXmlSelecionadas = array_values(array_filter(
                $this->nfeTranspXmlSelecionadas,
                static fn (int $id): bool => $id !== $nfeId,
            ));

            return;
        }

        $this->nfeTranspXmlSelecionadas[] = $nfeId;
    }

    public function nfeTranspXmlNotaMarcada(int $nfeId): bool
    {
        if ($this->nfeTranspXmlTodas) {
            return ! in_array($nfeId, $this->nfeTranspXmlExcluidas, true);
        }

        return in_array($nfeId, $this->nfeTranspXmlSelecionadas, true);
    }

    /**
     * @return array{
     *     itens: list<array{id: int, numero: string, serie: string, data: string, cliente: string, total: string}>,
     *     total: int,
     *     pagina: int,
     *     paginas: int,
     *     selecionadas: int
     * }
     */
    public function nfeTranspXmlListaPagina(): array
    {
        $vazio = [
            'itens' => [],
            'total' => 0,
            'pagina' => 1,
            'paginas' => 1,
            'selecionadas' => 0,
        ];

        $empresa = $this->currentNfeTranspXmlEmpresa();
        $transportadoraId = (int) ($this->nfeTranspXmlTransportadoraId ?? 0);

        if (! $empresa || $transportadoraId <= 0 || $this->nfeTranspXmlDe === '' || $this->nfeTranspXmlAte === '') {
            return $vazio;
        }

        try {
            $paginator = app(NfeTransportadoraXmlPacoteService::class)->listarNotas(
                (int) $empresa->id,
                $transportadoraId,
                $this->nfeTranspXmlDe,
                $this->nfeTranspXmlAte,
                $this->nfeTranspXmlPagina,
            );
        } catch (Throwable) {
            return $vazio;
        }

        $paginas = max(1, (int) $paginator->lastPage());

        if ($this->nfeTranspXmlPagina > $paginas) {
            $this->nfeTranspXmlPagina = $paginas;
        }

        $itens = [];

        foreach ($paginator->items() as $nfe) {
            $itens[] = [
                'id' => (int) $nfe->id,
                'numero' => (string) $nfe->numero,
                'serie' => (string) $nfe->serie,
                'data' => $nfe->data_emissao ? $nfe->data_emissao->format('d/m/Y') : '',
                'cliente' => mb_strtoupper((string) ($nfe->cliente?->nome_razao ?? '—'), 'UTF-8'),
                'total' => number_format((float) $nfe->total, 2, ',', '.'),
            ];
        }

        $total = (int) $paginator->total();
        $selecionadas = $this->nfeTranspXmlTodas
            ? max(0, $total - count($this->nfeTranspXmlExcluidas))
            : count($this->nfeTranspXmlSelecionadas);

        return [
            'itens' => $itens,
            'total' => $total,
            'pagina' => (int) $paginator->currentPage(),
            'paginas' => $paginas,
            'selecionadas' => $selecionadas,
        ];
    }

    public function nfeTranspXmlPacoteAnexoLabel(): string
    {
        $empresa = $this->currentNfeTranspXmlEmpresa();
        $transportadora = $this->nfeTranspXmlTransportadoraId
            ? app(NfeTransportadoraXmlPacoteService::class)->transportadora((int) $this->nfeTranspXmlTransportadoraId)
            : null;

        if (! $empresa || ! $transportadora || $this->nfeTranspXmlDe === '' || $this->nfeTranspXmlAte === '') {
            return 'XML NFE TRANSPORTADORA.ZIP';
        }

        return strtoupper(app(NfeTransportadoraXmlPacoteService::class)->zipFileName(
            $empresa,
            $transportadora,
            $this->nfeTranspXmlDe,
            $this->nfeTranspXmlAte,
        ));
    }

    public function updatedNfeTranspXmlEmailMessage(string $value): void
    {
        $clean = WhatsAppMessageHelper::stripSystemFooter($value);

        if ($clean !== $value) {
            $this->nfeTranspXmlEmailMessage = $clean;
        }
    }

    public function baixarNfeTranspXmlZip(): ?BinaryFileResponse
    {
        $pacote = $this->buildNfeTranspXmlPacoteOrNotify();

        if ($pacote === null) {
            return null;
        }

        return response()->download($pacote['path'], $pacote['name'], [
            'Content-Type' => 'application/zip',
        ])->deleteFileAfterSend(true);
    }

    public function sendNfeTranspXmlEmail(): void
    {
        $this->validate([
            'nfeTranspXmlEmailTo' => ['required', 'email'],
            'nfeTranspXmlEmailSubject' => ['required', 'string', 'max:255'],
            'nfeTranspXmlEmailMessage' => ['required', 'string', 'max:5000'],
        ], [
            'nfeTranspXmlEmailTo.required' => 'Informe o e-mail da transportadora.',
            'nfeTranspXmlEmailTo.email' => 'Informe um e-mail válido.',
            'nfeTranspXmlEmailSubject.required' => 'Informe o assunto.',
            'nfeTranspXmlEmailMessage.required' => 'Informe a mensagem.',
        ]);

        $empresa = $this->currentNfeTranspXmlEmpresa();

        if (! $empresa) {
            Notification::make()
                ->title('Empresa não identificada na sessão.')
                ->warning()
                ->send();

            return;
        }

        $service = app(NfeTransportadoraXmlPacoteService::class);
        $zipPath = null;
        $workDir = null;

        try {
            $pacote = $this->buildNfeTranspXmlPacoteOrNotify();

            if ($pacote === null) {
                return;
            }

            $zipPath = $pacote['path'];
            $workDir = $pacote['workDir'] ?? null;

            FiscalMailService::sendForEmpresa(
                empresaId: (int) $empresa->id,
                to: $this->nfeTranspXmlEmailTo,
                messageBody: $this->nfeTranspXmlEmailMessage,
                subjectLine: $this->nfeTranspXmlEmailSubject,
                fileAttachments: [[
                    'path' => $pacote['path'],
                    'name' => $pacote['name'],
                ]],
                fromAddress: $empresa->email ?: null,
                fromName: $empresa->nome ?: null,
            );

            Notification::make()
                ->title('ZIP enviado por e-mail à transportadora.')
                ->body($this->nfeTranspXmlResumoPacote($pacote))
                ->success()
                ->send();

            $this->closeNfeTransportadoraXmlModal();
        } catch (Throwable $exception) {
            report($exception);

            Notification::make()
                ->title('Falha ao enviar o ZIP por e-mail.')
                ->body($exception->getMessage())
                ->danger()
                ->send();
        } finally {
            $service->limparTemporarios($zipPath, $workDir);
        }
    }

    public function sendNfeTranspXmlWhatsApp(): void
    {
        $this->nfeTranspXmlEmailMessage = WhatsAppMessageHelper::stripSystemFooter($this->nfeTranspXmlEmailMessage);
        $maxLength = WhatsAppMessageHelper::maxUserMessageLength();

        $this->validate([
            'nfeTranspXmlWhatsAppTo' => ['required', 'string', 'max:30', new CelularBrasileiroValido()],
            'nfeTranspXmlEmailMessage' => ['required', 'string', 'max:'.$maxLength],
        ], [
            'nfeTranspXmlWhatsAppTo.required' => 'Informe o WhatsApp da transportadora.',
            'nfeTranspXmlEmailMessage.required' => 'Informe a mensagem.',
        ]);

        $empresa = $this->currentNfeTranspXmlEmpresa();

        if (! $empresa) {
            Notification::make()
                ->title('Empresa não identificada na sessão.')
                ->warning()
                ->send();

            return;
        }

        $service = app(NfeTransportadoraXmlPacoteService::class);
        $zipPath = null;
        $workDir = null;

        try {
            $pacote = $this->buildNfeTranspXmlPacoteOrNotify();

            if ($pacote === null) {
                return;
            }

            $zipPath = $pacote['path'];
            $workDir = $pacote['workDir'] ?? null;

            $result = app(WhatsAppSender::class)->sendDocumentMessage(
                empresa: $empresa,
                tipo: WhatsAppSender::TIPO_NFE,
                number: $this->nfeTranspXmlWhatsAppTo,
                text: $this->nfeTranspXmlEmailMessage,
                documentPath: $pacote['path'],
                documentName: $pacote['name'],
                mimetype: 'application/zip',
            );

            if (! $result['ok']) {
                Notification::make()
                    ->title('Não foi possível enviar o WhatsApp.')
                    ->body($result['message'])
                    ->warning()
                    ->send();

                return;
            }

            Notification::make()
                ->title('ZIP enviado por WhatsApp à transportadora.')
                ->body($this->nfeTranspXmlResumoPacote($pacote))
                ->success()
                ->send();

            $this->closeNfeTransportadoraXmlModal();
        } catch (Throwable $exception) {
            report($exception);

            Notification::make()
                ->title('Falha ao enviar o ZIP por WhatsApp.')
                ->body('Verifique a conexão em Empresa → Parâmetros → WhatsApp.')
                ->danger()
                ->send();
        } finally {
            $service->limparTemporarios($zipPath, $workDir);
        }
    }

    /**
     * @return array{path: string, name: string, workDir: string, totalNotas: int, totalXml: int}|null
     */
    protected function buildNfeTranspXmlPacoteOrNotify(): ?array
    {
        if (! $this->erpAuthorizeOrNotify('nfe.access')) {
            return null;
        }

        $empresa = $this->currentNfeTranspXmlEmpresa();

        if (! $empresa) {
            Notification::make()
                ->title('Empresa não identificada na sessão.')
                ->warning()
                ->send();

            return null;
        }

        $service = app(NfeTransportadoraXmlPacoteService::class);
        $transportadoraId = (int) ($this->nfeTranspXmlTransportadoraId ?? 0);
        $transportadora = $service->transportadora($transportadoraId);

        if (! $transportadora) {
            Notification::make()
                ->title('Selecione uma transportadora cadastrada.')
                ->warning()
                ->send();

            return null;
        }

        try {
            $ids = $service->resolverIdsSelecionados(
                empresaId: (int) $empresa->id,
                transportadoraId: (int) $transportadora->id,
                de: $this->nfeTranspXmlDe,
                ate: $this->nfeTranspXmlAte,
                todas: $this->nfeTranspXmlTodas,
                ids: $this->nfeTranspXmlSelecionadas,
                excluidas: $this->nfeTranspXmlExcluidas,
            );

            return $service->buildZip($empresa, $transportadora, $this->nfeTranspXmlDe, $this->nfeTranspXmlAte, $ids);
        } catch (Throwable $exception) {
            Notification::make()
                ->title('Não foi possível gerar o ZIP.')
                ->body($exception->getMessage())
                ->warning()
                ->send();

            return null;
        }
    }

    /**
     * @param  array{totalNotas: int, totalXml: int}  $pacote
     */
    protected function nfeTranspXmlResumoPacote(array $pacote): string
    {
        return sprintf('%d nota(s), %d XML(s).', $pacote['totalNotas'], $pacote['totalXml']);
    }

    protected function atualizarNfeTranspXmlTextos(?Transportadora $transportadora = null): void
    {
        $transportadora ??= $this->nfeTranspXmlTransportadoraId
            ? app(NfeTransportadoraXmlPacoteService::class)->transportadora((int) $this->nfeTranspXmlTransportadoraId)
            : null;

        if (! $transportadora || $this->nfeTranspXmlDe === '' || $this->nfeTranspXmlAte === '') {
            $this->nfeTranspXmlEmailSubject = '';
            $this->nfeTranspXmlEmailMessage = '';

            return;
        }

        $service = app(NfeTransportadoraXmlPacoteService::class);
        $this->nfeTranspXmlEmailSubject = $service->defaultEmailSubject($transportadora, $this->nfeTranspXmlDe, $this->nfeTranspXmlAte);
        $this->nfeTranspXmlEmailMessage = $service->defaultEmailMessage($transportadora, $this->nfeTranspXmlDe, $this->nfeTranspXmlAte);
    }

    protected function formatNfeTranspXmlWhatsAppDisplay(string $phone): string
    {
        $phoneDigits = WhatsAppPhone::digitsOnly($phone);

        if ($phoneDigits === '') {
            return '';
        }

        if (strlen($phoneDigits) === 11) {
            return WhatsAppPhone::formatDisplay($phoneDigits);
        }

        return WhatsAppPhone::formatDisplay(str_starts_with($phoneDigits, '55') ? $phoneDigits : '55'.$phoneDigits);
    }

    protected function resetNfeTranspXmlSelecao(): void
    {
        $this->nfeTranspXmlTodas = true;
        $this->nfeTranspXmlSelecionadas = [];
        $this->nfeTranspXmlExcluidas = [];
    }

    protected function resetNfeTranspXmlForm(): void
    {
        $this->nfeTranspXmlBusca = '';
        $this->nfeTranspXmlTransportadoraId = null;
        $this->nfeTranspXmlTransportadoraNome = '';
        $this->nfeTranspXmlSugestoes = [];
        $this->nfeTranspXmlSugestoesOpen = false;
        $this->nfeTranspXmlDe = '';
        $this->nfeTranspXmlAte = '';
        $this->nfeTranspXmlPagina = 1;
        $this->nfeTranspXmlEmailTo = '';
        $this->nfeTranspXmlWhatsAppTo = '';
        $this->nfeTranspXmlEmailSubject = '';
        $this->nfeTranspXmlEmailMessage = '';
        $this->resetNfeTranspXmlSelecao();
    }

    protected function currentNfeTranspXmlEmpresa(): ?Empresa
    {
        $empresaId = session('erp_empresa_id', Auth::user()?->empresa_id);

        return $empresaId ? Empresa::query()->find($empresaId) : null;
    }
}
