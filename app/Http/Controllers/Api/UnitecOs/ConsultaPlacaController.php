<?php

namespace App\Http\Controllers\Api\UnitecOs;

use App\Models\Empresa;
use App\Models\OsVeiculo;
use App\Models\User;
use App\Support\Erp\Os\ConsultaPlacaOsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Consulta de placa para o app Unitec OS.
 * Reutiliza ConsultaPlacaOsService / os_veiculos — sem integração paralela nem credenciais no app.
 */
class ConsultaPlacaController
{
    public function consultar(Request $request): JsonResponse
    {
        $data = $request->validate([
            'placa' => ['required', 'string', 'max:15'],
            'forcar_externo' => ['nullable', 'boolean'],
            'somente_local' => ['nullable', 'boolean'],
        ]);

        $placa = OsVeiculo::normalizarPlaca((string) $data['placa']);
        if (! OsVeiculo::placaValida($placa)) {
            throw ValidationException::withMessages([
                'placa' => 'Informe uma placa válida (ABC1234 ou ABC1D23).',
            ]);
        }

        $empresaId = $this->empresaId($request);
        $forcar = (bool) ($data['forcar_externo'] ?? false);
        $somenteLocal = (bool) ($data['somente_local'] ?? false);

        $local = OsVeiculo::porEmpresaPlaca($empresaId, $placa);
        if ($local !== null && ! $forcar) {
            $fields = $local->camposOs();
            $fields['placa'] = $placa;

            return response()->json([
                'ok' => true,
                'fonte' => 'local',
                'message' => 'Dados do veículo preenchidos pelo cadastro.',
                'preview' => $fields,
            ]);
        }

        if ($somenteLocal) {
            return response()->json([
                'ok' => true,
                'fonte' => 'nenhum',
                'message' => '',
                'preview' => (object) [],
            ]);
        }

        $empresa = Empresa::query()->find($empresaId);
        if ($empresa === null) {
            return response()->json(['ok' => false, 'message' => 'Empresa inválida.'], 422);
        }

        // Mesmo lock da OS web: evita consulta duplicada / crédito dobrado.
        $lockKey = 'os-consulta-placa:'.$empresaId.':'.$placa;
        $espera = max(15, min(300, (int) config('unitec.consulta_placa.timeout', 10)) + 5);
        $lock = Cache::lock($lockKey, $espera);
        if (! $lock->get()) {
            return response()->json([
                'ok' => false,
                'message' => 'A consulta desta placa já está em andamento.',
            ], 429);
        }

        try {
            $local = OsVeiculo::porEmpresaPlaca($empresaId, $placa);
            if ($local !== null && ! $forcar) {
                $fields = $local->camposOs();
                $fields['placa'] = $placa;

                return response()->json([
                    'ok' => true,
                    'fonte' => 'local',
                    'message' => 'Dados do veículo preenchidos pelo cadastro.',
                    'preview' => $fields,
                ]);
            }

            if ($forcar && Cache::has($lockKey.':cooldown')) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Aguarde alguns segundos antes de consultar novamente.',
                ], 429);
            }

            $resultado = app(ConsultaPlacaOsService::class)->consultar($empresa, $placa);
            if (! ($resultado['ok'] ?? false)) {
                return response()->json([
                    'ok' => false,
                    'message' => (string) ($resultado['message'] ?? 'Não foi possível consultar a placa.'),
                    'preview' => $resultado['fields'] ?? [],
                ], 422);
            }

            $vehicle = $resultado['vehicle'] ?? null;
            if (! is_array($vehicle) || ! OsVeiculo::vehicleIdentificavel($vehicle)) {
                return response()->json([
                    'ok' => false,
                    'message' => 'Não foi possível obter os dados do veículo. Tente novamente.',
                ], 422);
            }

            $salvo = OsVeiculo::salvarDaApi($empresaId, $placa, $vehicle);
            Cache::put($lockKey.':cooldown', 1, now()->addSeconds(20));

            $fields = $salvo->camposOs();
            $fields['placa'] = $placa;

            return response()->json([
                'ok' => true,
                'fonte' => 'api',
                'message' => (string) ($resultado['message'] ?? 'Dados do veículo preenchidos.'),
                'preview' => $fields,
            ]);
        } finally {
            $lock->release();
        }
    }

    private function empresaId(Request $request): int
    {
        /** @var User|null $user */
        $user = $request->user();
        $empresaId = $user?->empresa_id ? (int) $user->empresa_id : 0;
        if ($empresaId <= 0) {
            throw ValidationException::withMessages([
                'empresa' => 'Empresa não vinculada à sessão.',
            ]);
        }

        return $empresaId;
    }
}
