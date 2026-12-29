<?php

namespace App\Support\Erp;

use App\Models\Empresa;
use App\Models\Estoque;
use App\Models\EstoqueMovimentacao;
use App\Models\EstoqueTransferencia;
use App\Models\EstoqueTransferenciaItem;
use App\Models\PlanoConta;
use App\Models\Product;
use App\Models\ProductEstoqueSaldo;
use App\Models\RhFuncionario;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Transferência interna (mesma empresa / mesmo estabelecimento fiscal) — Etapa 1.
 *
 * Entre CNPJs / NF-e / trânsito: estrutura preparada, fluxo bloqueado até Etapa 2+.
 */
final class EstoqueTransferenciaService
{
    private const EPS = 0.0005;

    public function __construct(
        private readonly ProductEstoqueSaldoService $saldos = new ProductEstoqueSaldoService(),
        private readonly EstoqueTransferenciaSaldoCompat $compat = new EstoqueTransferenciaSaldoCompat(),
    ) {}

    /**
     * Confirma transferência interna: cria documento (ou usa rascunho) e move estoque
     * origem→destino em uma única transação. Net de products.estoque = 0.
     *
     * @param  array{
     *     empresa_id: int,
     *     estoque_origem_id: int,
     *     estoque_destino_id: int,
     *     data?: string|null,
     *     observacoes?: string|null,
     *     idempotencia_token?: string|null,
     *     transferencia_id?: int|null,
     *     usuario_id?: int|null,
     *     tipo_preco?: string|null,
     *     funcionario_id?: int|null,
     *     plano_conta_id?: int|null,
     *     itens: list<array{product_id: int, qtd: float|int|string, valor_unitario?: float|int|string|null}>
     * }  $payload
     */
    public function confirmar(array $payload): EstoqueTransferencia
    {
        if (! Schema::hasTable('estoque_transferencias')) {
            throw new EstoqueTransferenciaException('Módulo de transferência não migrado.');
        }

        return DB::transaction(function () use ($payload): EstoqueTransferencia {
            $empresaId = (int) ($payload['empresa_id'] ?? 0);
            $origemId = (int) ($payload['estoque_origem_id'] ?? 0);
            $destinoId = (int) ($payload['estoque_destino_id'] ?? 0);
            $token = $this->normalizeToken($payload['idempotencia_token'] ?? null);
            $transferenciaId = (int) ($payload['transferencia_id'] ?? 0);
            $usuarioId = (int) ($payload['usuario_id'] ?? Auth::id() ?? 0);
            $itens = $this->normalizarItens($payload['itens'] ?? []);

            if ($token !== null) {
                $porToken = EstoqueTransferencia::query()
                    ->where('idempotencia_token', $token)
                    ->lockForUpdate()
                    ->first();

                if ($porToken !== null) {
                    if ($porToken->isConfirmada()) {
                        return $porToken->load('itens');
                    }
                    $transferenciaId = (int) $porToken->id;
                }
            }

            $transferencia = null;
            if ($transferenciaId > 0) {
                $transferencia = EstoqueTransferencia::query()
                    ->whereKey($transferenciaId)
                    ->lockForUpdate()
                    ->first();

                if ($transferencia === null) {
                    throw new EstoqueTransferenciaException('Transferência não encontrada.');
                }

                if ($transferencia->isConfirmada()) {
                    return $transferencia->load('itens');
                }

                if (! $transferencia->isRascunho()) {
                    throw new EstoqueTransferenciaException(
                        'Só é possível confirmar transferências em rascunho (situação: '.$transferencia->situacaoLabel().').'
                    );
                }

                $empresaId = (int) $transferencia->empresa_origem_id;
                $origemId = (int) $transferencia->estoque_origem_id;
                $destinoId = (int) $transferencia->estoque_destino_id;
            }

            [$empresa, $origem, $destino] = $this->validarDepositosInternos($empresaId, $origemId, $destinoId);

            $fiscal = $this->avaliarFluxoFiscal((int) $empresa->id, (int) $empresa->id);
            if ($fiscal['exige_nfe']) {
                throw new EstoqueTransferenciaException(
                    'Fluxo fiscal de transferência ainda não validado. A NF-e não é emitida automaticamente.'
                );
            }

            if ($itens === []) {
                throw new EstoqueTransferenciaException('Inclua ao menos um produto na transferência.');
            }

            // Número, data e situação são controlados pelo sistema.
            $data = now('America/Sao_Paulo')->toDateString();
            if ($transferencia !== null && $transferencia->data !== null) {
                $data = $transferencia->data->toDateString();
            }

            $observacoes = $this->trimObs($payload['observacoes'] ?? null);
            $tipoPreco = EstoqueTransferenciaPreco::normalizar($payload['tipo_preco'] ?? null);
            $temPrecoHdr = Schema::hasColumn('estoque_transferencias', 'tipo_preco');
            $temPrecoItem = Schema::hasColumn('estoque_transferencia_itens', 'valor_unitario');
            $funcionarioId = $this->funcionarioValido((int) ($payload['funcionario_id'] ?? 0), (int) $empresa->id);
            $planoContaId = $this->planoContaValido((int) ($payload['plano_conta_id'] ?? 0));
            $temFuncionario = Schema::hasColumn('estoque_transferencias', 'funcionario_id');
            $temPlano = Schema::hasColumn('estoque_transferencias', 'plano_conta_id');

            if ($transferencia === null) {
                $transferencia = EstoqueTransferencia::query()->create([
                    'empresa_origem_id' => (int) $empresa->id,
                    'empresa_destino_id' => (int) $empresa->id,
                    'estoque_origem_id' => (int) $origem->id,
                    'estoque_destino_id' => (int) $destino->id,
                    'numero' => EstoqueTransferencia::nextNumero((int) $empresa->id),
                    'situacao' => EstoqueTransferencia::SITUACAO_RASCUNHO,
                    'modo' => EstoqueTransferencia::MODO_INTERNA,
                    'data' => $data,
                    'observacoes' => $observacoes,
                    'usuario_id' => $usuarioId > 0 ? $usuarioId : null,
                    'idempotencia_token' => $token ?? (string) Str::uuid(),
                    ...($temPrecoHdr ? ['tipo_preco' => $tipoPreco, 'valor_total' => 0] : []),
                    ...($temFuncionario ? ['funcionario_id' => $funcionarioId] : []),
                    ...($temPlano ? ['plano_conta_id' => $planoContaId] : []),
                ]);

                $transferencia = EstoqueTransferencia::query()
                    ->whereKey($transferencia->id)
                    ->lockForUpdate()
                    ->firstOrFail();
            } else {
                $transferencia->fill([
                    'estoque_origem_id' => (int) $origem->id,
                    'estoque_destino_id' => (int) $destino->id,
                    'empresa_destino_id' => (int) $empresa->id,
                    'data' => $data,
                    'observacoes' => $observacoes,
                    'modo' => EstoqueTransferencia::MODO_INTERNA,
                    ...($temPrecoHdr ? ['tipo_preco' => $tipoPreco] : []),
                    ...($temFuncionario ? ['funcionario_id' => $funcionarioId] : []),
                    ...($temPlano ? ['plano_conta_id' => $planoContaId] : []),
                ]);
                if ($token !== null && $transferencia->idempotencia_token === null) {
                    $transferencia->idempotencia_token = $token;
                }
                $transferencia->save();
                $transferencia->itens()->delete();
            }

            $seq = 0;
            $valorTotalDoc = 0.0;
            $precosPorProduto = [];
            foreach ($payload['itens'] ?? [] as $row) {
                if (! is_array($row)) {
                    continue;
                }
                $pid = (int) ($row['product_id'] ?? 0);
                if ($pid > 0 && array_key_exists('valor_unitario', $row)) {
                    $precosPorProduto[$pid] = $row['valor_unitario'];
                }
            }

            foreach ($itens as $linha) {
                $seq++;
                $productId = (int) $linha['product_id'];
                $qtd = round((float) $linha['qtd'], 3);

                $disponivel = $this->compat->assertProdutoTransferivel($productId, (int) $origem->id, $qtd);
                $product = Product::query()->whereKey($productId)->firstOrFail();

                $globalAntes = $this->compat->estoqueGlobal($productId);
                $unitario = EstoqueTransferenciaPreco::unitario(
                    $product,
                    $tipoPreco,
                    $precosPorProduto[$productId] ?? null,
                );
                $totalItem = EstoqueTransferenciaPreco::total($qtd, $unitario);
                $valorTotalDoc = round($valorTotalDoc + $totalItem, 2);

                EstoqueTransferenciaItem::query()->create([
                    'estoque_transferencia_id' => (int) $transferencia->id,
                    'item' => $seq,
                    'product_id' => $productId,
                    'produto_codigo' => (string) ($product->codigo ?? ''),
                    'produto_descricao' => (string) ($product->descricao ?? ''),
                    'qtd' => $qtd,
                    'qtd_disponivel_origem' => $disponivel,
                    ...($temPrecoItem ? ['valor_unitario' => $unitario, 'valor_total' => $totalItem] : []),
                ]);

                $origemNumero = (string) $transferencia->numero;
                $obsMov = 'Transferência interna '.$origemNumero
                    .' (dep. '.$origem->codigo.' → '.$destino->codigo.')';

                $this->saldos->decrementar(
                    $productId,
                    $qtd,
                    (int) $origem->id,
                    $empresa,
                    EstoqueMovimentacaoContext::make(
                        EstoqueMovimentacao::TIPO_TRANSFERENCIA,
                        empresaId: (int) $empresa->id,
                        origemTipo: 'estoque_transferencia',
                        origemId: (int) $transferencia->id,
                        origemNumero: $origemNumero,
                        usuarioId: $usuarioId > 0 ? $usuarioId : null,
                        observacao: $obsMov.' — saída',
                    ),
                );

                // Hub, ao criar linha nova, inicializa com products.estoque (legado).
                // Sem alterar o hub: garante destino explícito em 0 antes do incremento.
                $this->garantirSaldoDestinoZeradoSeAusente($productId, (int) $destino->id);

                $this->saldos->incrementar(
                    $productId,
                    $qtd,
                    (int) $destino->id,
                    $empresa,
                    EstoqueMovimentacaoContext::make(
                        EstoqueMovimentacao::TIPO_TRANSFERENCIA,
                        empresaId: (int) $empresa->id,
                        origemTipo: 'estoque_transferencia',
                        origemId: (int) $transferencia->id,
                        origemNumero: $origemNumero,
                        usuarioId: $usuarioId > 0 ? $usuarioId : null,
                        observacao: $obsMov.' — entrada',
                    ),
                );

                $globalDepois = $this->compat->estoqueGlobal($productId);
                if (abs($globalDepois - $globalAntes) > self::EPS) {
                    throw new EstoqueTransferenciaException(
                        'Falha de integridade: o estoque global do produto '
                        .trim((string) ($product->codigo ?? $productId))
                        .' mudaria de '.number_format($globalAntes, 3, ',', '.')
                        .' para '.number_format($globalDepois, 3, ',', '.')
                        .' nesta transferência interna. Operação cancelada (rollback).'
                    );
                }
            }

            $transferencia->situacao = EstoqueTransferencia::SITUACAO_CONFIRMADA;
            $transferencia->confirmado_em = now();
            $transferencia->confirmado_por = $usuarioId > 0 ? $usuarioId : null;
            if ($temPrecoHdr) {
                $transferencia->tipo_preco = $tipoPreco;
                $transferencia->valor_total = $valorTotalDoc;
            }
            if ($temFuncionario) {
                $transferencia->funcionario_id = $funcionarioId;
            }
            if ($temPlano) {
                $transferencia->plano_conta_id = $planoContaId;
            }
            // Confirmação interna não é aceite de recebimento e não gera financeiro.
            $transferencia->save();

            return $transferencia->load('itens');
        });
    }

