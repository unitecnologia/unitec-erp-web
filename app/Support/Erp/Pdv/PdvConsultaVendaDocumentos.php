<?php

namespace App\Support\Erp\Pdv;

use App\Models\Nfe;
use App\Models\PdvVenda;
use App\Models\PdvVendaNfce;
use App\Support\Erp\ErpAccess;
use Illuminate\Support\Collection;

/**
 * Ctrl+O (Consulta / Reimpressão / Estorno): quais documentos da venda podem ser impressos.
 * Só reaproveita as travas existentes (NFC-e: PdvNfceReimpressao; NF-e: mesma regra da tela NF-e).
 * Documento fiscal indisponível nunca vira Pedido: o motivo é devolvido para o operador.
 */
final class PdvConsultaVendaDocumentos
{
    public const PEDIDO = 'pedido';

    public const NFCE = 'nfce';

    public const NFE = 'nfe';

    private const NFE_STATUS_IGNORADOS = [
        Nfe::STATUS_CANCELADA,
        Nfe::STATUS_INUTILIZADA,
        Nfe::STATUS_DESCARTADA,
    ];

    private const NFE_COLUNAS = ['id', 'empresa_id', 'pdv_venda_id', 'venda_id', 'numero', 'status', 'chave'];

    /**
     * NF-e mais recente de cada venda da lista, numa única consulta (sem carregar o XML).
     *
     * @param  Collection<int, PdvVenda>  $vendas
     * @return array<int, Nfe> indexado pelo id da venda do PDV
     */
    public static function nfesDasVendas(Collection $vendas): array
    {
        $ids = $vendas->pluck('id')->map(fn ($id): int => (int) $id)->filter()->values()->all();

        if ($ids === []) {
            return [];
        }

        $porVendaErp = [];

        foreach ($vendas as $venda) {
            if ((int) ($venda->venda_id ?? 0) > 0) {
                $porVendaErp[(int) $venda->venda_id] = (int) $venda->id;
            }
        }

        $nfes = Nfe::query()
            ->select(self::NFE_COLUNAS)
            ->whereNotIn('status', self::NFE_STATUS_IGNORADOS)
            ->where(function ($q) use ($ids, $porVendaErp): void {
                $q->whereIn('pdv_venda_id', $ids);

                if ($porVendaErp !== []) {
                    $q->orWhereIn('venda_id', array_keys($porVendaErp));
                }
            })
            ->orderByDesc('id')
            ->get();

        $resultado = [];

        foreach ($nfes as $nfe) {
            $pdvVendaId = in_array((int) $nfe->pdv_venda_id, $ids, true)
                ? (int) $nfe->pdv_venda_id
                : ($porVendaErp[(int) $nfe->venda_id] ?? 0);

            if ($pdvVendaId > 0 && ! isset($resultado[$pdvVendaId])) {
                $resultado[$pdvVendaId] = $nfe;
            }
        }

        return $resultado;
    }

    /** Mesma vinculação de PdvNfeModelo55::nfeAtivaDaVendaPdv, sem carregar o XML. */
    public static function nfeDaVenda(PdvVenda $venda): ?Nfe
    {
        return Nfe::query()
            ->select(self::NFE_COLUNAS)
            ->selectRaw("(xml IS NOT NULL AND xml <> '') AS tem_xml")
            ->whereNotIn('status', self::NFE_STATUS_IGNORADOS)
            ->where(function ($q) use ($venda): void {
                $q->where('pdv_venda_id', (int) $venda->id);

                if ((int) ($venda->venda_id ?? 0) > 0) {
                    $q->orWhere('venda_id', (int) $venda->venda_id);
                }
            })
            ->orderByDesc('id')
            ->first();
    }

    /**
     * F4 NF-e modelo 55: a venda é gravada com fiscal=1 e sem registro de NFC-e. A falta
     * desse registro não é NFC-e simulada; o documento da venda é a NF-e.
     */
    public static function vendaPorNfe(PdvVenda $venda): bool
    {
        return PdvFinalizarOperacao::isNfe55((string) ($venda->nfce_operacao ?? ''))
            || (string) $venda->situacao === PdvNfeModelo55::SITUACAO_AGUARDANDO_NFE;
    }

