<?php

namespace App\Filament\Pages;

use App\Support\Erp\ErpMoney;
use App\Support\Erp\ErpScreen;
use App\Support\Erp\Pdv\PdvCaixaSessaoAdminConsulta;
use App\Support\Erp\Pdv\PdvCaixaSessaoAdminEncerramento;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Facades\Auth;
use InvalidArgumentException;

class PdvSessoesAbandonadasPage extends Page
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static ?string $title = '';

    protected static ?string $slug = 'sessoes-pdv-abandonadas';

    protected static bool $shouldRegisterNavigation = false;

    /** @var list<array<string, mixed>> */
    public array $sessoes = [];

    public ?int $sessaoSelecionadaId = null;

    public bool $confirmOpen = false;

    public string $dinheiroInformado = '';

    public string $motivoEncerramento = '';

    public bool $confirmacaoEncerramento = false;

    public static function canAccess(): bool
    {
        return (bool) Auth::user()?->is_admin;
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        ErpScreen::set('Sessões PDV Abertas');
        $this->carregarSessoes();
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
            'erp-list-page',
            'erp-pdv-sessoes-abandonadas-page',
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->gap(false)
            ->components([
                View::make('filament.components.erp.pdv-sessoes-abandonadas.screen'),
            ]);
    }

    public function carregarSessoes(): void
    {
        $empresaId = $this->empresaId();
        $this->sessoes = app(PdvCaixaSessaoAdminConsulta::class)
            ->listarAbertas($empresaId)
            ->all();
    }

    public function abrirEncerramento(int $sessaoId): void
    {
        $linha = $this->linhaPorId($sessaoId);

        if ($linha === null) {
            Notification::make()
                ->title('Sessão não encontrada.')
                ->warning()
                ->send();

            return;
        }

        if (! ($linha['pode_encerrar'] ?? false)) {
            Notification::make()
                ->title('Sessão já encerrada.')
                ->warning()
                ->send();

            return;
        }

        $this->sessaoSelecionadaId = $sessaoId;
        $this->dinheiroInformado = '';
        $this->motivoEncerramento = '';
        $this->confirmacaoEncerramento = false;
        $this->confirmOpen = true;
    }

    public function cancelarEncerramento(): void
    {
        $this->confirmOpen = false;
        $this->sessaoSelecionadaId = null;
        $this->dinheiroInformado = '';
        $this->motivoEncerramento = '';
        $this->confirmacaoEncerramento = false;
    }

    public function confirmarEncerramento(): void
    {
        $user = Auth::user();
        $sessaoId = (int) ($this->sessaoSelecionadaId ?? 0);

        if (! $user || $sessaoId <= 0) {
            $this->cancelarEncerramento();

            return;
        }

        $dinheiroInformado = ErpMoney::tryParseBr($this->dinheiroInformado);
        if ($dinheiroInformado === null) {
            Notification::make()
                ->title('Informe o dinheiro contado.')
                ->body('Digite o valor conferido, inclusive R$ 0,00 quando não houver dinheiro.')
                ->warning()
                ->send();

            return;
        }

        try {
            $resultado = app(PdvCaixaSessaoAdminEncerramento::class)->encerrar(
                $user,
                $this->empresaId(),
                $sessaoId,
                $dinheiroInformado,
                $this->motivoEncerramento,
                $this->confirmacaoEncerramento,
            );
        } catch (InvalidArgumentException $e) {
            Notification::make()
                ->title('Não foi possível encerrar a sessão.')
                ->body($e->getMessage())
                ->danger()
                ->send();

            return;
        }

        $this->cancelarEncerramento();
        $this->carregarSessoes();

        if ($resultado['ja_fechada']) {
            Notification::make()
                ->title('Sessão já estava fechada.')
                ->warning()
                ->send();

            return;
        }

        $totalLivro = 0.0;
        foreach ($resultado['lancamentos'] as $lancamento) {
            $totalLivro += (float) $lancamento->entrada - (float) $lancamento->saida;
        }

        $diferenca = round($resultado['dinheiro_informado'] - $resultado['saldo_dinheiro'], 2);
        $body = 'Dinheiro informado: R$ '.ErpMoney::formatBr($resultado['dinheiro_informado'])
            .' · Saldo em dinheiro: R$ '.ErpMoney::formatBr($resultado['saldo_dinheiro'])
            .' · Diferença: R$ '.ErpMoney::formatBr($diferenca);
        $body .= $resultado['lancamentos'] !== []
            ? ' · Transferido ao Livro Caixa: R$ '.ErpMoney::formatBr($totalLivro)
            : ' · Sem saldo a transferir ao Livro Caixa.';

        Notification::make()
            ->title('Sessão PDV encerrada.')
            ->body($body)
            ->success()
            ->send();
    }

    public function closeScreen(): void
    {
        ErpScreen::set('Principal');
        $this->redirect(filament()->getUrl());
    }

    /**
     * @return array<string, mixed>|null
     */
    public function sessaoConfirmacao(): ?array
    {
        $id = (int) ($this->sessaoSelecionadaId ?? 0);

        return $id > 0 ? $this->linhaPorId($id) : null;
    }

    private function empresaId(): int
    {
        return (int) (session('erp_empresa_id') ?: Auth::user()?->empresa_id ?: 0);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function linhaPorId(int $sessaoId): ?array
    {
        foreach ($this->sessoes as $linha) {
            if ((int) ($linha['id'] ?? 0) === $sessaoId) {
                return $linha;
            }
        }

        $this->carregarSessoes();

        foreach ($this->sessoes as $linha) {
            if ((int) ($linha['id'] ?? 0) === $sessaoId) {
                return $linha;
            }
        }

        return null;
    }
}
