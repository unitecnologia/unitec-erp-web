<?php

namespace App\Filament\Pages\Concerns;

use App\Models\CaixaConta;
use App\Models\Empresa;
use App\Models\PdvCaixaMovimento;
use App\Models\PdvCaixaSessao;
use App\Models\Terminal;
use App\Models\User;
use App\Support\Erp\ErpMoney;
use App\Support\Erp\ErpTimezone;
use App\Support\Erp\Printing\Documents\PdvCaixaResumoCupomPrintDocument;
use App\Support\Erp\Printing\Documents\PdvMovimentoCaixaCupomPrintDocument;
use App\Support\Erp\Printing\PrintFacade;
use Carbon\CarbonInterface;
use App\Support\Erp\Pdv\PdvCaixaEncerramentoService;
use App\Support\Erp\Pdv\PdvCaixaSessaoResolver;
use App\Support\Erp\Pdv\TerminalResolver;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;

trait ManagesPdvCaixa
{
    public ?int $caixaSessaoId = null;

    protected ?string $caixaBloqueioTitulo = null;

    /** @var list<string> */
    protected array $caixaBloqueioLinhas = [];

    /** @var array{valor: string, usuario_id: string, senha: string} */
    public array $aberturaForm = [
        'valor' => '0,00',
        'usuario_id' => '',
        'senha' => '',
    ];

    public string $aberturaOperadorLabel = '—';

    public string $aberturaCaixaLabel = 'SEM CAIXA PDV VINCULADO';

    /** @var array{dinheiro_informado: string} */
    public array $fechamentoForm = [
        'dinheiro_informado' => '0,00',
    ];

    public bool $fechamentoMoedasModalOpen = false;

    public bool $pdvConfirmImprimirMovimentoCaixa = false;

    public ?int $pdvImprimirMovimentoCaixaId = null;

    public ?string $pdvImprimirMovimentoCaixaTipo = null;

    public bool $pdvConfirmImprimirResumoCaixa = false;

    public ?int $pdvImprimirResumoCaixaSessaoId = null;

    public float $pdvImprimirResumoCaixaDinheiro = 0.0;

    /**
     * Quantidades por face (chave = centavos: 100, 50, 25, 10, 5).
     * Sem ponto no key — Livewire interpreta "." como path aninhado.
     *
     * @var array<string, string>
     */
    public array $fechamentoMoedasQtd = [
        '100' => '',
        '50' => '',
        '25' => '',
        '10' => '',
        '5' => '',
    ];

    /**
     * Faces de moeda BRL usadas no contador.
     *
     * @return list<float>
     */
    public function fechamentoMoedasFaces(): array
    {
        return [1.0, 0.5, 0.25, 0.1, 0.05];
    }

    /**
     * Chave Livewire estável (centavos) para a face.
     */
    public function fechamentoMoedasKey(float $face): string
    {
        return (string) (int) round($face * 100);
    }
    /**
     * Contexto exibido no modal Abrir/Fechar Caixa.
     *
     * @return array{usuario: string, operador: string, empresa: string, terminal: string, caixa: string}
     */
    public function getCaixaModalContextoProperty(): array
    {
        $user = Auth::user();
        $empresaId = $this->resolveEmpresaId();
        $empresaNome = '';

        if ($empresaId) {
            $empresaNome = (string) (Empresa::query()->whereKey($empresaId)->value('nome') ?? '');
        }

        $terminal = TerminalResolver::make()->resolveOrCreateDefault($empresaId);
        $operador = trim((string) ($this->vendedor ?? ''));

        if ($operador === '' && $user) {
            $vendedor = $user->relationLoaded('vendedor')
                ? $user->vendedor
                : $user->vendedor()->first();
            $operador = trim((string) ($vendedor?->nome ?? ''));
        }

        // Sessão aberta: conta já gravada. Abertura: mesma resolução de caixaContaPdvDaSessao().
        $caixaContaId = null;
        $sessao = $this->caixaSessaoAtual();

        if ($sessao && Schema::hasColumn((new PdvCaixaSessao)->getTable(), 'caixa_conta_id')) {
            $caixaContaId = $sessao->caixa_conta_id ? (int) $sessao->caixa_conta_id : null;
        }

        $caixaContaId ??= $this->caixaContaPdvDaSessao();
        $caixaNome = '';

        if ($caixaContaId) {
            $caixaNome = trim((string) (CaixaConta::query()->whereKey($caixaContaId)->value('nome') ?? ''));
        }

        if ($caixaNome === '') {
            $caixaNome = 'SEM CAIXA PDV VINCULADO';
        }

        return [
            'usuario' => mb_strtoupper(trim((string) ($user?->name ?? '—')), 'UTF-8'),
            'operador' => $operador !== ''
                ? mb_strtoupper($operador, 'UTF-8')
                : '—',
            'empresa' => $empresaNome !== ''
                ? mb_strtoupper($empresaNome, 'UTF-8')
                : '—',
            'terminal' => mb_strtoupper(trim((string) ($terminal?->nome ?? 'PDV')), 'UTF-8'),
            'caixa' => mb_strtoupper($caixaNome, 'UTF-8'),
        ];
    }

    protected function resolveEmpresaId(): ?int
    {
        $empresaId = session('erp_empresa_id', Auth::user()?->empresa_id);

        return filled($empresaId) ? (int) $empresaId : null;
    }

