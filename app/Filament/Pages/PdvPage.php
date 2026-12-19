<?php

namespace App\Filament\Pages;

use App\Models\CaixaConta;
use App\Support\Erp\ErpAccess;
use App\Filament\Pages\Concerns\ManagesPdvUi;
use App\Support\Erp\ErpScreen;
use App\Support\Erp\Pdv\PdvErpPolicy;
use App\Support\Erp\Pdv\TerminalResolver;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use BackedEnum;

class PdvPage extends Page
{
    use ManagesPdvUi;

    /** Liga o Livewire child leve do cupom/bip (hot path). */
    public bool $pdvHotPathEnabled = true;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalculator;

    protected static ?string $navigationLabel = 'PDV';

    protected static ?string $title = '';

    protected static ?string $slug = 'pdv';

    protected static bool $shouldRegisterNavigation = false;

    public static function canAccess(): bool
    {
        return PdvErpPolicy::habilitado() && ErpAccess::currentCan('pdv.access');
    }

    public static function getRoutePath(\Filament\Panel $panel): string
    {
        return 'pdv';
    }

    public function mount(): void
    {
        ErpScreen::set('PDV');

        $terminal = TerminalResolver::make()->resolveOrCreateDefault();

        if ($terminal === null && TerminalResolver::ultimoErro() !== null) {
            $this->openPdvAcessoNegado(
                'Terminal não identificado',
                [
                    'Este computador ainda não tem terminal no ERP.',
                    e(TerminalResolver::ultimoErro()),
                ],
                true,
                'Ou, em Configurações → Terminais, selecione um terminal existente e use "Usar este terminal".',
            );

            return;
        }

        if ($terminal !== null && ! PdvErpPolicy::terminalPermitePdv($terminal)) {
            $this->avisarPdvIndisponivelNoTerminal($terminal);

            return;
        }

        $user = Auth::user();
        if ($user && ! $user->podeOperarPdvNoTerminal($terminal)) {
            $nome = trim((string) ($terminal?->nome ?? '')) ?: 'este terminal';

            $this->openPdvAcessoNegado(
                'PDV não liberado',
                [
                    'Você não tem permissão para operar no PDV <strong>'.e($nome).'</strong>.',
                    'Solicite ao gerente a liberação deste usuário para o terminal.',
                ],
                true,
                'Depois tente abrir o PDV novamente.',
            );

            return;
        }

        // Normalização de tipo PDV: só no mount (não no render do bip).
        CaixaConta::ensurePdvOperacional();

        if ($user && ! $user->podeOperarComCaixaPdv()) {
            $this->openPdvAcessoNegado(
                'Sem caixa PDV vinculado',
                [
                    'O PDV só opera com conta caixa do tipo <strong>PDV</strong> vinculada ao usuário.',
                    'Em Usuários e permissões → Caixas, vincule um Caixa PDV e marque o padrão.',
                ],
                true,
                'Sem vínculo não é permitido abrir o PDV no Caixa Geral.',
            );

            return;
        }

        $this->loadPdvSessionState();

        if ($this->caixaBloqueioTitulo) {
            $this->openPdvAcessoNegado(
                $this->caixaBloqueioTitulo,
                $this->caixaBloqueioLinhas,
                true,
                'Nenhuma sessão antiga é fechada ou alterada automaticamente.',
            );

            return;
        }

        $this->loadCupomFromSession();
        $this->restaurarMesaAoMontar();
        $this->ensurePdvPriceTableInicialAposCupom();

        if (! $this->garantirOperadorDoUsuarioLogado(notify: false)) {
            $this->notificarOperadorObrigatorio(voltarDashboard: true);

            return;
        }

        if (! $this->caixaAberto) {
            $this->iniciarAberturaCaixaForm();
            $this->openPdvModal('abrir_caixa');
        }
    }

    public function getHeading(): string|Htmlable|null
    {
        return null;
    }

    public function getSubheading(): string|Htmlable|null
    {
        return null;
    }

    /**
     * @return array<string>
     */
    public function getPageClasses(): array
    {
        return [
            ...parent::getPageClasses(),
            'erp-pdv-page',
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->gap(false)
            ->components([
                View::make('filament.components.erp.pdv.screen'),
            ]);
    }
}