    /**
     * Aceite efetivo de recebimento. Não usar na confirmação interna.
     */
    public function registrarAceite(int $transferenciaId, ?int $usuarioId = null): EstoqueTransferencia
    {
        return DB::transaction(function () use ($transferenciaId, $usuarioId): EstoqueTransferencia {
            $transf = EstoqueTransferencia::query()->whereKey($transferenciaId)->lockForUpdate()->first();
            if ($transf === null) {
                throw new EstoqueTransferenciaException('Transferência não encontrada.');
            }

            $situacao = (string) $transf->situacao;
            if (! in_array($situacao, [
                EstoqueTransferencia::SITUACAO_EM_TRANSITO,
                EstoqueTransferencia::SITUACAO_AGUARDANDO_RECEBIMENTO,
            ], true)) {
                throw new EstoqueTransferenciaException('Só há aceite quando a mercadoria está em trânsito ou aguardando recebimento.');
            }

            if (! Schema::hasColumn('estoque_transferencias', 'aceite_por')) {
                throw new EstoqueTransferenciaException('Aceite ainda não disponível neste banco.');
            }

            $uid = (int) ($usuarioId ?? Auth::id() ?? 0);
            if ($uid <= 0) {
                throw new EstoqueTransferenciaException('Usuário de aceite não identificado.');
            }

            $transf->aceite_por = $uid;
            $transf->aceite_em = now();
            $transf->recebido_em = now();
            $transf->situacao = EstoqueTransferencia::SITUACAO_CONFIRMADA;
            $transf->save();

            return $transf;
        });
    }