    public static function rotuloGrade(PdvVenda $venda, ?Nfe $nfe): string
    {
        if ($nfe !== null) {
            $rotulo = 'NF-e '.self::numeroNfe($nfe);

            return (string) $nfe->status === Nfe::STATUS_TRANSMITIDA
                ? $rotulo
                : $rotulo.' · '.mb_strtoupper((string) $nfe->status, 'UTF-8');
        }

        if (self::vendaPorNfe($venda) && self::semNfceReal($venda)) {
            return 'NF-e · NÃO EMITIDA';
        }

        if (! $venda->fiscal) {
            return 'PEDIDO';
        }

        $nfce = $venda->nfce;

        if ($nfce === null) {
            return 'NFC-e · NÃO EMITIDA';
        }

        if ($nfce->simulada || (string) $nfce->status === PdvVendaNfce::STATUS_SIMULADA) {
            return 'NFC-e SIMULADA';
        }

        $rotulo = 'NFC-e '.str_pad((string) ($nfce->numero ?? ''), 6, '0', STR_PAD_LEFT);
        $status = (string) $nfce->status;

        return in_array($status, [PdvVendaNfce::STATUS_AUTORIZADA, PdvVendaNfce::STATUS_CONTINGENCIA], true)
            ? $rotulo
            : $rotulo.' · '.mb_strtoupper($status, 'UTF-8');
    }

    /**
     * Venda com nfce carregada. NF-e: informe o resultado de nfeDaVenda().
     *
     * @return array{
     *     principal: string,
     *     pedido: array{existe: bool, disponivel: bool, rotulo: string, motivo: ?string},
     *     nfce: array{existe: bool, disponivel: bool, rotulo: string, motivo: ?string},
     *     nfe: array{existe: bool, disponivel: bool, rotulo: string, motivo: ?string, nfe_id: ?int}
     * }
     */
    public static function documentos(PdvVenda $venda, ?Nfe $nfe, int $empresaId): array
    {
        $podeReimprimir = ErpAccess::currentCan('vendas.reprint_cupom');
        $semPermissao = 'Sem permissão para reimprimir documentos de venda.';

        $nfce = self::avaliarNfce($venda, $empresaId, $nfe !== null || self::vendaPorNfe($venda));

        if ($nfce['disponivel'] && ! $podeReimprimir) {
            $nfce['disponivel'] = false;
            $nfce['motivo'] = $semPermissao;
        }

        $nfeDoc = self::avaliarNfe($nfe, $empresaId, self::vendaPorNfe($venda));

        if ($nfeDoc['disponivel'] && ! $podeReimprimir && ! ErpAccess::currentCan('nfe.access')) {
            $nfeDoc['disponivel'] = false;
            $nfeDoc['motivo'] = $semPermissao;
        }

        return [
            'principal' => $nfeDoc['existe'] ? self::NFE : ($nfce['existe'] ? self::NFCE : self::PEDIDO),
            'pedido' => self::avaliarPedido($venda, $nfe, $nfce, $nfeDoc, $podeReimprimir, $semPermissao),
            'nfce' => $nfce,
            'nfe' => $nfeDoc,
        ];
    }

    /** NFC-e (inclusive pendente/rejeitada/simulada) ou NF-e ativa vinculada: venda já fiscal. */
    public static function vendaFiscalizada(PdvVenda $venda, ?Nfe $nfe): bool
    {
        return (bool) $venda->fiscal || $nfe !== null;
    }

    /**
     * Pedido só para venda não concretizada por documento fiscal. NFC-e/NF-e pendente,
     * rejeitada ou bloqueada também impede o Pedido: o bloqueio fiscal prevalece.
     *
     * @param  array{existe: bool, rotulo: string}  $nfce
     * @param  array{existe: bool, rotulo: string}  $nfe
     * @return array{existe: bool, disponivel: bool, rotulo: string, motivo: ?string}
     */
    private static function avaliarPedido(PdvVenda $venda, ?Nfe $nfeModel, array $nfce, array $nfe, bool $podeReimprimir, string $semPermissao): array
    {
        $rotulo = 'Pedido nº '.str_pad((string) $venda->numero, 6, '0', STR_PAD_LEFT);

        if (self::vendaFiscalizada($venda, $nfeModel)) {
            $documento = $nfe['existe'] ? $nfe['rotulo'] : ($nfce['existe'] ? $nfce['rotulo'] : 'NF-e');

            return [
                'existe' => false,
                'disponivel' => false,
                'rotulo' => $rotulo,
                'motivo' => 'Venda com documento fiscal ('.$documento.'): Pedido não disponível.',
            ];
        }

        return [
            'existe' => true,
            'disponivel' => $podeReimprimir,
            'rotulo' => $rotulo,
            'motivo' => $podeReimprimir ? null : $semPermissao,
        ];
    }

