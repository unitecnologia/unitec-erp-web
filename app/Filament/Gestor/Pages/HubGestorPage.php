<?php

namespace App\Filament\Gestor\Pages;

use App\Filament\Gestor\Concerns\InteractsWithGestorShell;
use App\Support\Gestor\GestorMultiEmpresaService;
use Filament\Pages\Page;
use Illuminate\Contracts\Support\Htmlable;

class HubGestorPage extends Page
{
    use InteractsWithGestorShell;

    protected static ?string $slug = 'hub';

    protected static ?string $title = 'Empresas';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.gestor.hub';

    /**
     * @var list<array{id: int, nome: string, cnpj: string, host: string, url_gestor: string, url_acesso: string, atual: bool}>
     */
    public array $servidores = [];

    public string $busca = '';

    public static function canAccess(): bool
    {
        return static::canAccessGestor();
    }

    public function mount(): void
    {
        $this->mountGestorShell();
        $this->carregarServidores();
    }

    public function getHeading(): string|Htmlable|null
    {
        return null;
    }

    public function carregarServidores(): void
    {
        $this->servidores = app(GestorMultiEmpresaService::class)->opcoesParaUi();
    }

    /**
     * @return list<array{id: int, nome: string, cnpj: string, host: string, url_gestor: string, url_acesso: string, atual: bool}>
     */
    public function servidoresFiltrados(): array
    {
        $termo = mb_strtolower(trim($this->busca));
        if ($termo === '') {
            return $this->servidores;
        }

        $termoDigitos = preg_replace('/\D+/', '', $termo) ?? '';

        return array_values(array_filter($this->servidores, static function (array $item) use ($termo, $termoDigitos): bool {
            if (str_contains(mb_strtolower($item['nome']), $termo)) {
                return true;
            }
            if (str_contains(mb_strtolower($item['host']), $termo)) {
                return true;
            }
            if ($termoDigitos !== '') {
                $cnpjDigitos = preg_replace('/\D+/', '', $item['cnpj']) ?? '';
                if ($cnpjDigitos !== '' && str_contains($cnpjDigitos, $termoDigitos)) {
                    return true;
                }
            }

            return false;
        }));
    }

    public function dashboardUrl(): string
    {
        return DashboardGestorPage::getUrl(panel: 'gestor');
    }

    public function gerenciarUrl(): string
    {
        return EmpresasGestorPage::getUrl(panel: 'gestor');
    }
}
