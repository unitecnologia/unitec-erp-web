<?php

namespace App\Support\Fiscal;

use RuntimeException;

/**
 * 539 com chave conflitante fora do prazo de consulta (cStat 526): a SEFAZ não
 * confirma o protocolo via webservice. A UI (F5) pede confirmação manual antes
 * de renumerar a NFC-e pendente.
 */
final class NfceConflito539ConfirmacaoPendenteException extends RuntimeException
{
    public function __construct(
        public readonly int $nfceId,
        public readonly ?string $chaveConflitante,
        string $detalhe,
        public readonly ?string $sefazMotivo = null,
        public readonly ?string $sefazCodigo = '526',
    ) {
        $chaveTxt = filled($chaveConflitante) ? ' Chave conflitante: '.$chaveConflitante.'.' : '';

        parent::__construct(
            'Rejeição 539: conflito de numeração exige confirmação manual. '.$detalhe
            .$chaveTxt
            .' Confirme na consulta pública da SEFAZ que a chave citada já está autorizada '
            .'e que esta venda não possui NFC-e/NF-e autorizada; em seguida use F5 para emitir com novo número.',
        );
    }
}
