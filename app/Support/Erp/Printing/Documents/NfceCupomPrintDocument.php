<?php

namespace App\Support\Erp\Printing\Documents;

use App\Models\Empresa;
use App\Models\PdvVenda;
use App\Support\Erp\Fiscal\IbptLookupService;
use App\Support\Erp\Pdv\PdvConfig;
use App\Support\Erp\Pdv\PdvDavCupomLayout;
use App\Support\Erp\Pdv\PdvFinalizarOperacao;
use App\Support\Erp\Pdv\PdvNfceSimuladaService;
use App\Support\Erp\Printing\EscPos\EscPosCharset;
use App\Support\Erp\Printing\EscPos\EscPosCupomStyle;
use App\Support\Erp\Printing\EscPos\Mike42EscPosWriter;
use App\Support\Erp\Printing\EscPos\NfceQrInfoRaster;
use App\Support\Erp\Printing\PrintDocument;
use App\Support\Erp\Printing\PrintTarget;
use Mike42\Escpos\Printer;

/**
 * Cupom NFC-e: Device Service (RAW/ESC-POS) com fallback HTML no navegador.
 */
final class NfceCupomPrintDocument implements PrintDocument
{
    public function __construct(
        private readonly PdvVenda $venda,
        private readonly ?Empresa $empresa,
        private readonly string $usuario,
        private readonly string $operacao = PdvFinalizarOperacao::NFCE_TRANSMITIR,
    ) {}

    public function key(): string
    {
        return 'nfce_cupom';
    }

    public function htmlUrl(bool $autoPrint = false, int $copies = 1): string
    {
        return route('erp.reports.nfce-cupom', [
            'venda' => $this->venda->id,
            'auto' => $autoPrint ? 1 : 0,
            'copias' => max(1, min(3, $copies)),
        ]);
    }

    public function a4Url(bool $autoPrint = false, int $copies = 1): string
    {
        return route('erp.reports.nfce-danfe-a4', [
            'venda' => $this->venda->id,
            'auto' => $autoPrint ? 1 : 0,
            'copias' => max(1, min(3, $copies)),
        ]);
    }

    public function clientPayload(PrintTarget $target): array
    {
        $copies = max(1, min(3, $target->copies));

        if ($target->impressoraA4()) {
            return [
                'document' => $this->key(),
                'url' => $target->nfceA4()
                    ? $this->a4Url(autoPrint: true, copies: $copies)
                    : $this->htmlUrl(autoPrint: true, copies: $copies),
                'mode' => 'browser',
                'copias' => $copies,
                'printer' => $target->printerName,
                'tipo' => $target->tipoImpressora,
                'vendaId' => (int) $this->venda->id,
                'escposUrl' => null,
                'printInFrame' => $target->nfceA4(),
            ];
        }

        $mode = $target->preferredMode();
        $useDevice = $mode === 'device' && $target->hasPrinter();

        return [
            'document' => $this->key(),
            'url' => $this->htmlUrl(autoPrint: ! $useDevice, copies: $copies),
            'mode' => $mode,
            'copias' => $copies,
            'printer' => $target->printerName,
            'tipo' => $target->tipoImpressora,
            'vendaId' => (int) $this->venda->id,
            'escposUrl' => $useDevice
                ? route('erp.print.nfce-escpos', [
                    'venda' => $this->venda->id,
                    'copias' => $copies,
                ])
                : null,
        ];
    }

