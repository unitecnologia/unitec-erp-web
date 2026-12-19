<?php

namespace Unitec\FiscalEngine\Dto;

use Unitec\FiscalEngine\Certificate\Certificate;

final class CancelarNfceRequest
{
    /**
     * @param  string|null  $chaveSubstituta  NFC-e autorizada que substitui esta: gera o evento
     *                                         110112 (cancelamento por substituição) no lugar do 110111
     */
    public function __construct(
        public readonly Certificate $certificate,
        public readonly string $cnpj,
        public readonly string $chave,
        public readonly string $protocoloAutorizacao,
        public readonly string $justificativa,
        public readonly int $tpAmb,
        public readonly ?\DateTimeInterface $dataEvento = null,
        public readonly ?string $chaveSubstituta = null,
        public readonly string $verAplic = 'UNITEC-ERP',
    ) {}
}