    /**
     * Transferência interna (mesmo CNPJ) não exige NF-e. Entre CNPJs permanece bloqueada até o fluxo fiscal.
     *
     * @return array{modo: string, exige_nfe: bool, pode_emitir: bool, rotulo: string}
     */
    public function avaliarFluxoFiscal(int $empresaOrigemId, int $empresaDestinoId): array
    {
        $origem = Empresa::query()->whereKey($empresaOrigemId)->first(['id', 'cnpj']);
        $destino = Empresa::query()->whereKey($empresaDestinoId)->first(['id', 'cnpj']);
        $cnpjOrigem = preg_replace('/\D+/', '', (string) ($origem->cnpj ?? '')) ?? '';
        $cnpjDestino = preg_replace('/\D+/', '', (string) ($destino->cnpj ?? '')) ?? '';
        $mesmoCnpj = $empresaOrigemId === $empresaDestinoId
            || ($cnpjOrigem !== '' && $cnpjOrigem === $cnpjDestino);

        if ($mesmoCnpj) {
            return [
                'modo' => EstoqueTransferencia::MODO_INTERNA,
                'exige_nfe' => false,
                'pode_emitir' => false,
                'rotulo' => 'Interna — sem NF-e',
            ];
        }

        return [
            'modo' => EstoqueTransferencia::MODO_ENTRE_CNPJS,
            'exige_nfe' => true,
            'pode_emitir' => false,
            'rotulo' => 'Entre CNPJs — NF-e pendente de validação fiscal',
        ];
    }

