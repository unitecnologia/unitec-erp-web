<?php

namespace App\Support\ForcaVendas;

use App\Models\CaixaConta;
use App\Models\Estoque;
use App\Models\ForcaVendasOrder;
use App\Models\FormaPagamento;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Person;
use App\Models\Product;
use App\Models\User;
use App\Models\Venda;
use App\Models\Vendedor;
use App\Support\Erp\ErpContext;
use App\Support\Erp\ErpTimezone;
use App\Support\Erp\EstoqueReservaService;
use App\Support\Erp\Financeiro\FormaPagamentoDestino;
use App\Support\Erp\Financeiro\VendaCaixaDestinoResolver;
use App\Support\Erp\Pdv\PdvFinalizarPagamentosHelper;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ForcaVendasTelaVendaService
{
    /**
     * Situações em que o pedido ainda pode ser editado na Tela de Venda.
     *
     * @return list<string>
     */
    public static function situacoesEditaveis(): array
    {
        return [
            ForcaVendasOrder::SITUACAO_PENDENTE,
            ForcaVendasOrder::SITUACAO_FINANCEIRO,
            ForcaVendasOrder::SITUACAO_CONFIRMADO,
        ];
    }

    public function assertEditavel(ForcaVendasOrder $order): void
    {
        if ($order->tipo !== ForcaVendasOrder::TIPO_PEDIDO) {
            throw new \RuntimeException('Somente pedidos podem ser editados nesta tela.');
        }

        // Pedidos originados no Vendas Internas: bloqueio persistente EM EDIÇÃO NO VI.
        $viLocks = app(\App\Support\VendasInternas\VendasInternasEdicaoLockService::class);
        $viLocks->assertForcaVendasOrderLivre($order);

        // Pedidos do App Força de Vendas em reabertura: bloqueio EM EDIÇÃO NO FV.
        $fvLocks = app(ForcaVendasEdicaoLockService::class);
        $fvLocks->assertNaoEmEdicaoFv($order);

        // Mantém TTL do bloqueio ERP vivo enquanto grava/edita.
        $user = \Illuminate\Support\Facades\Auth::user();
        if ($user instanceof \App\Models\User) {
            $viLocks->tocarErpPorForcaVendasOrderId((int) $order->id, $user);
            $fvLocks->tocarErp($order, $user);
        }

        if (! in_array((string) $order->situacao, self::situacoesEditaveis(), true)) {
            throw new \RuntimeException('Este pedido não pode mais ser editado (situação: '.$order->situacaoLabel().').');
        }

        // Reabertura no Monitor mantém venda_id com status aberto — ainda editável.
        // Fechada/cancelada (ou inexistente) bloqueia como faturado/encerrado.
        if ($order->venda_id) {
            $venda = Venda::query()->find((int) $order->venda_id);

            if ($venda instanceof Venda && $venda->status === Venda::STATUS_ABERTO) {
                return;
            }

            if ($venda instanceof Venda && $venda->status === Venda::STATUS_CANCELADO) {
                throw new \RuntimeException('Pedido com venda cancelada. Não é possível editar.');
            }

            throw new \RuntimeException('Pedido já faturado. Não é possível editar.');
        }
    }

    /**
     * Mesmas regras de assertEditavel(), sem renovar a trava.
     * Uso exclusivo da Tela de Vendas durante a edição aberta.
     *
     * @throws \RuntimeException
     */
    public function assertEditavelSemRenovar(ForcaVendasOrder $order): void
    {
        if ($order->tipo !== ForcaVendasOrder::TIPO_PEDIDO) {
            throw new \RuntimeException('Somente pedidos podem ser editados nesta tela.');
        }

        // Pedidos originados no Vendas Internas: bloqueio persistente EM EDIÇÃO NO VI.
        $viLocks = app(\App\Support\VendasInternas\VendasInternasEdicaoLockService::class);
        $viLocks->assertForcaVendasOrderLivre($order);

        // Pedidos do App Força de Vendas em reabertura: bloqueio EM EDIÇÃO NO FV.
        $fvLocks = app(ForcaVendasEdicaoLockService::class);
        $fvLocks->assertNaoEmEdicaoFv($order);

        if (! in_array((string) $order->situacao, self::situacoesEditaveis(), true)) {
            throw new \RuntimeException('Este pedido não pode mais ser editado (situação: '.$order->situacaoLabel().').');
        }

        // Reabertura no Monitor mantém venda_id com status aberto — ainda editável.
        // Fechada/cancelada (ou inexistente) bloqueia como faturado/encerrado.
        if ($order->venda_id) {
            $venda = Venda::query()->find((int) $order->venda_id);

            if ($venda instanceof Venda && $venda->status === Venda::STATUS_ABERTO) {
                return;
            }

            if ($venda instanceof Venda && $venda->status === Venda::STATUS_CANCELADO) {
                throw new \RuntimeException('Pedido com venda cancelada. Não é possível editar.');
            }

            throw new \RuntimeException('Pedido já faturado. Não é possível editar.');
        }
    }

    /**
     * Tela de Vendas: o operador ainda é dono das travas FV e VI, dentro do prazo.
     * Não renova e não retoma trava vencida.
     *
     * @throws \RuntimeException
     */
    public function assertTravasPropriasTelaVenda(ForcaVendasOrder $order, User $user): void
    {
        $fvLocks = app(ForcaVendasEdicaoLockService::class);

        if ($fvLocks->colunasErpDisponiveis()) {
            $donoFv = (int) ($order->em_edicao_erp_user_id ?? 0);

            if (! $fvLocks->estaEmEdicaoErp($order, respeitarTtl: true) || $donoFv !== (int) $user->id) {
                throw new \RuntimeException($this->mensagemTravaPerdidaTelaVenda(
                    $fvLocks->estaEmEdicaoErp($order, respeitarTtl: false) && $donoFv > 0 && $donoFv !== (int) $user->id,
                    false,
                ));
            }
        }

        $viLocks = app(\App\Support\VendasInternas\VendasInternasEdicaoLockService::class);
        $vi = $viLocks->porForcaVendasOrderId((int) $order->id);

        if ($vi !== null && $viLocks->colunasErpDisponiveis()) {
            $donoVi = (int) ($vi->em_edicao_erp_user_id ?? 0);

            if (! $viLocks->estaEmEdicaoErp($vi, respeitarTtl: true) || $donoVi !== (int) $user->id) {
                throw new \RuntimeException($this->mensagemTravaPerdidaTelaVenda(
                    $viLocks->estaEmEdicaoErp($vi, respeitarTtl: false) && $donoVi > 0 && $donoVi !== (int) $user->id,
                    true,
                ));
            }
        }
    }

    /**
     * Renova as travas FV e VI deste operador sem alterar updated_at.
     * Trava vencida ou de outro operador não é renovada nem retomada.
     *
     * @throws \RuntimeException
     */
    public function renovarTravasTelaVenda(ForcaVendasOrder $order, User $user): void
    {
        $this->assertTravasPropriasTelaVenda($order, $user);

        $fvLocks = app(ForcaVendasEdicaoLockService::class);
        if ($fvLocks->colunasErpDisponiveis()) {
            $order->timestamps = false;
            $order->forceFill(['em_edicao_erp_at' => now()])->save();
        }

        $viLocks = app(\App\Support\VendasInternas\VendasInternasEdicaoLockService::class);
        $vi = $viLocks->porForcaVendasOrderId((int) $order->id);

        if ($vi !== null && $viLocks->colunasErpDisponiveis()) {
            $vi->timestamps = false;
            $vi->forceFill(['em_edicao_erp_at' => now()])->save();
        }
    }

    private function mensagemTravaPerdidaTelaVenda(bool $outroOperador, bool $vendasInternas): string
    {
        if ($outroOperador) {
            return 'Documento já está em edição no ERP por outro usuário (EM EDIÇÃO NO ERP).';
        }

        return $vendasInternas
            ? 'A edição deste pedido no Vendas Internas expirou ou foi liberada. Reabra o pedido para continuar.'
            : 'A edição deste pedido expirou ou foi liberada. Reabra o pedido para continuar.';
    }

    /**
     * Isolamento multiempresa: o DAV deve pertencer à empresa informada.
     *
     * @throws \RuntimeException
     */
    public function assertOrderDaEmpresa(ForcaVendasOrder $order, int $empresaId): void
    {
        if ($empresaId <= 0) {
            throw new \RuntimeException('Empresa da operação inválida.');
        }

        $orderEmpresaId = (int) ($order->empresa_id ?? 0);

        if ($orderEmpresaId <= 0) {
            throw new \RuntimeException(
                'Este pedido não possui empresa vinculada e não pode ser operado pela Tela de Venda.'
            );
        }

        if ($orderEmpresaId !== $empresaId) {
            throw new \RuntimeException(
                'Este pedido pertence a outra empresa. Selecione a empresa correta antes de abrir, gravar ou faturar.'
            );
        }

        if (! ErpContext::userCanAccessEmpresa($empresaId)) {
            throw new \RuntimeException('Sem permissão para a empresa deste pedido.');
        }
    }

    /**
     * Grava pedido novo ou atualiza um existente (Pedido + ForcaVendasOrder).
     *
     * @param  array{
     *   empresa_id?: int|null,
     *   cliente_id: int,
     *   vendedor_id?: int|null,
     *   caixa_conta_id?: int|null,
     *   estoque_id?: int|null,
     *   observacoes?: string|null,
     *   cpf_nota?: string|null,
     *   desconto_valor?: float,
     *   percentual_desconto?: float,
     *   forma_pagamento_id?: int|null,
     *   forma_pagamento?: string|null,
     *   tabela_prazo_dias?: list<int>|string|null,
     *   itens: list<array{product_id: int, quantidade: float, preco_unitario: float, desconto?: float, acrescimo?: float, descricao?: string|null, product_grade_id?: int|null}>
     * }  $data
     */
    public function gravarPedido(User $user, array $data, ?ForcaVendasOrder $existente = null): ForcaVendasOrder
    {
        if ($existente) {
            return $this->atualizarPedido($existente, $user, $data);
        }

        return $this->criarPedido($user, $data);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function criarPedido(User $user, array $data): ForcaVendasOrder
    {
        $empresaId = $this->resolverEmpresaIdOperacao($data, $user);
        [$clienteId, $itens, $vendedorId, $descontoValor, $percentualDesconto, $formaId, $formaNome] = $this->validarPayload($data, $user, $empresaId);

        // Idempotência Tela de Venda: UUID da operação congelado na Page (F3/Sair/F10).
        // Fallback: gera novo (chamadas sem uuid). Numeração Pedido::nextNumero preservada.
        $uuid = trim((string) ($data['uuid'] ?? ''));
        if ($uuid === '' || ! Str::isUuid($uuid)) {
            $uuid = (string) Str::uuid();
        }

        $existentePorUuid = ForcaVendasOrder::query()->where('uuid', $uuid)->first();
        if ($existentePorUuid instanceof ForcaVendasOrder) {
            return $this->orderIdempotenteExistente($existentePorUuid, $empresaId);
        }

        $momentoLocal = ErpTimezone::toLocal();

        try {
            return DB::transaction(function () use (
                $user,
                $uuid,
                $clienteId,
                $vendedorId,
                $itens,
                $descontoValor,
                $percentualDesconto,
                $formaId,
                $formaNome,
                $data,
                $momentoLocal,
                $empresaId,
            ): ForcaVendasOrder {
                // Revalida empresa da sessão dentro da TX (troca em outra aba).
                $this->assertSessaoCompativelComEmpresa($empresaId);

                // Corrida residual: outro request pode ter criado entre o find e a TX.
                $jaExiste = ForcaVendasOrder::query()->where('uuid', $uuid)->lockForUpdate()->first();
                if ($jaExiste instanceof ForcaVendasOrder) {
                    return $this->orderIdempotenteExistente($jaExiste, $empresaId);
                }

                $pedido = Pedido::query()->create([
                    'numero' => Pedido::nextNumero(),
                    'data' => $momentoLocal->toDateString(),
                    'hora' => $momentoLocal->format('H:i:s'),
                    'cliente_id' => $clienteId,
                    'vendedor_id' => $vendedorId,
                    'subtotal' => 0,
                    'percentual_desconto' => $percentualDesconto,
                    'desconto_valor' => $descontoValor,
                    'forma_pagamento' => $formaNome !== '' ? $formaNome : null,
                    'validade_dias' => 0,
                    'observacoes' => $data['observacoes'] ?? null,
                    'total' => 0,
                    'status' => Pedido::STATUS_ABERTO,
                    'plataforma' => Pedido::PLATAFORMA_FV,
                ]);

                [$subtotal, $payloadItens] = $this->gravarItens($pedido, $itens);
                $total = round($subtotal - $descontoValor, 2);

                $pedido->update([
                    'subtotal' => round($subtotal, 2),
                    'total' => $total,
                ]);

                $dataSanitizado = $this->sanitizarPrazoNoData($data, $formaId, $formaNome);
                $payload = $this->montarPayload(
                    uuid: $uuid,
                    clienteId: $clienteId,
                    payloadItens: $payloadItens,
                    descontoValor: $descontoValor,
                    percentualDesconto: $percentualDesconto,
                    formaId: $formaId,
                    formaNome: $formaNome,
                    data: $dataSanitizado,
                    tabelaPrazo: $dataSanitizado['tabela_prazo_dias'] ?? null,
                );

                $orcamentoId = filled($data['orcamento_id'] ?? null) ? (int) $data['orcamento_id'] : null;
                $orcamentoId = $orcamentoId > 0 ? $orcamentoId : null;

                // Antes de criar o DAV: lock + elegibilidade + IMPORTADO (rollback se a TX falhar).
                if ($orcamentoId !== null) {
                    app(ForcaVendasOrcamentoVinculo::class)->vincularAoGravarDav($orcamentoId);
                }

                $fvOrder = ForcaVendasOrder::query()->create([
                    'uuid' => $uuid,
                    'device_uuid' => 'monitor-web',
                    'user_id' => $user->id,
                    'empresa_id' => $empresaId,
                    'tipo' => ForcaVendasOrder::TIPO_PEDIDO,
                    'cliente_id' => $clienteId,
                    'vendedor_id' => $vendedorId,
                    'orcamento_id' => $orcamentoId,
                    'pedido_id' => $pedido->id,
                    'venda_id' => null,
                    'total' => $total,
                    'status' => ForcaVendasOrder::STATUS_IMPORTADO,
                    'situacao' => ForcaVendasOrder::SITUACAO_PENDENTE,
                    'payload' => $payload,
                    'client_created_at' => now(),
                    'received_at' => now(),
                ]);

                (new EstoqueReservaService())->reservarPedido($fvOrder, $pedido, $user);

                try {
                    app(\App\Support\Gestor\GestorPushService::class)->notifyPedidoPendente($fvOrder);
                } catch (\Throwable) {
                    // Push não deve quebrar a gravação.
                }

                return $fvOrder->fresh(['pedido', 'cliente']) ?? $fvOrder;
            });
        } catch (UniqueConstraintViolationException $e) {
            $existente = ForcaVendasOrder::query()->where('uuid', $uuid)->first();
            if ($existente instanceof ForcaVendasOrder) {
                return $this->orderIdempotenteExistente($existente, $empresaId);
            }

            throw $e;
        }
    }

    /**
     * Retorno idempotente: mesmo UUID → mesmo DAV (sem criar segundo pedido).
     */
    private function orderIdempotenteExistente(ForcaVendasOrder $order, int $empresaId): ForcaVendasOrder
    {
        $this->assertOrderDaEmpresa($order, $empresaId);

        return $order->fresh(['pedido', 'cliente']) ?? $order;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function atualizarPedido(ForcaVendasOrder $order, User $user, array $data): ForcaVendasOrder
    {
        $this->assertEditavel($order);

        $empresaId = $this->resolverEmpresaIdOperacao($data, $user, $order);
        $this->assertOrderDaEmpresa($order, $empresaId);

        [$clienteId, $itens, $vendedorId, $descontoValor, $percentualDesconto, $formaId, $formaNome] = $this->validarPayload($data, $user, $empresaId);

        return DB::transaction(function () use (
            $order,
            $user,
            $clienteId,
            $vendedorId,
            $itens,
            $descontoValor,
            $percentualDesconto,
            $formaId,
            $formaNome,
            $data,
            $empresaId,
        ): ForcaVendasOrder {
            $order = ForcaVendasOrder::query()->lockForUpdate()->findOrFail($order->id);
            $this->assertTravasPropriasTelaVenda($order, $user);
            $this->assertEditavel($order);
            $this->assertOrderDaEmpresa($order, $empresaId);
            $this->assertSessaoCompativelComEmpresa($empresaId);

            $pedido = Pedido::query()->lockForUpdate()->find($order->pedido_id);

            if (! $pedido) {
                throw new \RuntimeException('Pedido (DAV) não encontrado.');
            }

            $reserva = new EstoqueReservaService();
            $reserva->liberarPedido($order);

            PedidoItem::query()->where('pedido_id', $pedido->id)->delete();

            [$subtotal, $payloadItens] = $this->gravarItens($pedido, $itens);
            $total = round($subtotal - $descontoValor, 2);

            $pedido->update([
                'cliente_id' => $clienteId,
                'vendedor_id' => $vendedorId,
                'percentual_desconto' => $percentualDesconto,
                'desconto_valor' => $descontoValor,
                'forma_pagamento' => $formaNome !== '' ? $formaNome : null,
                'observacoes' => $data['observacoes'] ?? null,
                'subtotal' => round($subtotal, 2),
                'total' => $total,
                'status' => Pedido::STATUS_ABERTO,
            ]);

            $payloadAnterior = is_array($order->payload) ? $order->payload : [];
            $dataSanitizado = $this->sanitizarPrazoNoData($data, $formaId, $formaNome, $payloadAnterior);
            $tabelaPrazo = $dataSanitizado['tabela_prazo_dias'] ?? null;

            if (is_array($tabelaPrazo)) {
                $tabelaPrazo = implode(',', array_map('intval', $tabelaPrazo));
            }

            if ($tabelaPrazo === '') {
                $tabelaPrazo = null;
            }

            $payload = $this->montarPayload(
                uuid: (string) $order->uuid,
                clienteId: $clienteId,
                payloadItens: $payloadItens,
                descontoValor: $descontoValor,
                percentualDesconto: $percentualDesconto,
                formaId: $formaId,
                formaNome: $formaNome,
                data: $dataSanitizado,
                tabelaPrazo: $tabelaPrazo,
            );
            $payload['origem'] = 'monitor_tela_venda_edicao';
            $payload['editado_em'] = now()->toIso8601String();
            $payload['device_uuid'] = $payloadAnterior['device_uuid'] ?? 'monitor-web';

            $order->update([
                'cliente_id' => $clienteId,
                'vendedor_id' => $vendedorId,
                'total' => $total,
                'payload' => $payload,
                'status' => ForcaVendasOrder::STATUS_IMPORTADO,
            ]);

            $order = $order->fresh(['pedido', 'cliente']) ?? $order;
            $reserva->reservarPedido($order, $pedido->fresh('itens') ?? $pedido, $user);

            return $order->fresh(['pedido', 'cliente']) ?? $order;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array{0: int, 1: list<array<string, mixed>>, 2: int|null, 3: float, 4: float, 5: int|null, 6: string}
     */
    private function validarPayload(array $data, User $user, ?int $empresaIdOperacao = null): array
    {
        $clienteId = (int) ($data['cliente_id'] ?? 0);
        $itens = is_array($data['itens'] ?? null) ? $data['itens'] : [];

        if ($clienteId <= 0 || ! Person::query()->whereKey($clienteId)->exists()) {
            throw new \RuntimeException('Selecione um cliente válido.');
        }

        if ($itens === []) {
            throw new \RuntimeException('Inclua ao menos um item na venda.');
        }

        $empresaId = $empresaIdOperacao ?? $this->resolverEmpresaIdOperacao($data, $user);
        $this->assertSessaoCompativelComEmpresa($empresaId);

        $vendedorId = (int) ($data['vendedor_id'] ?? $user->vendedor_id ?? 0) ?: null;
        $this->assertVendedorDaEmpresa($vendedorId, $empresaId);

        $caixaId = filled($data['caixa_conta_id'] ?? null) ? (int) $data['caixa_conta_id'] : null;

        // Sem caixa vinculado/selecionado: CAIXA GERAL (padrão).
        if ($caixaId === null || $caixaId <= 0) {
            $caixaId = (int) CaixaConta::ensureCaixaGeral()->id;
        }

        $this->assertCaixaDaEmpresa($caixaId, $user, $empresaId);

        $estoqueId = filled($data['estoque_id'] ?? null) ? (int) $data['estoque_id'] : null;

        if ($estoqueId === null || $estoqueId <= 0) {
            $productIds = collect($itens)
                ->pluck('product_id')
                ->filter(fn ($id): bool => (int) $id > 0)
                ->map(fn ($id): int => (int) $id)
                ->unique()
                ->values()
                ->all();

            if ($productIds !== []) {
                $temProdutoFisico = Product::query()
                    ->whereIn('id', $productIds)
                    ->where('is_servico', false)
                    ->exists();

                if ($temProdutoFisico) {
                    throw new \RuntimeException(
                        'Depósito de estoque não definido. Vincule um estoque ao vendedor antes de vender produtos.'
                    );
                }
            }
        } else {
            $this->assertEstoqueDaEmpresa($estoqueId, $vendedorId, $empresaId);
        }

        $descontoValor = round((float) ($data['desconto_valor'] ?? 0), 2);
        $percentualDesconto = round((float) ($data['percentual_desconto'] ?? 0), 4);
        $formaId = filled($data['forma_pagamento_id'] ?? null) ? (int) $data['forma_pagamento_id'] : null;
        $formaNome = trim((string) ($data['forma_pagamento'] ?? ''));

        if ($formaId && $formaNome === '') {
            $formaNome = (string) (FormaPagamento::query()->whereKey($formaId)->value('descricao') ?? '');
        }

        return [$clienteId, $itens, $vendedorId, $descontoValor, $percentualDesconto, $formaId, $formaNome];
    }

    /**
     * Empresa da operação: payload congelado da tela → order → sessão → user.
     *
     * @param  array<string, mixed>  $data
     */
    private function resolverEmpresaIdOperacao(array $data, User $user, ?ForcaVendasOrder $order = null): int
    {
        $fromData = filled($data['empresa_id'] ?? null) ? (int) $data['empresa_id'] : 0;
        $fromOrder = $order && $order->empresa_id ? (int) $order->empresa_id : 0;
        $fromSessao = (int) (ErpContext::currentEmpresaId() ?? 0);
        $fromUser = (int) ($user->empresa_id ?? 0);

        $empresaId = $fromData > 0
            ? $fromData
            : ($fromOrder > 0 ? $fromOrder : ($fromSessao > 0 ? $fromSessao : $fromUser));

        if ($empresaId <= 0) {
            throw new \RuntimeException('Nenhuma empresa selecionada para gravar a venda.');
        }

        if (! ErpContext::userCanAccessEmpresa($empresaId, $user)) {
            throw new \RuntimeException('Sem permissão para a empresa da venda.');
        }

        // Payload e pedido existentes não podem divergir.
        if ($fromData > 0 && $fromOrder > 0 && $fromData !== $fromOrder) {
            throw new \RuntimeException('Empresa do contexto diverge da empresa do pedido.');
        }

        return $empresaId;
    }

    /**
     * @throws \RuntimeException
     */
    private function assertSessaoCompativelComEmpresa(int $empresaId): void
    {
        $sessao = ErpContext::currentEmpresaId();

        if ($sessao === null || (int) $sessao !== $empresaId) {
            throw new \RuntimeException(
                'A empresa ativa foi alterada. Retorne à empresa original da venda '
                .'antes de gravar ou faturar.'
            );
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function assertVendedorDaEmpresa(?int $vendedorId, int $empresaId): void
    {
        if ($vendedorId === null || $vendedorId <= 0) {
            throw new \RuntimeException('Selecione um vendedor válido para a venda.');
        }

        $vendedor = Vendedor::query()->with('empresas')->find($vendedorId);

        if (! $vendedor) {
            throw new \RuntimeException('Vendedor inválido.');
        }

        if (! $vendedor->ativo || ! $vendedor->efetua_venda) {
            throw new \RuntimeException('Vendedor inativo ou sem permissão de venda.');
        }

        $ok = (int) ($vendedor->empresa_id ?? 0) === $empresaId
            || $vendedor->empresas->contains(fn ($e): bool => (int) $e->id === $empresaId);

        if (! $ok) {
            throw new \RuntimeException('Vendedor não autorizado para a empresa desta venda.');
        }
    }

    /**
     * @throws \RuntimeException
     */
    private function assertCaixaDaEmpresa(int $caixaId, User $user, int $empresaId): void
    {
        $geralId = (int) CaixaConta::ensureCaixaGeral()->id;

        if ($caixaId === $geralId) {
            return;
        }

        if (! CaixaConta::query()->whereKey($caixaId)->where('ativo', true)->exists()) {
            throw new \RuntimeException('Caixa inválido ou inativo.');
        }

        $opcoes = app(VendaCaixaDestinoResolver::class)->opcoesParaUsuario($user, $empresaId);
        $ids = array_map(static fn (array $op): int => (int) ($op['id'] ?? 0), $opcoes);

        if (! in_array($caixaId, $ids, true)) {
            throw new \RuntimeException('Caixa não autorizado para a empresa desta venda.');
        }
    }

    /**
     * Depósito deve pertencer à empresa e, se o vendedor tiver vínculo, coincidir com ele.
     *
     * @throws \RuntimeException
     */
    private function assertEstoqueDaEmpresa(int $estoqueId, ?int $vendedorId, int $empresaId): void
    {
        $estoque = Estoque::query()->find($estoqueId);

        if (! $estoque || ! $estoque->ativo) {
            throw new \RuntimeException('Depósito de estoque inválido ou inativo.');
        }

        $estoqueEmpresa = (int) ($estoque->empresa_id ?? 0);

        if ($estoqueEmpresa > 0 && $estoqueEmpresa !== $empresaId) {
            throw new \RuntimeException('Depósito não pertence à empresa desta venda.');
        }

        if ($vendedorId && $vendedorId > 0) {
            $vendedorEstoqueId = (int) (Vendedor::query()->whereKey($vendedorId)->value('estoque_id') ?? 0);

            if ($vendedorEstoqueId > 0 && $vendedorEstoqueId !== $estoqueId) {
                throw new \RuntimeException('Depósito não corresponde ao vínculo do vendedor da venda.');
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $itens
     * @return array{0: float, 1: list<array<string, mixed>>}
     */
    private function gravarItens(Pedido $pedido, array $itens): array
    {
        $subtotal = 0.0;
        $linha = 1;
        $payloadItens = [];

        $productIds = [];
        foreach ($itens as $item) {
            $pid = (int) ($item['product_id'] ?? 0);
            if ($pid > 0) {
                $productIds[$pid] = $pid;
            }
        }

        /** @var \Illuminate\Support\Collection<int, Product> $products */
        $products = $productIds === []
            ? collect()
            : Product::query()
                ->whereIn('id', array_values($productIds))
                ->get(['id', 'descricao'])
                ->keyBy('id');

        foreach ($itens as $item) {
            $productId = (int) ($item['product_id'] ?? 0);
            $product = $productId > 0 ? $products->get($productId) : null;

            if (! $product) {
                throw new \RuntimeException('Produto inválido no item '.$linha.'.');
            }

            $quantidade = (float) ($item['quantidade'] ?? 0);
            $precoInformado = (float) ($item['preco_unitario'] ?? 0);
            $acrItem = (float) ($item['acrescimo'] ?? 0);
            $descItem = (float) ($item['desconto'] ?? 0);

            if ($quantidade <= 0 || $precoInformado <= 0) {
                throw new \RuntimeException('Quantidade/preço inválidos no item '.$linha.'.');
            }

            // PedidoItem não tem acréscimo: incorpora no unitário para não perder valor.
            $precoPedido = $precoInformado;
            if ($acrItem > 0 && $quantidade > 0) {
                $precoPedido = round($precoInformado + ($acrItem / $quantidade), 2);
            }

            $totalItem = round(($quantidade * $precoInformado) + $acrItem - $descItem, 2);
            $subtotal += $totalItem;
            $descricao = (string) ($item['descricao'] ?? $product->descricao ?? '');

            PedidoItem::query()->create([
                'pedido_id' => $pedido->id,
                'item' => $linha,
                'product_id' => $productId,
                'product_grade_id' => $item['product_grade_id'] ?? null,
                'quantidade' => $quantidade,
                'preco_unitario' => $precoPedido,
                'total' => $totalItem,
                'desconto' => $descItem,
                'descricao' => $descricao,
            ]);

            $payloadItens[] = [
                'product_id' => $productId,
                'product_grade_id' => $item['product_grade_id'] ?? null,
                'quantidade' => $quantidade,
                'preco_unitario' => $precoInformado,
                'preco_manual' => (bool) ($item['preco_manual'] ?? false),
                'desconto' => $descItem,
                'acrescimo' => $acrItem,
                'descricao' => $descricao,
            ];

            $linha++;
        }

        return [$subtotal, $payloadItens];
    }

    /**
     * @param  list<array<string, mixed>>  $payloadItens
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function montarPayload(
        string $uuid,
        int $clienteId,
        array $payloadItens,
        float $descontoValor,
        float $percentualDesconto,
        ?int $formaId,
        string $formaNome,
        array $data,
        mixed $tabelaPrazo,
    ): array {
        $acrescimoValor = round(array_sum(array_map(
            static fn (array $i): float => (float) ($i['acrescimo'] ?? 0),
            $payloadItens,
        )), 2);

        $descontoExibicao = $descontoValor > 0
            ? $descontoValor
            : round(array_sum(array_map(
                static fn (array $i): float => (float) ($i['desconto'] ?? 0),
                $payloadItens,
            )), 2);

        $mantemPrazo = $this->formaMantemCamposPrazo($formaId, $formaNome, $data);
        $condicao = array_key_exists('condicao_pagamento', $data)
            ? $data['condicao_pagamento']
            : null;

        $payload = [
            'uuid' => $uuid,
            'device_uuid' => 'monitor-web',
            'tipo' => ForcaVendasOrder::TIPO_PEDIDO,
            'cliente_id' => $clienteId,
            'itens' => $payloadItens,
            'desconto_valor' => $descontoExibicao,
            'percentual_desconto' => $percentualDesconto,
            'acrescimo_valor' => $acrescimoValor,
            'forma_pagamento' => $formaNome !== '' ? $formaNome : null,
            'forma_pagamento_id' => $formaId,
            'tabela_prazo_dias' => $mantemPrazo ? $tabelaPrazo : null,
            'condicao_pagamento' => $mantemPrazo ? $condicao : null,
            'cartao_canhoto' => $mantemPrazo && is_array($data['cartao_canhoto'] ?? null)
                ? $data['cartao_canhoto']
                : null,
            'caixa_conta_id' => filled($data['caixa_conta_id'] ?? null) ? (int) $data['caixa_conta_id'] : null,
            'estoque_id' => filled($data['estoque_id'] ?? null) ? (int) $data['estoque_id'] : null,
            'observacoes' => $data['observacoes'] ?? null,
            'cpf_nota' => filled($data['cpf_nota'] ?? null) ? trim((string) $data['cpf_nota']) : null,
            'created_at' => now()->toIso8601String(),
            'origem' => 'monitor_tela_venda',
        ];

        // Pagamento misto: lista com valores reais (sem migration; só JSON do payload).
        if (isset($data['pagamentos']) && is_array($data['pagamentos']) && $data['pagamentos'] !== []) {
            $payload['pagamentos'] = array_values(array_filter(
                $data['pagamentos'],
                static function (mixed $p): bool {
                    if (! is_array($p)) {
                        return false;
                    }
                    $valor = isset($p['valor']) && is_numeric($p['valor'])
                        ? (float) $p['valor']
                        : 0.0;

                    return $valor > 0.009;
                },
            ));
        }

        // TROCA rateada nos itens (Tela de Venda): meta para comissão respeitar nao_pagar_comissao.
        if (isset($data['troca_desconto']) && is_array($data['troca_desconto'])) {
            $tv = round((float) ($data['troca_desconto']['valor'] ?? 0), 2);
            if ($tv > 0.009) {
                $payload['troca_desconto'] = [
                    'valor' => $tv,
                    'forma_pagamento_id' => (int) ($data['troca_desconto']['forma_pagamento_id'] ?? 0),
                    'descricao' => (string) ($data['troca_desconto']['descricao'] ?? 'TROCA'),
                    'nao_pagar_comissao' => (bool) ($data['troca_desconto']['nao_pagar_comissao'] ?? false),
                ];
            }
        }

        return $payload;
    }

    /**
     * Null explícito em tabela_prazo_dias / cartao_canhoto / condicao_pagamento
     * não ressuscita valor antigo do payload (evita `??` indevido).
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $payloadAnterior
     * @return array<string, mixed>
     */
    private function sanitizarPrazoNoData(
        array $data,
        ?int $formaId,
        string $formaNome,
        array $payloadAnterior = [],
    ): array {
        if (array_key_exists('tabela_prazo_dias', $data)) {
            $tabela = $data['tabela_prazo_dias'];
        } else {
            $tabela = $payloadAnterior['tabela_prazo_dias'] ?? null;
        }

        if (is_array($tabela)) {
            $tabela = implode(',', array_map('intval', $tabela));
        }

        if ($tabela === '') {
            $tabela = null;
        }

        if (array_key_exists('cartao_canhoto', $data)) {
            $canhoto = is_array($data['cartao_canhoto']) ? $data['cartao_canhoto'] : null;
        } else {
            $canhoto = is_array($payloadAnterior['cartao_canhoto'] ?? null)
                ? $payloadAnterior['cartao_canhoto']
                : null;
        }

        if (array_key_exists('condicao_pagamento', $data)) {
            $condicao = $data['condicao_pagamento'];
        } else {
            $condicao = $payloadAnterior['condicao_pagamento'] ?? null;
        }

        $data['tabela_prazo_dias'] = $tabela;
        $data['cartao_canhoto'] = $canhoto;
        $data['condicao_pagamento'] = $condicao !== '' ? $condicao : null;

        if (! $this->formaMantemCamposPrazo($formaId, $formaNome, $data)) {
            $data['tabela_prazo_dias'] = null;
            $data['cartao_canhoto'] = null;
            $data['condicao_pagamento'] = null;
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function formaMantemCamposPrazo(?int $formaId, string $formaNome, array $data): bool
    {
        // Sem forma na gravação (ex.: pendente): preserva prazo já negociado.
        if ((! $formaId || $formaId <= 0) && trim($formaNome) === '') {
            return true;
        }

        $canhoto = $data['cartao_canhoto'] ?? null;
        $temCanhoto = is_array($canhoto) && ! empty($canhoto['dias']) && is_array($canhoto['dias']);

        // Misto: qualquer linha a prazo/cartão/CR mantém os campos de prazo do payload.
        $pagamentos = $data['pagamentos'] ?? null;
        if (is_array($pagamentos) && $pagamentos !== []) {
            foreach ($pagamentos as $pag) {
                if (! is_array($pag)) {
                    continue;
                }

                $linha = [
                    'forma' => (string) ($pag['descricao'] ?? $pag['forma_pagamento'] ?? $pag['forma'] ?? ''),
                    'tipo' => (string) ($pag['tipo'] ?? ''),
                    'tipo_movimento' => (string) ($pag['tipo_movimento'] ?? ''),
                    'aparece_contas_receber' => (bool) ($pag['aparece_contas_receber'] ?? false),
                ];

                if (PdvFinalizarPagamentosHelper::isFormaCartao($linha)) {
                    if ($temCanhoto) {
                        return true;
                    }

                    continue;
                }

                if (PdvFinalizarPagamentosHelper::precisaParcelasCarne($linha)) {
                    return true;
                }

                if (FormaPagamentoDestino::geraContasReceber($linha)) {
                    return true;
                }
            }

            // Misto só à vista (dinheiro/PIX/caixa): não mantém prazo residual.
            return false;
        }

        $formaModel = $formaId && $formaId > 0
            ? FormaPagamento::query()->find($formaId)
            : null;

        if (! $formaModel && $formaNome !== '') {
            $formaModel = FormaPagamento::query()
                ->whereRaw('UPPER(TRIM(descricao)) = ?', [mb_strtoupper($formaNome, 'UTF-8')])
                ->orderByDesc('ativo')
                ->first();
        }

        $pagamento = [
            'forma' => $formaNome !== '' ? $formaNome : (string) ($formaModel?->descricao ?? ''),
            'tipo' => (string) ($formaModel?->tipo ?? ''),
            'tipo_movimento' => (string) ($formaModel?->tipo_movimento ?? ''),
            'aparece_contas_receber' => (bool) ($formaModel?->aparece_contas_receber ?? false),
        ];

        // Cartão: só mantém prazo do canhoto (não herda carnê antigo).
        if (PdvFinalizarPagamentosHelper::isFormaCartao($pagamento)) {
            return $temCanhoto;
        }

        if (PdvFinalizarPagamentosHelper::precisaParcelasCarne($pagamento)) {
            return true;
        }

        if ($formaModel !== null && FormaPagamentoDestino::geraContasReceber($formaModel)) {
            return true;
        }

        return false;
    }

    /**
     * Copia só o comercial de um pedido cancelado para um DAV novo e pendente.
     * Venda, financeiro e fiscal do original não são copiados.
     * Reserva ativa do cancelado é liberada; só o clone fica segurando estoque.
     */
    public function clonarPedidoCancelado(
        ForcaVendasOrder $order,
        User $user,
        ?callable $aoAvancar = null,
    ): ForcaVendasOrder {
        $avancar = function (string $nome) use ($aoAvancar): void {
            if ($aoAvancar !== null) {
                $aoAvancar($nome);
            }
        };

        $avancar('Validando pedido cancelado');

        if ($order->tipo !== ForcaVendasOrder::TIPO_PEDIDO) {
            throw new \RuntimeException('Somente pedidos podem ser clonados nesta tela.');
        }

        if ($order->situacao !== ForcaVendasOrder::SITUACAO_CANCELADO) {
            throw new \RuntimeException('Somente um pedido cancelado pode ser clonado por aqui.');
        }

        $order->loadMissing('pedido.itens');
        $pedidoOrigem = $order->pedido;
        $payload = is_array($order->payload) ? $order->payload : [];
        $payloadItens = is_array($payload['itens'] ?? null) ? $payload['itens'] : [];
        $linhas = $pedidoOrigem
            ? $this->linhasComerciais($pedidoOrigem, $payloadItens)
            : $this->linhasComerciaisDoPayload($payloadItens);

        if ($linhas === []) {
            throw new \RuntimeException('Pedido cancelado sem itens para clonar.');
        }

        $clienteId = (int) ($order->cliente_id ?: $pedidoOrigem?->cliente_id ?: ($payload['cliente_id'] ?? 0));

        if ($clienteId <= 0 || ! Person::query()->whereKey($clienteId)->exists()) {
            throw new \RuntimeException('Pedido cancelado sem cliente válido para clonar.');
        }

        $vendedorId = (int) ($order->vendedor_id ?: $pedidoOrigem?->vendedor_id ?: 0) ?: null;
        $uuid = (string) Str::uuid();
        $momentoLocal = ErpTimezone::toLocal();

        return DB::transaction(function () use (
            $order,
            $user,
            $pedidoOrigem,
            $payload,
            $linhas,
            $clienteId,
            $vendedorId,
            $uuid,
            $momentoLocal,
            $avancar,
        ): ForcaVendasOrder {
            $avancar('Preparando clonagem');

            $travado = ForcaVendasOrder::query()->whereKey($order->getKey())->lockForUpdate()->first();

            if (! $travado instanceof ForcaVendasOrder
                || $travado->situacao !== ForcaVendasOrder::SITUACAO_CANCELADO) {
                throw new \RuntimeException('O pedido não está mais cancelado.');
            }

            $avancar('Copiando cliente e vendedor');
            $avancar('Copiando itens');
            $avancar('Copiando condições comerciais');

            $descontoValor = round((float) ($pedidoOrigem?->desconto_valor ?? ($payload['desconto_valor'] ?? 0)), 2);
            $percentualDesconto = round((float) ($pedidoOrigem?->percentual_desconto ?? ($payload['percentual_desconto'] ?? 0)), 4);
            $subtotal = round(array_sum(array_map(
                static fn (array $linha): float => (float) $linha['total'],
                $linhas,
            )), 2);
            $total = round((float) ($pedidoOrigem?->total ?? ($subtotal - $descontoValor)), 2);
            $formaNome = trim((string) ($pedidoOrigem?->forma_pagamento ?? ($payload['forma_pagamento'] ?? '')));
            $observacoes = $pedidoOrigem?->observacoes ?? ($payload['observacoes'] ?? null);

            $avancar('Gerando novo DAV/pedido');

            $pedido = Pedido::query()->create([
                'numero' => Pedido::nextNumero(),
                'data' => $momentoLocal->toDateString(),
                'hora' => $momentoLocal->format('H:i:s'),
                'cliente_id' => $clienteId,
                'cliente_nome' => $pedidoOrigem?->cliente_nome,
                'cliente_cpf_cnpj' => $pedidoOrigem?->cliente_cpf_cnpj,
                'cliente_endereco' => $pedidoOrigem?->cliente_endereco,
                'cliente_numero' => $pedidoOrigem?->cliente_numero,
                'cliente_bairro' => $pedidoOrigem?->cliente_bairro,
                'cliente_cep' => $pedidoOrigem?->cliente_cep,
                'cliente_cidade' => $pedidoOrigem?->cliente_cidade,
                'cliente_uf' => $pedidoOrigem?->cliente_uf,
                'cliente_fone' => $pedidoOrigem?->cliente_fone,
                'cliente_whatsapp' => $pedidoOrigem?->cliente_whatsapp,
                'vendedor_id' => $vendedorId,
                'subtotal' => $subtotal,
                'percentual_desconto' => $percentualDesconto,
                'desconto_valor' => $descontoValor,
                'forma_pagamento' => $formaNome !== '' ? $formaNome : null,
                'validade_dias' => (int) ($pedidoOrigem?->validade_dias ?? 0),
                'observacoes' => $observacoes,
                'total' => $total,
                'status' => Pedido::STATUS_ABERTO,
                'plataforma' => Pedido::PLATAFORMA_FV,
            ]);

            $payloadItensNovos = [];

            foreach ($linhas as $linha) {
                PedidoItem::query()->create([
                    'pedido_id' => $pedido->id,
                    'item' => $linha['item'],
                    'product_id' => $linha['product_id'],
                    'product_grade_id' => $linha['product_grade_id'],
                    'quantidade' => $linha['quantidade'],
                    'preco_unitario' => $linha['preco_unitario'],
                    'total' => $linha['total'],
                    'desconto' => $linha['desconto'],
                    'descricao' => $linha['descricao'],
                ]);
                $payloadItensNovos[] = $linha['payload'];
            }

            $novoPayload = [
                'uuid' => $uuid,
                'device_uuid' => 'monitor-web',
                'tipo' => ForcaVendasOrder::TIPO_PEDIDO,
                'cliente_id' => $clienteId,
                'itens' => $payloadItensNovos,
                'desconto_valor' => $descontoValor,
                'percentual_desconto' => $percentualDesconto,
                'acrescimo_valor' => round(array_sum(array_map(
                    static fn (array $item): float => (float) ($item['acrescimo'] ?? 0),
                    $payloadItensNovos,
                )), 2),
                'forma_pagamento' => $formaNome !== '' ? $formaNome : null,
                'forma_pagamento_id' => filled($payload['forma_pagamento_id'] ?? null)
                    ? (int) $payload['forma_pagamento_id']
                    : null,
                'observacoes' => $observacoes,
                'created_at' => now()->toIso8601String(),
                'origem' => 'monitor_tela_venda_clone',
            ];

            foreach ([
                'tabela_prazo_dias',
                'condicao_pagamento',
                'cartao_canhoto',
                'caixa_conta_id',
                'caixa_id',
                'estoque_id',
                'transporte',
                'convenio_id',
                'convenio',
                'propriedade_id',
                'propriedade',
                'local_estoque_id',
                'tabela_preco_id',
                'cpf_nota',
            ] as $chave) {
                if (! array_key_exists($chave, $payload) || $payload[$chave] === null || $payload[$chave] === '') {
                    continue;
                }

                $novoPayload[$chave] = $payload[$chave];
            }

            $fvOrder = ForcaVendasOrder::query()->create([
                'uuid' => $uuid,
                'device_uuid' => 'monitor-web',
                'user_id' => $user->id,
                'empresa_id' => $order->empresa_id ?: (ErpContext::currentEmpresaId() ?? $user->empresa_id),
                'tipo' => ForcaVendasOrder::TIPO_PEDIDO,
                'cliente_id' => $clienteId,
                'vendedor_id' => $vendedorId,
                'pedido_id' => $pedido->id,
                'venda_id' => null,
                'total' => $total,
                'status' => ForcaVendasOrder::STATUS_IMPORTADO,
                'situacao' => ForcaVendasOrder::SITUACAO_PENDENTE,
                'payload' => $novoPayload,
                'client_created_at' => now(),
                'received_at' => now(),
            ]);

            $avancar('Criando reserva de estoque');

            $reservas = new EstoqueReservaService();
            $reservas->liberarPedido($travado);
            $reservas->reservarPedido(
                $fvOrder,
                $pedido->fresh('itens') ?? $pedido,
                $user,
            );

            return $fvOrder->fresh(['pedido', 'cliente']) ?? $fvOrder;
        });
    }

    /**
     * @param  list<array<string, mixed>>  $payloadItens
     * @return list<array<string, mixed>>
     */
    private function linhasComerciais(Pedido $pedido, array $payloadItens): array
    {
        $fila = [];

        foreach ($payloadItens as $raw) {
            if (! is_array($raw)) {
                continue;
            }

            $chave = ((int) ($raw['product_id'] ?? 0)).':'
                .(filled($raw['product_grade_id'] ?? null) ? (int) $raw['product_grade_id'] : 0);
            $fila[$chave][] = $raw;
        }

        $linhas = [];
        $numero = 1;

        foreach ($pedido->itens->sortBy(fn ($item) => (int) ($item->item ?? 0)) as $item) {
            $chave = ((int) $item->product_id).':'
                .(filled($item->product_grade_id) ? (int) $item->product_grade_id : 0);
            $raw = ! empty($fila[$chave]) ? (array_shift($fila[$chave]) ?? []) : [];

            $linhas[] = [
                'item' => $numero,
                'product_id' => (int) $item->product_id,
                'product_grade_id' => $item->product_grade_id ? (int) $item->product_grade_id : null,
                'quantidade' => $item->quantidade,
                'preco_unitario' => $item->preco_unitario,
                'total' => $item->total,
                'desconto' => $item->desconto ?? 0,
                'descricao' => $item->descricao,
                'payload' => $this->itemPayloadComercial($raw, $item),
            ];
            $numero++;
        }

        return $linhas;
    }

    /**
     * @param  list<mixed>  $payloadItens
     * @return list<array<string, mixed>>
     */
    private function linhasComerciaisDoPayload(array $payloadItens): array
    {
        $linhas = [];
        $numero = 1;

        foreach ($payloadItens as $raw) {
            if (! is_array($raw) || (int) ($raw['product_id'] ?? 0) <= 0) {
                continue;
            }

            $quantidade = (float) ($raw['quantidade'] ?? 0);
            $preco = (float) ($raw['preco_unitario'] ?? 0);
            $desconto = (float) ($raw['desconto'] ?? 0);
            $acrescimo = (float) ($raw['acrescimo'] ?? 0);

            $linhas[] = [
                'item' => $numero,
                'product_id' => (int) $raw['product_id'],
                'product_grade_id' => filled($raw['product_grade_id'] ?? null) ? (int) $raw['product_grade_id'] : null,
                'quantidade' => $quantidade,
                'preco_unitario' => $preco,
                'total' => round(($quantidade * $preco) + $acrescimo - $desconto, 2),
                'desconto' => $desconto,
                'descricao' => $raw['descricao'] ?? null,
                'payload' => $this->itemPayloadComercial($raw, null),
            ];
            $numero++;
        }

        return $linhas;
    }

    /**
     * @param  array<string, mixed>  $raw
     * @return array<string, mixed>
     */
    private function itemPayloadComercial(array $raw, ?PedidoItem $item): array
    {
        $payload = [
            'product_id' => (int) ($item?->product_id ?? $raw['product_id'] ?? 0),
            'product_grade_id' => filled($item?->product_grade_id ?? $raw['product_grade_id'] ?? null)
                ? (int) ($item?->product_grade_id ?? $raw['product_grade_id'])
                : null,
            'quantidade' => (float) ($raw['quantidade'] ?? $item?->quantidade ?? 0),
            'preco_unitario' => (float) ($raw['preco_unitario'] ?? $item?->preco_unitario ?? 0),
            'desconto' => (float) ($raw['desconto'] ?? $item?->desconto ?? 0),
            'acrescimo' => (float) ($raw['acrescimo'] ?? 0),
            'descricao' => (string) ($raw['descricao'] ?? $item?->descricao ?? ''),
        ];

        if (filled($raw['codigo'] ?? null)) {
            $payload['codigo'] = (string) $raw['codigo'];
        }

        return $payload;
    }
}