    protected function loadCaixaFromDatabase(): void
    {
        $this->caixaBloqueioTitulo = null;
        $this->caixaBloqueioLinhas = [];
        $this->caixaSessaoId = null;
        $this->caixaAberto = false;
        session()->forget('erp.pdv.caixa_sessao_id');

        $empresaId = (int) ($this->resolveEmpresaId() ?? 0);
        $user = Auth::user();
        $terminal = $empresaId > 0 ? TerminalResolver::make()->terminalDoCookie($empresaId) : null;

        if ($empresaId <= 0 || ! $user || ! $terminal) {
            if ($user && $empresaId > 0 && ! $terminal) {
                $this->caixaBloqueioTitulo = 'Terminal não identificado';
                $this->caixaBloqueioLinhas = [
                    'Este navegador ainda não tem terminal vinculado nesta empresa. Nenhuma sessão foi aberta ou alterada.',
                ];
            }

            return;
        }

        $resolver = app(PdvCaixaSessaoResolver::class);
        $caixaId = (int) ($user->caixaPdvVinculadoId($empresaId) ?? 0);

        if ($caixaId <= 0 || ! $resolver->operadorPode($user, $empresaId, (int) $terminal->id, $caixaId)) {
            return;
        }

        $busca = $resolver->classificar($empresaId, (int) $terminal->id, $caixaId);

        if ($busca['estado'] === PdvCaixaSessaoResolver::UNICA && $busca['sessao']) {
            $this->caixaSessaoId = (int) $busca['sessao']->id;
            $this->caixaAberto = true;
            session(['erp.pdv.caixa_sessao_id' => $this->caixaSessaoId]);

            return;
        }

        if (in_array($busca['estado'], [PdvCaixaSessaoResolver::DUPLICADA, PdvCaixaSessaoResolver::LEGADA], true)) {
            $this->marcarBloqueioCaixa($busca, $resolver);
        }
    }

    /**
     * @param  array{estado: string, sessao: ?PdvCaixaSessao, sessoes: \Illuminate\Support\Collection<int, PdvCaixaSessao>}  $busca
     */
    protected function marcarBloqueioCaixa(array $busca, PdvCaixaSessaoResolver $resolver): void
    {
        $this->caixaBloqueioTitulo = $busca['estado'] === PdvCaixaSessaoResolver::DUPLICADA
            ? 'Caixa com sessões duplicadas'
            : 'Sessão antiga sem Caixa PDV';
        $this->caixaBloqueioLinhas = [$resolver->mensagem($busca)];
    }

    protected function exigirSessaoUnicaDoCaixa(bool $travar = true): ?PdvCaixaSessao
    {
        $this->caixaBloqueioTitulo = null;
        $this->caixaBloqueioLinhas = [];

        $empresaId = (int) ($this->resolveEmpresaId() ?? 0);
        $terminal = $empresaId > 0 ? TerminalResolver::make()->terminalDoCookie($empresaId) : null;
        $user = Auth::user();
        $sessaoId = (int) ($this->caixaSessaoId ?? 0);

        if ($empresaId <= 0 || ! $terminal || ! $user || $sessaoId <= 0) {
            $this->caixaBloqueioTitulo = 'Terminal não identificado';
            $this->caixaBloqueioLinhas = [
                'O navegador não está vinculado a um terminal desta empresa. Nenhuma sessão de outro terminal foi usada.',
            ];

            return null;
        }

        $atual = PdvCaixaSessao::query()->find($sessaoId);

        if (! $atual || $atual->fechado_em !== null) {
            return null;
        }

        if ((int) $atual->empresa_id !== $empresaId || (int) $atual->terminal_id !== (int) $terminal->id) {
            $this->caixaBloqueioTitulo = 'Caixa de outro terminal';
            $this->caixaBloqueioLinhas = [
                'Esta sessão não pertence ao terminal deste navegador e não foi alterada.',
            ];

            return null;
        }

        $caixaId = (int) ($atual->caixa_conta_id ?? 0);
        $resolver = app(PdvCaixaSessaoResolver::class);

        if (! $resolver->operadorPode($user, $empresaId, (int) $terminal->id, $caixaId)) {
            $this->caixaBloqueioTitulo = 'Sem permissão neste caixa';
            $this->caixaBloqueioLinhas = [
                'Você não pode movimentar o Caixa PDV aberto neste terminal. A sessão não foi alterada.',
            ];

            return null;
        }

        $busca = $resolver->classificar($empresaId, (int) $terminal->id, $caixaId, $travar);

        if ($busca['estado'] === PdvCaixaSessaoResolver::UNICA && (int) ($busca['sessao']?->id ?? 0) === $sessaoId) {
            return $busca['sessao'];
        }

        if (in_array($busca['estado'], [PdvCaixaSessaoResolver::DUPLICADA, PdvCaixaSessaoResolver::LEGADA], true)) {
            $this->marcarBloqueioCaixa($busca, $resolver);
        }

        return null;
    }

    protected function caixaSessaoAtual(): ?PdvCaixaSessao
    {
        if (! $this->caixaSessaoId) {
            return null;
        }

        return PdvCaixaSessao::query()->find($this->caixaSessaoId);
    }