    /**
     * Cancela apenas rascunho (sem movimento de estoque).
     */
    public function cancelarRascunho(int $transferenciaId, ?User $user = null): EstoqueTransferencia
    {
        return DB::transaction(function () use ($transferenciaId, $user): EstoqueTransferencia {
            $transf = EstoqueTransferencia::query()->whereKey($transferenciaId)->lockForUpdate()->first();
            if ($transf === null) {
                throw new EstoqueTransferenciaException('Transferência não encontrada.');
            }
            if ($transf->isConfirmada()) {
                throw new EstoqueTransferenciaException(
                    'Transferência confirmada deve ser cancelada pelo estorno de estoque, não como rascunho.'
                );
            }
            if ($transf->situacao === EstoqueTransferencia::SITUACAO_CANCELADA) {
                throw new EstoqueTransferenciaException('Esta transferência já está cancelada.');
            }
            if (! $transf->isRascunho()) {
                throw new EstoqueTransferenciaException('Situação não permite cancelamento na Etapa 1.');
            }

            $transf->situacao = EstoqueTransferencia::SITUACAO_CANCELADA;
            $transf->save();

            return $transf;
        });
    }

    /**
     * Cancela transferência confirmada: estorna destino → origem, revalida estoque
     * e preserva o histórico (documento + movimentos originais + estorno).
     *
     * @throws EstoqueTransferenciaException
     */
    public function cancelarConfirmada(int $transferenciaId, ?int $empresaId = null, ?int $usuarioId = null): EstoqueTransferencia
    {
        if (! Schema::hasTable('estoque_transferencias')) {
            throw new EstoqueTransferenciaException('Módulo de transferência não migrado.');
        }

        return DB::transaction(function () use ($transferenciaId, $empresaId, $usuarioId): EstoqueTransferencia {
            $transf = EstoqueTransferencia::query()
                ->whereKey($transferenciaId)
                ->lockForUpdate()
                ->first();

            if ($transf === null) {
                throw new EstoqueTransferenciaException('Transferência não encontrada.');
            }

            $empresaAtiva = (int) ($empresaId ?? 0);
            if ($empresaAtiva > 0 && (int) $transf->empresa_origem_id !== $empresaAtiva) {
                throw new EstoqueTransferenciaException('Transferência de outra empresa.');
            }

            if ($transf->isCancelada()) {
                throw new EstoqueTransferenciaException('Esta transferência já está cancelada.');
            }

            if (! $transf->isConfirmada()) {
                throw new EstoqueTransferenciaException(
                    'Só é possível cancelar transferências confirmadas (situação: '.$transf->situacaoLabel().').'
                );
            }

            $origemId = (int) $transf->estoque_origem_id;
            $destinoId = (int) $transf->estoque_destino_id;
            [$empresa, $origem, $destino] = $this->validarDepositosInternos(
                (int) $transf->empresa_origem_id,
                $origemId,
                $destinoId,
            );

            $itens = $transf->itens()->lockForUpdate()->get();
            if ($itens->isEmpty()) {
                throw new EstoqueTransferenciaException('Transferência sem itens para estornar.');
            }

            $uid = (int) ($usuarioId ?? Auth::id() ?? 0);
            $numero = (string) $transf->numero;
            $obsMov = 'Cancelamento da transferência interna '.$numero
                .' (dep. '.$destino->codigo.' → '.$origem->codigo.')';

            foreach ($itens as $item) {
                $productId = (int) $item->product_id;
                $qtd = round((float) $item->qtd, 3);
                if ($productId <= 0 || $qtd <= self::EPS) {
                    continue;
                }

                $pisoDestino = $this->compat->assertEstornoDestinoPermitido(
                    $productId,
                    $destinoId,
                    $qtd,
                    (int) $transf->id,
                );
                $product = Product::query()->whereKey($productId)->first(['id', 'codigo', 'descricao']);
                $globalAntes = $this->compat->estoqueGlobal($productId);

                try {
                    $this->saldos->decrementar(
                        $productId,
                        $qtd,
                        $destinoId,
                        $empresa,
                        EstoqueMovimentacaoContext::make(
                            EstoqueMovimentacao::TIPO_CANCELAMENTO_ESTORNO,
                            empresaId: (int) $empresa->id,
                            origemTipo: 'estoque_transferencia',
                            origemId: (int) $transf->id,
                            origemNumero: $numero,
                            usuarioId: $uid > 0 ? $uid : null,
                            observacao: $obsMov.' — saída do destino',
                        ),
                        $pisoDestino,
                    );

                    $this->saldos->incrementar(
                        $productId,
                        $qtd,
                        $origemId,
                        $empresa,
                        EstoqueMovimentacaoContext::make(
                            EstoqueMovimentacao::TIPO_CANCELAMENTO_ESTORNO,
                            empresaId: (int) $empresa->id,
                            origemTipo: 'estoque_transferencia',
                            origemId: (int) $transf->id,
                            origemNumero: $numero,
                            usuarioId: $uid > 0 ? $uid : null,
                            observacao: $obsMov.' — retorno à origem',
                        ),
                    );
                } catch (EstoqueTransferenciaException $e) {
                    throw $e;
                } catch (\RuntimeException $e) {
                    throw new EstoqueTransferenciaException($e->getMessage(), 0, $e);
                }

                $globalDepois = $this->compat->estoqueGlobal($productId);
                if (abs($globalDepois - $globalAntes) > self::EPS) {
                    $label = trim((string) ($product->codigo ?? $productId));
                    throw new EstoqueTransferenciaException(
                        'Falha de integridade: o estoque global do produto '.$label
                        .' mudaria de '.number_format($globalAntes, 3, ',', '.')
                        .' para '.number_format($globalDepois, 3, ',', '.')
                        .' no cancelamento. Operação cancelada (rollback).'
                    );
                }
            }

            $transf->situacao = EstoqueTransferencia::SITUACAO_CANCELADA;
            $transf->save();

            return $transf->load('itens');
        });
    }

