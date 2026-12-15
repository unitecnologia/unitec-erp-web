<?php

namespace Unitec\FiscalEngine\Dto;

final class ConsultarDistribuicaoDfeResponse
{
    /**
     * @param  list<DfeResumoNfe>  $documentos
     */
    public function __construct(
        public readonly string $statusCodigo,
        public readonly string $statusMotivo,
        public readonly string $ultNsu,
        public readonly string $maxNsu,
        public readonly array $documentos,
        public readonly string $xml,
    ) {}

    /** cStat 138: documento(s) localizado(s). */
    public function temDocumentos(): bool
    {
        return $this->statusCodigo === '138' || $this->documentos !== [];
    }

    /** cStat 137: nenhum documento localizado (aguardar 1 hora no distNSU). */
    public function semDocumentos(): bool
    {
        return $this->statusCodigo === '137';
    }

    public function possuiMaisDocumentos(): bool
    {
        return $this->ultNsu !== '' && $this->maxNsu !== '' && $this->ultNsu < $this->maxNsu;
    }

    /** ultNSU == maxNSU: não há mais documentos; nova consulta distNSU só após 1 hora. */
    public function chegouAoFimDaFila(): bool
    {
        return $this->semDocumentos()
            || ($this->ultNsu !== '' && $this->maxNsu !== '' && $this->ultNsu >= $this->maxNsu);
    }
}