    /**
     * @return array{existe: bool, disponivel: bool, rotulo: string, motivo: ?string}
     */
    private static function avaliarNfce(PdvVenda $venda, int $empresaId, bool $documentoNfe): array
    {
        if (! $venda->fiscal || ($documentoNfe && self::semNfceReal($venda))) {
            return ['existe' => false, 'disponivel' => false, 'rotulo' => 'Sem NFC-e', 'motivo' => 'Venda sem NFC-e.'];
        }

        // Venda fiscal sem registro de NFC-e: emissão falhou/ficou pendente ou venda legada sem documento.
        if ($venda->nfce === null) {
            return [
                'existe' => true,
                'disponivel' => false,
                'rotulo' => 'NFC-e não emitida',
                'motivo' => 'NFC-e da venda não foi emitida: não há documento para reimprimir.',
            ];
        }

        // Registro de NFC-e simulada: mesma impressão que o pós-venda já faz.
        if (PdvNfceCupomPrinter::isNfceSimulada($venda)) {
            return ['existe' => true, 'disponivel' => true, 'rotulo' => 'NFC-e simulada', 'motivo' => null];
        }

        $nfce = $venda->nfce;
        $rotulo = 'NFC-e nº '.str_pad((string) ($nfce->numero ?? ''), 6, '0', STR_PAD_LEFT)
            .' · '.mb_strtoupper((string) $nfce->status, 'UTF-8');

        if ($empresaId > 0 && (int) $nfce->empresa_id !== $empresaId) {
            return ['existe' => true, 'disponivel' => false, 'rotulo' => $rotulo, 'motivo' => 'NFC-e de outra empresa.'];
        }

        if (! PdvNfceReimpressao::podeReimprimir($nfce)) {
            return [
                'existe' => true,
                'disponivel' => false,
                'rotulo' => $rotulo,
                'motivo' => PdvNfceReimpressao::motivoIndisponivel($nfce),
            ];
        }

        return ['existe' => true, 'disponivel' => true, 'rotulo' => $rotulo, 'motivo' => null];
    }

    /**
     * Regra da tela NF-e (openNfeDanfePrint): só transmitida e com XML ou chave.
     *
     * @return array{existe: bool, disponivel: bool, rotulo: string, motivo: ?string, nfe_id: ?int}
     */
    private static function avaliarNfe(?Nfe $nfe, int $empresaId, bool $vendaPorNfe = false): array
    {
        if ($nfe === null && $vendaPorNfe) {
            return [
                'existe' => true,
                'disponivel' => false,
                'rotulo' => 'NF-e não emitida',
                'motivo' => 'NF-e da venda ainda não emitida: não há DANFE para imprimir.',
                'nfe_id' => null,
            ];
        }

        if ($nfe === null) {
            return ['existe' => false, 'disponivel' => false, 'rotulo' => 'Sem NF-e', 'motivo' => 'Venda sem NF-e.', 'nfe_id' => null];
        }

        $numero = 'NF-e nº '.self::numeroNfe($nfe);
        $status = (string) $nfe->status;
        $rotulo = $numero.' · '.mb_strtoupper($status, 'UTF-8');
        $base = ['existe' => true, 'rotulo' => $rotulo, 'nfe_id' => (int) $nfe->id];

        if ($empresaId > 0 && (int) $nfe->empresa_id !== $empresaId) {
            return $base + ['disponivel' => false, 'motivo' => 'NF-e de outra empresa.'];
        }

        if ($status !== Nfe::STATUS_TRANSMITIDA) {
            $motivo = $status === Nfe::STATUS_ABERTA
                ? $numero.' ainda não transmitida: não há DANFE para imprimir.'
                : $numero.' ('.$status.'): somente NF-e transmitida possui DANFE.';

            return $base + ['disponivel' => false, 'motivo' => $motivo];
        }

        $temXml = (bool) ($nfe->getAttribute('tem_xml') ?? false);

        if (! $temXml && blank($nfe->chave)) {
            return $base + ['disponivel' => false, 'motivo' => 'XML/chave da '.$numero.' não encontrados.'];
        }

        return $base + ['disponivel' => true, 'motivo' => null];
    }

    /** Venda por NF-e só mostra NFC-e se houver um registro real (não simulado) de NFC-e. */
    private static function semNfceReal(PdvVenda $venda): bool
    {
        $nfce = $venda->nfce;

        return $nfce === null
            || $nfce->simulada
            || (string) $nfce->status === PdvVendaNfce::STATUS_SIMULADA;
    }

    private static function numeroNfe(Nfe $nfe): string
    {
        $numero = ltrim((string) $nfe->numero, '0');

        return $numero !== '' ? $numero : (string) $nfe->numero;
    }
}