    /**
     * Bloqueia explicitamente transferência entre CNPJs até haver tratamento fiscal.
     *
     * @throws EstoqueTransferenciaException
     */
    public function assertModoInternoPermitido(int $empresaOrigemId, int $empresaDestinoId): void
    {
        if ($empresaOrigemId <= 0 || $empresaDestinoId <= 0) {
            throw new EstoqueTransferenciaException('Empresa inválida.');
        }

        if ($empresaOrigemId !== $empresaDestinoId) {
            throw new EstoqueTransferenciaException(
                'Transferência entre empresas/CNPJs diferentes está bloqueada nesta etapa. '
                .'Aguarde a Etapa 2 (tratamento fiscal com NF-e).'
            );
        }
    }

    /**
     * @return array{0: Empresa, 1: Estoque, 2: Estoque}
     */
    private function validarDepositosInternos(int $empresaId, int $origemId, int $destinoId): array
    {
        if ($empresaId <= 0) {
            throw new EstoqueTransferenciaException('Empresa ativa não informada.');
        }

        $this->assertModoInternoPermitido($empresaId, $empresaId);

        if ($origemId <= 0 || $destinoId <= 0) {
            throw new EstoqueTransferenciaException('Selecione o depósito de origem e o de destino.');
        }

        if ($origemId === $destinoId) {
            throw new EstoqueTransferenciaException('Depósito de origem e destino devem ser diferentes.');
        }

        $empresa = Empresa::query()->whereKey($empresaId)->first();
        if ($empresa === null || ! (bool) $empresa->ativo) {
            throw new EstoqueTransferenciaException('Empresa inválida ou inativa.');
        }

        $user = Auth::user();
        if ($user instanceof User && ! $user->is_admin && ! $user->canAccessEmpresa($empresaId)) {
            throw new EstoqueTransferenciaException('Usuário sem acesso à empresa da transferência.');
        }

        $origem = Estoque::query()->whereKey($origemId)->first();
        $destino = Estoque::query()->whereKey($destinoId)->first();

        if ($origem === null || $destino === null) {
            throw new EstoqueTransferenciaException('Depósito de origem ou destino não encontrado.');
        }

        if ((int) $origem->empresa_id !== $empresaId || (int) $destino->empresa_id !== $empresaId) {
            throw new EstoqueTransferenciaException(
                'Na Etapa 1, origem e destino devem pertencer à mesma empresa ativa. '
                .'Transferência entre estabelecimentos com CNPJ distinto permanece bloqueada.'
            );
        }

        if (! (bool) $origem->ativo || ! (bool) $destino->ativo) {
            throw new EstoqueTransferenciaException('Depósito de origem ou destino está inativo.');
        }

        return [$empresa, $origem, $destino];
    }

