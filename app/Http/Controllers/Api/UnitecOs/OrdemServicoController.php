<?php

namespace App\Http\Controllers\Api\UnitecOs;

use App\Models\OrdemServico;
use App\Models\OsVeiculo;
use App\Models\Person;
use App\Models\User;
use App\Models\Empresa;
use App\Support\Erp\Os\OrdemServicoReportService;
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
use Symfony\Component\HttpFoundation\BinaryFileResponse;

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

        // Marca do início da leitura (menos 2 s de folga): o app usa como `since` da próxima
        // sincronização. Calcular depois da consulta perderia o que mudou durante ela.
        $pulledAt = now()->subSeconds(2);

        if ($request->boolean('sync')) {
            return $this->indexSync($request, $query, $pulledAt);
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
        $lista = $query
            ->with(['atendente', 'cliente', 'itens.product'])
            ->orderByDesc('updated_at')
            ->orderByDesc('id')
            ->forPage($page, $limit)
            ->get();
        $imeis = OrdemServicoApiPayload::imeisParaOrdens($lista);
        $itens = $lista
            ->map(static fn (OrdemServico $os): array => OrdemServicoApiPayload::from($os, $imeis))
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
                'pulled_at' => $pulledAt->toIso8601String(),
            ],
        ]);
    }

    /**
     * Sincronização incremental do app: ordem estável (updated_at, id) e cursor por chave,
     * sem pular nem repetir registros quando algo muda entre uma página e outra.
     */
    private function indexSync(Request $request, Builder $query, \Illuminate\Support\Carbon $pulledAt): JsonResponse
    {
        $since = null;
        $sinceRaw = $request->query('since');
        if (is_string($sinceRaw) && $sinceRaw !== '') {
            try {
                $since = \Illuminate\Support\Carbon::parse($sinceRaw);
            } catch (\Throwable) {
                throw ValidationException::withMessages(['since' => 'Data de sincronização inválida.']);
            }
            $query->where('updated_at', '>', $since);
        }

        $cursorRaw = $request->query('cursor');
        if (is_string($cursorRaw) && $cursorRaw !== '') {
            $partes = explode('|', $cursorRaw, 2);
            $cursorEm = $partes[0] ?? '';
            $cursorId = (int) ($partes[1] ?? 0);
            if ($cursorEm === '' || $cursorId <= 0) {
                throw ValidationException::withMessages(['cursor' => 'Cursor inválido.']);
            }
            $query->where(function (Builder $q) use ($cursorEm, $cursorId): void {
                $q->where('updated_at', '>', $cursorEm)
                    ->orWhere(function (Builder $q2) use ($cursorEm, $cursorId): void {
                        $q2->where('updated_at', '=', $cursorEm)->where('id', '>', $cursorId);
                    });
            });
        }

        $limit = max(1, min(500, (int) $request->query('limit', 200)));

        $lote = $query
            ->with(['atendente', 'cliente', 'itens.product'])
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit($limit + 1)
            ->get();

        $hasMore = $lote->count() > $limit;
        $itens = $lote->take($limit)->values();
        $ultimo = $itens->last();
        $nextCursor = ($hasMore && $ultimo instanceof OrdemServico && $ultimo->updated_at !== null)
            ? $ultimo->updated_at->format('Y-m-d H:i:s').'|'.$ultimo->id
            : null;

        $imeis = OrdemServicoApiPayload::imeisParaOrdens($itens);

        return response()->json([
            'data' => $itens
                ->map(static fn (OrdemServico $os): array => OrdemServicoApiPayload::from($os, $imeis))
                ->values(),
            'meta' => [
                'full' => $since === null,
                'since' => $since?->toIso8601String(),
                'limit' => $limit,
                'has_more' => $hasMore,
                'next_cursor' => $nextCursor,
                'pulled_at' => $pulledAt->toIso8601String(),
            ],
        ]);
    }

    /**
     * IDs de todas as OS que o técnico enxerga hoje. O app remove as cópias locais que
     * não aparecem aqui (OS excluída no ERP ou reatribuída a outro técnico).
     */
    public function ids(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $query = $this->scopedQuery($user);
        if ($query === null) {
            return response()->json(['data' => [], 'scope_ok' => false]);
        }

        return response()->json([
            'data' => $query->pluck('id')->map(static fn ($id): int => (int) $id)->values(),
            'scope_ok' => true,
            'generated_at' => now()->toIso8601String(),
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

    /**
     * PDF oficial da OS (mesmo modelo DomPDF do ERP web).
     * Reutiliza OrdemServicoReportService — sem layout paralelo.
     */
    public function pdf(Request $request, int $id): BinaryFileResponse|JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        $query = $this->scopedQuery($user);
        if ($query === null) {
            return response()->json(['message' => 'OS não encontrada.'], 404);
        }

        $os = $query->whereKey($id)->first();
        if (! $os instanceof OrdemServico) {
            return response()->json(['message' => 'OS não encontrada.'], 404);
        }

        $empresa = Empresa::query()->find((int) ($os->empresa_id ?? 0));
        $tecnica = $request->boolean('tecnica');

        $anexo = app(OrdemServicoReportService::class)->storePdfAttachment(
            $os,
            $empresa,
            leveParaEnvio: true,
            tecnica: $tecnica,
        );

        return response()
            ->file($anexo['path'], [
                'Content-Type' => 'application/pdf',
                'Content-Disposition' => 'inline; filename="'.$anexo['name'].'"',
            ])
            ->deleteFileAfterSend(true);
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
            'data_criacao' => ['nullable', 'date'],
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
            // Numeração sequencial (max+1) serializada: duas criações simultâneas não
            // recebem o mesmo número. O lock cobre o commit da transação.
            $os = $this->comLockNumeracaoOs(fn (): OrdemServico => $this->gravarOsDoApp(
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
            ));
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

            // Cliente escolhido no app que não está mais ativo/cliente no ERP: não troca
            // silenciosamente por outro cadastro nem reativa.
            if (! $person instanceof Person && $clienteId) {
                throw ValidationException::withMessages([
                    'cliente' => 'O cliente selecionado não está mais ativo no ERP. Selecione outro cliente ou reative o cadastro no ERP.',
                ]);
            }

            if (! $person instanceof Person && $docDigits !== '') {
                $person = app(PersonCpfCnpjUnicidade::class)->encontrar($docDigits);
                if ($person instanceof Person) {
                    $this->assertPessoaAtivaParaOs($person);
                    if (! $person->is_cliente) {
                        $person->forceFill(['is_cliente' => true])->save();
                    }
                }
            }

            // Só liga por nome quando o app não informou cliente nem documento e o nome
            // identifica UM único cliente ativo (homônimos não são unificados).
            if (! $person instanceof Person && $docDigits === '') {
                $homonimos = Person::query()
                    ->where('ativo', true)
                    ->where('is_cliente', true)
                    ->whereRaw('UPPER(TRIM(nome_razao)) = ?', [$nome])
                    ->limit(2)
                    ->get();
                if ($homonimos->count() === 1) {
                    $person = $homonimos->first();
                }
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
                            $this->assertPessoaAtivaParaOs($person);
                            if (! $person->is_cliente) {
                                $person->forceFill(['is_cliente' => true])->save();
                            }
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

            // Mesmo controle da criação pelo ERP (ErpOrdemServicoFormPage): trava a última OS
            // até o commit, então a numeração do app e a do ERP se serializam entre si.
            OrdemServico::query()->lockForUpdate()->orderByDesc('id')->limit(1)->first();

            $os = OrdemServico::query()->create([
                'empresa_id' => $empresaId,
                'app_local_uuid' => $appLocalUuid,
                'device_uuid' => $deviceUuid,
                'numero' => OrdemServico::nextNumero(),
                'situacao' => OrdemServico::SITUACAO_ABERTA,
                'data_inicio' => self::dataCriacaoOffline($data['data_criacao'] ?? null, $agora)->toDateString(),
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

    /**
     * Data em que o técnico abriu a OS no app (offline). Limitada ao intervalo
     * [agora − 60 dias, agora]; fora disso (relógio errado) vale a data do servidor.
     */
    private static function dataCriacaoOffline(mixed $valor, \Illuminate\Support\Carbon $agora): \Illuminate\Support\Carbon
    {
        if (! is_string($valor) || trim($valor) === '') {
            return $agora;
        }

        try {
            $data = \Illuminate\Support\Carbon::parse($valor);
        } catch (\Throwable) {
            return $agora;
        }

        if ($data->greaterThan($agora) || $data->lessThan($agora->copy()->subDays(60))) {
            return $agora;
        }

        return $data;
    }

    /**
     * @template T
     *
     * @param  \Closure(): T  $callback
     * @return T
     */
    private function comLockNumeracaoOs(\Closure $callback): mixed
    {
        try {
            return \Illuminate\Support\Facades\Cache::lock('unitec-os:numeracao-os', 20)->block(10, $callback);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException) {
            // 429: o app trata como falha transitória e tenta de novo (não quarentena).
            abort(429, 'Servidor ocupado numerando outra OS. Tente novamente em instantes.');
        }
    }

    /**
     * Cadastro inativo no ERP (bloqueado/desativado de propósito) não é reativado pela API.
     *
     * @throws ValidationException
     */
    private function assertPessoaAtivaParaOs(Person $person): void
    {
        if (! $person->ativo) {
            throw ValidationException::withMessages([
                'cliente.cpf_cnpj' => 'Já existe um cadastro inativo com este CPF/CNPJ no ERP. Reative-o no ERP antes de abrir a OS.',
            ]);
        }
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
            // Versão (updated_at) da OS na última leitura feita pelo app.
            'base_updated_at' => ['nullable', 'date'],
        ]);

        // Concorrência otimista: se a OS mudou no ERP depois da última leitura do app,
        // a troca completa de peças/serviços apagaria o que foi feito lá.
        $alteradaNoErp = false;
        if (! empty($data['base_updated_at']) && $os->updated_at !== null) {
            try {
                $alteradaNoErp = $os->updated_at->gt(\Illuminate\Support\Carbon::parse((string) $data['base_updated_at']));
            } catch (\Throwable) {
                $alteradaNoErp = false;
            }
        }
        if ($alteradaNoErp && (array_key_exists('pecas', $data) || array_key_exists('servicos', $data))) {
            $os->load(['atendente', 'cliente', 'itens.product']);

            return response()->json([
                'message' => 'Esta OS foi alterada no ERP depois da última sincronização. Revise antes de enviar suas alterações.',
                'code' => 'os_conflito',
                'data' => OrdemServicoApiPayload::from($os),
            ], 409);
        }
        if ($alteradaNoErp) {
            // Sem troca de itens: não deixa o app regredir a situação definida no ERP.
            unset($data['status']);
        }

        // OS já enviada para faturamento: o app não edita mais. Reenvio idêntico do
        // "finalizar" (resposta perdida) é tratado como sucesso, sem alterar nada.
        if ($os->isEditable() && $os->aguardandoFaturamento()) {
            $soFinalizar = ! empty($data['finalizar'])
                && ! array_key_exists('pecas', $data)
                && ! array_key_exists('servicos', $data)
                && empty($data['iniciar_atendimento']);
            if ($soFinalizar) {
                $os->load(['atendente', 'cliente', 'itens.product']);

                return response()->json([
                    'data' => OrdemServicoApiPayload::from($os),
                    'message' => 'OS já estava em faturamento.',
                ]);
            }
        }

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
                        // Atendimento já em andamento não volta para "Pendente" por envio atrasado.
                        $regressao = $situacao === OrdemServico::SITUACAO_ABERTA
                            && $travada->situacao === OrdemServico::SITUACAO_ANDAMENTO;
                        if ($situacao !== null && ! $regressao) {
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

                    // vl_desc_* = desconto GLOBAL do ERP: a API nunca o grava nem o "corrige".
                    // (A heurística antiga zerava descontos globais legítimos que coincidiam
                    // com a soma dos descontos dos itens.)

                    if (array_key_exists('pecas', $data)) {
                        $preservarPecas = self::camposDoErpPorItem($travada, 'P');
                        $travada->itens()->where('tipo', 'P')->delete();
                        self::gravarItensCatalogo($travada, $user, $vendedorId, (array) $data['pecas'], 'P', permitirPrecoManual: \App\Support\Erp\EmpresaParametros::unitecOsAlterarPrecoPeca((int) ($travada->empresa_id ?? $user->empresa_id ?? 0)), preservar: $preservarPecas);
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

                        $preservarServicos = self::camposDoErpPorItem($travada, 'S');
                        $travada->itens()->where('tipo', 'S')->delete();
                        self::gravarItensCatalogo($travada, $user, $vendedorId, (array) $data['servicos'], 'S', permitirPrecoManual: true, servicoPrestado: $servicoPrestado, preservar: $preservarServicos);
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

                        // Aberta sem hora de início = atendimento ainda não iniciado.
                        $atendimentoIniciado = filled($travada->hora_inicio)
                            || $travada->situacao === OrdemServico::SITUACAO_ANDAMENTO;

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
        if ($os->isHistoricoImportado()) {
            throw new DomainException('OS histórica importada não pode ser alterada.');
        }

        if (! $os->isEditable() || $os->aguardandoFaturamento()) {
            throw new DomainException('OS faturada, em faturamento ou cancelada não pode ser alterada pelo aplicativo.');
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
        array $preservar = [],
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

            $productIdInformado = $productId !== null && $productId > 0 ? $productId : null;
            $product = null;
            $precoCadastro = null;
            if ($productIdInformado !== null) {
                $product = \App\Models\Product::query()->whereKey($productIdInformado)->first();
                if ($product) {
                    $nome = trim((string) ($product->descricao ?: $nome));
                    $empresaId = (int) ($os->empresa_id ?? $user->empresa_id ?? 0);
                    $precoCadastro = (float) app(\App\Support\Erp\ProductEmpresaPrecoService::class)
                        ->resolvePrecoVenda($product, $empresaId > 0 ? $empresaId : null);
                } else {
                    $productId = null;
                }
            }

            $nome = mb_strtoupper($nome, 'UTF-8');
            if ($nome === '') {
                continue;
            }

            // Campos que o app não envia mas existem no ERP (acréscimo, preço manual, funcionário
            // do item) são mantidos quando o mesmo item continua na lista.
            $chaveItem = $productId ? 'p'.$productId : 'd'.$nome;
            $doErp = $preservar[$chaveItem] ?? null;
            if ($doErp !== null) {
                unset($preservar[$chaveItem]);
            }
            $acrescimo = $doErp !== null ? max(0.0, (float) ($doErp['acrescimo'] ?? 0)) : 0.0;

            // Preço do item com produto do catálogo:
            //  - o valor informado vale quando a empresa permite preço manual (serviços sempre;
            //    peças só com o parâmetro "Permitir alterar o valor unitário das peças no App OS");
            //  - preço manual já gravado no ERP (preco_manual) e reenviado sem alteração é
            //    preservado mesmo com o parâmetro desligado (não é revertido ao cadastro);
            //  - nos demais casos vale o preço do cadastro/tabela da empresa.
            if ($precoCadastro !== null) {
                $manualDoErpPreservado = $doErp !== null
                    && ($doErp['preco_manual'] ?? false)
                    && $precoInformado
                    && abs($preco - (float) ($doErp['preco'] ?? 0)) < 0.005;
                $inalteradoAntes = $doErp !== null
                    && abs($qtd - (float) ($doErp['qtd'] ?? 0)) < 0.0005
                    && abs($preco - (float) ($doErp['preco'] ?? 0)) < 0.005
                    && abs($desconto - (float) ($doErp['desconto'] ?? 0)) < 0.005;
                if (
                    ! $inalteradoAntes
                    && $precoCadastro <= 0
                    && $tipo === 'P'
                    && ! $permitirPrecoManual
                    && ! $manualDoErpPreservado
                ) {
                    throw ValidationException::withMessages([
                        'pecas' => 'O produto "'.$nome.'" está sem preço de venda e a empresa não permite informar o valor da peça no aplicativo.',
                    ]);
                }
                if (! $precoInformado || (! $permitirPrecoManual && ! $manualDoErpPreservado)) {
                    $preco = $precoCadastro;
                }
            }

            $bruto = round($preco * $qtd, 2);

            // Regras do ERP para item novo ou alterado (item idêntico ao que já estava na OS
            // não é revalidado: não trava OS antigas).
            $inalterado = $doErp !== null
                && abs($qtd - (float) ($doErp['qtd'] ?? 0)) < 0.0005
                && abs($preco - (float) ($doErp['preco'] ?? 0)) < 0.005
                && abs($desconto - (float) ($doErp['desconto'] ?? 0)) < 0.005;

            // Peça com preço diferente do cadastro fica marcada como manual (o ERP não a
            // reprecifica na tabela nem no faturamento); voltou ao cadastro, deixa de ser.
            $precoManualItem = (bool) ($doErp['preco_manual'] ?? false);
            if ($tipo === 'P' && $precoCadastro !== null) {
                if (abs($preco - $precoCadastro) > 0.004) {
                    $precoManualItem = true;
                } elseif ($permitirPrecoManual && $precoInformado && ! $inalterado) {
                    $precoManualItem = false;
                }
            }
            if (! $inalterado) {
                self::validarItemDoApp(
                    $os,
                    $tipo,
                    $nome,
                    $product,
                    $productIdInformado,
                    $preco,
                    $bruto,
                    $desconto,
                );
            }

            $desconto = min($desconto, $bruto);
            // Paridade ERP: total = qtd*preco + acrescimo - desconto.
            $total = round(max(0.0, $bruto + $acrescimo - $desconto), 2);

            $os->itens()->create([
                'empresa_id' => $os->empresa_id,
                'usuario_id' => $user->id,
                'funcionario_id' => ($doErp['funcionario_id'] ?? null) ?: $vendedorId,
                'preco_manual' => $precoManualItem,
                'product_id' => $productId,
                'tipo' => $tipo,
                'discriminacao' => $nome,
                'servico_prestado' => $servicoPrestado[$productId ? 'p'.$productId : 'd'.$nome] ?? null,
                'nome' => $nome,
                'qtd' => $qtd,
                'preco' => $preco,
                'desconto' => $desconto,
                'acrescimo' => $acrescimo,
                'total' => $total,
            ]);
        }
    }

    /**
     * Campos dos itens existentes que o app não conhece, por "p{produto}" ou "d{DESCRIÇÃO}".
     *
     * @return array<string, array{acrescimo: float, funcionario_id: int|null, preco_manual: bool}>
     */
    private static function camposDoErpPorItem(OrdemServico $os, string $tipo): array
    {
        $mapa = [];
        foreach ($os->itens()->where('tipo', $tipo)->get() as $item) {
            $descricao = mb_strtoupper(trim((string) ($item->discriminacao ?: $item->nome ?: '')), 'UTF-8');
            $chave = $item->product_id ? 'p'.$item->product_id : 'd'.$descricao;
            if (isset($mapa[$chave])) {
                continue;
            }
            $mapa[$chave] = [
                'acrescimo' => (float) ($item->acrescimo ?? 0),
                'funcionario_id' => $item->funcionario_id ? (int) $item->funcionario_id : null,
                'preco_manual' => (bool) ($item->preco_manual ?? false),
                'qtd' => (float) ($item->qtd ?? 0),
                'preco' => (float) ($item->preco ?? 0),
                'desconto' => (float) ($item->desconto ?? 0),
            ];
        }

        return $mapa;
    }

    /**
     * Regras de item do ERP aplicadas ao que o app envia:
     *  - peça precisa ser produto físico, ativo, do catálogo (estoque/reserva dependem disso);
     *  - serviço com produto precisa ser produto de serviço (peça não vira serviço);
     *  - valor unitário > 0 (o formulário da OS no ERP exige);
     *  - desconto limitado ao percentual máximo da empresa (`param_desconto_maximo`, a mesma
     *    regra do PDV) e nunca acima do valor do item.
     *
     * @throws ValidationException
     */
    private static function validarItemDoApp(
        OrdemServico $os,
        string $tipo,
        string $nome,
        ?\App\Models\Product $product,
        ?int $productIdInformado,
        float $preco,
        float $bruto,
        float $desconto,
    ): void {
        $campo = $tipo === 'S' ? 'servicos' : 'pecas';
        $fail = static function (string $msg) use ($campo): never {
            throw ValidationException::withMessages([$campo => $msg]);
        };

        if ($tipo === 'P') {
            if ($product === null) {
                $fail('Peça "'.$nome.'" sem produto válido do catálogo. Selecione o produto cadastrado.');
            }
            if (! $product->ativo) {
                $fail('O produto "'.$nome.'" está inativo e não pode ser lançado.');
            }
            if ($product->is_servico) {
                $fail('"'.$nome.'" é um serviço cadastrado: lance-o na aba Serviços.');
            }
        } elseif ($productIdInformado !== null) {
            if ($product === null) {
                $fail('Serviço "'.$nome.'" sem produto válido do catálogo.');
            }
            if (! $product->ativo) {
                $fail('O serviço "'.$nome.'" está inativo e não pode ser lançado.');
            }
            if (! $product->is_servico) {
                $fail('"'.$nome.'" é um produto físico e não pode ser lançado como serviço (sem estoque nem reserva).');
            }
        }

        if ($preco <= 0) {
            $fail('Informe o valor unitário de "'.$nome.'" (maior que zero).');
        }

        if ($desconto > 0) {
            $empresa = \App\Models\Empresa::query()->find($os->empresa_id);
            $maxPct = (float) ($empresa?->param_desconto_maximo ?? 0);
            if ($maxPct > 0 && $desconto > round($bruto * $maxPct / 100, 2) + 0.004) {
                $fail('Desconto de "'.$nome.'" acima do máximo permitido pela empresa ('
                    .rtrim(rtrim(number_format($maxPct, 2, ',', ''), '0'), ',').'%).');
            }
        }
    }

    /**
     * Totais alinhados ao ERP (ErpOrdemServicoFormPage::recalcTotais):
     * subgrupo = Σ(qtd*preco); totalgrupo = subgrupo - Σ(desconto item) - vl_desc_global.
     * Não altera vl_desc_* (desconto global do ERP). Não movimenta estoque.
     */
    private static function recalcularTotaisOs(OrdemServico $os): void
    {
        if ($os->isHistoricoImportado()) {
            return;
        }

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
