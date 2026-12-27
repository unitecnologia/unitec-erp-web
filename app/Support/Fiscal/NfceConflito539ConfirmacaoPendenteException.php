<?php

namespace App\Support\Fiscal;

use RuntimeException;

/**
 * Conflito de numeração (539, número já usado no ERP, ou chave fora do prazo de consulta / cStat 526):
 * a NFC-e nunca troca de número sozinha. A UI (F5) mostra o conflito e só renumera com a
 * confirmação explícita do operador.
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
            'Conflito de numeração: '.$detalhe.'.'
            .$chaveTxt
            .' A numeração não foi trocada e nada foi enviado. Confira que a chave citada pertence a outro documento '
            .'(consulta pública da SEFAZ) e que esta venda não possui NFC-e/NF-e autorizada; só então confirme (F5) '
            .'para emitir com novo número.',
        );
    }
}