    /**
     * @param  mixed  $itens
     * @return list<array{product_id: int, qtd: float}>
     */
    private function normalizarItens(mixed $itens): array
    {
        if (! is_array($itens)) {
            return [];
        }

        $out = [];
        $vistos = [];

        foreach ($itens as $row) {
            if (! is_array($row)) {
                continue;
            }
            $productId = (int) ($row['product_id'] ?? 0);
            $qtd = round((float) BrDecimal::parse($row['qtd'] ?? 0, 3), 3);
            if ($productId <= 0 || $qtd <= self::EPS) {
                continue;
            }
            if (isset($vistos[$productId])) {
                $out[$vistos[$productId]]['qtd'] = round($out[$vistos[$productId]]['qtd'] + $qtd, 3);
                continue;
            }
            $vistos[$productId] = count($out);
            $out[] = ['product_id' => $productId, 'qtd' => $qtd];
        }

        return array_values($out);
    }

    private function normalizeToken(mixed $token): ?string
    {
        $token = trim((string) ($token ?? ''));
        if ($token === '') {
            return null;
        }

        return Str::lower($token);
    }

    private function funcionarioValido(int $funcionarioId, int $empresaId): ?int
    {
        if ($funcionarioId <= 0 || ! Schema::hasTable('rh_funcionarios')) {
            return null;
        }

        $ok = RhFuncionario::query()
            ->whereKey($funcionarioId)
            ->where('ativo', true)
            ->where(function ($q) use ($empresaId): void {
                $q->where('empresa_id', $empresaId)->orWhereNull('empresa_id');
            })
            ->exists();

        if (! $ok) {
            throw new EstoqueTransferenciaException('Funcionário responsável inválido para esta empresa.');
        }

        return $funcionarioId;
    }

