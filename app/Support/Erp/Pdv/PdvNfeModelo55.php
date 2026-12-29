<?php

namespace App\Support\Erp\Pdv;

use App\Filament\Resources\NfeResource;
use App\Models\Nfe;
use App\Models\PdvVenda;
use App\Models\Person;
use App\Support\Erp\ErpAccess;
use App\Support\Erp\ErpContext;
use Illuminate\Support\Facades\Auth;

/**
 * PDV: cliente com CNPJ ou produtor rural com IE emite NF-e 55, não NFC-e.
 */
final class PdvNfeModelo55
{
    public const OPERACAO = 'nfe_55';

    public const LABEL_F4 = 'Emitir NF-e Modelo 55';

    /** Venda PDV gravada só para emitir NF-e; estoque/caixa/financeiro ainda não postados. */
    public const SITUACAO_AGUARDANDO_NFE = 'N';

    public const SESSION_VENDA = 'erp.pdv.nfe55_aguardando_id';

    public const SESSION_FINALIZAR = 'erp.pdv.nfe55_finalizar';

    public static function clienteExigeNfe55(?Person $cliente): bool
    {
        if ($cliente === null) {
            return false;
        }

        if (Person::isCodigoConsumidorFinal($cliente->codigo !== null ? (string) $cliente->codigo : null)) {
            return false;
        }

        $digits = preg_replace('/\D/', '', (string) ($cliente->cpf_cnpj ?? '')) ?? '';
        $pessoaTipo = (string) ($cliente->pessoa_tipo ?? '');

        if ($pessoaTipo === Person::PESSOA_JURIDICA || strlen($digits) === 14) {
            return true;
        }

        return self::ehProdutorRuralComIe($cliente);
    }

    public static function clienteExigeNfe55PorId(?int $clienteId): bool
    {
        if ($clienteId === null || $clienteId <= 0) {
            return false;
        }

        $cliente = Person::query()->find($clienteId, [
            'id',
            'codigo',
            'cpf_cnpj',
            'pessoa_tipo',
            'rg_ie',
            'tipo_contribuinte',
        ]);

        return self::clienteExigeNfe55($cliente);
    }

    /**
     * Produtor primário: pessoa física, contribuinte de ICMS e IE preenchida.
     * RG numérico sem tipo contribuinte não dispara NF-e.
     */
    public static function ehProdutorRuralComIe(Person $cliente): bool
    {
        $digits = preg_replace('/\D/', '', (string) ($cliente->cpf_cnpj ?? '')) ?? '';

        if (! $cliente->isPessoaFisica() && strlen($digits) !== 11) {
            return false;
        }

        if (strtolower(trim((string) ($cliente->tipo_contribuinte ?? ''))) !== 'contribuinte') {
            return false;
        }

        $ie = trim((string) ($cliente->rg_ie ?? ''));
        $ieDigits = preg_replace('/\D/', '', $ie) ?? '';

        return $ie !== '' && strtoupper($ie) !== 'ISENTO' && $ieDigits !== '';
    }

    public static function vendaExigeNfe55(PdvVenda $venda): bool
    {
        $venda->loadMissing('person');

        if (self::clienteExigeNfe55($venda->person)) {
            return true;
        }

        $cpfNota = preg_replace('/\D/', '', (string) ($venda->cpf_nota ?? '')) ?? '';

        return strlen($cpfNota) === 14;
    }

    public static function mensagemBloqueioNfce(): string
    {
        return 'Cliente identificado por CNPJ ou produtor rural com IE deve emitir NF-e modelo 55. NFC-e não é permitida.';
    }

    public static function vendaAguardandoNfe55(?PdvVenda $venda): bool
    {
        return $venda !== null
            && (string) ($venda->situacao ?? '') === self::SITUACAO_AGUARDANDO_NFE;
    }

    public static function situacaoFiscalIndefinida(?Nfe $nfe): bool
    {
        if ($nfe === null) {
            return false;
        }

        if (in_array((string) $nfe->status, [Nfe::STATUS_TRANSMITIDA, 'autorizada'], true)) {
            return false;
        }

        if ($nfe->status !== Nfe::STATUS_ABERTA) {
            return true;
        }

        $descarte = app(\App\Support\Erp\Nfe\NfePdvRascunhoDescarteService::class);

        if (! $descarte->precisaConsultarAntesDeDescartar($nfe)) {
            return false;
        }

        return ! $descarte->ultimaTransmissaoFoiRejeicaoDefinitiva($nfe);
    }

