<?php

namespace App\Filament\Pages\Concerns;

use App\Models\Terminal;
use App\Support\Erp\Pdv\PdvErpPolicy;
use App\Support\Erp\Pdv\TerminalResolver;

/**
 * PDV desabilitado em Configurações → Terminais: barra só o início de venda (abrir caixa,
 * lançar item, importar, recuperar, abrir mesa, abrir finalização). Finalização já iniciada,
 * fechamento de caixa e operações fiscais seguem livres.
 */
trait ManagesPdvTerminalHabilitado
{
    protected function pdvTerminalPermiteNovaVenda(): bool
    {
        if (PdvErpPolicy::terminalPermitePdv()) {
            return true;
        }

        $this->avisarPdvIndisponivelNoTerminal(TerminalResolver::make()->terminalDesteNavegador());

        return false;
    }

    protected function avisarPdvIndisponivelNoTerminal(?Terminal $terminal): void
    {
        $nome = trim((string) ($terminal?->device_name ?: $terminal?->nome)) ?: 'este computador';

        $this->openPdvAcessoNegado(
            'PDV indisponível neste terminal',
            [
                'O PDV está desabilitado em <strong>'.e($nome).'</strong>.',
                'Os demais módulos continuam funcionando normalmente.',
            ],
            true,
            'Para liberar, em Configurações → Terminais marque "Habilitar PDV neste terminal".',
        );
    }
}
