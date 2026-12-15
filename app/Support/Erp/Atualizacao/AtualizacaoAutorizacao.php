<?php

namespace App\Support\Erp\Atualizacao;

use App\Models\Empresa;
use App\Support\Erp\License\LicencaRemotaService;
use App\Support\Erp\License\LicencaSnapshot;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Autorizacao da ATUALIZACAO OFICIAL pelo portal, centralizada no servidor.
 *
 * Regra igual a do HOTFIX: todas as empresas ativas com CNPJ precisam estar com licenca valida
 * e modo que permita atualizacao oficial, confirmado agora no portal. Portal indisponivel ou
 * resposta vinda de cache/grace = adiado (fail-closed). A estacao nao consulta o portal:
 * ela so acompanha uma versao que o servidor ja aplicou.
 */
final class AtualizacaoAutorizacao
{
    private const CACHE_KEY = 'erp.atualizacao.autorizacao';

    /**
     * @return array{ok: bool, motivo: string}
     */
    public static function verificar(bool $forcar = true, int $cacheSegundos = 0): array
    {
        if ($cacheSegundos > 0 && ! $forcar) {
            $c = Cache::get(self::CACHE_KEY);
            if (is_array($c) && isset($c['ok'], $c['motivo'])) {
                return $c;
            }
        }

        $resultado = self::consultar();

        if ($cacheSegundos > 0) {
            try {
                Cache::put(self::CACHE_KEY, $resultado, $cacheSegundos);
            } catch (Throwable) {
            }
        }

        return $resultado;
    }

    /**
     * @return array{ok: bool, motivo: string}
     */
    private static function consultar(): array
    {
        try {
            $licencas = app(LicencaRemotaService::class);

            if (! $licencas->isEnabled()) {
                return ['ok' => true, 'motivo' => 'Licenciamento desativado nesta instalação.'];
            }

            $cnpjs = self::cnpjsEmpresasAtivas();
            if ($cnpjs === []) {
                return ['ok' => true, 'motivo' => 'Nenhuma empresa ativa com CNPJ: nada a consultar no portal.'];
            }

            foreach ($cnpjs as $cnpj) {
                $snapshot = $licencas->checkCnpj($cnpj, forceRefresh: true);

                if ($snapshot->fromCache || $snapshot->status === LicencaSnapshot::STATUS_INDISPONIVEL) {
                    return ['ok' => false, 'motivo' => 'Portal indisponível para o CNPJ '.$cnpj.'; atualização adiada.'];
                }

                if (! $snapshot->isAllowed() || ! $snapshot->permiteAtualizacaoOficial()) {
                    return [
                        'ok' => false,
                        'motivo' => 'Atualização oficial não liberada no portal para o CNPJ '.$cnpj
                            .' (modo='.($snapshot->modoAtualizacao ?? 'ausente').').',
                    ];
                }
            }

            return ['ok' => true, 'motivo' => 'Liberada no portal para '.count($cnpjs).' empresa(s).'];
        } catch (Throwable $e) {
            return ['ok' => false, 'motivo' => 'Falha ao consultar o portal: '.$e->getMessage()];
        }
    }

    /**
     * @return list<string>
     */
    public static function cnpjsEmpresasAtivas(): array
    {
        $empresa = new Empresa;
        $query = Empresa::query()->withoutGlobalScopes()->whereNotNull('cnpj')->where('cnpj', '!=', '');

        if (Schema::hasColumn($empresa->getTable(), 'ativo')) {
            $query->where(fn ($q) => $q->whereNull('ativo')->orWhere('ativo', true));
        }

        $cnpjs = [];

        foreach ($query->pluck('cnpj') as $cnpj) {
            $digitos = preg_replace('/\D/', '', (string) $cnpj) ?? '';

            if (strlen($digitos) === 14) {
                $cnpjs[] = $digitos;
            }
        }

        return array_values(array_unique($cnpjs));
    }
}
