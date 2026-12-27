<?php

namespace App\Filament\Gestor\Pages;

use App\Filament\Gestor\Concerns\InteractsWithGestorShell;
use App\Models\GestorServidor;
use App\Support\Gestor\GestorMultiEmpresaService;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;

class EmpresasGestorPage extends Page
{
    use InteractsWithGestorShell;

    protected static ?string $slug = 'empresas';

    protected static ?string $title = 'Multiempresas';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.gestor.empresas';

    /**
     * @var list<array{id: int, nome: string, cnpj: string, host: string, url_gestor: string, url_acesso: string, ordem: int, ativo: bool, atual: bool}>
     */
    public array $registros = [];

    public bool $mostrarFormulario = false;

    public ?int $editandoId = null;

    public string $nome = '';

    public string $cnpj = '';

    public string $urlGestor = '';

    public int $ordem = 0;

    public bool $ativo = true;

    public string $erroForm = '';

    public static function canAccess(): bool
    {
        return static::canAccessGestor();
    }

    public function mount(): void
    {
        $this->mountGestorShell();
        $this->carregarRegistros();

        if ($this->registros === []) {
            $this->mostrarFormulario = true;
            $this->ordem = 1;
        }
    }

    public function getHeading(): string|Htmlable|null
    {
        return null;
    }

    public function carregarRegistros(): void
    {
        $service = app(GestorMultiEmpresaService::class);
        $hubUrl = $service->hubUrlAtual();

        $this->registros = $service->todosServidores()
            ->map(static function (GestorServidor $s) use ($service, $hubUrl): array {
                return [
                    'id' => (int) $s->id,
                    'nome' => (string) $s->nome,
                    'cnpj' => (string) (GestorServidor::formatarCnpj($s->cnpj) ?? ''),
                    'host' => $s->hostLabel(),
                    'url_gestor' => (string) $s->url_gestor,
                    'url_acesso' => $service->montarUrlAcesso($s, $hubUrl),
                    'ordem' => (int) $s->ordem,
                    'ativo' => (bool) $s->ativo,
                    'atual' => $service->isServidorAtual($s),
                ];
            })
            ->values()
            ->all();
    }

    public function novoRegistro(): void
    {
        $this->editandoId = null;
        $this->nome = '';
        $this->cnpj = '';
        $this->urlGestor = '';
        $this->ordem = count($this->registros) + 1;
        $this->ativo = true;
        $this->erroForm = '';
        $this->mostrarFormulario = true;
    }

    public function preencherComEmpresaAtual(): void
    {
        $dados = app(GestorMultiEmpresaService::class)
            ->dadosEmpresaAtualParaSugestao($this->empresaIdAtiva());

        $this->nome = $dados['nome'];
        $this->cnpj = $dados['cnpj'];
        $this->urlGestor = $dados['url_gestor'];
        $this->erroForm = '';
        $this->mostrarFormulario = true;
    }

    public function editar(int $id): void
    {
        $servidor = GestorServidor::query()->find($id);
        if (! $servidor) {
            return;
        }

        $this->editandoId = (int) $servidor->id;
        $this->nome = (string) $servidor->nome;
        $this->cnpj = (string) (GestorServidor::formatarCnpj($servidor->cnpj) ?? '');
        $this->urlGestor = (string) $servidor->url_gestor;
        $this->ordem = (int) $servidor->ordem;
        $this->ativo = (bool) $servidor->ativo;
        $this->erroForm = '';
        $this->mostrarFormulario = true;
    }

    public function cancelarEdicao(): void
    {
        $this->editandoId = null;
        $this->erroForm = '';
        $this->mostrarFormulario = false;
    }

    public function salvar(): void
    {
        $this->erroForm = '';

        $nome = trim($this->nome);
        if ($nome === '' || mb_strlen($nome) > 120) {
            $this->erroForm = 'Informe o nome da empresa (até 120 caracteres).';

            return;
        }

        $cnpjBruto = trim($this->cnpj);
        $cnpjFormatado = null;
        if ($cnpjBruto !== '') {
            if (! GestorServidor::validarCnpj($cnpjBruto)) {
                $this->erroForm = 'CNPJ inválido. Confira os 14 dígitos ou deixe em branco.';

                return;
            }
            $cnpjFormatado = GestorServidor::formatarCnpj($cnpjBruto);
        }

        $urlNormalizada = GestorServidor::normalizarUrlGestor($this->urlGestor);
        if ($urlNormalizada === null) {
            $this->erroForm = 'Informe um endereço válido do Gestor (ex.: https://loja.seudominio.com/gestor).';

            return;
        }

        $ordem = max(0, min(9999, (int) $this->ordem));

        if ($this->editandoId !== null) {
            $servidor = GestorServidor::query()->find($this->editandoId);
            if (! $servidor) {
                $this->erroForm = 'Empresa não encontrada.';

                return;
            }
            $servidor->update([
                'nome' => $nome,
                'cnpj' => $cnpjFormatado,
                'url_gestor' => $urlNormalizada,
                'ordem' => $ordem,
                'ativo' => $this->ativo,
            ]);
            $msg = 'Empresa atualizada';
        } else {
            GestorServidor::query()->create([
                'nome' => $nome,
                'cnpj' => $cnpjFormatado,
                'url_gestor' => $urlNormalizada,
                'ordem' => $ordem,
                'ativo' => $this->ativo,
            ]);
            $msg = 'Empresa cadastrada';
        }

        app(GestorMultiEmpresaService::class)->limparCache();
        $this->carregarRegistros();
        $this->editandoId = null;
        $this->nome = '';
        $this->cnpj = '';
        $this->urlGestor = '';
        $this->ordem = count($this->registros) + 1;
        $this->ativo = true;
        $this->mostrarFormulario = false;

        Notification::make()->title($msg)->success()->send();
    }

    public function alternarAtivo(int $id): void
    {
        $servidor = GestorServidor::query()->find($id);
        if (! $servidor) {
            return;
        }

        $servidor->update(['ativo' => ! $servidor->ativo]);
        app(GestorMultiEmpresaService::class)->limparCache();
        $this->carregarRegistros();

        Notification::make()
            ->title($servidor->ativo ? 'Empresa ativada' : 'Empresa desativada')
            ->success()
            ->send();
    }

    public function excluir(int $id): void
    {
        $servidor = GestorServidor::query()->find($id);
        if (! $servidor) {
            return;
        }

        $servidor->delete();
        app(GestorMultiEmpresaService::class)->limparCache();

        if ($this->editandoId === $id) {
            $this->editandoId = null;
            $this->mostrarFormulario = false;
        }

        $this->carregarRegistros();
        Notification::make()->title('Empresa removida')->success()->send();
    }

    public function hubPublicoUrl(): string
    {
        return app(GestorMultiEmpresaService::class)->hubUrlAtual();
    }

    public function maisUrl(): string
    {
        return MaisGestorPage::getUrl(panel: 'gestor');
    }
}
