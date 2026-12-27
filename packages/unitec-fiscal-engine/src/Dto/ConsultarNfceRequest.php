<?php

namespace Unitec\FiscalEngine\Dto;

use Unitec\FiscalEngine\Certificate\Certificate;

final class ConsultarNfceRequest
{
    /**
     * @param  int|null  $limiteSegundos  espera total da consulta; null = padrão do cliente SOAP
     */
    public function __construct(
        public readonly Certificate $certificate,
        public readonly string $chave,
        public readonly int $tpAmb,
        public readonly ?int $limiteSegundos = null,
    ) {}
}
