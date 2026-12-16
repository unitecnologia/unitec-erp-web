<?php

namespace App\Support\Fiscal;

use Unitec\FiscalEngine\Dto\EmitirNfceRequest;
use Unitec\FiscalEngine\Nfce\NfceQrCodeBuilder;
use Unitec\FiscalEngine\Xml\NfceXmlBuilder;
use Unitec\FiscalEngine\Xml\XmlSigner;

/**
 * Monta e assina NFC-e com sanitização ICMSSN500/ICMS60 antes da assinatura.
 * Usado no F5/emissão para não depender só do patch em packages/.
 */
final class NfcePrepararAssinadaService
{
    public function __construct(
        private readonly NfceXmlBuilder $xmlBuilder = new NfceXmlBuilder(),
        private readonly XmlSigner $signer = new XmlSigner(),
        private readonly NfceQrCodeBuilder $qrCodeBuilder = new NfceQrCodeBuilder(),
    ) {}

    /**
     * @return array{nfeXml: string, chave: string, qrUrl: string, enviNfe: string}
     */
    public function preparar(EmitirNfceRequest $request): array
    {
        Icmssn500XmlHotfixPatch::applyIfNeeded();

        $built = $this->xmlBuilder->build($request);
        $dom = $built['dom'];
        $chave = $built['chave'];
        $dhEmiIso = $built['dhEmiIso'];

        Icmssn500XmlSanitizer::sanitizeDom($dom);

        $cpf = $request->destinatario?->cpf;
        $cnpj = $request->destinatario?->cnpj;
        $tpEmis = $request->ide->tpEmis;

        $this->signer->signInfNFe($dom, $request->certificate);
        $digest = $this->signer->extractDigestValue($dom);

        $qrUrl = $this->qrCodeBuilder->buildUrl(
            chave: $chave,
            tpAmb: $request->ide->tpAmb,
            tpEmis: $tpEmis,
            versaoQrcode: $request->versaoQrcode,
            idToken: $request->idToken,
            csc: $request->csc,
            dhEmiIso: $dhEmiIso,
            valorNota: $request->valorNota,
            digestValueBase64: $tpEmis === 9 ? $digest : '',
            certificate: $request->certificate,
            cpf: $cpf,
            cnpj: $cnpj,
        );
        $this->xmlBuilder->appendQrCode($dom, $qrUrl, $request->ide->tpAmb);

        $nfeXml = $this->xmlBuilder->finalizeNfeXml($dom);
        NfceXmlTotaisConsistencia::validarOuFalhar($nfeXml);

        return [
            'nfeXml' => $nfeXml,
            'chave' => $chave,
            'qrUrl' => $qrUrl,
            'enviNfe' => $this->xmlBuilder->wrapEnviNfe($nfeXml),
        ];
    }
}
