<?php

namespace App\Support\Erp\Nfe;

use App\Mail\OrcamentoEmail;
use App\Models\Empresa;
use App\Models\VendasParametro;
use Unitec\FiscalEngine\Nfe\DfeDistribuidor;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Throwable;

final class NfeFiscalConfig
{
    /**
     * @return list<string>
     */
    public static function ufOptions(): array
    {
        return [
            'AC', 'AL', 'AP', 'AM', 'BA', 'CE', 'DF', 'ES', 'GO', 'MA', 'MT', 'MS', 'MG',
            'PA', 'PB', 'PR', 'PE', 'PI', 'RJ', 'RN', 'RS', 'RO', 'RR', 'SC', 'SP', 'SE', 'TO',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function sslLibOptions(): array
    {
        return [
            0 => 'libNone',
            1 => 'libOpenSSL',
            2 => 'libCapicom',
            3 => 'libCapicomDelphiSignature',
            4 => 'libWinCrypt',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function sslTypeOptions(): array
    {
        return [
            0 => 'LT_all',
            1 => 'LT_SSLv2',
            2 => 'LT_SSLv3',
            3 => 'LT_TLSv1',
            4 => 'LT_TLSv1_1',
            5 => 'LT_TLSv1_2',
            6 => 'LT_TLSv1_3',
            7 => 'LT_SSHv2',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function cryptLibOptions(): array
    {
        return [
            0 => 'cryNone',
            1 => 'cryOpenSSL',
            2 => 'cryCapicom',
            3 => 'cryWinCrypt',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function httpLibOptions(): array
    {
        return [
            0 => 'httpNone',
            1 => 'httpWinINet',
            2 => 'httpWinHttp',
            3 => 'httpOpenSSL',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function xmlSignLibOptions(): array
    {
        return [
            0 => 'xsNone',
            1 => 'xsXmlSec',
            2 => 'xsMsXml',
            3 => 'xsMsXmlCapicom',
            4 => 'xsLibXml2',
        ];
    }

    /**
     * Valores fixos da pilha OpenSSL/PHP no servidor web (equivalente ACBr no Linux).
     *
     * @return array<string, int|string>
     */
    public static function defaultWebStack(): array
    {
        return [
            'forma_emissao' => 1,
            'crypt_lib' => '1',
            'http_lib' => '3',
            'xml_sign' => '4',
            'ssl_tipo' => 5,
        ];
    }

    public static function syncWebStack(VendasParametro $params): VendasParametro
    {
        $updates = [];

        foreach (self::defaultWebStack() as $field => $value) {
            if ($params->{$field} != $value) {
                $updates[$field] = $value;
            }
        }

        if ($updates !== []) {
            $params->update($updates);

            return $params->fresh();
        }

        return $params;
    }

    public static function ensureDefaults(VendasParametro $params, ?Empresa $empresa = null): void
    {
        $empresaId = (int) $params->empresa_id;
        $respTecnico = self::defaultRespTecnico();
        $defaults = [
            'uf' => $params->uf ?: ($empresa?->uf ?: 'SC'),
            'ambiente' => $params->ambiente ?? VendasParametro::AMBIENTE_HOMOLOGACAO,
            'versao_nfe' => $params->versao_nfe ?? 4,
            'tipo_emissao' => $params->tipo_emissao ?? 1,
            ...self::defaultWebStack(),
            'aguardar' => $params->aguardar ?? 5,
            'tentativas' => $params->tentativas ?? 5,
            'intervalo' => $params->intervalo ?? 10,
            'ajustar_auto' => $params->ajustar_auto ?? 'S',
            'numero' => $params->numero ?? 1,
            'serie' => $params->serie ?? '1',
            'serie_nfe' => $params->serie_nfe ?? 1,
            'numero_nfe' => $params->numero_nfe ?? 1,
            'resp_tecnico_cnpj' => $respTecnico['cnpj'],
            'resp_tecnico_contato' => $respTecnico['contato'],
            'resp_tecnico_email' => $respTecnico['email'],
            'resp_tecnico_fone' => $respTecnico['fone'],
            ...self::defaultStoragePaths($empresaId),
        ];

        foreach (self::defaultStoragePaths($empresaId) as $field => $default) {
            if (self::isInvalidStoragePath($params->{$field})) {
                $defaults[$field] = $default;
            } else {
                $defaults[$field] = $params->{$field};
            }
        }

        $dirty = false;
        $pathFields = array_keys(self::defaultStoragePaths($empresaId));

        foreach ($defaults as $field => $value) {
            $current = $params->{$field};
            $shouldUpdate = $current === null || $current === '';

            if (in_array($field, $pathFields, true) && self::isInvalidStoragePath($current)) {
                $shouldUpdate = true;
            }

            if ($shouldUpdate) {
                $params->{$field} = $value;
                $dirty = true;
            }
        }

        if ($dirty) {
            $params->save();
        }

        self::syncStoragePaths($params->fresh());
        self::syncWebStack($params->fresh());
    }

    public static function storageBase(int $empresaId): string
    {
        return "nfe/{$empresaId}";
    }

    /**
     * @return array<string, string>
     */
    public static function defaultStoragePaths(int $empresaId): array
    {
        $base = self::storageBase($empresaId);

        return [
            'path_salvar_nfe' => "{$base}/xml",
            'path_schemas_nfe' => "{$base}/schemas",
            'path_enviada_nfe' => "{$base}/enviadas",
            'path_can_nfe' => "{$base}/canceladas",
            'path_inuti_nfe' => "{$base}/inutilizadas",
            'path_evento_nfe' => "{$base}/eventos",
            'path_pdf_nfe' => "{$base}/pdf",
        ];
    }

    public static function isInvalidStoragePath(?string $path): bool
    {
        $path = trim((string) $path);

        if ($path === '') {
            return true;
        }

        return (bool) preg_match('/^[A-Za-z]:[\\\\\\/]/', $path)
            || str_contains($path, ':\\')
            || str_starts_with($path, '/');
    }

    public static function syncStoragePaths(VendasParametro $params): VendasParametro
    {
        $defaults = self::defaultStoragePaths((int) $params->empresa_id);
        $updates = [];

        foreach ($defaults as $field => $default) {
            if (self::isInvalidStoragePath($params->{$field})) {
                $updates[$field] = $default;
            }
        }

        if ($updates !== []) {
            $params->update($updates);
            $params = $params->fresh();
        }

        self::ensureDirectories($params);

        return $params;
    }

    /**
     * @return array<int, string>
     */
    public static function versaoNfeOptions(): array
    {
        return [
            4 => '4.00 (VE400)',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function tipoEmissaoNfeOptions(): array
    {
        return [
            1 => 'Normal',
            2 => 'Contingência FS-IA',
            3 => 'Contingência SCAN',
            4 => 'Contingência DPEC',
            5 => 'Contingência FS-DA',
            6 => 'Contingência SVC-AN',
            7 => 'Contingência SVC-RS',
            9 => 'Contingência off-line NFC-e',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function tipoEmissaoNfceOptions(): array
    {
        return [
            1 => 'Normal',
            9 => 'Contingência off-line NFC-e',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function versaoQrcodeOptions(): array
    {
        return [
            2 => '2.00',
            3 => '3.00',
        ];
    }

    public static function ensureDirectories(VendasParametro $params): void
    {
        foreach (self::pathFields() as $field) {
            $relative = (string) ($params->{$field} ?? '');

            if ($relative === '') {
                continue;
            }

            Storage::disk('local')->makeDirectory($relative);
        }

        Storage::disk('local')->makeDirectory('certificados/'.$params->empresa_id);
    }

    /**
     * @return list<string>
     */
    public static function pathFields(): array
    {
        return [
            'path_salvar_nfe',
            'path_schemas_nfe',
            'path_enviada_nfe',
            'path_can_nfe',
            'path_inuti_nfe',
            'path_evento_nfe',
            'path_pdf_nfe',
        ];
    }

    public static function certificadoAbsolutePath(VendasParametro $params): ?string
    {
        $relative = trim((string) $params->caminho_certificado);

        if ($relative === '') {
            return null;
        }

        if (File::exists($relative)) {
            self::ensureCertificadoPfxNoBanco($params, $relative);

            return $relative;
        }

        $storagePath = Storage::disk('local')->path($relative);

        if (File::exists($storagePath)) {
            self::ensureCertificadoPfxNoBanco($params, $storagePath);

            return $storagePath;
        }

        if (self::restoreCertificadoPfxFromDatabase($params, $relative, $storagePath)) {
            return File::exists($relative) ? $relative : (File::exists($storagePath) ? $storagePath : null);
        }

        return null;
    }

    /**
     * Cliente antigo: .pfx no disco e campo do banco vazio → grava cópia criptografada.
     */
    private static function ensureCertificadoPfxNoBanco(VendasParametro $params, string $absolutePath): void
    {
        if (! $params->exists || $params->getKey() === null) {
            return;
        }

        if (filled($params->getRawOriginal('certificado_pfx'))) {
            return;
        }

        $content = @file_get_contents($absolutePath);

        if ($content === false || $content === '') {
            return;
        }

        try {
            $params->forceFill(['certificado_pfx' => $content])->save();
        } catch (Throwable) {
            return;
        }
    }

    /**
     * Backup restaurado sem storage: recria o .pfx a partir do banco.
     */
    private static function restoreCertificadoPfxFromDatabase(
        VendasParametro $params,
        string $relative,
        string $storagePath,
    ): bool {
        if (! filled($params->getRawOriginal('certificado_pfx'))) {
            return false;
        }

        try {
            $content = $params->certificado_pfx;
        } catch (DecryptException) {
            return false;
        } catch (Throwable) {
            return false;
        }

        if (! is_string($content) || $content === '') {
            return false;
        }

        $isAbsolute = preg_match('/^[a-zA-Z]:[\\\\\\/]/', $relative) === 1
            || str_starts_with($relative, '/')
            || str_starts_with($relative, '\\');

        if ($isAbsolute) {
            $dir = dirname($relative);

            if (! is_dir($dir) && ! @mkdir($dir, 0755, true) && ! is_dir($dir)) {
                return false;
            }

            return @file_put_contents($relative, $content) !== false;
        }

        try {
            $dir = dirname(str_replace('\\', '/', $relative));
            if ($dir !== '' && $dir !== '.') {
                Storage::disk('local')->makeDirectory($dir);
            }

            Storage::disk('local')->put($relative, $content);

            return File::exists($storagePath);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array{ok: bool, message: string, validade?: string, numero_serie?: string}
     */
    public static function readPkcs12(string $content, string $senha): array
    {
        \App\Support\Erp\OpenSslLegacy::ensure();

        $certs = [];
        $opensslError = '';

        while (openssl_error_string() !== false) {
        }

        try {
            $ok = @openssl_pkcs12_read($content, $certs, $senha);
        } catch (\Throwable $e) {
            $ok = false;
            $opensslError = $e->getMessage();
        }

        if (! $ok) {
            if ($opensslError === '') {
                $opensslError = \App\Support\Erp\OpenSslLegacy::lastError();
            }

            // OpenSSL 3 / PFX A1: "mac verify failure", "The MAC is invalid", etc.
            if (\App\Support\Erp\OpenSslLegacy::shouldRetryViaSubprocess($opensslError)
                || self::isPkcs12MacOrLegacyError($opensslError)) {
                $viaSub = \App\Support\Erp\OpenSslLegacy::readPkcs12ViaSubprocess($content, $senha);
                if ($viaSub['ok'] ?? false) {
                    $certs = $viaSub['certs'] ?? [];
                    $ok = true;
                    $opensslError = '';
                } else {
                    $opensslError = (string) ($viaSub['error'] ?? $opensslError);
                }
            }
        }

        if (! $ok) {
            return [
                'ok' => false,
                'message' => self::formatPkcs12ReadError($opensslError),
            ];
        }

        try {
            $parsed = openssl_x509_parse($certs['cert'] ?? '');
        } catch (\Throwable) {
            $parsed = false;
        }

        if ($parsed === false) {
            return ['ok' => false, 'message' => 'Não foi possível ler o certificado.'];
        }

        $validade = date('d/m/Y', (int) ($parsed['validTo_time_t'] ?? time()));
        $validadeInicio = date('d/m/Y', (int) ($parsed['validFrom_time_t'] ?? time()));

        return [
            'ok' => true,
            'message' => 'Certificado lido com sucesso.',
            'validade' => $validade,
            'validade_inicio' => $validadeInicio,
            'numero_serie' => self::formatCertificadoSerial($parsed),
            'titulo' => self::formatCertificadoNome($parsed['subject'] ?? []),
            'emissor' => self::formatCertificadoNome($parsed['issuer'] ?? []),
        ];
    }

    private static function isPkcs12MacOrLegacyError(string $opensslError): bool
    {
        $normalizedError = mb_strtolower($opensslError);

        return $normalizedError !== '' && (
            str_contains($normalizedError, 'unsupported')
            || str_contains($normalizedError, 'legacy')
            || str_contains($normalizedError, 'digital envelope')
            || str_contains($normalizedError, 'mac verify')
            || str_contains($normalizedError, 'mac is invalid')
            || str_contains($normalizedError, 'rc2')
            || str_contains($normalizedError, 'pkcs12')
        );
    }

    private static function formatPkcs12ReadError(string $opensslError): string
    {
        $hint = ' Senha diferencia maiúsculas/minúsculas. Digite de novo a senha do .pfx (a mesma do Windows).';
        $normalizedError = mb_strtolower($opensslError);

        if (self::isPkcs12MacOrLegacyError($opensslError)) {
            $hint = ' Em geral a senha do .pfx está incorreta (diferencia maiúsculas/minúsculas). '
                .'Confira a senha ou reexporte o certificado no Windows (PFX com todas as chaves).';
        }

        // Nunca devolve jargão cru de OpenSSL/Laravel como título principal.
        $message = 'Não foi possível abrir o certificado .pfx.'.$hint;

        if ($opensslError !== '' && ! str_contains($normalizedError, 'mac is invalid')) {
            $message .= ' ('.$opensslError.')';
        }

        return $message;
    }

    /**
     * @param  array<string, mixed>  $dn
     */
    public static function formatCertificadoNome(array $dn): string
    {
        if (isset($dn['CN'])) {
            return (string) $dn['CN'];
        }

        $parts = [];

        foreach (['O', 'OU', 'emailAddress'] as $key) {
            if (! empty($dn[$key])) {
                $parts[] = (string) $dn[$key];
            }
        }

        return $parts !== [] ? implode(' — ', $parts) : 'Certificado digital';
    }

    /**
     * @return array{titulo: string, emissor: string, validade_inicio: string, validade: string, numero_serie: string}
     */
    public static function certificadoOpcaoFromParsed(array $parsed): array
    {
        return [
            'titulo' => self::formatCertificadoNome($parsed['subject'] ?? []),
            'emissor' => self::formatCertificadoNome($parsed['issuer'] ?? []),
            'validade_inicio' => date('d/m/Y', (int) ($parsed['validFrom_time_t'] ?? time())),
            'validade' => date('d/m/Y', (int) ($parsed['validTo_time_t'] ?? time())),
            'numero_serie' => self::formatCertificadoSerial($parsed),
        ];
    }

    /**
     * @return array{ok: bool, message: string, numero_serie?: string}
     */
    public static function readCertificadoSerial(VendasParametro $params, ?string $senha = null): array
    {
        $path = self::certificadoAbsolutePath($params);

        if ($path === null) {
            return ['ok' => false, 'message' => 'Informe o caminho do certificado ou selecione um arquivo .pfx.'];
        }

        $senha = $senha ?? $params->safeSenhaCertificado();

        if ($senha === null || $senha === '') {
            $message = $params->hasStoredSenhaCertificado()
                ? 'Senha do certificado não pôde ser lida. Informe-a novamente nas configurações fiscais.'
                : 'Informe a senha do certificado.';

            return ['ok' => false, 'message' => $message];
        }

        $result = self::readPkcs12(File::get($path), $senha);

        if (! $result['ok']) {
            return $result;
        }

        return [
            'ok' => true,
            'message' => 'Número de série lido do certificado.',
            'numero_serie' => $result['numero_serie'] ?? '',
        ];
    }

    /**
     * @param  array<string, mixed>  $parsed
     */
    public static function formatCertificadoSerial(array $parsed): string
    {
        if (! empty($parsed['serialNumberHex'])) {
            return strtoupper((string) $parsed['serialNumberHex']);
        }

        $serial = (string) ($parsed['serialNumber'] ?? '');

        if ($serial === '') {
            return '';
        }

        if (function_exists('gmp_init') && ctype_digit($serial)) {
            return strtoupper(gmp_strval(gmp_init($serial, 10), 16));
        }

        $normalized = strtoupper(preg_replace('/[^0-9A-F]/', '', $serial) ?? '');

        return $normalized !== '' ? $normalized : strtoupper($serial);
    }

    /**
     * @return array{ok: bool, message: string, validade?: string}
     */
    public static function testCertificado(VendasParametro $params, ?string $senha = null): array
    {
        $path = self::certificadoAbsolutePath($params);

        if ($path === null) {
            return ['ok' => false, 'message' => 'Certificado não encontrado. Envie o arquivo .pfx.'];
        }

        $senha = $senha ?? $params->safeSenhaCertificado();

        if ($senha === null || $senha === '') {
            $message = $params->hasStoredSenhaCertificado()
                ? 'Senha do certificado não pôde ser lida. Informe-a novamente nas configurações fiscais.'
                : 'Informe a senha do certificado.';

            return ['ok' => false, 'message' => $message];
        }

        $result = self::readPkcs12(File::get($path), $senha);

        if (! $result['ok']) {
            return $result;
        }

        return [
            'ok' => true,
            'message' => "Certificado válido até {$result['validade']}.",
            'validade' => $result['validade'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function toFormArray(VendasParametro $params): array
    {
        return [
            'uf' => $params->uf ?? 'SC',
            'ambiente' => (int) ($params->ambiente ?? VendasParametro::AMBIENTE_HOMOLOGACAO),
            'forma_emissao' => (int) ($params->forma_emissao ?? 1),
            'versao_nfe' => (int) ($params->versao_nfe ?? 4),
            'tipo_emissao' => (int) ($params->tipo_emissao ?? 1),
            'aguardar' => (int) ($params->aguardar ?? 5),
            'intervalo' => (int) ($params->intervalo ?? 10),
            'tentativas' => (int) ($params->tentativas ?? 5),
            'ajustar_auto' => ($params->ajustar_auto ?? 'S') === 'S',
            'proxy_host' => $params->proxy_host ?? '',
            'proxy_porta' => $params->proxy_porta ?? '',
            'proxy_usuario' => $params->proxy_usuario ?? '',
            'proxy_senha' => (string) ($params->safeEncrypted('proxy_senha') ?? ''),
            'numero_serie_certificado' => $params->numero_serie_certificado ?? '',
            // Senha do A1 independente do .pfx: migração/legado pode gravar só a senha/série.
            'senha_certificado' => $params->hasStoredSenhaCertificado()
                ? (string) ($params->safeSenhaCertificado() ?? '')
                : '',
            'crypt_lib' => (string) ($params->crypt_lib ?? '1'),
            'http_lib' => (string) ($params->http_lib ?? '2'),
            'xml_sign' => (string) ($params->xml_sign ?? '4'),
            'ssl_tipo' => (int) ($params->ssl_tipo ?? 5),
            'id_token' => $params->id_token ?? '',
            'token' => $params->token ?? '',
            'versao_qrcode' => (int) ($params->versao_qrcode ?? 2),
            'path_salvar_nfe' => $params->path_salvar_nfe ?? '',
            'path_schemas_nfe' => $params->path_schemas_nfe ?? '',
            'path_enviada_nfe' => $params->path_enviada_nfe ?? '',
            'path_can_nfe' => $params->path_can_nfe ?? '',
            'path_inuti_nfe' => $params->path_inuti_nfe ?? '',
            'path_evento_nfe' => $params->path_evento_nfe ?? '',
            'path_pdf_nfe' => $params->path_pdf_nfe ?? '',
            'logomarca' => $params->logomarca ?? '',
            'numero' => (int) ($params->numero ?? 1),
            'serie' => (string) ($params->serie ?? '1'),
            'serie_nfe' => (int) ($params->serie_nfe ?? 1),
            'numero_nfe' => (int) ($params->numero_nfe ?? 1),
            'dfe_ultimo_nsu' => DfeDistribuidor::normalizarNsu((string) ($params->dfe_ultimo_nsu ?? '')),
            'email_host' => $params->email_host ?? '',
            'email_porta' => $params->email_porta ?? '',
            'email_user' => $params->email_user ?? '',
            'email_senha' => (string) ($params->safeEncrypted('email_senha') ?? ''),
            'email_assunto' => $params->email_assunto ?? '',
            'email_ssl' => ($params->email_ssl ?? 'N') === 'S',
            'email_tls' => ($params->email_tls ?? 'N') === 'S',
            'email_modo' => (string) ($params->email_modo ?: 'smtp'),
            'email_api_provedor' => (string) ($params->email_api_provedor ?? 'brevo'),
            'email_api_key' => (string) ($params->email_api_key ?? ''),
            'caminho_certificado' => $params->caminho_certificado ?? '',
            ...self::respTecnicoFormValues($params),
        ];
    }

    /**
     * Padrão UniTecnologia (infRespTec). Usado na instalação e quando o campo está vazio.
     *
     * @return array{cnpj: string, contato: string, email: string, fone: string}
     */
    public static function defaultRespTecnico(): array
    {
        return [
            'cnpj' => '22469772000100',
            'contato' => 'unitecnologia sistemas',
            'email' => 'sac@unitecnologiasc.com',
            'fone' => '47984002117',
        ];
    }

    /**
     * Valores da aba Técnico Responsável (DB com fallback ao padrão).
     *
     * @return array{resp_tecnico_cnpj: string, resp_tecnico_contato: string, resp_tecnico_email: string, resp_tecnico_fone: string, resp_tecnico_id_csrt: string, resp_tecnico_csrt: string}
     */
    public static function respTecnicoFormValues(VendasParametro $params): array
    {
        $default = self::defaultRespTecnico();

        return [
            'resp_tecnico_cnpj' => filled($params->resp_tecnico_cnpj) ? (string) $params->resp_tecnico_cnpj : $default['cnpj'],
            'resp_tecnico_contato' => filled($params->resp_tecnico_contato) ? (string) $params->resp_tecnico_contato : $default['contato'],
            'resp_tecnico_email' => filled($params->resp_tecnico_email) ? (string) $params->resp_tecnico_email : $default['email'],
            'resp_tecnico_fone' => filled($params->resp_tecnico_fone) ? (string) $params->resp_tecnico_fone : $default['fone'],
            'resp_tecnico_id_csrt' => $params->resp_tecnico_id_csrt ?? '',
            'resp_tecnico_csrt' => $params->resp_tecnico_csrt ?? '',
        ];
    }

    public static function respTecnicoFromParametros(VendasParametro $params): ?\Unitec\FiscalEngine\Dto\RespTecnicoDto
    {
        $values = self::respTecnicoFormValues($params);

        return new \Unitec\FiscalEngine\Dto\RespTecnicoDto(
            cnpj: $values['resp_tecnico_cnpj'],
            contato: $values['resp_tecnico_contato'],
            email: $values['resp_tecnico_email'],
            fone: $values['resp_tecnico_fone'],
            idCsrt: filled($values['resp_tecnico_id_csrt']) ? (string) $values['resp_tecnico_id_csrt'] : null,
            hashCsrt: null,
            csrtToken: filled($values['resp_tecnico_csrt']) ? trim((string) $values['resp_tecnico_csrt']) : null,
        );
    }

    public static function respTecnicoConfigurado(VendasParametro $params): bool
    {
        $respTecnico = self::respTecnicoFromParametros($params);

        return $respTecnico !== null && $respTecnico->isComplete();
    }

    /**
     * @param  array<string, mixed>  $form
     */
    public static function smtpEncryptionFromForm(array $form): ?string
    {
        $port = (int) ($form['email_porta'] ?? 0);

        // Porta 465: SSL tem prioridade (mesmo se TLS também estiver marcado).
        if (! empty($form['email_ssl']) || $port === 465) {
            return 'ssl';
        }

        if (! empty($form['email_tls']) || $port === 587) {
            return 'tls';
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $form
     */
    public static function resolveEmailPassword(array $form, VendasParametro $params): ?string
    {
        if (filled($form['email_senha'] ?? '')) {
            return (string) $form['email_senha'];
        }

        return $params->safeEncrypted('email_senha');
    }

    /**
     * @param  array<string, mixed>  $form
     */
    public static function applySmtpMailConfig(array $form, VendasParametro $params): void
    {
        $host = trim((string) ($form['email_host'] ?? ''));
        $port = (int) ($form['email_porta'] ?? 587);
        $user = trim((string) ($form['email_user'] ?? ''));
        $password = self::resolveEmailPassword($form, $params);
        $encryption = self::smtpEncryptionFromForm($form);
        $port = $port > 0 ? $port : ($encryption === 'ssl' ? 465 : 587);

        // Laravel 11+ / Symfony Mailer: scheme smtps = SSL; smtp = STARTTLS/plain.
        $scheme = $encryption === 'ssl' ? 'smtps' : 'smtp';

        $config = [
            'mail.default' => 'smtp',
            'mail.mailers.smtp.transport' => 'smtp',
            'mail.mailers.smtp.scheme' => $scheme,
            'mail.mailers.smtp.url' => null,
            'mail.mailers.smtp.host' => $host,
            'mail.mailers.smtp.port' => $port,
            'mail.mailers.smtp.username' => $user,
            'mail.mailers.smtp.password' => $password,
            'mail.mailers.smtp.timeout' => 30,
            'mail.from.address' => filter_var($user, FILTER_VALIDATE_EMAIL) ? $user : config('mail.from.address'),
            'mail.from.name' => config('mail.from.name', 'Uni Sistemas'),
        ];

        if ($encryption !== null) {
            $config['mail.mailers.smtp.encryption'] = $encryption;
        }

        config($config);
        Mail::purge('smtp');
    }

    /**
     * @param  array<string, mixed>  $form
     * @return array{ok: bool, message: string}
     */
    public static function testSmtpEmail(array $form, VendasParametro $params, string $to, ?string $fromName = null): array
    {
        $host = trim((string) ($form['email_host'] ?? ''));
        $user = trim((string) ($form['email_user'] ?? ''));
        $to = trim($to);

        if ($host === '' || $user === '') {
            return ['ok' => false, 'message' => 'Informe o host SMTP e o usuário.'];
        }

        if ($to === '' || ! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'message' => 'Informe um e-mail de destino válido.'];
        }

        $password = self::resolveEmailPassword($form, $params);

        if ($password === null || $password === '') {
            return ['ok' => false, 'message' => 'Informe a senha SMTP ou salve uma senha nas configurações.'];
        }

        try {
            self::applySmtpMailConfig($form, $params);

            $subject = trim((string) ($form['email_assunto'] ?? ''));

            if ($subject === '') {
                $subject = 'Teste de e-mail — Uni Sistemas';
            }

            $body = "Este é um e-mail de teste enviado pelas configurações de E-mail da Empresa no Uni Sistemas.\n\n"
                ."Host: {$host}\n"
                ."Usuário: {$user}\n"
                .'Data/hora: '.now()->format('d/m/Y H:i:s');

            Mail::to($to)->send(new OrcamentoEmail(
                messageBody: $body,
                subjectLine: $subject,
                fromAddress: $user,
                fromName: $fromName ?: 'Uni Sistemas',
            ));

            return ['ok' => true, 'message' => "E-mail de teste enviado para {$to}."];
        } catch (Throwable $exception) {
            return ['ok' => false, 'message' => 'Falha ao enviar: '.$exception->getMessage()];
        }
    }
}
