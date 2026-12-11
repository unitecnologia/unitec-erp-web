<?php

namespace App\Http\Controllers\Api\UnitecOs;

use App\Models\OrdemServico;
use App\Models\OsVeiculo;
use App\Models\Person;
use App\Models\User;
use App\Support\Erp\Os\OsFiscalLock;
use App\Support\Erp\PersonCpfCnpjUnicidade;
use App\Support\Erp\PersonDocumentoDuplicadoException;
use App\Support\UnitecOs\OrdemServicoApiPayload;
use DomainException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class OrdemServicoController
{
    public function index(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $query = $this->scopedQuery($user);
        if ($query === null) {
            return response()->json(['data' => [], 'meta' => ['has_more' => false, 'full' => true]]);
        }

        $since = null;
        $sinceRaw = $request->query('since');
        if (is_string($sinceRaw) && $sinceRaw !== '') {
            try {
                $since = \Illuminate\Support\Carbon::parse($sinceRaw);
            } catch (\Throwable) {
                $since = null;
            }
        }

        if ($since !== null) {
            $query->where('updated_at', '>', $since);
        }

        // Histórico / filtros leves — sempre dentro do scopedQuery (empresa + técnico).
        $clienteId = (int) $request->query('cliente_id', 0);
        if ($clienteId > 0) {
            $query->where('cliente_id', $clienteId);
        }

        $clienteNome = trim((string) $request->query('cliente', ''));
        if ($clienteNome !== '') {
            $like = '%'.$clienteNome.'%';
            $query->where(function ($q) use ($like): void {
                $q->where('nome', 'like', $like)
                    ->orWhereHas('cliente', function ($c) use ($like): void {
                        $c->where('nome_razao', 'like', $like)
                            ->orWhere('apelido_fantasia', 'like', $like);
                    });
            });
        }

        $equipamento = trim((string) $request->query('equipamento', ''));
        if ($equipamento !== '') {
            $likeEq = '%'.$equipamento.'%';
            $query->where(function ($q) use ($likeEq): void {
                $q->where('descricao', 'like', $likeEq)
                    ->orWhere('marca', 'like', $likeEq)
                    ->orWhere('modelo', 'like', $likeEq)
                    ->orWhere('marca_veiculo', 'like', $likeEq)
                    ->orWhere('modelo_veiculo', 'like', $likeEq)
                    ->orWhere('numero_serie', 'like', $likeEq);
            });
        }

        $placa = preg_replace('/[\s\-]/', '', mb_strtoupper(trim((string) $request->query('placa', '')), 'UTF-8')) ?? '';
        if ($placa !== '') {
            $query->where(function ($q) use ($placa): void {
                $q->whereRaw("REPLACE(REPLACE(UPPER(COALESCE(placa,'')), '-', ''), ' ', '') = ?", [$placa])
                    ->orWhereRaw("REPLACE(REPLACE(UPPER(COALESCE(placa_veiculo,'')), '-', ''), ' ', '') = ?", [$placa]);
            });
        }

        $excluirId = (int) $request->query('excluir_id', 0);
        if ($excluirId > 0) {
            $query->where('id', '!=', $excluirId);
        }

        $limit = max(1, min(500, (int) $request->query('limit', 200)));
        $page = max(1, (int) $request->query('page', 1));

        $total = (clone $query)->count();
        $itens = $query
            ->with(['atendente', 'cliente', 'itens.product'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->forPage($page, $limit)
            ->get()
            ->map(static fn (OrdemServico $os): array => OrdemServicoApiPayload::from($os))
            ->values();

        return response()->json([
            'data' => $itens,
            'meta' => [
                'full' => $since === null && $page === 1 && $total <= $limit,
                'since' => $since?->toIso8601String(),
                'page' => $page,
                'limit' => $limit,
                'total' => $total,
                'has_more' => ($page * $limit) < $total,
                'pulled_at' => now()->toIso8601String(),
            ],
        ]);
    }

    public function show(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $query = $this->scopedQuery($user);
        if ($query === null) {
            return response()->json(['message' => 'OS não encontrada.'], 404);
        }

        $os = $query
            ->with(['atendente', 'cliente', 'itens'])
            ->whereKey($id)
            ->first();

        if (! $os instanceof OrdemServico) {
            return response()->json(['message' => 'OS não encontrada.'], 404);
        }

        return response()->json([
            'data' => OrdemServicoApiPayload::from($os),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $empresaId = (int) ($user->empresa_id ?? 0);
        $vendedorId = $user->vendedor_id ? (int) $user->vendedor_id : null;

        if ($empresaId <= 0) {
            throw ValidationException::withMessages([
                'empresa_id' => 'Usuário sem empresa. Não é possível criar OS.',
            ]);
        }

        if ($vendedorId === null) {
            throw ValidationException::withMessages([
                'tecnico' => 'Usuário sem técnico/vendedor vinculado.',
            ]);
        }

        if (trim((string) $request->input('app_local_uuid', '')) === '') {
            $request->merge(['app_local_uuid' => null]);
        }
        if (trim((string) $request->input('device_uuid', '')) === '') {
            $request->merge(['device_uuid' => null]);
        }

        $data = $request->validate([
            'app_local_uuid' => ['nullable', 'uuid'],
            'device_uuid' => ['nullable', 'string', 'max:120'],
            'cliente_id' => ['nullable', 'integer', 'exists:people,id'],
            'cliente' => ['required', 'string', 'max:255'],
            'telefone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'string', 'max:120'],
            'cpf_cnpj' => ['nullable', 'string', 'max:20'],
            'nome_fantasia' => ['nullable', 'string', 'max:255'],
            'cep' => ['nullable', 'string', 'max:12'],
            'endereco' => ['nullable', 'string', 'max:255'],
            'numero' => ['nullable', 'string', 'max:20'],
            'bairro' => ['nullable', 'string', 'max:120'],
            'cidade' => ['nullable', 'string', 'max:120'],
            'uf' => ['nullable', 'string', 'max:2'],
            'equipamento' => ['nullable', 'string', 'max:255'],
            'modelo' => ['nullable', 'string', 'max:120'],
            'ano' => ['nullable', 'string', 'max:40'],
            'numero_serie' => ['nullable', 'string', 'max:80'],
            'placa' => ['nullable', 'string', 'max:12'],
            'km' => ['nullable', 'integer', 'min:0', 'max:9999999'],
            'cor' => ['nullable', 'string', 'max:60'],
            'chassi' => ['nullable', 'string', 'max:40'],
            'descricao2' => ['nullable', 'string', 'max:500'],
            'problema' => ['nullable', 'string', 'max:5000'],
        ]);

        $nome = mb_strtoupper(trim((string) $data['cliente']), 'UTF-8');
        $fantasia = mb_strtoupper(trim((string) ($data['nome_fantasia'] ?? '')), 'UTF-8');
        $telefone = trim((string) ($data['telefone'] ?? ''));
        $email = mb_strtolower(trim((string) ($data['email'] ?? '')), 'UTF-8');
        $docDigits = preg_replace('/\D/', '', (string) ($data['cpf_cnpj'] ?? '')) ?? '';
        $cepDigits = preg_replace('/\D/', '', (string) ($data['cep'] ?? '')) ?? '';
        $endereco = mb_strtoupper(trim((string) ($data['endereco'] ?? '')), 'UTF-8');
        $numero = trim((string) ($data['numero'] ?? ''));
        $bairro = mb_strtoupper(trim((string) ($data['bairro'] ?? '')), 'UTF-8');
        $cidade = mb_strtoupper(trim((string) ($data['cidade'] ?? '')), 'UTF-8');
        $uf = mb_strtoupper(trim((string) ($data['uf'] ?? '')), 'UTF-8');
        $equipamento = mb_strtoupper(trim((string) ($data['equipamento'] ?? '')), 'UTF-8');
        $problema = trim((string) ($data['problema'] ?? ''));
        $equipamentoCampos = self::normalizarCamposEquipamento($data);
        $cpfCnpj = $this->formatCpfCnpj($docDigits);
        $cep = $this->formatCep($cepDigits);

        if ($nome === '') {
            throw ValidationException::withMessages([
                'cliente' => 'Informe o cliente.',
            ]);
        }

        if ($docDigits !== '' && ! in_array(strlen($docDigits), [11, 14], true)) {
            throw ValidationException::withMessages([
                'cpf_cnpj' => 'Informe um CPF (11) ou CNPJ (14) válido.',
            ]);
        }

        $appLocalUuid = isset($data['app_local_uuid'])
            ? strtolower((string) $data['app_local_uuid'])
            : null;
        $deviceUuid = isset($data['device_uuid'])
            ? trim((string) $data['device_uuid'])
            : null;

        if ($appLocalUuid !== null) {
            $existente = $this->osDoApp($empresaId, $appLocalUuid);
            if ($existente !== null) {
                return $this->respostaOsCriada($existente, false);
            }
        }

        try {
            $os = $this->gravarOsDoApp(
                $data,
                $user,
                $empresaId,
                $vendedorId,
                $nome,
                $fantasia,
                $telefone,
                $email,
                $docDigits,
                $cpfCnpj,
                $cep,
                $endereco,
                $numero,
                $bairro,
                $cidade,
                $uf,
                $equipamento,
                $problema,
                $equipamentoCampos,
                $appLocalUuid,
                $deviceUuid,
            );
        } catch (UniqueConstraintViolationException $e) {
            if ($appLocalUuid === null) {
                throw $e;
            }

            $existente = $this->osDoApp($empresaId, $appLocalUuid);
            if ($existente === null) {
                throw $e;
            }

            return $this->respostaOsCriada($existente, false);
        }

        return $this->respostaOsCriada($os, (bool) $os->getAttribute('_cliente_criado'), 201);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array{modelo: string, ano: string, numero_serie: string, placa: string, km: ?int, cor: string, chassi: string, descricao2: string}  $equipamentoCampos
     */
    private function gravarOsDoApp(
        array $data,
        User $user,
        int $empresaId,
        int $vendedorId,
        string $nome,
        string $fantasia,
        string $telefone,
        string $email,
        string $docDigits,
        string $cpfCnpj,
        string $cep,
        string $endereco,
        string $numero,
        string $bairro,
        string $cidade,
        string $uf,
        string $equipamento,
        string $problema,
        array $equipamentoCampos,
        ?string $appLocalUuid,
        ?string $deviceUuid,
    ): OrdemServico {
        return DB::transaction(function () use (
            $data,
            $user,
            $empresaId,
            $vendedorId,
            $nome,
            $fantasia,
            $telefone,
            $email,
            $docDigits,
            $cpfCnpj,
            $cep,
            $endereco,
            $numero,
            $bairro,
            $cidade,
            $uf,
            $equipamento,
            $problema,
            $equipamentoCampos,
            $appLocalUuid,
            $deviceUuid,
        ): OrdemServico {
            $clienteId = ! empty($data['cliente_id']) ? (int) $data['cliente_id'] : null;
            $person = null;

            if ($clienteId) {
                $person = Person::query()
                    ->whereKey($clienteId)
                    ->where('ativo', true)
                    ->where('is_cliente', true)
                    ->first();
            }

            if (! $person instanceof Person && $docDigits !== '') {
                $person = app(PersonCpfCnpjUnicidade::class)->encontrar($docDigits);
                if ($person instanceof Person && (! $person->is_cliente || ! $person->ativo)) {
                    $person->forceFill([
                        'is_cliente' => true,
                        'ativo' => true,
                    ])->save();
                }
            }

            if (! $person instanceof Person) {
                $person = Person::query()
                    ->where('ativo', true)
                    ->where('is_cliente', true)
                    ->whereRaw('UPPER(TRIM(nome_razao)) = ?', [$nome])
                    ->first();
            }

            $clienteCriado = false;
            $pessoaTipo = strlen($docDigits) === 14
                ? Person::PESSOA_JURIDICA
                : Person::PESSOA_FISICA;

            if (! $person instanceof Person) {
                if ($docDigits !== '') {
                    try {
                        app(PersonCpfCnpjUnicidade::class)->assertDisponivel($docDigits);
                    } catch (PersonDocumentoDuplicadoException $e) {
                        if ($e->existente) {
                            $person = $e->existente;
                            $person->forceFill([
                                'is_cliente' => true,
                                'ativo' => true,
                            ])->save();
                        } else {
                            throw ValidationException::withMessages([
                                'cliente.cpf_cnpj' => $e->getMessage(),
                            ]);
                        }
                    }
                }

                if (! $person instanceof Person) {
                    $person = Person::query()->create([
                        'codigo' => Person::nextCodigo(),
                        'pessoa_tipo' => $pessoaTipo,
                        'nome_razao' => $nome,
                        'apelido_fantasia' => $fantasia !== '' ? $fantasia : null,
                        'cpf_cnpj' => $cpfCnpj !== '' ? $cpfCnpj : null,
                        'cep' => $cep !== '' ? $cep : null,
                        'endereco' => $endereco !== '' ? $endereco : null,
                        'numero' => $numero !== '' ? $numero : null,
                        'bairro' => $bairro !== '' ? $bairro : null,
                        'cidade_nome' => $cidade !== '' ? $cidade : null,
                        'uf' => $uf !== '' ? $uf : null,
                        'email' => $email !== '' ? $email : null,
                        'fone1' => $telefone !== '' ? $telefone : null,
                        'is_cliente' => true,
                        'ativo' => true,
                    ]);
                    $clienteCriado = true;
                }
            } else {
                $updates = [];
                if ($fantasia !== '' && blank($person->apelido_fantasia)) {
                    $updates['apelido_fantasia'] = $fantasia;
                }
                if ($telefone !== '' && blank($person->fone1)) {
                    $updates['fone1'] = $telefone;
                }
                if ($email !== '' && blank($person->email)) {
                    $updates['email'] = $email;
                }
                if ($cpfCnpj !== '' && blank($person->cpf_cnpj)) {
                    try {
                        app(PersonCpfCnpjUnicidade::class)->assertDisponivel($cpfCnpj, $person->getKey());
                        $updates['cpf_cnpj'] = $cpfCnpj;
                        $updates['pessoa_tipo'] = $pessoaTipo;
                    } catch (PersonDocumentoDuplicadoException $e) {
                        throw ValidationException::withMessages([
                            'cliente.cpf_cnpj' => $e->getMessage(),
                        ]);
                    }
                }
                if ($cep !== '' && blank($person->cep)) {
                    $updates['cep'] = $cep;
                }
                if ($endereco !== '' && blank($person->endereco)) {
                    $updates['endereco'] = $endereco;
                }
                if ($numero !== '' && blank($person->numero)) {
                    $updates['numero'] = $numero;
                }
                if ($bairro !== '' && blank($person->bairro)) {
                    $updates['bairro'] = $bairro;
                }
                if ($cidade !== '' && blank($person->cidade_nome)) {
                    $updates['cidade_nome'] = $cidade;
                }
                if ($uf !== '' && blank($person->uf)) {
                    $updates['uf'] = $uf;
                }
                if ($updates !== []) {
                    $person->forceFill($updates)->save();
                }
            }

            $agora = now();
            $logradouroOs = $endereco !== ''
                ? $endereco.($numero !== '' ? ', '.$numero : '')
                : (mb_strtoupper(trim((string) ($person->endereco ?? '')), 'UTF-8')
                    .($person->numero ? ', '.$person->numero : ''));
            $logradouroOs = trim($logradouroOs, ' ,');

            $os = OrdemServico::query()->create([
                'empresa_id' => $empresaId,
                'app_local_uuid' => $appLocalUuid,
                'device_uuid' => $deviceUuid,
                'numero' => OrdemServico::nextNumero(),
                'situacao' => OrdemServico::SITUACAO_ABERTA,
                'data_inicio' => $agora->toDateString(),
                // hora_inicio é gravada ao Iniciar atendimento (não na abertura).
                'hora_inicio' => null,
                'cliente_id' => $person->id,
                'atendente_id' => $vendedorId,
                'usuario_id' => $user->id,
                'nome' => $nome,
                'documento' => $cpfCnpj !== '' ? $cpfCnpj : ($person->cpf_cnpj ?: null),
                'fone1' => $telefone !== '' ? $telefone : ($person->fone1 ?: null),
                'endereco' => $logradouroOs !== '' ? $logradouroOs : null,
                'bairro' => $bairro !== '' ? $bairro : (mb_strtoupper((string) ($person->bairro ?? ''), 'UTF-8') ?: null),
                'cidade' => $cidade !== '' ? $cidade : (mb_strtoupper((string) ($person->cidade_nome ?? ''), 'UTF-8') ?: null),
                'uf' => $uf !== '' ? $uf : (mb_strtoupper((string) ($person->uf ?? ''), 'UTF-8') ?: null),
                'descricao' => $equipamento !== '' ? $equipamento : null,
                'modelo' => $equipamentoCampos['modelo'] !== '' ? $equipamentoCampos['modelo'] : null,
                'ano' => $equipamentoCampos['ano'] !== '' ? $equipamentoCampos['ano'] : null,
                'numero_serie' => $equipamentoCampos['numero_serie'] !== '' ? $equipamentoCampos['numero_serie'] : null,
                'placa' => $equipamentoCampos['placa'] !== '' ? $equipamentoCampos['placa'] : null,
                'km' => $equipamentoCampos['km'],
                'cor_veiculo' => $equipamentoCampos['cor'] !== '' ? $equipamentoCampos['cor'] : null,
                'chassi_veiculo' => $equipamentoCampos['chassi'] !== '' ? $equipamentoCampos['chassi'] : null,
                'descricao2' => $equipamentoCampos['descricao2'] !== '' ? $equipamentoCampos['descricao2'] : null,
                'problema' => $problema !== '' ? $problema : null,
            ]);

            $os->setAttribute('_cliente_criado', $clienteCriado);

            return $os;
        });
    }

    private function osDoApp(int $empresaId, string $appLocalUuid): ?OrdemServico
    {
        return OrdemServico::query()
            ->where('empresa_id', $empresaId)
            ->where('app_local_uuid', $appLocalUuid)
            ->first();
    }

    private function respostaOsCriada(OrdemServico $os, bool $clienteCriado, int $status = 200): JsonResponse
    {
        $os->load(['atendente', 'cliente', 'itens']);

        return response()->json([
            'data' => OrdemServicoApiPayload::from($os),
            'cliente_criado' => $clienteCriado,
            'message' => 'OS criada com sucesso.',
        ], $status);
    }

    /**
     * Campos canônicos da aba Equipamento (alinhados ao formulário Filament).
     *
     * @param  array<string, mixed>  $data
     * @return array{modelo: string, ano: string, numero_serie: string, placa: string, km: ?int, cor: string, chassi: string, descricao2: string}
     */
    private static function normalizarCamposEquipamento(array $data): array
    {
        $placa = OsVeiculo::normalizarPlaca((string) ($data['placa'] ?? ''));
        $kmRaw = $data['km'] ?? null;
        $km = is_numeric($kmRaw) ? max(0, (int) $kmRaw) : null;

        return [
            'modelo' => mb_strtoupper(trim((string) ($data['modelo'] ?? '')), 'UTF-8'),
            'ano' => trim((string) ($data['ano'] ?? '')),
            'numero_serie' => mb_strtoupper(trim((string) ($data['numero_serie'] ?? '')), 'UTF-8'),
            'placa' => $placa,
            'km' => $km,
            'cor' => mb_strtoupper(trim((string) ($data['cor'] ?? '')), 'UTF-8'),
            'chassi' => mb_strtoupper(trim((string) ($data['chassi'] ?? '')), 'UTF-8'),
            'descricao2' => mb_strtoupper(trim((string) ($data['descricao2'] ?? '')), 'UTF-8'),
        ];
    }

    /**
     * Aplica campos de equipamento no update apenas quando enviados.
     *
     * @param  array<string, mixed>  $data
     */
    private static function aplicarCamposEquipamento(OrdemServico $os, array $data): void
    {
        if (array_key_exists('equipamento', $data)) {
            $equipamento = mb_strtoupper(trim((string) ($data['equipamento'] ?? '')), 'UTF-8');
            $os->descricao = $equipamento !== '' ? $equipamento : null;
        }

        $campos = self::normalizarCamposEquipamento($data);

        if (array_key_exists('modelo', $data)) {
            $os->modelo = $campos['modelo'] !== '' ? $campos['modelo'] : null;
        }
        if (array_key_exists('ano', $data)) {
            $os->ano = $campos['ano'] !== '' ? $campos['ano'] : null;
        }
        if (array_key_exists('numero_serie', $data)) {
            $os->numero_serie = $campos['numero_serie'] !== '' ? $campos['numero_serie'] : null;
        }
        if (array_key_exists('placa', $data)) {
            $os->placa = $campos['placa'] !== '' ? $campos['placa'] : null;
        }
        if (array_key_exists('km', $data)) {
            $os->km = $campos['km'];
        }
        if (array_key_exists('cor', $data)) {
            $os->cor_veiculo = $campos['cor'] !== '' ? $campos['cor'] : null;
        }
        if (array_key_exists('chassi', $data)) {
            $os->chassi_veiculo = $campos['chassi'] !== '' ? $campos['chassi'] : null;
        }
        if (array_key_exists('descricao2', $data)) {
            $os->descricao2 = $campos['descricao2'] !== '' ? $campos['descricao2'] : null;
        }
    }

    private function formatCpfCnpj(string $digits): string
    {
        if (strlen($digits) === 11) {
            return substr($digits, 0, 3).'.'.substr($digits, 3, 3).'.'.substr($digits, 6, 3).'-'.substr($digits, 9, 2);
        }

        if (strlen($digits) === 14) {
            return substr($digits, 0, 2).'.'.substr($digits, 2, 3).'.'.substr($digits, 5, 3).'/'.substr($digits, 8, 4).'-'.substr($digits, 12, 2);
        }

        return $digits;
    }

    private function formatCep(string $digits): string
    {
        if (strlen($digits) !== 8) {
            return $digits;
        }

        return substr($digits, 0, 5).'-'.substr($digits, 5, 3);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $query = $this->scopedQuery($user);
        if ($query === null) {
            return response()->json(['message' => 'OS não encontrada.'], 404);
        }

        /** @var OrdemServico|null $os */
        $os = $query->whereKey($id)->first();
        if (! $os instanceof OrdemServico) {
            return response()->json(['message' => 'OS não encontrada.'], 404);
        }

        $data = $request->validate([
            'status' => ['nullable', 'string', 'max:40'],
            'hora_inicio' => ['nullable', 'string', 'max:8'],
            'servico_realizado' => ['nullable', 'string', 'max:10000'],
            'observacoes' => ['nullable', 'string', 'max:10000'],
            'equipamento' => ['nullable', 'string', 'max:255'],
            'modelo' => ['nullable', 'string', 'max:120'],
            'ano' => ['nullable', 'string', 'max:40'],
            'numero_serie' => ['nullable', 'string', 'max:80'],
            'placa' => ['nullable', 'string', 'max:12'],
            'km' => ['nullable', 'integer', 'min:0', 'max:9999999'],
            'cor' => ['nullable', 'string', 'max:60'],
            'chassi' => ['nullable', 'string', 'max:40'],
            'descricao2' => ['nullable', 'string', 'max:500'],
            'problema' => ['nullable', 'string', 'max:5000'],
            'pecas' => ['nullable', 'array'],
            'pecas.*' => ['nullable'],
            'servicos' => ['nullable', 'array'],
            'servicos.*' => ['nullable'],
            'iniciar_atendimento' => ['nullable', 'boolean'],
            'finalizar' => ['nullable', 'boolean'],
        ]);

        try {
            OsFiscalLock::executar((int) $os->id, function () use ($os, $data, $user): void {
                DB::transaction(function () use ($os, $data, $user): void {
                    $travada = OrdemServico::query()->whereKey($os->id)->lockForUpdate()->first();

                    if (! $travada instanceof OrdemServico) {
                        throw ValidationException::withMessages([
                            'os' => 'OS não encontrada.',
                        ]);
                    }

                    self::assertOsPodeSerMutadaPelaApi($travada);

                    $agora = now();
                    $empresaId = (int) ($user->empresa_id ?? 0);
                    $vendedorId = $user->vendedor_id ? (int) $user->vendedor_id : null;

                    if (! empty($data['iniciar_atendimento'])) {
                        if ($empresaId <= 0) {
                            throw ValidationException::withMessages([
                                'empresa_id' => 'Usuário sem empresa. Não é possível iniciar atendimento.',
                            ]);
                        }

                        if ($vendedorId === null) {
                            throw ValidationException::withMessages([
                                'tecnico' => 'Usuário sem técnico/vendedor vinculado.',
                            ]);
                        }

                        if ($travada->situacao === OrdemServico::SITUACAO_ABERTA) {
                            $travada->situacao = OrdemServico::SITUACAO_ANDAMENTO;
                        }

                        if (blank($travada->hora_inicio)) {
                            $travada->hora_inicio = $agora->format('H:i:s');
                        }
                        if (blank($travada->data_inicio)) {
                            $travada->data_inicio = $agora->toDateString();
                        }

                        $travada->atendente_id = $vendedorId;
                    }

                    if (
                        array_key_exists('hora_inicio', $data)
                        && filled($data['hora_inicio'])
                        && blank($travada->hora_inicio)
                    ) {
                        $hora = trim((string) $data['hora_inicio']);
                        $travada->hora_inicio = strlen($hora) === 5 ? $hora.':00' : $hora;
                    }

                    if (array_key_exists('status', $data) && filled($data['status']) && empty($data['finalizar'])) {
                        $statusApp = trim((string) $data['status']);

                        // Apps instalados podem ainda enviar "Em faturamento" sem finalizar
                        // (bug antigo do sync). Ignora a mudança de situação; demais campos seguem.
                        if (OrdemServicoApiPayload::statusProibidoSemFluxoOficial($statusApp)) {
                            throw ValidationException::withMessages([
                                'status' => 'A OS não pode ser finalizada ou cancelada pelo aplicativo. Use o fluxo oficial no ERP.',
                            ]);
                        }

                        $situacao = OrdemServicoApiPayload::situacaoFromApp($statusApp);
                        if ($situacao !== null) {
                            $travada->situacao = $situacao;
                        }
                    }

                    if (array_key_exists('servico_realizado', $data)) {
                        $travada->laudo = trim((string) ($data['servico_realizado'] ?? '')) ?: null;
                    }

                    if (array_key_exists('observacoes', $data)) {
                        $travada->observacoes = trim((string) ($data['observacoes'] ?? '')) ?: null;
                    }

                    if (array_key_exists('problema', $data)) {
                        $travada->problema = trim((string) ($data['problema'] ?? '')) ?: null;
                    }

                    self::aplicarCamposEquipamento($travada, $data);

                    $travada->usuario_id = $user->id;
                    $travada->save();

                    $vendedorId = $user->vendedor_id ? (int) $user->vendedor_id : null;

                    if (array_key_exists('pecas', $data) || array_key_exists('servicos', $data)) {
                        // vl_desc_* no ERP = desconto GLOBAL extra (não soma dos itens).
                        // API antiga gravava a soma dos itens em vl_desc_* → poluição.
                        self::sanearDescontosGlobaisPoluidos($travada);
                    }

                    if (array_key_exists('pecas', $data)) {
                        $travada->itens()->where('tipo', 'P')->delete();
                        self::gravarItensCatalogo($travada, $user, $vendedorId, (array) $data['pecas'], 'P', permitirPrecoManual: false);
                    }

                    if (array_key_exists('servicos', $data)) {
                        $servicoPrestado = $travada->itens()
                            ->where('tipo', 'S')
                            ->whereNotNull('servico_prestado')
                            ->get(['product_id', 'discriminacao', 'servico_prestado'])
                            ->mapWithKeys(static fn ($item): array => [
                                ($item->product_id ? 'p'.$item->product_id : 'd'.mb_strtoupper((string) $item->discriminacao, 'UTF-8')) => $item->servico_prestado,
                            ])
                            ->all();

                        $travada->itens()->where('tipo', 'S')->delete();
                        self::gravarItensCatalogo($travada, $user, $vendedorId, (array) $data['servicos'], 'S', permitirPrecoManual: true, servicoPrestado: $servicoPrestado);
                    }

                    if (array_key_exists('pecas', $data) || array_key_exists('servicos', $data)) {
                        self::recalcularTotaisOs($travada);
                    }

                    if (array_key_exists('pecas', $data)) {
                        // Reserva no mesmo estoque_reservas do ERP (sem baixa física).
                        try {
                            app(\App\Support\Erp\Os\OsEstoqueReservaService::class)
                                ->sincronizar($travada->fresh(['itens.product', 'atendente', 'cliente']), $user);
                        } catch (\RuntimeException $e) {
                            throw ValidationException::withMessages([
                                'pecas' => $e->getMessage(),
                            ]);
                        }
                    }

                    if (! empty($data['finalizar'])) {
                        if ($empresaId <= 0) {
                            throw ValidationException::withMessages([
                                'empresa_id' => 'Usuário sem empresa. Não é possível finalizar a OS.',
                            ]);
                        }

                        if ($vendedorId === null) {
                            throw ValidationException::withMessages([
                                'tecnico' => 'Usuário sem técnico/vendedor vinculado.',
                            ]);
                        }

                        $travada->refresh();
                        self::assertOsPodeSerMutadaPelaApi($travada);

                        $atendimentoIniciado = filled($travada->hora_inicio)
                            || in_array($travada->situacao, [
                                OrdemServico::SITUACAO_ANDAMENTO,
                                OrdemServico::SITUACAO_ABERTA,
                            ], true);

                        if (! $atendimentoIniciado) {
                            throw ValidationException::withMessages([
                                'atendimento' => 'Inicie o atendimento antes de enviar a OS para faturamento.',
                            ]);
                        }

                        $qtdServicos = $travada->itens()->where('tipo', 'S')->count();
                        if ($qtdServicos < 1) {
                            throw ValidationException::withMessages([
                                'servicos' => 'Informe pelo menos um serviço realizado antes de enviar para faturamento.',
                            ]);
                        }

                        $travada->situacao = OrdemServico::SITUACAO_ABERTA;
                        if (blank($travada->data_termino)) {
                            $travada->data_termino = $agora->toDateString();
                        }
                        if (blank($travada->hora_termino)) {
                            $travada->hora_termino = $agora->format('H:i:s');
                        }
                        $travada->usuario_id = $user->id;
                        $travada->save();
                    }

                    $os->setRawAttributes($travada->getAttributes(), true);
                });
            });
        } catch (DomainException $exception) {
            throw ValidationException::withMessages([
                'os' => $exception->getMessage(),
            ]);
        }

        $os->refresh()->load(['atendente', 'cliente', 'itens.product']);

        return response()->json([
            'data' => OrdemServicoApiPayload::from($os),
            'message' => 'OS atualizada.',
        ]);
    }

    /**
     * @param  list<mixed>  $itens
     */
    private static function osJaFaturada(OrdemServico $os): bool
    {
        return in_array($os->situacao, [
            OrdemServico::SITUACAO_FINALIZADA,
            OrdemServico::SITUACAO_ENTREGUE,
        ], true);
    }

    /**
     * @throws DomainException
     */
    private static function assertOsPodeSerMutadaPelaApi(OrdemServico $os): void
    {
        if (! $os->isEditable()) {
            throw new DomainException('OS faturada ou cancelada não pode ser alterada pelo aplicativo.');
        }

        OsFiscalLock::assertPodeAlterar($os);
    }

    /**
     * @param  list<mixed>  $itens
     * @param  array<string, string>  $servicoPrestado  chave "p{product_id}" ou "d{DESCRIÇÃO}"
     */
    private static function gravarItensCatalogo(
        OrdemServico $os,
        User $user,
        ?int $vendedorId,
        array $itens,
        string $tipo,
        bool $permitirPrecoManual,
        array $servicoPrestado = [],
    ): void {
        foreach ($itens as $item) {
            $productId = null;
            $nome = '';
            $preco = 0.0;
            $qtd = 1.0;
            $precoInformado = false;

            $desconto = 0.0;

            if (is_array($item)) {
                $productId = isset($item['produto_id'])
                    ? (int) $item['produto_id']
                    : (isset($item['id']) ? (int) $item['id'] : null);
                $nome = trim((string) ($item['descricao'] ?? $item['nome'] ?? ''));
                if (array_key_exists('preco', $item) && $item['preco'] !== null && $item['preco'] !== '') {
                    $preco = (float) $item['preco'];
                    $precoInformado = true;
                }
                if (isset($item['qtd']) && is_numeric($item['qtd'])) {
                    $qtd = max(0.001, (float) $item['qtd']);
                }
                if (isset($item['desconto']) && is_numeric($item['desconto'])) {
                    $desconto = max(0.0, (float) $item['desconto']);
                }
            } else {
                $nome = trim((string) $item);
            }

            if ($productId && $productId > 0) {
                $product = \App\Models\Product::query()->whereKey($productId)->first();
                if ($product) {
                    $nome = trim((string) ($product->descricao ?: $nome));
                    if (! $precoInformado || ! $permitirPrecoManual) {
                        $empresaId = (int) ($os->empresa_id ?? $user->empresa_id ?? 0);
                        $preco = app(\App\Support\Erp\ProductEmpresaPrecoService::class)
                            ->resolvePrecoVenda($product, $empresaId > 0 ? $empresaId : null);
                    }
                } else {
                    $productId = null;
                }
            }

            $nome = mb_strtoupper($nome, 'UTF-8');
            if ($nome === '') {
                continue;
            }

            $bruto = round($preco * $qtd, 2);
            $desconto = min($desconto, $bruto);
            // Paridade ERP: total = qtd*preco + acrescimo - desconto (API não expõe acréscimo).
            $total = round(max(0.0, $bruto - $desconto), 2);

            $os->itens()->create([
                'empresa_id' => $os->empresa_id,
                'usuario_id' => $user->id,
                'funcionario_id' => $vendedorId,
                'product_id' => $productId,
                'tipo' => $tipo,
                'discriminacao' => $nome,
                'servico_prestado' => $servicoPrestado[$productId ? 'p'.$productId : 'd'.$nome] ?? null,
                'nome' => $nome,
                'qtd' => $qtd,
                'preco' => $preco,
                'desconto' => $desconto,
                'acrescimo' => 0,
                'total' => $total,
            ]);
        }
    }

    /**
     * Corrige vl_desc_* poluído pela API antiga (que gravava a soma dos descontos de item).
     * Semântica ERP: vl_desc_* = desconto GLOBAL extra; descontos de linha ficam no item.
     * Não cria reserva nem baixa estoque — isso permanece só no faturamento oficial.
     */
    private static function sanearDescontosGlobaisPoluidos(OrdemServico $os): void
    {
        $os->loadMissing('itens');
        $sumPecas = round((float) $os->itens->where('tipo', 'P')->sum('desconto'), 2);
        $sumServicos = round((float) $os->itens->where('tipo', 'S')->sum('desconto'), 2);
        $vlPecas = round(max(0.0, (float) ($os->vl_desc_pecas ?? 0)), 2);
        $vlServicos = round(max(0.0, (float) ($os->vl_desc_servicos ?? 0)), 2);
        $dirty = false;

        if ($vlPecas > 0 && abs($vlPecas - $sumPecas) < 0.009) {
            $os->vl_desc_pecas = 0;
            $dirty = true;
        }
        if ($vlServicos > 0 && abs($vlServicos - $sumServicos) < 0.009) {
            $os->vl_desc_servicos = 0;
            $dirty = true;
        }
        if ($dirty) {
            $os->save();
        }
    }

    /**
     * Totais alinhados ao ERP (ErpOrdemServicoFormPage::recalcTotais):
     * subgrupo = Σ(qtd*preco); totalgrupo = subgrupo - Σ(desconto item) - vl_desc_global.
     * Não altera vl_desc_* (desconto global do ERP). Não movimenta estoque.
     */
    private static function recalcularTotaisOs(OrdemServico $os): void
    {
        $os->load('itens');
        $pecas = $os->itens->where('tipo', 'P');
        $servicos = $os->itens->where('tipo', 'S');

        $subPecas = round((float) $pecas->sum(static fn ($i) => (float) $i->qtd * (float) $i->preco), 2);
        $subServicos = round((float) $servicos->sum(static fn ($i) => (float) $i->qtd * (float) $i->preco), 2);
        $descItensPecas = round((float) $pecas->sum('desconto'), 2);
        $descItensServicos = round((float) $servicos->sum('desconto'), 2);
        $descGlobalPecas = round(max(0.0, (float) ($os->vl_desc_pecas ?? 0)), 2);
        $descGlobalServicos = round(max(0.0, (float) ($os->vl_desc_servicos ?? 0)), 2);
        $totalPecas = round(max(0, $subPecas - $descItensPecas - $descGlobalPecas), 2);
        $totalServicos = round(max(0, $subServicos - $descItensServicos - $descGlobalServicos), 2);

        $os->forceFill([
            'subtotal' => round($subPecas + $subServicos, 2),
            'subtotal_pecas' => $subPecas,
            'subtotal_servicos' => $subServicos,
            'total_produtos' => $totalPecas,
            'total_servicos' => $totalServicos,
            'total_geral' => round($totalPecas + $totalServicos, 2),
        ])->save();
    }

    /**
     * Escopo obrigatório: mesma empresa da sessão + mesmo técnico/vendedor.
     * Sem empresa ou sem vendedor → nada acessível.
     */
    private function scopedQuery(User $user): ?Builder
    {
        $empresaId = (int) ($user->empresa_id ?? 0);
        $vendedorId = $user->vendedor_id ? (int) $user->vendedor_id : null;

        if ($empresaId <= 0 || $vendedorId === null) {
            return null;
        }

        return OrdemServico::query()
            ->where('empresa_id', $empresaId)
            ->where(function (Builder $q) use ($vendedorId): void {
                $q->where('atendente_id', $vendedorId)
                    ->orWhereHas('itens', function (Builder $itens) use ($vendedorId): void {
                        $itens->where('funcionario_id', $vendedorId);
                    });
            });
    }
}