    /**
     * @return array{printer: string|null, raw_base64: string, copias: int}
     */
    public function buildEscPosPayload(PrintTarget $target, PdvNfceSimuladaService $service): array
    {
        $w = PdvDavCupomLayout::width($target->charsPerLine);
        $data = $service->buildViewData(
            venda: $this->venda->loadMissing(['itens.product', 'pagamentos', 'person', 'nfce']),
            empresa: $this->empresa,
            usuario: $this->usuario,
            operacao: $this->operacao,
            copias: 1,
            autoPrint: false,
            charsPerLine: $w,
        );

        $writer = new Mike42EscPosWriter;
        $p = $writer->printer();

        /** @var PdvVenda $venda */
        $venda = $data['venda'];
        $emitente = $data['emitente'] ?? [];

        $p->selectCharacterTable(EscPosCharset::TABLE_PC850);
        EscPosCupomStyle::reset($p);
        $p->setJustification(Printer::JUSTIFY_CENTER);
        $p->setEmphasis(true);
        $p->textRaw(EscPosCharset::encode((string) ($emitente['fantasia'] ?: $emitente['nome'] ?? ''))."\n");
        $p->setEmphasis(false);
        $p->textRaw(EscPosCharset::encode((string) ($emitente['nome'] ?? ''))."\n");
        $p->textRaw(EscPosCharset::encode('CNPJ: '.($emitente['cnpj'] ?? '').' IE: '.($emitente['ie'] ?? ''))."\n");
        $p->textRaw(EscPosCharset::encode((string) ($emitente['endereco'] ?? ''))."\n");
        $p->textRaw(EscPosCharset::encode(trim(($emitente['municipio'] ?? '').' - '.($emitente['uf'] ?? '')))."\n");
        $p->textRaw(str_repeat('-', $w)."\n");
        // Bloco NFC-e/PDV/usuário compacto (mesmas linhas do cupom HTML).
        $infoLines = $data['infoHeaderLines'] ?? PdvNfceSimuladaService::infoHeaderLines($data, $w);
        $firstInfo = true;
        foreach ($infoLines as $infoLine) {
            if ($firstInfo) {
                $p->setEmphasis(true);
            }
            $p->textRaw(EscPosCharset::encode((string) $infoLine)."\n");
            if ($firstInfo) {
                $p->setEmphasis(false);
                $firstInfo = false;
            }
        }

        $p->textRaw(str_repeat('-', $w)."\n");
        EscPosCupomStyle::beforeItems($p);

        $p->setEmphasis(true);
        foreach (($data['itemHeaderLines'] ?? PdvDavCupomLayout::itemHeaderLines($w)) as $hdr) {
            $p->textRaw(EscPosCharset::encode((string) $hdr)."\n");
        }
        $p->setEmphasis(false);
        $p->textRaw(str_repeat('-', $w)."\n");

        $itens = $venda->itens->values();
        $ultimo = $itens->count() - 1;
        $descricaoCompleta = PdvConfig::make($this->empresa)->nfceDescricaoCompleta();
        foreach ($itens as $index => $item) {
            foreach (PdvDavCupomLayout::formatItemLines($item, $w, $descricaoCompleta) as $linha) {
                $p->textRaw(EscPosCharset::encode($linha)."\n");
            }
            if ($index < $ultimo) {
                $p->textRaw("\n");
            }
        }

        EscPosCupomStyle::fontA($p);
        $p->textRaw(str_repeat('-', $w)."\n");
        $totaisCupom = is_array($data['danfeTotais'] ?? null) ? $data['danfeTotais'] : [];
        $subtotalCupom = (float) ($totaisCupom['subtotal'] ?? $venda->subtotal);
        $descontoCupom = (float) ($totaisCupom['desconto'] ?? $venda->desconto);
        $acrescimoCupom = (float) ($totaisCupom['acrescimo'] ?? $venda->acrescimo);
        $totalNfce = (float) ($totaisCupom['valor_pagar'] ?? $data['totalNfceImpressao'] ?? $venda->total);
        $trocoCupom = (float) ($totaisCupom['troco'] ?? $venda->troco);
        $p->textRaw(EscPosCharset::encode('Subtotal: R$ '.number_format($subtotalCupom, 2, ',', ''))."\n");

        if ($descontoCupom > 0) {
            $p->textRaw(EscPosCharset::encode('Desconto: R$ '.number_format($descontoCupom, 2, ',', ''))."\n");
        }
        if ($acrescimoCupom > 0) {
            $p->textRaw(EscPosCharset::encode('Acrescimo: R$ '.number_format($acrescimoCupom, 2, ',', ''))."\n");
        }

        $p->setEmphasis(true);
        $p->textRaw(EscPosCharset::encode('TOTAL NFC-e: R$ '.number_format($totalNfce, 2, ',', ''))."\n");
        $p->setEmphasis(false);

        if ($trocoCupom > 0) {
            $p->textRaw(EscPosCharset::encode('Troco: R$ '.number_format($trocoCupom, 2, ',', ''))."\n");
        }

        $economizado = (float) ($data['economizado'] ?? 0);
        if ($economizado > 0) {
            $p->setEmphasis(true);
            $p->textRaw(EscPosCharset::encode('Voce economizou: R$ '.number_format($economizado, 2, ',', ''))."\n");
            $p->setEmphasis(false);
        }

        if ($venda->pagamentos->isNotEmpty()) {
            foreach ($venda->pagamentos as $pagamento) {
                $p->textRaw(EscPosCharset::encode($pagamento->linhaCupom())."\n");
            }
        }

        $rtcLinhas = $data['rtcDanfeLinhas'] ?? [];
        if (is_array($rtcLinhas) && $rtcLinhas !== []) {
            foreach ($rtcLinhas as $linhaRtc) {
                $linhaRtc = trim((string) $linhaRtc);
                if ($linhaRtc === '') {
                    continue;
                }
                $p->textRaw(EscPosCharset::encode($linhaRtc)."\n");
            }
        }

        if (! empty($data['cpfNota'])) {
            $p->textRaw(EscPosCharset::encode('CPF: '.$data['cpfNota'])."\n");
        }

        $observacoes = trim((string) ($venda->observacoes ?? ''));
        if ($observacoes !== '') {
            foreach (preg_split('/\R/u', wordwrap($observacoes, $w, "\n", true)) ?: [] as $linhaObs) {
                if (trim($linhaObs) === '') {
                    continue;
                }
                $p->textRaw(EscPosCharset::encode($linhaObs)."\n");
            }
        }

        $obsNfce = trim((string) ($data['obsNfce'] ?? ''));
        if ($obsNfce !== '') {
            foreach (preg_split('/\R/u', wordwrap($obsNfce, $w, "\n", true)) ?: [] as $linhaObsNfce) {
                if (trim($linhaObsNfce) === '') {
                    continue;
                }
                $p->textRaw(EscPosCharset::encode($linhaObsNfce)."\n");
            }
        }

        $mensagemCreditoDanfe = trim((string) ($data['mensagemCreditoDanfeNfce'] ?? ''));
        if ($mensagemCreditoDanfe !== '') {
            $p->setEmphasis(true);
            foreach (preg_split('/\R/u', wordwrap($mensagemCreditoDanfe, $w, "\n", true)) ?: [] as $linhaCredito) {
                if (trim($linhaCredito) === '') {
                    continue;
                }
                $p->textRaw(EscPosCharset::encode($linhaCredito)."\n");
            }
            $p->setEmphasis(false);
        }

        $mensagensLegais = $data['mensagensLegaisNfce'] ?? [];
        if (is_array($mensagensLegais)) {
            foreach ($mensagensLegais as $mensagemLegal) {
                $mensagemLegal = trim((string) $mensagemLegal);
                if ($mensagemLegal === '' || $mensagemLegal === $mensagemCreditoDanfe) {
                    continue;
                }
                foreach (preg_split('/\R/u', wordwrap($mensagemLegal, $w, "\n", true)) ?: [] as $linhaLegal) {
                    if (trim($linhaLegal) === '') {
                        continue;
                    }
                    $p->textRaw(EscPosCharset::encode($linhaLegal)."\n");
                }
            }
        }

        $p->textRaw(str_repeat('-', $w)."\n");

        $qr = trim((string) ($data['qrTexto'] ?? ''));
        $chave = preg_replace('/\D+/', '', (string) ($data['chave'] ?? '')) ?: (string) ($data['chave'] ?? '');
        $protocoloLabel = ! empty($data['simulada']) ? 'Protocolo (simulado)' : 'Protocolo autorizacao';
        $infoLines = array_values(array_filter([
            $protocoloLabel,
            (string) ($data['protocoloFormatado'] ?? ''),
            'No '.$data['numeroNf'].' Serie '.$data['serie'].' Mod '.$data['modelo'],
            'Chave de acesso:',
            ...NfceQrInfoRaster::wrapChave($chave, 20),
        ], static fn (string $line): bool => trim($line) !== ''));

        $p->setJustification(Printer::JUSTIFY_CENTER);
        if ($qr !== '') {
            try {
                $img = NfceQrInfoRaster::toEscposImage($qr, $infoLines);
                $p->bitImage($img);
            } catch (\Throwable) {
                // Fallback textual se a impressora/raster falhar.
                $p->setJustification(Printer::JUSTIFY_LEFT);
                foreach ($infoLines as $line) {
                    $p->textRaw(EscPosCharset::encode($line)."\n");
                }
                try {
                    $p->setJustification(Printer::JUSTIFY_CENTER);
                    $p->qrCode($qr, Printer::QR_ECLEVEL_L, 5);
                } catch (\Throwable) {
                    // segue sem QR
                }
            }
        } else {
            $p->setJustification(Printer::JUSTIFY_LEFT);
            foreach ($infoLines as $line) {
                $p->textRaw(EscPosCharset::encode($line)."\n");
            }
        }

        EscPosCupomStyle::fontA($p);
        $p->textRaw(str_repeat('-', $w)."\n");

        $linhasIbpt = $data['linhasIbpt'] ?? null;
        if (! is_array($linhasIbpt) || $linhasIbpt === []) {
            $linhasIbpt = app(IbptLookupService::class)->linhasBobina([
                'trib_fed' => (float) ($data['tribFed'] ?? 0),
                'trib_est' => (float) ($data['tribEst'] ?? 0),
                'trib_mun' => (float) ($data['tribMun'] ?? 0),
                'v_tot_trib' => (float) ($data['vTotTrib'] ?? 0),
                'fonte' => 'IBPT',
            ], $w);
        }
        foreach ($linhasIbpt as $linhaIbpt) {
            $linhaIbpt = trim((string) $linhaIbpt);
            if ($linhaIbpt === '') {
                continue;
            }
            $p->textRaw(EscPosCharset::encode($linhaIbpt)."\n");
        }

        $p->setJustification(Printer::JUSTIFY_CENTER);
        $p->setEmphasis(true);
        $p->textRaw(EscPosCharset::encode('DESENVOLVIDO POR UNITECNOLOGIA SISTEMAS LTDA')."\n");
        $p->setEmphasis(false);

        EscPosCupomStyle::reset($p);
        $p->feed(2);
        $p->cut();

        return [
            'printer' => $target->printerName,
            'copias' => max(1, min(3, $target->copies)),
            'raw_base64' => base64_encode($writer->getData()),
        ];
    }
}