    public static function nfeAtivaDaVendaPdv(PdvVenda $venda): ?Nfe
    {
        $query = Nfe::query()
            ->whereNotIn('status', [
                Nfe::STATUS_CANCELADA,
                Nfe::STATUS_INUTILIZADA,
                Nfe::STATUS_DESCARTADA,
            ])
            ->where(function ($q) use ($venda): void {
                $q->where('pdv_venda_id', (int) $venda->id);

                if ((int) ($venda->venda_id ?? 0) > 0) {
                    $q->orWhere('venda_id', (int) $venda->venda_id);
                }
            })
            ->orderByDesc('id');

        return $query->first();
    }

    public static function urlOverlay(int $pdvVendaId): string
    {
        $params = [
            'pdv' => '1',
            'pdv_venda_id' => $pdvVendaId,
        ];

        return NfeResource::getUrl('index').'?'.http_build_query($params);
    }

    public static function operadorTemAcessoRetaguardaNfe(): bool
    {
        return ErpAccess::currentCan('nfe.access');
    }

    public static function operadorSomentePdvNfe(): bool
    {
        return ! self::operadorTemAcessoRetaguardaNfe()
            && ErpAccess::currentCan('pdv.access');
    }

    /**
     * Venda do PDV que o operador logado pode emitir: mesma empresa e (ele fechou a venda ou abriu o caixa).
     */
    public static function vendaPdvAutorizadaParaOperador(?PdvVenda $venda): bool
    {
        if ($venda === null) {
            return false;
        }

        $userId = (int) (Auth::id() ?? 0);

        if ($userId <= 0) {
            return false;
        }

        $venda->loadMissing('sessao');

        $empresaId = (int) (ErpContext::currentEmpresaId() ?? 0);
        $sessaoEmpresaId = (int) ($venda->sessao?->empresa_id ?? 0);

        if ($empresaId > 0 && $sessaoEmpresaId > 0 && $sessaoEmpresaId !== $empresaId) {
            return false;
        }

        return (int) ($venda->user_id ?? 0) === $userId
            || (int) ($venda->sessao?->user_id ?? 0) === $userId;
    }

    public static function vendaPdvAutorizadaParaOperadorPorId(int $pdvVendaId): bool
    {
        if ($pdvVendaId <= 0) {
            return false;
        }

        return self::vendaPdvAutorizadaParaOperador(
            PdvVenda::query()->with('sessao')->find($pdvVendaId),
        );
    }

    /**
     * NF-e vinculada à venda autorizada. $pdvVendaIdEsperado, se informado, tem de coincidir.
     */
    public static function nfeAutorizadaParaOperadorPdv(?Nfe $nfe, ?int $pdvVendaIdEsperado = null): bool
    {
        if ($nfe === null) {
            return false;
        }

        $pdvVendaId = (int) ($nfe->pdv_venda_id ?? 0);

        if ($pdvVendaId <= 0 && (int) ($nfe->venda_id ?? 0) > 0) {
            $pdvVendaId = (int) (PdvVenda::query()->where('venda_id', (int) $nfe->venda_id)->value('id') ?? 0);
        }

        if ($pdvVendaId <= 0) {
            return false;
        }

        if ($pdvVendaIdEsperado !== null && $pdvVendaIdEsperado > 0 && $pdvVendaId !== $pdvVendaIdEsperado) {
            return false;
        }

        if (! (bool) ($nfe->origem_pdv ?? false)) {
            return false;
        }

        return self::vendaPdvAutorizadaParaOperadorPorId($pdvVendaId);
    }

    /**
     * Overlay do PDV: o caixa só entra com a venda (ou a NF-e) que ele pode emitir.
     */
    public static function operadorPodeAbrirOverlayNfePdv(): bool
    {
        if (! request()->boolean('pdv') || ! ErpAccess::currentCan('pdv.access')) {
            return false;
        }

        $pdvVendaId = (int) request()->query('pdv_venda_id', 0);
        $nfeId = (int) request()->query('nfe_id', 0);

        if ($pdvVendaId > 0 && ! self::vendaPdvAutorizadaParaOperadorPorId($pdvVendaId)) {
            return false;
        }

        if ($nfeId > 0) {
            $nfe = Nfe::query()->find($nfeId);

            return self::nfeAutorizadaParaOperadorPdv($nfe, $pdvVendaId > 0 ? $pdvVendaId : null);
        }

        return $pdvVendaId > 0;
    }
}
