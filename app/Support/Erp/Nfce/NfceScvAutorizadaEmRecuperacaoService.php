<?php

namespace App\Support\Erp\Nfce;

use App\Models\PdvVendaNfce;
use App\Support\Erp\ErpTimezone;
use App\Support\Fiscal\NfceXmlProtocolo;
use Illuminate\Support\Facades\DB;

/**
 * Recupera autorizada_em das NFC-e migradas com protocolo de autorização,
 * usando somente o dhRecbto original do protNFe. Não inventa data.
 */
final class NfceScvAutorizadaEmRecuperacaoService
{
    /**
     * @return array{
     *     analisados: int,
     *     recuperaveis: int,
     *     recuperados: int,
     *     permaneceram_nulos: int,
     *     nulos_por_motivo: array<string, int>,
     *     aplicado: bool
     * }
     */
    public function executar(bool $aplicar): array
    {
        $nulosPorMotivo = [
            'sem_protocolo_autorizacao' => 0,
            'cancelada_sem_dhRecbto' => 0,
            'contingencia_nao_autorizada' => 0,
            'dhRecbto_invalido' => 0,
            'protocolo_divergente' => 0,
            'cstat_nao_autorizado' => 0,
            'chave_divergente' => 0,
        ];
        $recuperaveis = 0;
        $recuperados = 0;
        $analisados = 0;

        $query = PdvVendaNfce::query()
            ->whereNull('autorizada_em')
            ->where(function ($inner): void {
                $inner->where('simulada', false)->orWhereNull('simulada');
            })
            ->where('operacao', NfceListDavNumero::OPERACAO_SCV_HIST)
            ->orderBy('id');

        $aplicarAgora = function () use ($aplicar, $query, &$nulosPorMotivo, &$recuperaveis, &$recuperados, &$analisados): void {
            $query->cursor()->each(function (PdvVendaNfce $nfce) use ($aplicar, &$nulosPorMotivo, &$recuperaveis, &$recuperados, &$analisados): void {
                $analisados++;
                $decisao = $this->decidir($nfce);

                if ($decisao['ok'] !== true) {
                    $nulosPorMotivo[$decisao['motivo']] = ($nulosPorMotivo[$decisao['motivo']] ?? 0) + 1;

                    return;
                }

                $recuperaveis++;

                if (! $aplicar) {
                    return;
                }

                $atualizados = PdvVendaNfce::query()
                    ->where('id', $nfce->id)
                    ->whereNull('autorizada_em')
                    ->where('status', '!=', PdvVendaNfce::STATUS_CONTINGENCIA)
                    ->update(['autorizada_em' => $decisao['autorizada_em']]);

                $recuperados += $atualizados;
            });
        };

        if ($aplicar) {
            DB::transaction($aplicarAgora);
        } else {
            $aplicarAgora();
        }

        $permaneceram = PdvVendaNfce::query()
            ->whereNull('autorizada_em')
            ->where(function ($inner): void {
                $inner->where('simulada', false)->orWhereNull('simulada');
            })
            ->where('operacao', NfceListDavNumero::OPERACAO_SCV_HIST)
            ->count();

        return [
            'analisados' => $analisados,
            'recuperaveis' => $recuperaveis,
            'recuperados' => $aplicar ? $recuperados : 0,
            'permaneceram_nulos' => $aplicar ? $permaneceram : ($analisados - $recuperaveis),
            'nulos_por_motivo' => $nulosPorMotivo,
            'aplicado' => $aplicar,
        ];
    }

    /**
     * @return array{ok: bool, motivo?: string, autorizada_em?: string}
     */
    public function decidir(PdvVendaNfce $nfce): array
    {
        if ($nfce->status === PdvVendaNfce::STATUS_CONTINGENCIA) {
            return ['ok' => false, 'motivo' => 'contingencia_nao_autorizada'];
        }

        $xml = (string) ($nfce->xml ?? '');
        $protocoloDb = preg_replace('/\D/', '', (string) ($nfce->protocolo ?? '')) ?? '';
        $dhRecbto = NfceXmlProtocolo::dhRecbto($xml);
        $nProtXml = '';
        $prot = NfceXmlProtocolo::protNFe($xml);
        if (is_string($prot) && $prot !== '') {
            $nProtXml = preg_replace('/\D/', '', NfceXmlProtocolo::protocoloDoProtocolo($prot)) ?? '';
        }

        if ($nfce->status === PdvVendaNfce::STATUS_CANCELADA && $dhRecbto === '') {
            return ['ok' => false, 'motivo' => 'cancelada_sem_dhRecbto'];
        }

        if ($protocoloDb === '' || $nProtXml === '' || $dhRecbto === '') {
            return ['ok' => false, 'motivo' => 'sem_protocolo_autorizacao'];
        }

        if ($protocoloDb !== $nProtXml) {
            return ['ok' => false, 'motivo' => 'protocolo_divergente'];
        }

        $cStat = NfceXmlProtocolo::cStatProtocolo($xml);
        if (! in_array($cStat, ['100', '150'], true)) {
            return ['ok' => false, 'motivo' => 'cstat_nao_autorizado'];
        }

        $chaveProt = NfceXmlProtocolo::chaveDoProtocolo((string) $prot);
        if ($chaveProt !== '' && $chaveProt !== (string) $nfce->chave) {
            return ['ok' => false, 'motivo' => 'chave_divergente'];
        }

        try {
            $autorizadaEm = ErpTimezone::toLocal($dhRecbto)->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return ['ok' => false, 'motivo' => 'dhRecbto_invalido'];
        }

        if (! preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $autorizadaEm)) {
            return ['ok' => false, 'motivo' => 'dhRecbto_invalido'];
        }

        return ['ok' => true, 'autorizada_em' => $autorizadaEm];
    }
}
