<?php

namespace App\Support\Erp\Nfce;

use App\Models\PdvVendaNfce;
use App\Support\Fiscal\NfceContingenciaJustificativa;
use App\Support\Fiscal\NfceContingenciaTransmissaoAutomatica;

/**
 * Texto do rodapé amarelo da listagem NFC-e (Contingência / Duplicidade / Rejeitado / Gravados).
 */
final class NfceListAvisoRodape
{
    /**
     * @return array{titulo: string, motivo: string, ajuda: string}|null
     */
    public static function fromRecord(PdvVendaNfce $record, string $statusFilter): ?array
    {
        $numero = str_pad((string) $record->numero, 6, '0', STR_PAD_LEFT);

        if ($statusFilter === PdvVendaNfce::TAB_CONTINGENCIA
            && $record->status === PdvVendaNfce::STATUS_CONTINGENCIA) {
            $motivo = trim((string) ($record->motivo_contingencia ?? ''));
            if ($motivo === '') {
                $motivo = NfceContingenciaJustificativa::PADRAO;
            }

            return [
                'titulo' => 'NFC-e '.$numero.' em contingência',
                'motivo' => $motivo,
                'ajuda' => NfceContingenciaTransmissaoAutomatica::situacao($record)
                    ?? 'A nota foi emitida sem autorização da SEFAZ e será transmitida automaticamente, com o mesmo XML e chave, quando a comunicação voltar. F5 | Transmitir envia agora.',
            ];
        }

        if ($statusFilter === PdvVendaNfce::TAB_CONTINGENCIA) {
            return NfceSubstituicaoPendente::avisoRodape($record);
        }

        if ($statusFilter === PdvVendaNfce::TAB_DUPLICIDADE
            && $record->status === PdvVendaNfce::STATUS_DUPLICIDADE) {
            $motivo = trim((string) ($record->motivo_rejeicao ?? ''));
            if ($motivo === '') {
                $motivo = 'Rejeição 539: este número já foi autorizado na SEFAZ com outra chave.';
            }

            $motivoLower = mb_strtolower($motivo, 'UTF-8');
            $conflitoConfirmado = str_contains($motivoLower, 'conflito confirmado');
            $exigeConfirmacaoManual = str_contains($motivoLower, 'confirmação manual')
                || str_contains($motivoLower, 'cstat 526')
                || str_contains($motivoLower, 'fora do prazo de consulta');

            return [
                'titulo' => 'NFC-e '.$numero.' em duplicidade (539)',
                'motivo' => $motivo,
                'ajuda' => match (true) {
                    $conflitoConfirmado && str_contains($motivoLower, 'manualmente') => 'Conflito confirmado manualmente (chave antiga / cStat 526). Use F5 | Transmitir — o sistema emite com número novo e ajusta a sequência do terminal.',
                    $conflitoConfirmado => 'Conflito confirmado: a SEFAZ já tem outra NFC-e com este número (conteúdo diferente desta venda). O F4 não pode restaurar. A numeração não é trocada automaticamente: use F5 | Transmitir, confira o conflito e confirme para emitir com número novo.',
                    $exigeConfirmacaoManual => 'A chave conflitante está fora do prazo de consulta SEFAZ (cStat 526). Confirme no portal público e use F5 | Transmitir — o sistema pedirá confirmação manual e só então emitirá com número novo, sem alterar a venda nem documentos já autorizados.',
                    default => 'O número pode já ter sido usado na SEFAZ com outra chave. Use F4 | Recuperar para tentar restaurar a nota autorizada. Se o conflito for confirmado como outra emissão, o F5 | Transmitir pede sua confirmação antes de usar número novo.',
                },
            ];
        }

        if ($statusFilter === PdvVendaNfce::TAB_GRAVADOS
            && (string) $record->status === PdvVendaNfce::STATUS_PENDENTE) {
            $motivo = trim((string) ($record->motivo_rejeicao ?? ''));
            if ($motivo === '') {
                return null;
            }

            $temNumero = filled($record->numero);

            return [
                'titulo' => $temNumero
                    ? 'NFC-e '.$numero.' gravada — não transmitida'
                    : 'NFC-e gravada — não transmitida',
                'motivo' => $motivo,
                'ajuda' => $temNumero
                    ? 'A venda já está concluída. Corrija o problema indicado e use F5 | Transmitir para regularizar com o mesmo número.'
                    : 'A venda já está concluída. Corrija o problema indicado e use F5 | Transmitir para regularizar.',
            ];
        }

        if ($statusFilter === PdvVendaNfce::TAB_DENEGADO
            && in_array((string) $record->status, [
                PdvVendaNfce::STATUS_REJEITADA,
                PdvVendaNfce::STATUS_DENEGADA,
            ], true)) {
            $motivo = trim((string) ($record->motivo_rejeicao ?? ''));
            if ($motivo === '') {
                return null;
            }

            $cStat = $record->cStatDoMotivoRejeicao();
            $denegada = (string) $record->status === PdvVendaNfce::STATUS_DENEGADA;
            $titulo = $denegada
                ? 'NFC-e '.$numero.' com uso denegado'
                : 'NFC-e '.$numero.' rejeitada';
            if ($cStat !== null) {
                $titulo .= ' (cStat '.$cStat.')';
            }

            return [
                'titulo' => $titulo,
                'motivo' => $motivo,
                'ajuda' => $denegada
                    ? 'Uso denegado pela SEFAZ: o número foi consumido e não deve ser retransmitido. Regularize conforme orientação do contador.'
                    : 'Corrija o problema indicado pela SEFAZ e use F5 | Transmitir para reenviar. Em dúvida, consulte o contador.',
            ];
        }

        return null;
    }
}
