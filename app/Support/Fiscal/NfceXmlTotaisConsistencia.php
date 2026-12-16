<?php

namespace App\Support\Fiscal;

use App\Models\PdvVendaNfce;
use DOMDocument;
use DOMXPath;
use Unitec\FiscalEngine\Dto\ConsultarNfceResponse;
use Unitec\FiscalEngine\Exception\FiscalEngineException;
use Unitec\FiscalEngine\Util\XmlHelper;

/**
 * Regras locais de totais da NFC-e (rejeição 537 e pagamento/troco) sem consultar a SEFAZ.
 */
final class NfceXmlTotaisConsistencia
{
    /**
     * @return array{
     *     v_prod: float,
     *     v_desc: float,
     *     v_outro: float,
     *     v_nf: float,
     *     soma_v_desc_itens: float,
     *     soma_v_outro_itens: float,
     *     soma_v_pag: float,
     *     v_troco: float,
     *     diff_desc: float,
     *     v_bc: float,
     *     v_icms: float,
     *     v_pis: float,
     *     v_cofins: float
     * }
     */
    public static function extrair(?string $xml): array
    {
        $vazio = [
            'v_prod' => 0.0,
            'v_desc' => 0.0,
            'v_outro' => 0.0,
            'v_nf' => 0.0,
            'soma_v_desc_itens' => 0.0,
            'soma_v_outro_itens' => 0.0,
            'soma_v_pag' => 0.0,
            'v_troco' => 0.0,
            'diff_desc' => 0.0,
            'v_bc' => 0.0,
            'v_icms' => 0.0,
            'v_pis' => 0.0,
            'v_cofins' => 0.0,
        ];

        $nfe = NfceXmlProtocolo::nfe($xml) ?? (is_string($xml) ? $xml : '');
        if ($nfe === '') {
            return $vazio;
        }

        $dom = new DOMDocument();
        $dom->preserveWhiteSpace = false;
        if (! @$dom->loadXML($nfe)) {
            return $vazio;
        }

        $xp = new DOMXPath($dom);
        $xp->registerNamespace('n', XmlHelper::NFE_NS);

        $money = static function (mixed $nodes): float {
            if ($nodes === false || $nodes === null) {
                return 0.0;
            }
            $soma = 0.0;
            if ($nodes instanceof \DOMNodeList) {
                foreach ($nodes as $node) {
                    $soma += (float) str_replace(',', '.', trim((string) $node->textContent));
                }

                return round($soma, 2);
            }

            return round((float) str_replace(',', '.', trim((string) $nodes)), 2);
        };

        $tagTot = static function (string $nome) use ($xp, $money): float {
            return $money($xp->evaluate('string(//n:ICMSTot/n:'.$nome.')'));
        };

        $vDesc = $tagTot('vDesc');
        $somaDesc = $money($xp->query('//n:det/n:prod/n:vDesc'));
        $somaOutro = $money($xp->query('//n:det/n:prod/n:vOutro'));

        $dados = [
            'v_prod' => $tagTot('vProd'),
            'v_desc' => $vDesc,
            'v_outro' => $tagTot('vOutro'),
            'v_nf' => $tagTot('vNF'),
            'soma_v_desc_itens' => $somaDesc,
            'soma_v_outro_itens' => $somaOutro,
            'soma_v_pag' => $money($xp->query('//n:detPag/n:vPag')),
            'v_troco' => $money($xp->evaluate('string(//n:pag/n:vTroco)')),
            'diff_desc' => round($vDesc - $somaDesc, 2),
            'v_bc' => $tagTot('vBC'),
            'v_icms' => $tagTot('vICMS'),
            'v_pis' => $tagTot('vPIS'),
            'v_cofins' => $tagTot('vCOFINS'),
        ];

        return $dados;
    }

    public static function descontoInconsistente(?string $xml): bool
    {
        $d = self::extrair($xml);

        return abs($d['diff_desc']) >= 0.005;
    }

