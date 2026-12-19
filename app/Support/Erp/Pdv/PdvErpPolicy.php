<?php

namespace App\Support\Erp\Pdv;

use App\Models\Empresa;
use App\Models\Terminal;
use App\Support\Erp\ErpContext;

final class PdvErpPolicy
{
    private const REQUEST_ATTR_TERMINAL = 'erp.pdv_habilitado_terminal.';

    public static function habilitado(?Empresa $empresa = null): bool
    {
        $empresa ??= ErpContext::currentEmpresa();

        if ($empresa === null) {
            return true;
        }

        $raw = $empresa->getRawOriginal('param_geral_usar_pdv_erp');

        if ($raw === null) {
            return true;
        }

        return filter_var($raw, FILTER_VALIDATE_BOOLEAN);
    }

    /** PDV liberado na empresa e neste computador (Configurações → Terminais). */
    public static function habilitadoNesteTerminal(?Empresa $empresa = null): bool
    {
        return self::habilitado($empresa)
            && self::terminalPermitePdv(empresaId: $empresa?->getKey() !== null ? (int) $empresa->getKey() : null);
    }

    /**
     * Sem terminal identificado = habilitado (o PDV cria/resolve o terminal ao abrir).
     * Memorizado por requisição e por empresa: menu, atalhos e fingerprint chamam várias vezes.
     */
    public static function terminalPermitePdv(?Terminal $terminal = null, ?int $empresaId = null): bool
    {
        if ($terminal !== null) {
            return $terminal->pdvHabilitadoNoTerminal();
        }

        $resolver = TerminalResolver::make();
        $empresaId ??= $resolver->resolveEmpresaId();

        if (! $empresaId) {
            return true;
        }

        $request = request();
        $chave = self::REQUEST_ATTR_TERMINAL.$empresaId;
        $cached = $request?->attributes->get($chave);

        if (is_bool($cached)) {
            return $cached;
        }

        $terminal = $resolver->terminalDesteNavegador($empresaId);
        $permite = $terminal === null || $terminal->pdvHabilitadoNoTerminal();

        $request?->attributes->set($chave, $permite);

        return $permite;
    }

    public static function esquecerCache(?int $empresaId = null): void
    {
        $request = request();
        $empresaId ??= TerminalResolver::make()->resolveEmpresaId();

        if ($request !== null && $empresaId) {
            $request->attributes->remove(self::REQUEST_ATTR_TERMINAL.$empresaId);
        }
    }
}