    protected function persistCaixaState(bool $aberto): void
    {
        $this->caixaAberto = $aberto;
        $this->dispatch('erp-pdv-hot-sync-caixa', aberto: $aberto)->to(\App\Livewire\Erp\PdvHotPath::class);

        if (! $aberto) {
            $this->caixaSessaoId = null;
            session()->forget('erp.pdv.caixa_sessao_id');
            $this->dispatch('erp-pdv-caixa-closed');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function getResumoCaixaProperty(): array
    {
        $sessao = $this->caixaSessaoAtual();

        if (! $sessao || ! $this->caixaAberto) {
            return [
                'total_entrada' => '0,00',
                'total_saida' => '0,00',
                'saldo_total' => '0,00',
                'saldo_dinheiro' => '0,00',
                'movimentos' => [],
                'vendas_canceladas' => [],
                'produtos_cancelados' => [],
                'espera_descartadas' => [],
                'total_vendas_canceladas' => '0,00',
                'total_produtos_cancelados' => '0,00',
                'total_espera_descartadas' => '0,00',
            ];
        }

        return $this->montarResumoCaixaSessao($sessao);
    }

    /**
     * @return array<string, mixed>
     */
    protected function montarResumoCaixaSessao(PdvCaixaSessao $sessao): array
    {
        $linhasResumo = \App\Support\Erp\Pdv\PdvCaixaResumoMovimentos::fromSessao($sessao);
        $entradaResumo = 0.0;
        $saidaResumo = 0.0;

        foreach ($linhasResumo as $linha) {
            $entradaResumo = round($entradaResumo + (float) ($linha['entrada'] ?? 0), 2);
            $saidaResumo = round($saidaResumo + (float) ($linha['saida'] ?? 0), 2);
        }

        $movimentos = collect($linhasResumo)
            ->map(fn (array $linha): array => [
                'historico' => $linha['historico'],
                'entrada' => ErpMoney::formatBr($linha['entrada']),
                'saida' => ErpMoney::formatBr($linha['saida']),
            ])
            ->all();

        $vendasCanceladas = \App\Models\PdvVenda::query()
            ->where('pdv_caixa_sessao_id', $sessao->id)
            ->where('situacao', 'C')
            ->orderBy('id')
            ->get(['id', 'numero', 'total', 'motivo_estorno', 'fechado_em', 'updated_at'])
            ->map(fn ($v): array => [
                'numero' => (string) $v->numero,
                'total' => ErpMoney::formatBr($v->total),
                'motivo' => (string) ($v->motivo_estorno ?: '—'),
                'em' => $this->formatCancelamentoEm($v->updated_at ?? $v->fechado_em),
            ])
            ->all();

        $produtosCancelados = [];
        $totalProdutos = 0.0;

        foreach (is_array($sessao->itens_cancelados) ? $sessao->itens_cancelados : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $total = (float) ($row['total'] ?? 0);
            $totalProdutos += $total;
            $produtosCancelados[] = [
                'codigo' => (string) ($row['codigo'] ?? ''),
                'descricao' => (string) ($row['descricao'] ?? ''),
                'qtd' => ErpMoney::formatBr((float) ($row['qtd'] ?? 0), 3),
                'total' => ErpMoney::formatBr($total),
                'em' => $this->formatCancelamentoEm($row['em'] ?? null),
            ];
        }

        $totalVendas = (float) \App\Models\PdvVenda::query()
            ->where('pdv_caixa_sessao_id', $sessao->id)
            ->where('situacao', 'C')
            ->sum('total');

        $esperaDescartadas = [];
        $totalEspera = 0.0;

        foreach (is_array($sessao->vendas_espera_descartadas) ? $sessao->vendas_espera_descartadas : [] as $row) {
            if (! is_array($row)) {
                continue;
            }

            $total = (float) ($row['total'] ?? 0);
            $totalEspera += $total;
            $esperaDescartadas[] = [
                'numero' => (string) ($row['numero'] ?? ''),
                'cliente' => (string) ($row['cliente'] ?? '—'),
                'itens' => (int) ($row['itens'] ?? 0),
                'total' => ErpMoney::formatBr($total),
                'motivo' => (string) ($row['motivo'] ?? '—'),
                'em' => $this->formatCancelamentoEm($row['em'] ?? null),
            ];
        }

        return [
            'total_entrada' => ErpMoney::formatBr($entradaResumo),
            'total_saida' => ErpMoney::formatBr($saidaResumo),
            'saldo_total' => ErpMoney::formatBr(round($entradaResumo - $saidaResumo, 2)),
            'saldo_dinheiro' => ErpMoney::formatBr($sessao->saldoDinheiro()),
            'movimentos' => $movimentos,
            'vendas_canceladas' => $vendasCanceladas,
            'produtos_cancelados' => $produtosCancelados,
            'espera_descartadas' => $esperaDescartadas,
            'total_vendas_canceladas' => ErpMoney::formatBr($totalVendas),
            'total_produtos_cancelados' => ErpMoney::formatBr($totalProdutos),
            'total_espera_descartadas' => ErpMoney::formatBr($totalEspera),
        ];
    }

    protected function formatCancelamentoEm(CarbonInterface|string|null $moment): string
    {
        if ($moment === null || $moment === '') {
            return '—';
        }

        try {
            return ErpTimezone::toLocal($moment)->format('d/m/Y H:i');
        } catch (\Throwable) {
            return '—';
        }
    }

    public function getFechamentoMoedasTotalProperty(): float
    {
        $total = 0.0;

        foreach ($this->fechamentoMoedasFaces() as $face) {
            $key = $this->fechamentoMoedasKey($face);
            $raw = preg_replace('/\D+/', '', (string) ($this->fechamentoMoedasQtd[$key] ?? '')) ?? '';
            $qtd = $raw === '' ? 0 : max(0, (int) $raw);
            $total += $face * $qtd;
        }

        return round($total, 2);
    }

    public function abrirContarMoedas(): void
    {
        if ($this->activeModal !== 'fechar_caixa') {
            return;
        }

        foreach ($this->fechamentoMoedasFaces() as $face) {
            $key = $this->fechamentoMoedasKey($face);
            $this->fechamentoMoedasQtd[$key] = (string) ($this->fechamentoMoedasQtd[$key] ?? '');
        }

        $this->fechamentoMoedasModalOpen = true;
        $this->dispatch('erp-pdv-contar-moedas-opened');
    }

    public function fecharContarMoedas(): void
    {
        $this->fechamentoMoedasModalOpen = false;
    }

    public function confirmarContarMoedas(): void
    {
        $total = $this->fechamentoMoedasTotal;
        $this->fechamentoForm['dinheiro_informado'] = ErpMoney::formatBr($total);
        $this->fechamentoMoedasModalOpen = false;

        Notification::make()
            ->title('Moedas lançadas')
            ->body('Dinheiro contado: R$ '.ErpMoney::formatBr($total))
            ->success()
            ->send();
    }

    public function imprimirResumoCaixaFechamento(): void
    {
        $sessao = $this->caixaSessaoAtual();

        if (! $sessao) {
            Notification::make()
                ->title('Nenhuma sessão de caixa aberta.')
                ->warning()
                ->send();

            return;
        }

        $dinheiro = ErpMoney::parseBr($this->fechamentoForm['dinheiro_informado'] ?? '0');
        $this->imprimirResumoCaixaEscPos($sessao, $dinheiro);
    }

    /** Resumo parcial da sessão aberta: só imprime (não fecha, não altera saldos nem transfere valores). */
    public function imprimirResumoCaixaAtual(): void
    {
        $sessao = $this->caixaSessaoAtual();

        if (! $sessao) {
            Notification::make()
                ->title('Nenhuma sessão de caixa aberta.')
                ->warning()
                ->send();

            return;
        }

        $this->imprimirResumoCaixaEscPos($sessao, 0.0);
    }

    protected function resetFechamentoForm(): void
    {
        $this->fechamentoForm = ['dinheiro_informado' => '0,00'];
        $this->fechamentoMoedasModalOpen = false;
        $this->fechamentoMoedasQtd = [
            '100' => '',
            '50' => '',
            '25' => '',
            '10' => '',
            '5' => '',
        ];
    }
    /**
     * @return array<string, string>
     */
    public function getAberturaUsuariosOptionsProperty(): array
    {
        $empresaId = $this->resolveEmpresaId();

        if (! $empresaId) {
            return [];
        }

        $logadoId = (int) (Auth::id() ?? 0);

        return User::query()
            ->where('ativo', true)
            ->where(function ($query) use ($empresaId): void {
                $query->where('is_admin', true)
                    ->orWhere('empresa_id', $empresaId)
                    ->orWhereHas('empresas', fn ($empresas) => $empresas->whereKey($empresaId));
            })
            ->orderBy('name')
            ->get(['id', 'name'])
            ->sortBy(fn (User $user): array => [
                (int) $user->id === $logadoId ? 0 : 1,
                mb_strtoupper((string) $user->name, 'UTF-8'),
            ])
            ->values()
            ->mapWithKeys(function (User $user): array {
                $label = mb_strtoupper(trim((string) $user->name), 'UTF-8');

                return [(string) $user->id => $label !== '' ? $label : 'USUARIO'];
            })
            ->all();
    }

    protected function iniciarAberturaCaixaForm(): void
    {
        $logadoId = (string) (Auth::id() ?? '');

        $this->aberturaForm = [
            'valor' => '0,00',
            'usuario_id' => $logadoId,
            'senha' => '',
        ];
        $this->syncAberturaUsuarioSelecionado();
    }

    public function updatedAberturaFormUsuarioId(): void
    {
        $this->aberturaForm['senha'] = '';
        $this->syncAberturaUsuarioSelecionado();
    }

    public function syncAberturaUsuarioSelecionado(): void
    {
        $usuarioId = (int) ($this->aberturaForm['usuario_id'] ?? 0);
        $user = $usuarioId > 0
            ? User::query()->with('vendedor')->find($usuarioId)
            : null;

        $operador = trim((string) ($user?->vendedor?->nome ?? ''));
        $this->aberturaOperadorLabel = $operador !== ''
            ? mb_strtoupper($operador, 'UTF-8')
            : '—';

        if (! $user) {
            $this->aberturaCaixaLabel = 'SEM CAIXA PDV VINCULADO';

            return;
        }

        $caixaId = $this->caixaContaIdParaUsuario($user, $this->resolveEmpresaId());
        if (! $caixaId) {
            $this->aberturaCaixaLabel = 'SEM CAIXA PDV VINCULADO';

            return;
        }

        $caixaNome = trim((string) (CaixaConta::query()->whereKey($caixaId)->value('nome') ?? ''));
        $this->aberturaCaixaLabel = mb_strtoupper(
            $caixaNome !== '' ? $caixaNome : 'SEM CAIXA PDV VINCULADO',
            'UTF-8',
        );
    }

    public function confirmAbrirCaixa(): void
    {
        if ($this->caixaAberto) {
            $this->closePdvModal();

            return;
        }

        if (! $this->pdvTerminalPermiteNovaVenda()) {
            return;
        }

        $usuarioId = (int) ($this->aberturaForm['usuario_id'] ?? 0);
        $senha = (string) ($this->aberturaForm['senha'] ?? '');

        if ($usuarioId <= 0) {
            Notification::make()
                ->title('Selecione o usuário.')
                ->warning()
                ->send();

            return;
        }

        if (trim($senha) === '') {
            Notification::make()
                ->title('Informe a senha do usuário.')
                ->warning()
                ->send();

            return;
        }

        $user = User::query()
            ->with('vendedor')
            ->whereKey($usuarioId)
            ->where('ativo', true)
            ->first();

        if (! $user || ! Hash::check($senha, $user->password)) {
            Notification::make()
                ->title('Senha inválida.')
                ->body('Confira a senha do usuário selecionado.')
                ->danger()
                ->send();
            $this->aberturaForm['senha'] = '';

            return;
        }

        $vendedor = $user->vendedor;

        if (! $vendedor || ! $vendedor->ativo) {
            Notification::make()
                ->title('Operador não vinculado ao usuário.')
                ->body('Em RH → Funcionários, vincule um Operador ativo a este usuário.')
                ->danger()
                ->send();

            return;
        }

        $valorAbertura = ErpMoney::parseBr($this->aberturaForm['valor'] ?? '0');

        if ($valorAbertura < 0) {
            Notification::make()
                ->title('Informe um valor de abertura válido.')
                ->warning()
                ->send();

            return;
        }

        $empresaId = $this->resolveEmpresaId();

        try {
            app(\App\Support\Erp\Financeiro\CaixaAbertoGuard::class)
                ->assertEmpresaOperacional($empresaId > 0 ? (int) $empresaId : null);
        } catch (\InvalidArgumentException $e) {
            Notification::make()
                ->title($e->getMessage())
                ->danger()
                ->send();

            return;
        }

        $terminal = $empresaId
            ? TerminalResolver::make()->terminalDoCookie((int) $empresaId)
            : null;

        if (! $terminal) {
            Notification::make()
                ->title('Terminal não identificado.')
                ->body('Este navegador não tem terminal vinculado nesta empresa. Nenhuma sessão foi aberta.')
                ->danger()
                ->send();

            return;
        }

        if (! $user->podeOperarPdvNoTerminal($terminal)) {
            $nome = trim((string) ($terminal->nome ?? '')) ?: 'este terminal';

            Notification::make()
                ->title('PDV não liberado para este usuário.')
                ->body('O usuário selecionado não tem permissão para operar no PDV "'.$nome.'".')
                ->danger()
                ->send();

            return;
        }

        CaixaConta::ensurePdvOperacional();

        $caixaContaId = $this->caixaContaIdParaUsuario($user, $empresaId);

        if (! $caixaContaId) {
            Notification::make()
                ->title('Sem caixa PDV vinculado.')
                ->body(
                    'Vincule um Caixa PDV em Permissões → Caixas para este usuário (marque o padrão). '
                    .'Não é permitido abrir o PDV no Caixa Geral.'
                )
                ->danger()
                ->send();

            return;
        }

        $resolver = app(PdvCaixaSessaoResolver::class);
        $logado = Auth::user();

        if (
            ! $logado
            || ! $resolver->operadorPode($logado, (int) $empresaId, (int) $terminal->id, (int) $caixaContaId)
            || ! $resolver->operadorPode($user, (int) $empresaId, (int) $terminal->id, (int) $caixaContaId)
        ) {
            Notification::make()
                ->title('Sem permissão neste caixa.')
                ->body('O operador e o responsável pela abertura precisam poder usar este terminal e esta conta Caixa PDV.')
                ->danger()
                ->send();

            return;
        }

        if (! $this->aplicarVendedorDoUsuarioLogado() || ! $this->vendedorId) {
            $this->notificarOperadorObrigatorio();
            $this->closePdvModal();

            return;
        }

        $criouAgora = false;

        $resultado = DB::transaction(function () use (
            $valorAbertura,
            $terminal,
            $user,
            $empresaId,
            $caixaContaId,
            $resolver,
            &$criouAgora,
        ): array {
            // Mesmo lock da gravação do terminal: desabilitar o PDV e abrir caixa não se cruzam.
            $travado = Terminal::query()->whereKey($terminal->id)->lockForUpdate()->first();

            if ($travado !== null && ! $travado->pdvHabilitadoNoTerminal()) {
                return ['estado' => 'pdv_desabilitado', 'sessao' => null, 'sessoes' => collect()];
            }

            $busca = $resolver->classificar((int) $empresaId, (int) $terminal->id, (int) $caixaContaId, true);

            if ($busca['estado'] !== PdvCaixaSessaoResolver::NENHUMA) {
                return $busca;
            }

            $sessao = PdvCaixaSessao::query()->create([
                'user_id' => $user->id,
                'empresa_id' => $empresaId,
                'terminal_id' => $terminal->id,
                'valor_abertura' => $valorAbertura,
                'aberto_em' => now(),
                'caixa_conta_id' => $caixaContaId,
            ]);

            PdvCaixaMovimento::query()->create(
                $this->pdvMovimentoPayload('abertura', [
                    'pdv_caixa_sessao_id' => $sessao->id,
                    'user_id' => $user->id,
                    'tipo' => 'abertura',
                    'historico' => 'ABERTURA DE CAIXA',
                    'entrada' => $valorAbertura,
                    'saida' => 0,
                ]),
            );

            $criouAgora = true;

            return [
                'estado' => 'criada',
                'sessao' => $sessao,
                'sessoes' => collect([$sessao]),
            ];
        });

        if ($resultado['estado'] === 'pdv_desabilitado') {
            $this->avisarPdvIndisponivelNoTerminal($terminal);

            return;
        }

        if (in_array($resultado['estado'], [PdvCaixaSessaoResolver::DUPLICADA, PdvCaixaSessaoResolver::LEGADA], true)) {
            Notification::make()
                ->title($resultado['estado'] === PdvCaixaSessaoResolver::DUPLICADA
                    ? 'Caixa com sessões duplicadas.'
                    : 'Sessão antiga sem Caixa PDV.')
                ->body($resolver->mensagem($resultado))
                ->danger()
                ->send();

            return;
        }

        $sessao = $resultado['sessao'] ?? null;

        if (! $sessao) {
            Notification::make()
                ->title('Não foi possível abrir o caixa.')
                ->danger()
                ->send();

            return;
        }

        $this->caixaSessaoId = $sessao->id;
        $this->caixaAberto = true;
        session(['erp.pdv.caixa_sessao_id' => $sessao->id]);
        $this->dispatch('erp-pdv-hot-sync-caixa', aberto: true)->to(\App\Livewire\Erp\PdvHotPath::class);
        $this->aberturaForm = [
            'valor' => ErpMoney::formatBr((float) $sessao->valor_abertura),
            'usuario_id' => (string) $user->id,
            'senha' => '',
        ];
        $this->closePdvModal();

        if (! $criouAgora) {
            Notification::make()
                ->title('Caixa já está aberto neste terminal.')
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title('Caixa aberto.')
            ->body(
                'Valor inicial: R$ '.ErpMoney::formatBr($valorAbertura)
                .' · Operador: '.$this->vendedor
            )
            ->success()
            ->send();

        $this->dispatch('erp-pdv-caixa-opened');
    }

    /**
     * Conta da sessão PDV: só vínculo explícito tipo PDV (Permissões → Caixas).
     * Sem vínculo não usa CAIXA GERAL — a abertura deve bloquear.
     */
    protected function caixaContaPdvDaSessao(?User $user = null): ?int
    {
        return $this->caixaContaIdParaUsuario($user ?? Auth::user(), $this->resolveEmpresaId());
    }

    protected function caixaContaIdParaUsuario(?User $user, ?int $empresaId): ?int
    {
        if (! $user) {
            return null;
        }

        return $user->caixaPdvVinculadoId($empresaId);
    }

    /** Conta ativa tipo PDV (nunca Geral / BANCO / null). */
    protected function caixaContaIdEhPdvOperacional(?int $caixaContaId): bool
    {
        if (! $caixaContaId || $caixaContaId <= 0) {
            return false;
        }

        $geralId = (int) CaixaConta::ensureCaixaGeral()->id;
        if ($caixaContaId === $geralId) {
            return false;
        }

        $conta = CaixaConta::query()
            ->whereKey($caixaContaId)
            ->where('ativo', true)
            ->first(['id', 'tipo', 'nome']);

        if (! $conta) {
            return false;
        }

        $tipo = (string) ($conta->tipo ?? '');

        return in_array($tipo, [CaixaConta::TIPO_PDV, 'CAIXA', 'X'], true)
            && mb_strtoupper(trim((string) $conta->nome), 'UTF-8') !== CaixaConta::NOME_CAIXA_GERAL;
    }

    protected function sessaoTemCaixaPdvValido(PdvCaixaSessao $sessao): bool
    {
        if (! Schema::hasColumn((new PdvCaixaSessao)->getTable(), 'caixa_conta_id')) {
            return false;
        }

        return $this->caixaContaIdEhPdvOperacional(
            $sessao->caixa_conta_id ? (int) $sessao->caixa_conta_id : null
        );
    }

    public function confirmFecharCaixa(): void
    {
        if (! $this->caixaAberto || ! $this->caixaSessaoId) {
            $this->closePdvModal();

            return;
        }

        $dinheiroInformado = ErpMoney::parseBr($this->fechamentoForm['dinheiro_informado'] ?? '0');

        if ($dinheiroInformado <= 0) {
            Notification::make()
                ->title('Informe o dinheiro contado.')
                ->body('O valor em Dinheiro contado deve ser maior que R$ 0,00 para finalizar o caixa.')
                ->warning()
                ->send();

            return;
        }

        if ($this->cupomTemItens()) {
            Notification::make()
                ->title('Existe venda em andamento.')
                ->body('Finalize ou cancele o cupom antes de fechar o caixa.')
                ->warning()
                ->send();

            return;
        }

        $esperas = $this->vendasEmEsperaPendentesCount();

        if ($esperas > 0) {
            Notification::make()
                ->title('Existem vendas em espera.')
                ->body("Recupere ou descarte as {$esperas} venda(s) em espera antes de fechar o caixa.")
                ->warning()
                ->send();

            return;
        }

        $lancamentos = [];
        $fechouAgora = false;
        $bloqueio = null;
        $sessaoFechadaId = 0;

        DB::transaction(function () use (&$lancamentos, &$fechouAgora, &$bloqueio, &$sessaoFechadaId): void {
            $locked = $this->exigirSessaoUnicaDoCaixa(true);

            if (! $locked) {
                $bloqueio = $this->caixaBloqueioTitulo;

                return;
            }

            try {
                $resultado = app(PdvCaixaEncerramentoService::class)->encerrar($locked);
            } catch (\InvalidArgumentException $e) {
                if (! str_contains($e->getMessage(), 'espera')) {
                    throw $e;
                }

                $bloqueio = $e->getMessage();
                $this->caixaBloqueioTitulo = 'Não foi possível fechar o caixa.';
                $this->caixaBloqueioLinhas = [$e->getMessage()];

                return;
            }

            $lancamentos = $resultado['lancamentos'];
            $sessaoFechadaId = (int) $locked->id;
            $fechouAgora = (bool) $resultado['fechou'];
        });

        if ($bloqueio) {
            Notification::make()
                ->title($this->caixaBloqueioTitulo ?? 'Caixa inconsistente.')
                ->body(implode(' ', $this->caixaBloqueioLinhas))
                ->danger()
                ->send();

            return;
        }

        if (! $fechouAgora) {
            $this->persistCaixaState(false);
            $this->closePdvModal();

            Notification::make()
                ->title('Caixa já estava fechado.')
                ->warning()
                ->send();

            return;
        }

        $sessaoId = $sessaoFechadaId;

        $this->persistCaixaState(false);
        $this->limparCupom();
        $this->resetFechamentoForm();
        $this->closePdvModal();

        $totalLivro = round(array_sum(array_map(
            fn ($l): float => (float) $l->entrada - (float) $l->saida,
            $lancamentos,
        )), 2);

        $body = $lancamentos !== []
            ? 'Transferido ao Livro Caixa: R$ '.ErpMoney::formatBr($totalLivro)
            : 'Sem saldo em caixa. Cartões ficam no Contas a Receber até cair na conta.';

        Notification::make()
            ->title('Caixa fechado.')
            ->body($body)
            ->success()
            ->send();

        $this->pdvImprimirResumoCaixaSessaoId = $sessaoId;
        $this->pdvImprimirResumoCaixaDinheiro = $dinheiroInformado;

        if (! $this->pdvConfig()->perguntarImprimir()) {
            $this->confirmImprimirResumoCaixa(true);

            return;
        }

        $this->pdvConfirmImprimirResumoCaixa = true;
        $this->dispatch('erp-pdv-imprimir-resumo-caixa-opened');
    }

    public function confirmImprimirResumoCaixa(bool $imprimir): void
    {
        $sessaoId = $this->pdvImprimirResumoCaixaSessaoId;
        $dinheiro = $this->pdvImprimirResumoCaixaDinheiro;

        $this->pdvConfirmImprimirResumoCaixa = false;
        $this->pdvImprimirResumoCaixaSessaoId = null;
        $this->pdvImprimirResumoCaixaDinheiro = 0.0;

        if ($imprimir && $sessaoId) {
            $sessao = PdvCaixaSessao::query()
                ->with(['user', 'terminal', 'movimentos', 'empresa'])
                ->find($sessaoId);

            if ($sessao) {
                $this->imprimirResumoCaixaEscPos($sessao, $dinheiro);
            }
        }

        $this->dispatch('erp-pdv-focus-search');
    }

    protected function imprimirResumoCaixaEscPos(PdvCaixaSessao $sessao, float $dinheiroInformado): void
    {
        $user = Auth::user();
        $empresaId = session('erp_empresa_id', $user?->empresa_id);
        $empresa = $sessao->empresa_id
            ? Empresa::query()->find($sessao->empresa_id)
            : ($empresaId ? Empresa::query()->find($empresaId) : $user?->empresa);

        $this->js(PrintFacade::livewireOpenJs(
            new PdvCaixaResumoCupomPrintDocument(
                sessao: $sessao,
                empresa: $empresa,
                dinheiroInformado: $dinheiroInformado,
                usuarioFallback: $user?->name,
            ),
            1,
        ));
    }

    public function gravarSangria(): void
    {
        if (! $this->caixaAberto || ! $this->caixaSessaoId) {
            Notification::make()
                ->title('Caixa fechado.')
                ->warning()
                ->send();

            return;
        }

        try {
            app(\App\Support\Erp\Financeiro\CaixaAbertoGuard::class)->assertEmpresaOperacional(
                ($eid = (int) $this->resolveEmpresaId()) > 0 ? $eid : null
            );
        } catch (\InvalidArgumentException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        $valor = ErpMoney::parseBr($this->sangriaForm['valor'] ?? '0');

        if ($valor <= 0) {
            Notification::make()
                ->title('Informe o valor da sangria.')
                ->warning()
                ->send();

            return;
        }

        $forma = mb_strtoupper(trim((string) ($this->sangriaForm['tipo_conta'] ?? '')), 'UTF-8');

        if (! in_array($forma, ['DINHEIRO', 'CHEQUE'], true)) {
            Notification::make()
                ->title('Sangria permitida somente em DINHEIRO ou CHEQUE.')
                ->warning()
                ->send();

            return;
        }

        $historico = filled($this->sangriaForm['historico'] ?? null)
            ? mb_strtoupper(trim($this->sangriaForm['historico']), 'UTF-8')
            : 'SANGRIA';

        // Sangria = saída do Caixa PDV da sessão aberta. Não lança no Livro Caixa:
        // o valor retirado vai ao CAIXA GERAL só no fechamento (PdvCaixaFechamentoService).
        $erro = null;
        $saldo = 0.0;

        $movimento = DB::transaction(function () use ($valor, $historico, $forma, &$erro, &$saldo): ?PdvCaixaMovimento {
            $sessao = $this->exigirSessaoUnicaDoCaixa(true);

            if (! $sessao) {
                $erro = $this->caixaBloqueioTitulo ? 'inconsistencia' : 'sessao';

                return null;
            }

            $saldo = $sessao->saldoPorForma($forma);

            if ($valor > round($saldo + 0.001, 2)) {
                $erro = 'saldo';

                return null;
            }

            return PdvCaixaMovimento::query()->create(
                $this->pdvMovimentoPayload('sangria', [
                    'pdv_caixa_sessao_id' => $sessao->id,
                    'tipo' => 'sangria',
                    'historico' => $historico,
                    'forma_pagamento' => $forma,
                    'sangria_destino' => null,
                    'entrada' => 0,
                    'saida' => $valor,
                ]),
            );
        });

        if ($erro === 'sessao' || $erro === 'inconsistencia' || ! $movimento) {
            Notification::make()
                ->title($erro === 'saldo'
                    ? 'Valor acima do saldo.'
                    : ($erro === 'inconsistencia'
                        ? ($this->caixaBloqueioTitulo ?? 'Caixa inconsistente.')
                        : 'Sessão de caixa não encontrada.'))
                ->body($erro === 'saldo'
                    ? $forma.' disponível no Caixa PDV: R$ '.ErpMoney::formatBr($saldo)
                    : ($erro === 'inconsistencia'
                        ? implode(' ', $this->caixaBloqueioLinhas)
                        : 'A sangria só pode sair do Caixa PDV da sessão aberta.'))
                ->warning()
                ->send();

            return;
        }

        $this->sangriaForm = [
            'historico' => '',
            'valor' => '0,00',
            'tipo_conta' => '',
        ];

        $this->closePdvModal();
        $this->abrirConfirmImprimirMovimentoCaixa((int) $movimento->id, 'sangria');

        Notification::make()
            ->title('Sangria registrada.')
            ->success()
            ->send();
    }
    public function gravarSuprimento(): void
    {
        if (! $this->caixaAberto || ! $this->caixaSessaoId) {
            Notification::make()
                ->title('Caixa fechado.')
                ->warning()
                ->send();

            return;
        }

        try {
            app(\App\Support\Erp\Financeiro\CaixaAbertoGuard::class)->assertEmpresaOperacional(
                ($eid = (int) $this->resolveEmpresaId()) > 0 ? $eid : null
            );
        } catch (\InvalidArgumentException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        $valor = ErpMoney::parseBr($this->suprimentoForm['valor'] ?? '0');

        if ($valor <= 0) {
            Notification::make()
                ->title('Informe o valor do suprimento.')
                ->warning()
                ->send();

            return;
        }

        $historico = filled($this->suprimentoForm['historico'] ?? null)
            ? mb_strtoupper(trim($this->suprimentoForm['historico']), 'UTF-8')
            : 'SUPRIMENTO DE CAIXA';

        $movimento = DB::transaction(function () use ($valor, $historico) {
            if (! $this->exigirSessaoUnicaDoCaixa(true)) {
                return null;
            }

            return PdvCaixaMovimento::query()->create(
                $this->pdvMovimentoPayload('suprimento', [
                    'pdv_caixa_sessao_id' => $this->caixaSessaoId,
                    'tipo' => 'suprimento',
                    'historico' => $historico,
                    'forma_pagamento' => $this->suprimentoForm['tipo_conta'] ?: 'DINHEIRO',
                    'entrada' => $valor,
                    'saida' => 0,
                ]),
            );
        });

        if (! $movimento) {
            Notification::make()
                ->title($this->caixaBloqueioTitulo ?? 'Caixa inconsistente.')
                ->body(implode(' ', $this->caixaBloqueioLinhas) ?: 'A sessão não foi alterada.')
                ->danger()
                ->send();

            return;
        }

        $this->suprimentoForm = [
            'historico' => 'SUPRIMENTO DE CAIXA',
            'valor' => '0,00',
            'tipo_conta' => '',
        ];

        $this->closePdvModal();
        $this->abrirConfirmImprimirMovimentoCaixa((int) $movimento->id, 'suprimento');

        Notification::make()
            ->title('Suprimento registrado.')
            ->success()
            ->send();
    }

    public function confirmImprimirMovimentoCaixa(bool $imprimir): void
    {
        $movimentoId = $this->pdvImprimirMovimentoCaixaId;

        $this->pdvConfirmImprimirMovimentoCaixa = false;
        $this->pdvImprimirMovimentoCaixaId = null;
        $this->pdvImprimirMovimentoCaixaTipo = null;

        if ($imprimir && $movimentoId) {
            $movimento = PdvCaixaMovimento::query()
                ->with(['sessao.user', 'sessao.terminal', 'sessao.empresa'])
                ->find($movimentoId);

            if ($movimento) {
                $user = Auth::user();
                $empresaId = session('erp_empresa_id', $user?->empresa_id);
                $sessao = $movimento->sessao;
                $empresa = $sessao?->empresa_id
                    ? Empresa::query()->find($sessao->empresa_id)
                    : ($empresaId ? Empresa::query()->find($empresaId) : $user?->empresa);

                $this->js(PrintFacade::livewireOpenJs(
                    new PdvMovimentoCaixaCupomPrintDocument(
                        movimento: $movimento,
                        empresa: $empresa,
                        usuarioFallback: $user?->name,
                    ),
                    $this->pdvConfig()->viasImpressao(),
                ));
            }
        }

        $this->dispatch('erp-pdv-focus-search');
    }

    protected function abrirConfirmImprimirMovimentoCaixa(int $movimentoId, string $tipo): void
    {
        $this->pdvImprimirMovimentoCaixaId = $movimentoId;
        $this->pdvImprimirMovimentoCaixaTipo = $tipo;

        if (! $this->pdvConfig()->perguntarImprimir()) {
            $this->confirmImprimirMovimentoCaixa(true);

            return;
        }

        $this->pdvConfirmImprimirMovimentoCaixa = true;
        $this->dispatch('erp-pdv-imprimir-movimento-caixa-opened');
    }
}