    private function planoContaValido(int $planoContaId): ?int
    {
        if ($planoContaId <= 0 || ! Schema::hasTable('planos_contas')) {
            return null;
        }

        $ok = PlanoConta::query()
            ->whereKey($planoContaId)
            ->where('ativo', true)
            ->exists();

        if (! $ok) {
            throw new EstoqueTransferenciaException('Plano de contas inválido.');
        }

        return $planoContaId;
    }

    private function trimObs(mixed $obs): ?string
    {
        $obs = trim((string) ($obs ?? ''));
        if ($obs === '') {
            return null;
        }

        return mb_substr($obs, 0, 250);
    }

    /**
     * Evita o bootstrap legado do hub (nova linha = products.estoque inteiro)
     * sem alterar ProductEstoqueSaldoService.
     */
    private function garantirSaldoDestinoZeradoSeAusente(int $productId, int $estoqueDestinoId): void
    {
        if (! Schema::hasTable('product_estoque_saldos') || $productId <= 0 || $estoqueDestinoId <= 0) {
            return;
        }

        $existe = ProductEstoqueSaldo::query()
            ->where('product_id', $productId)
            ->where('estoque_id', $estoqueDestinoId)
            ->lockForUpdate()
            ->exists();

        if ($existe) {
            return;
        }

        ProductEstoqueSaldo::query()->create([
            'product_id' => $productId,
            'estoque_id' => $estoqueDestinoId,
            'quantidade' => 0,
        ]);
    }
}