    /**
     * @return list<string>
     */
    public static function inconsistencias(?string $xml): array
    {
        $d = self::extrair($xml);
        $erros = [];

        if (abs($d['diff_desc']) >= 0.005) {
            $erros[] = 'Rejeição 537: ICMSTot/vDesc ('.self::br($d['v_desc'])
                .') difere da soma das vDesc dos itens ('.self::br($d['soma_v_desc_itens']).').';
        }

        $vNfEsperado = round($d['v_prod'] - $d['v_desc'] + $d['v_outro'], 2);
        if (abs($vNfEsperado - $d['v_nf']) >= 0.005) {
            $erros[] = 'Total da NFC-e (vNF '.self::br($d['v_nf'])
                .') diverge de vProd − vDesc + vOutro ('.self::br($vNfEsperado).').';
        }

        $diffPag = round($d['soma_v_pag'] - $d['v_nf'], 2);
        if ($diffPag > 0.005 && abs($d['v_troco'] - $diffPag) >= 0.005) {
            $erros[] = 'Soma dos pagamentos ('.self::br($d['soma_v_pag'])
                .') é maior que vNF ('.self::br($d['v_nf']).') e vTroco não confere ('
                .self::br($d['v_troco']).').';
        }

        if ($diffPag < -0.005) {
            $erros[] = 'Soma dos pagamentos ('.self::br($d['soma_v_pag'])
                .') é menor que vNF ('.self::br($d['v_nf']).'). Pagamento não será inventado.';
        }

        return $erros;
    }

    public static function validarOuFalhar(?string $xml): void
    {
        $erros = self::inconsistencias($xml);
        if ($erros === []) {
            return;
        }

        throw new FiscalEngineException(implode(' ', $erros));
    }

    /** cStat de consulta que NÃO comprovam ausência/autorização da NFC-e. */
    public const CSTAT_CONSULTA_INCONCLUSIVA = ['464', '703', '704'];

    public static function consultaInconclusiva(?ConsultarNfceResponse $consulta): bool
    {
        return $consulta !== null
            && in_array($consulta->statusCodigo, self::CSTAT_CONSULTA_INCONCLUSIVA, true);
    }

    /**
     * 464/703/704 (e consulta falha, tratada no F5) não regeneram XML 537.
     */
    public static function assertConsultaPermiteRegenerar537(?ConsultarNfceResponse $consulta): void
    {
        if (! self::consultaInconclusiva($consulta)) {
            return;
        }

        throw new FiscalEngineException(
            'Consulta SEFAZ não conclusiva (cStat '.$consulta->statusCodigo
            .'). A NFC-e não foi regenerada nem reenviada; use F4/F5 quando a chave constar como autorizada ou cStat 217.'
        );
    }

    /**
     * Remonta XML por 537 só com consulta conclusiva: cStat 217 (não recebida) ou
     * rejeição local 537 após a consulta ter excluído autorização. Nunca 464/703/704.
     */
    public static function deveRemontarPorDesconto537(
        PdvVendaNfce $nfce,
        ?ConsultarNfceResponse $consulta = null,
    ): bool {
        if ($consulta !== null && ($consulta->autorizada || $consulta->cancelada || $consulta->denegada)) {
            return false;
        }

        if (self::consultaInconclusiva($consulta)) {
            return false;
        }

        $status = (string) $nfce->status;

        if (in_array($status, [
            PdvVendaNfce::STATUS_AUTORIZADA,
            PdvVendaNfce::STATUS_CANCELADA,
            PdvVendaNfce::STATUS_DENEGADA,
            PdvVendaNfce::STATUS_CONTINGENCIA,
        ], true)) {
            return false;
        }

        if (! self::descontoInconsistente($nfce->xml)) {
            return false;
        }

        if ($consulta !== null && $consulta->statusCodigo === PdvNfceConsultaService::CSTAT_NAO_CONSTA) {
            return true;
        }

        return $status === PdvVendaNfce::STATUS_REJEITADA;
    }

    private static function br(float $v): string
    {
        return number_format($v, 2, ',', '.');
    }
}
