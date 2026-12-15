<?php

namespace App\Support\Fiscal;

use App\Support\Erp\ErpTimezone;
use Carbon\CarbonInterface;
use Unitec\FiscalEngine\Exception\FiscalEngineException;

final class DistribuicaoDfeMensagens
{
    public const CSTAT_CONSUMO_INDEVIDO = '656';

    /** NT 2014.002 v1.30: 137 = nenhum documento localizado (aguardar 1 hora). */
    public const CSTAT_SEM_DOCUMENTOS = '137';

    /** NT 2014.002 v1.30: 138 = documento(s) localizado(s). */
    public const CSTAT_COM_DOCUMENTOS = '138';

    public const CSTAT_NFE_INEXISTENTE = '217';

    /** Códigos internos (não são cStat da SEFAZ) para bloqueios decididos pelo próprio ERP. */
    public const CODIGO_ESPERA_LOCAL = 'ESPERA_LOCAL';

    public const CODIGO_EM_ANDAMENTO = 'EM_ANDAMENTO';

    /** Bloqueio 656 anterior ainda em vigor: nova chamada à SEFAZ seria recusada e zeraria o prazo. */
    public const CODIGO_BLOQUEIO_656 = 'BLOQUEIO_656';

    public const CODIGO_LIMITE_PONTUAL = 'LIMITE_PONTUAL';

    /** Rejeição 656 real devolvida pela SEFAZ. */
    public static function consumoIndevido(): string
    {
        return 'A SEFAZ bloqueou temporariamente as consultas deste CNPJ por consumo indevido (656). '
            . 'O bloqueio dura 1 hora.';
    }

    /** Espera preventiva do próprio ERP: a SEFAZ não foi consultada. */
    public static function esperaLocal(): string
    {
        return 'Consulta de documentos já realizada. A SEFAZ só deve ser consultada novamente após 1 hora.';
    }

    public static function limitePontual(): string
    {
        return 'Limite de 20 consultas por chave/NSU na última hora atingido.';
    }

    public static function consultaEmAndamento(): string
    {
        return 'Já existe uma consulta à SEFAZ em andamento para este CNPJ. Aguarde alguns segundos e tente novamente.';
    }

    /**
     * Consulta recusada pelo próprio ERP (espera de 1 hora, bloqueio 656 em vigor, limite pontual
     * ou consulta em andamento). A SEFAZ não foi consultada e nenhum prazo é renovado.
     */
    public static function isBloqueioLocalException(FiscalEngineException $exception): bool
    {
        return in_array($exception->sefazCodigo, [
            self::CODIGO_ESPERA_LOCAL,
            self::CODIGO_EM_ANDAMENTO,
            self::CODIGO_BLOQUEIO_656,
            self::CODIGO_LIMITE_PONTUAL,
        ], true);
    }

    public static function semDocumentosNovos(): string
    {
        return 'Nenhum documento novo encontrado na Distribuição DF-e.';
    }

    public static function nfeInexistente(): string
    {
        return 'A NF-e não foi localizada na Distribuição DF-e para a chave informada. '
            . 'Verifique se a chave está correta, se a nota foi emitida contra o CNPJ da empresa '
            . 'e se o ambiente fiscal (homologação ou produção) está configurado corretamente.';
    }

    public static function formatarMotivo(string $cStat, string $motivoSefaz = ''): string
    {
        return match ($cStat) {
            self::CSTAT_CONSUMO_INDEVIDO => self::consumoIndevido(),
            self::CSTAT_SEM_DOCUMENTOS => self::semDocumentosNovos(),
            self::CSTAT_COM_DOCUMENTOS => 'Documento(s) localizado(s) na Distribuição DF-e.',
            self::CSTAT_NFE_INEXISTENTE => self::nfeInexistente(),
            default => self::limparMotivoSefaz($motivoSefaz) ?: 'Retorno da SEFAZ.',
        };
    }

    /**
     * @return array{mensagem: string, codigo: ?string}
     */
    public static function mensagemOverlay(FiscalEngineException $exception): array
    {
        $bruta = trim($exception->getMessage());
        $codigo = self::extrairCodigoSefaz($bruta);
        $motivoSefaz = self::limparMensagemException($bruta);

        if ($codigo !== null) {
            return [
                'mensagem' => self::formatarMotivo($codigo, $motivoSefaz),
                'codigo' => $codigo,
            ];
        }

        return [
            'mensagem' => $motivoSefaz !== '' ? $motivoSefaz : $bruta,
            'codigo' => null,
        ];
    }

    public static function extrairCodigoSefaz(string $mensagem): ?string
    {
        if (preg_match('/\[cStat\s+(\d+)\]/iu', $mensagem, $matches) === 1) {
            return $matches[1];
        }

        return null;
    }

    public static function limparMensagemException(string $mensagem): string
    {
        $mensagem = (string) preg_replace('/\s*\[cStat\s+\d+\]\s*/iu', '', $mensagem);

        return self::limparMotivoSefaz($mensagem);
    }

    public static function isConsumoIndevidoException(FiscalEngineException $exception): bool
    {
        $message = mb_strtolower($exception->getMessage(), 'UTF-8');

        return $exception->sefazCodigo === self::CSTAT_CONSUMO_INDEVIDO
            || str_contains($message, 'consumo indevido')
            || str_contains($message, 'cstat 656')
            || str_contains($message, 'cstat656');
    }

    public static function limparMotivoSefaz(string $motivo): string
    {
        $motivo = trim($motivo);
        $motivo = (string) preg_replace('/^Rejei[cç][aã]o:\s*/iu', '', $motivo);
        $motivo = (string) preg_replace('/\s+/', ' ', $motivo);

        return trim($motivo);
    }

    public static function mensagemProximaTentativa(?CarbonInterface $bloqueadoAte): string
    {
        if (! $bloqueadoAte instanceof CarbonInterface) {
            return '';
        }

        $liberacao = ErpTimezone::toLocal($bloqueadoAte);

        if ($liberacao->isPast()) {
            return '';
        }

        $agora = ErpTimezone::toLocal();
        $minutos = max(1, (int) ceil($agora->floatDiffInMinutes($liberacao)));

        $hora = $liberacao->isToday()
            ? $liberacao->format('H:i')
            : $liberacao->format('d/m/Y H:i');

        return "Próxima consulta disponível às {$hora} (em {$minutos} minuto(s)).";
    }
}
