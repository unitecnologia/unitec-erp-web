<?php

namespace App\Support\Fiscal;

/**
 * HF4+: aplica correcao CSOSN 500 / ICMSSN500 (vICMSSTRet) no fiscal-engine fora de app/.
 * Atualiza packages/ e vendor/ (autoload lista os dois). A emissão também sanitiza o DOM.
 */
final class Icmssn500XmlHotfixPatch
{
    public const TARGET_RELATIVE = 'packages/unitec-fiscal-engine/src/Xml/NfeImpostoXmlBuilder.php';

    public const VENDOR_RELATIVE = 'vendor/unitec/fiscal-engine/src/Xml/NfeImpostoXmlBuilder.php';

    /** Conteúdo publicado em 6.4.1.284 (antes do HF4). */
    public const BASE_SHA256 = '585055778fb0f667a181b6bdd951c568e25b868386fee3f8a76338cf44535ae7';

    /** Builder 6.4.1.284 com correção CSOSN 500 / ICMSSN500 (vICMSSTRet). */
    public const FILE_SHA256 = '6255e11482c5852a6736ce07d4a4036e7fdf7eae0a9048287cafb248ad5bb871';

    private static bool $applying = false;

    /**
     * @return array{ok: bool, applied: bool, message: string}
     */
    public static function applyIfNeeded(): array
    {
        if (self::$applying) {
            return ['ok' => true, 'applied' => false, 'message' => 'Patch ICMSSN500 ja em andamento.'];
        }

        $bytes = base64_decode(self::payloadBase64(), true);
        if ($bytes === false || $bytes === '' || hash('sha256', $bytes) !== self::FILE_SHA256) {
            return ['ok' => false, 'applied' => false, 'message' => 'Payload do NfeImpostoXmlBuilder invalido.'];
        }

        self::$applying = true;
        $aplicados = [];
        $erros = [];

        try {
            foreach (self::destinos() as $destino) {
                $resultado = self::aplicarEm($destino, $bytes);
                if ($resultado['applied']) {
                    $aplicados[] = $destino;
                } elseif (! $resultado['ok']) {
                    $erros[] = $resultado['message'];
                }
            }
        } finally {
            self::$applying = false;
        }

        if ($erros !== [] && $aplicados === []) {
            return ['ok' => false, 'applied' => false, 'message' => implode(' | ', $erros)];
        }

        if ($aplicados !== []) {
            return [
                'ok' => true,
                'applied' => true,
                'message' => 'NfeImpostoXmlBuilder atualizado (CSOSN 500): '.implode(', ', $aplicados),
            ];
        }

        return ['ok' => true, 'applied' => false, 'message' => 'NfeImpostoXmlBuilder sem necessidade de patch CSOSN 500.'];
    }

    /**
     * @return list<string>
     */
    private static function destinos(): array
    {
        $lista = [];
        foreach ([self::TARGET_RELATIVE, self::VENDOR_RELATIVE] as $rel) {
            $full = base_path($rel);
            if (is_dir(dirname($full))) {
                $lista[] = $full;
            }
        }

        return $lista;
    }

    /**
     * @return array{ok: bool, applied: bool, message: string}
     */
    private static function aplicarEm(string $destino, string $bytes): array
    {
        if (is_file($destino)) {
            $conteudo = (string) file_get_contents($destino);
            $norm = str_replace(["\r\n", "\r"], "\n", $conteudo);
            $sha = hash('sha256', $norm);

            if ($sha === self::FILE_SHA256 || self::jaCorrigido($norm)) {
                return ['ok' => true, 'applied' => false, 'message' => 'ja corrigido'];
            }

            // Só substitui a base 6.4.1.284 ou o builder com o defeito clássico (vICMSSTRet sem pST obrigatório).
            if ($sha !== self::BASE_SHA256 && ! self::temDefeitoSchema($norm)) {
                return ['ok' => true, 'applied' => false, 'message' => 'arquivo diferente; nao sobrescrito'];
            }
        }

        $tmp = $destino.'.hotfix-tmp';
        if (@file_put_contents($tmp, $bytes) === false || ! is_file($tmp) || hash_file('sha256', $tmp) !== self::FILE_SHA256) {
            @unlink($tmp);

            return ['ok' => false, 'applied' => false, 'message' => 'Falha ao gravar temporario em '.$destino];
        }

        if (is_file($destino)) {
            @unlink($destino);
        }

        if (! @rename($tmp, $destino)) {
            if (! @copy($tmp, $destino) || hash_file('sha256', $destino) !== self::FILE_SHA256) {
                @unlink($tmp);

                return ['ok' => false, 'applied' => false, 'message' => 'Falha ao substituir '.$destino];
            }
            @unlink($tmp);
        }

        clearstatcache(true, $destino);
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($destino, true);
        }

        if (! is_file($destino) || hash_file('sha256', $destino) !== self::FILE_SHA256) {
            return ['ok' => false, 'applied' => false, 'message' => 'Hash divergente apos copia em '.$destino];
        }

        return ['ok' => true, 'applied' => true, 'message' => 'aplicado'];
    }

    private static function jaCorrigido(string $php): bool
    {
        return str_contains($php, 'if (! $imp->hasStRetida())')
            && str_contains($php, "XmlHelper::append(\$grupo, 'pST', NumberFormatter::decimal(\$imp->pStRet, 4));");
    }

    private static function temDefeitoSchema(string $php): bool
    {
        return str_contains($php, 'function appendIcmsStRetida')
            && str_contains($php, "XmlHelper::append(\$grupo, 'vICMSSTRet'")
            && str_contains($php, 'if ($imp->pStRet > 0)')
            && ! str_contains($php, 'if (! $imp->hasStRetida())');
    }

    private static function payloadBase64(): string
    {
        return
 'PD9waHAKCm5hbWVzcGFjZSBVbml0ZWNcRmlzY2FsRW5naW5lXFhtbDsKCnVzZSBET01FbGVtZW50Owp1c2UgVW5pdGVjXEZpc2NhbEVuZ2luZVxEdG9cSXRl'
            . 'bUltcG9zdG9EdG87CnVzZSBVbml0ZWNcRmlzY2FsRW5naW5lXEV4Y2VwdGlvblxGaXNjYWxFbmdpbmVFeGNlcHRpb247CnVzZSBVbml0ZWNcRmlzY2FsRW5n'
            . 'aW5lXFV0aWxcTnVtYmVyRm9ybWF0dGVyOwp1c2UgVW5pdGVjXEZpc2NhbEVuZ2luZVxVdGlsXFhtbEhlbHBlcjsKCmZpbmFsIGNsYXNzIE5mZUltcG9zdG9Y'
            . 'bWxCdWlsZGVyCnsKICAgIHB1YmxpYyBzdGF0aWMgZnVuY3Rpb24gYXBwZW5kSWNtcyhET01FbGVtZW50ICRpbXBvc3RvLCBJdGVtSW1wb3N0b0R0byAkaW1w'
            . 'KTogdm9pZAogICAgewogICAgICAgICRpY21zID0gJGltcG9zdG8tPm93bmVyRG9jdW1lbnQtPmNyZWF0ZUVsZW1lbnROUyhYbWxIZWxwZXI6Ok5GRV9OUywg'
            . 'J0lDTVMnKTsKICAgICAgICAkaW1wb3N0by0+YXBwZW5kQ2hpbGQoJGljbXMpOwoKICAgICAgICBpZiAoJGltcC0+dXNlc1NpbXBsZXMoKSkgewogICAgICAg'
            . 'ICAgICBzZWxmOjphcHBlbmRJY21zU2ltcGxlcygkaWNtcywgJGltcCk7CgogICAgICAgICAgICByZXR1cm47CiAgICAgICAgfQoKICAgICAgICBzZWxmOjph'
            . 'cHBlbmRJY21zTm9ybWFsKCRpY21zLCAkaW1wKTsKICAgIH0KCiAgICBwdWJsaWMgc3RhdGljIGZ1bmN0aW9uIGFwcGVuZElwaShET01FbGVtZW50ICRpbXBv'
            . 'c3RvLCBJdGVtSW1wb3N0b0R0byAkaW1wKTogdm9pZAogICAgewogICAgICAgIGlmICghICRpbXAtPmhhc0lwaSgpKSB7CiAgICAgICAgICAgIHJldHVybjsK'
            . 'ICAgICAgICB9CgogICAgICAgICRpcGkgPSAkaW1wb3N0by0+b3duZXJEb2N1bWVudC0+Y3JlYXRlRWxlbWVudE5TKFhtbEhlbHBlcjo6TkZFX05TLCAnSVBJ'
            . 'Jyk7CiAgICAgICAgJGltcG9zdG8tPmFwcGVuZENoaWxkKCRpcGkpOwoKICAgICAgICAkY3N0ID0gc2VsZjo6bm9ybWFsaXplQ3N0KCRpbXAtPmNzdElwaSA/'
            . 'PyAnOTknKSA/OiAnOTknOwogICAgICAgICRncnVwbyA9ICRpcGktPm93bmVyRG9jdW1lbnQtPmNyZWF0ZUVsZW1lbnROUyhYbWxIZWxwZXI6Ok5GRV9OUywg'
            . 'J0lQSVRyaWInKTsKICAgICAgICAkaXBpLT5hcHBlbmRDaGlsZCgkZ3J1cG8pOwoKICAgICAgICBYbWxIZWxwZXI6OmFwcGVuZCgkZ3J1cG8sICdDU1QnLCAk'
            . 'Y3N0KTsKICAgICAgICBYbWxIZWxwZXI6OmFwcGVuZCgkZ3J1cG8sICd2QkMnLCBOdW1iZXJGb3JtYXR0ZXI6OmRlY2ltYWwoJGltcC0+dkJjSXBpKSk7CiAg'
            . 'ICAgICAgWG1sSGVscGVyOjphcHBlbmQoJGdydXBvLCAncElQSScsIE51bWJlckZvcm1hdHRlcjo6ZGVjaW1hbCgkaW1wLT5wSXBpLCAyKSk7CiAgICAgICAg'
            . 'WG1sSGVscGVyOjphcHBlbmQoJGdydXBvLCAndklQSScsIE51bWJlckZvcm1hdHRlcjo6ZGVjaW1hbCgkaW1wLT52SXBpKSk7CiAgICB9CgogICAgcHVibGlj'
            . 'IHN0YXRpYyBmdW5jdGlvbiBhcHBlbmRQaXMoRE9NRWxlbWVudCAkaW1wb3N0bywgSXRlbUltcG9zdG9EdG8gJGltcCk6IHZvaWQKICAgIHsKICAgICAgICAk'
            . 'cGlzID0gJGltcG9zdG8tPm93bmVyRG9jdW1lbnQtPmNyZWF0ZUVsZW1lbnROUyhYbWxIZWxwZXI6Ok5GRV9OUywgJ1BJUycpOwogICAgICAgICRpbXBvc3Rv'
            . 'LT5hcHBlbmRDaGlsZCgkcGlzKTsKCiAgICAgICAgJGNzdCA9ICRpbXAtPmNzdFBpc1Jlc29sdmlkbygpOwogICAgICAgIGlmICgkY3N0ID09PSAnJykgewog'
            . 'ICAgICAgICAgICB0aHJvdyBuZXcgRmlzY2FsRW5naW5lRXhjZXB0aW9uKAogICAgICAgICAgICAgICAgJ0NTVCBkZSBQSVMgbsOjbyBpbmZvcm1hZG8gbm8g'
            . 'aXRlbS4gSW5mb3JtZSBubyBjYWRhc3RybyBkbyBwcm9kdXRvL29wZXJhw6fDo28gJwogICAgICAgICAgICAgICAgLicoZXguOiAwMS8wMiwgMDTigJMwOSwg'
            . 'NDkvOTkpLiBOw6NvIGludmVudGFyIENTVCAwMSBuZW0gMDcuJywKICAgICAgICAgICAgKTsKICAgICAgICB9CgogICAgICAgIGlmICgkY3N0ID09PSAnMDMn'
            . 'KSB7CiAgICAgICAgICAgIHRocm93IG5ldyBGaXNjYWxFbmdpbmVFeGNlcHRpb24oCiAgICAgICAgICAgICAgICAnQ1NUIGRlIFBJUyAwMyAoUElTUXRkZSkg'
            . 'YWluZGEgbsOjbyDDqSBzdXBvcnRhZG8gbmEgZW1pc3PDo28gb25saW5lLicsCiAgICAgICAgICAgICk7CiAgICAgICAgfQoKICAgICAgICAvLyA0OS85OSDi'
            . 'hpIgUElTT3V0ciAodkJDLCBwUElTLCB2UElTIG9icmlnYXTDs3Jpb3Mgbm8gWFNEOyBwb2RlbSBzZXIgemVybykuCiAgICAgICAgaWYgKGluX2FycmF5KCRj'
            . 'c3QsIFsnNDknLCAnOTknXSwgdHJ1ZSkpIHsKICAgICAgICAgICAgc2VsZjo6YXNzZXJ0T3V0ckNvbnNpc3RlbnRlKCRpbXAtPnZCY1BpcywgJGltcC0+cFBp'
            . 'cywgJGltcC0+dlBpcywgJ1BJUycpOwogICAgICAgICAgICAkZ3J1cG8gPSAkcGlzLT5vd25lckRvY3VtZW50LT5jcmVhdGVFbGVtZW50TlMoWG1sSGVscGVy'
            . 'OjpORkVfTlMsICdQSVNPdXRyJyk7CiAgICAgICAgICAgICRwaXMtPmFwcGVuZENoaWxkKCRncnVwbyk7CiAgICAgICAgICAgIFhtbEhlbHBlcjo6YXBwZW5k'
            . 'KCRncnVwbywgJ0NTVCcsICRjc3QpOwogICAgICAgICAgICBYbWxIZWxwZXI6OmFwcGVuZCgkZ3J1cG8sICd2QkMnLCBOdW1iZXJGb3JtYXR0ZXI6OmRlY2lt'
            . 'YWwoJGltcC0+dkJjUGlzKSk7CiAgICAgICAgICAgIFhtbEhlbHBlcjo6YXBwZW5kKCRncnVwbywgJ3BQSVMnLCBOdW1iZXJGb3JtYXR0ZXI6OmRlY2ltYWwo'
            . 'JGltcC0+cFBpcywgNCkpOwogICAgICAgICAgICBYbWxIZWxwZXI6OmFwcGVuZCgkZ3J1cG8sICd2UElTJywgTnVtYmVyRm9ybWF0dGVyOjpkZWNpbWFsKCRp'
            . 'bXAtPnZQaXMpKTsKCiAgICAgICAgICAgIHJldHVybjsKICAgICAgICB9CgogICAgICAgIGlmIChpbl9hcnJheSgkY3N0LCBbJzAxJywgJzAyJ10sIHRydWUp'
            . 'KSB7CiAgICAgICAgICAgICRncnVwbyA9ICRwaXMtPm93bmVyRG9jdW1lbnQtPmNyZWF0ZUVsZW1lbnROUyhYbWxIZWxwZXI6Ok5GRV9OUywgJ1BJU0FsaXEn'
            . 'KTsKICAgICAgICAgICAgJHBpcy0+YXBwZW5kQ2hpbGQoJGdydXBvKTsKICAgICAgICAgICAgWG1sSGVscGVyOjphcHBlbmQoJGdydXBvLCAnQ1NUJywgJGNz'
            . 'dCk7CiAgICAgICAgICAgIFhtbEhlbHBlcjo6YXBwZW5kKCRncnVwbywgJ3ZCQycsIE51bWJlckZvcm1hdHRlcjo6ZGVjaW1hbCgkaW1wLT52QmNQaXMpKTsK'
            . 'ICAgICAgICAgICAgWG1sSGVscGVyOjphcHBlbmQoJGdydXBvLCAncFBJUycsIE51bWJlckZvcm1hdHRlcjo6ZGVjaW1hbCgkaW1wLT5wUGlzLCA0KSk7CiAg'
            . 'ICAgICAgICAgIFhtbEhlbHBlcjo6YXBwZW5kKCRncnVwbywgJ3ZQSVMnLCBOdW1iZXJGb3JtYXR0ZXI6OmRlY2ltYWwoJGltcC0+dlBpcykpOwoKICAgICAg'
            . 'ICAgICAgcmV0dXJuOwogICAgICAgIH0KCiAgICAgICAgLy8gUElTTlQ6IDA0IG1vbm9mw6FzaWNvLCAwNSBTVCBkYSBjb250cmlidWnDp8OjbywgMDbigJMw'
            . 'OS4KICAgICAgICAvLyBEaXN0aW50byBkbyBncnVwbyBvcGNpb25hbCBQSVNTVCAocmV0ZW7Dp8Ojbykg4oCUIG7Do28gaW52ZW50YXIvZW1pdGlyIFBJU1NU'
            . 'IGFxdWkuCiAgICAgICAgaWYgKCEgaW5fYXJyYXkoJGNzdCwgWycwNCcsICcwNScsICcwNicsICcwNycsICcwOCcsICcwOSddLCB0cnVlKSkgewogICAgICAg'
            . 'ICAgICB0aHJvdyBuZXcgRmlzY2FsRW5naW5lRXhjZXB0aW9uKAogICAgICAgICAgICAgICAgJ0NTVCBkZSBQSVMgIicuJGNzdC4nIiBpbnbDoWxpZG8gcGFy'
            . 'YSBvIFhNTC4gVXNlIDAxLzAyLCAwNOKAkzA5IG91IDQ5Lzk5IGNvbmZvcm1lIGEgb3BlcmHDp8Ojby4nLAogICAgICAgICAgICApOwogICAgICAgIH0KCiAg'
            . 'ICAgICAgJGdydXBvID0gJHBpcy0+b3duZXJEb2N1bWVudC0+Y3JlYXRlRWxlbWVudE5TKFhtbEhlbHBlcjo6TkZFX05TLCAnUElTTlQnKTsKICAgICAgICAk'
            . 'cGlzLT5hcHBlbmRDaGlsZCgkZ3J1cG8pOwogICAgICAgIFhtbEhlbHBlcjo6YXBwZW5kKCRncnVwbywgJ0NTVCcsICRjc3QpOwogICAgfQoKICAgIHB1Ymxp'
            . 'YyBzdGF0aWMgZnVuY3Rpb24gYXBwZW5kQ29maW5zKERPTUVsZW1lbnQgJGltcG9zdG8sIEl0ZW1JbXBvc3RvRHRvICRpbXApOiB2b2lkCiAgICB7CiAgICAg'
            . 'ICAgJGNvZmlucyA9ICRpbXBvc3RvLT5vd25lckRvY3VtZW50LT5jcmVhdGVFbGVtZW50TlMoWG1sSGVscGVyOjpORkVfTlMsICdDT0ZJTlMnKTsKICAgICAg'
            . 'ICAkaW1wb3N0by0+YXBwZW5kQ2hpbGQoJGNvZmlucyk7CgogICAgICAgICRjc3QgPSAkaW1wLT5jc3RDb2ZpbnNSZXNvbHZpZG8oKTsKICAgICAgICBpZiAo'
            . 'JGNzdCA9PT0gJycpIHsKICAgICAgICAgICAgdGhyb3cgbmV3IEZpc2NhbEVuZ2luZUV4Y2VwdGlvbigKICAgICAgICAgICAgICAgICdDU1QgZGUgQ09GSU5T'
            . 'IG7Do28gaW5mb3JtYWRvIG5vIGl0ZW0uIEluZm9ybWUgbm8gY2FkYXN0cm8gZG8gcHJvZHV0by9vcGVyYcOnw6NvICcKICAgICAgICAgICAgICAgIC4nKGV4'
            . 'LjogMDEvMDIsIDA04oCTMDksIDQ5Lzk5KS4gTsOjbyBpbnZlbnRhciBDU1QgMDEgbmVtIDA3LicsCiAgICAgICAgICAgICk7CiAgICAgICAgfQoKICAgICAg'
            . 'ICBpZiAoJGNzdCA9PT0gJzAzJykgewogICAgICAgICAgICB0aHJvdyBuZXcgRmlzY2FsRW5naW5lRXhjZXB0aW9uKAogICAgICAgICAgICAgICAgJ0NTVCBk'
            . 'ZSBDT0ZJTlMgMDMgKENPRklOU1F0ZGUpIGFpbmRhIG7Do28gw6kgc3Vwb3J0YWRvIG5hIGVtaXNzw6NvIG9ubGluZS4nLAogICAgICAgICAgICApOwogICAg'
            . 'ICAgIH0KCiAgICAgICAgaWYgKGluX2FycmF5KCRjc3QsIFsnNDknLCAnOTknXSwgdHJ1ZSkpIHsKICAgICAgICAgICAgc2VsZjo6YXNzZXJ0T3V0ckNvbnNp'
            . 'c3RlbnRlKCRpbXAtPnZCY0NvZmlucywgJGltcC0+cENvZmlucywgJGltcC0+dkNvZmlucywgJ0NPRklOUycpOwogICAgICAgICAgICAkZ3J1cG8gPSAkY29m'
            . 'aW5zLT5vd25lckRvY3VtZW50LT5jcmVhdGVFbGVtZW50TlMoWG1sSGVscGVyOjpORkVfTlMsICdDT0ZJTlNPdXRyJyk7CiAgICAgICAgICAgICRjb2ZpbnMt'
            . 'PmFwcGVuZENoaWxkKCRncnVwbyk7CiAgICAgICAgICAgIFhtbEhlbHBlcjo6YXBwZW5kKCRncnVwbywgJ0NTVCcsICRjc3QpOwogICAgICAgICAgICBYbWxI'
            . 'ZWxwZXI6OmFwcGVuZCgkZ3J1cG8sICd2QkMnLCBOdW1iZXJGb3JtYXR0ZXI6OmRlY2ltYWwoJGltcC0+dkJjQ29maW5zKSk7CiAgICAgICAgICAgIFhtbEhl'
            . 'bHBlcjo6YXBwZW5kKCRncnVwbywgJ3BDT0ZJTlMnLCBOdW1iZXJGb3JtYXR0ZXI6OmRlY2ltYWwoJGltcC0+cENvZmlucywgNCkpOwogICAgICAgICAgICBY'
            . 'bWxIZWxwZXI6OmFwcGVuZCgkZ3J1cG8sICd2Q09GSU5TJywgTnVtYmVyRm9ybWF0dGVyOjpkZWNpbWFsKCRpbXAtPnZDb2ZpbnMpKTsKCiAgICAgICAgICAg'
            . 'IHJldHVybjsKICAgICAgICB9CgogICAgICAgIGlmIChpbl9hcnJheSgkY3N0LCBbJzAxJywgJzAyJ10sIHRydWUpKSB7CiAgICAgICAgICAgICRncnVwbyA9'
            . 'ICRjb2ZpbnMtPm93bmVyRG9jdW1lbnQtPmNyZWF0ZUVsZW1lbnROUyhYbWxIZWxwZXI6Ok5GRV9OUywgJ0NPRklOU0FsaXEnKTsKICAgICAgICAgICAgJGNv'
            . 'Zmlucy0+YXBwZW5kQ2hpbGQoJGdydXBvKTsKICAgICAgICAgICAgWG1sSGVscGVyOjphcHBlbmQoJGdydXBvLCAnQ1NUJywgJGNzdCk7CiAgICAgICAgICAg'
            . 'IFhtbEhlbHBlcjo6YXBwZW5kKCRncnVwbywgJ3ZCQycsIE51bWJlckZvcm1hdHRlcjo6ZGVjaW1hbCgkaW1wLT52QmNDb2ZpbnMpKTsKICAgICAgICAgICAg'
            . 'WG1sSGVscGVyOjphcHBlbmQoJGdydXBvLCAncENPRklOUycsIE51bWJlckZvcm1hdHRlcjo6ZGVjaW1hbCgkaW1wLT5wQ29maW5zLCA0KSk7CiAgICAgICAg'
            . 'ICAgIFhtbEhlbHBlcjo6YXBwZW5kKCRncnVwbywgJ3ZDT0ZJTlMnLCBOdW1iZXJGb3JtYXR0ZXI6OmRlY2ltYWwoJGltcC0+dkNvZmlucykpOwoKICAgICAg'
            . 'ICAgICAgcmV0dXJuOwogICAgICAgIH0KCiAgICAgICAgLy8gQ09GSU5TTlQ6IDA0IG1vbm9mw6FzaWNvLCAwNSBTVCBkYSBjb250cmlidWnDp8OjbywgMDbi'
            . 'gJMwOSAo4omgIGdydXBvIENPRklOU1NUKS4KICAgICAgICBpZiAoISBpbl9hcnJheSgkY3N0LCBbJzA0JywgJzA1JywgJzA2JywgJzA3JywgJzA4JywgJzA5'
            . 'J10sIHRydWUpKSB7CiAgICAgICAgICAgIHRocm93IG5ldyBGaXNjYWxFbmdpbmVFeGNlcHRpb24oCiAgICAgICAgICAgICAgICAnQ1NUIGRlIENPRklOUyAi'
            . 'Jy4kY3N0LiciIGludsOhbGlkbyBwYXJhIG8gWE1MLiBVc2UgMDEvMDIsIDA04oCTMDkgb3UgNDkvOTkgY29uZm9ybWUgYSBvcGVyYcOnw6NvLicsCiAgICAg'
            . 'ICAgICAgICk7CiAgICAgICAgfQoKICAgICAgICAkZ3J1cG8gPSAkY29maW5zLT5vd25lckRvY3VtZW50LT5jcmVhdGVFbGVtZW50TlMoWG1sSGVscGVyOjpO'
            . 'RkVfTlMsICdDT0ZJTlNOVCcpOwogICAgICAgICRjb2ZpbnMtPmFwcGVuZENoaWxkKCRncnVwbyk7CiAgICAgICAgWG1sSGVscGVyOjphcHBlbmQoJGdydXBv'
            . 'LCAnQ1NUJywgJGNzdCk7CiAgICB9CgogICAgLyoqCiAgICAgKiBJQ01TVUZEZXN0IChOQTAxKSDigJQgYXDDs3MgUElTL0NPRklOUzsgdmFsb3JlcyBOw4NP'
            . 'IGVudHJhbSBlbSB2TkYuCiAgICAgKiBPcmRlbSBYU0Q6IHZCQ1VGRGVzdCwgW3ZCQ0ZDUFVGRGVzdF0sIHBGQ1BVRkRlc3QsIHBJQ01TVUZEZXN0LCBwSUNN'
            . 'U0ludGVyLAogICAgICogcElDTVNJbnRlclBhcnQsIHZGQ1BVRkRlc3QsIHZJQ01TVUZEZXN0LCB2SUNNU1VGUmVtZXQuCiAgICAgKi8KICAgIHB1YmxpYyBz'
            . 'dGF0aWMgZnVuY3Rpb24gYXBwZW5kSWNtc1VmRGVzdChET01FbGVtZW50ICRpbXBvc3RvLCBJdGVtSW1wb3N0b0R0byAkaW1wKTogdm9pZAogICAgewogICAg'
            . 'ICAgIGlmICghICRpbXAtPmhhc0ljbXNVZkRlc3QoKSkgewogICAgICAgICAgICByZXR1cm47CiAgICAgICAgfQoKICAgICAgICAkZ3J1cG8gPSAkaW1wb3N0'
            . 'by0+b3duZXJEb2N1bWVudC0+Y3JlYXRlRWxlbWVudE5TKFhtbEhlbHBlcjo6TkZFX05TLCAnSUNNU1VGRGVzdCcpOwogICAgICAgICRpbXBvc3RvLT5hcHBl'
            . 'bmRDaGlsZCgkZ3J1cG8pOwoKICAgICAgICBYbWxIZWxwZXI6OmFwcGVuZCgkZ3J1cG8sICd2QkNVRkRlc3QnLCBOdW1iZXJGb3JtYXR0ZXI6OmRlY2ltYWwo'
            . 'JGltcC0+dkJjVWZEZXN0KSk7CiAgICAgICAgaWYgKCRpbXAtPnBGY3BVZkRlc3QgPiAwIHx8ICRpbXAtPnZGY3BVZkRlc3QgPiAwKSB7CiAgICAgICAgICAg'
            . 'ICR2QmNGY3AgPSAkaW1wLT52QmNGY3BVZkRlc3QgPiAwID8gJGltcC0+dkJjRmNwVWZEZXN0IDogJGltcC0+dkJjVWZEZXN0OwogICAgICAgICAgICBYbWxI'
            . 'ZWxwZXI6OmFwcGVuZCgkZ3J1cG8sICd2QkNGQ1BVRkRlc3QnLCBOdW1iZXJGb3JtYXR0ZXI6OmRlY2ltYWwoJHZCY0ZjcCkpOwogICAgICAgIH0KICAgICAg'
            . 'ICBYbWxIZWxwZXI6OmFwcGVuZCgkZ3J1cG8sICdwRkNQVUZEZXN0JywgTnVtYmVyRm9ybWF0dGVyOjpkZWNpbWFsKCRpbXAtPnBGY3BVZkRlc3QsIDQpKTsK'
            . 'ICAgICAgICBYbWxIZWxwZXI6OmFwcGVuZCgkZ3J1cG8sICdwSUNNU1VGRGVzdCcsIE51bWJlckZvcm1hdHRlcjo6ZGVjaW1hbCgkaW1wLT5wSWNtc1VmRGVz'
            . 'dCwgNCkpOwogICAgICAgIFhtbEhlbHBlcjo6YXBwZW5kKCRncnVwbywgJ3BJQ01TSW50ZXInLCBOdW1iZXJGb3JtYXR0ZXI6OmRlY2ltYWwoJGltcC0+cElj'
            . 'bXNJbnRlciwgNCkpOwogICAgICAgIFhtbEhlbHBlcjo6YXBwZW5kKCRncnVwbywgJ3BJQ01TSW50ZXJQYXJ0JywgTnVtYmVyRm9ybWF0dGVyOjpkZWNpbWFs'
            . 'KCRpbXAtPnBJY21zSW50ZXJQYXJ0LCA0KSk7CiAgICAgICAgWG1sSGVscGVyOjphcHBlbmQoJGdydXBvLCAndkZDUFVGRGVzdCcsIE51bWJlckZvcm1hdHRl'
            . 'cjo6ZGVjaW1hbCgkaW1wLT52RmNwVWZEZXN0KSk7CiAgICAgICAgWG1sSGVscGVyOjphcHBlbmQoJGdydXBvLCAndklDTVNVRkRlc3QnLCBOdW1iZXJGb3Jt'
            . 'YXR0ZXI6OmRlY2ltYWwoJGltcC0+dkljbXNVZkRlc3QpKTsKICAgICAgICBYbWxIZWxwZXI6OmFwcGVuZCgkZ3J1cG8sICd2SUNNU1VGUmVtZXQnLCBOdW1i'
            . 'ZXJGb3JtYXR0ZXI6OmRlY2ltYWwoJGltcC0+dkljbXNVZlJlbWV0KSk7CiAgICB9CgogICAgLyoqCiAgICAgKiBQSVNPdXRyL0NPRklOU091dHI6IGNhbXBv'
            . 'cyBvYnJpZ2F0w7NyaW9zOyBzZSBCQyBlIGFsw61xdW90YSA+IDAsIHZhbG9yIGRldmUgYmF0ZXIgKHRvbC4gMCwwMikuCiAgICAgKi8KICAgIHByaXZhdGUg'
            . 'c3RhdGljIGZ1bmN0aW9uIGFzc2VydE91dHJDb25zaXN0ZW50ZShmbG9hdCAkdkJjLCBmbG9hdCAkcEFsaXEsIGZsb2F0ICR2VHJpYiwgc3RyaW5nICRpbXBv'
            . 'c3RvKTogdm9pZAogICAgewogICAgICAgIGlmICgkdkJjIDwgMCB8fCAkcEFsaXEgPCAwIHx8ICR2VHJpYiA8IDApIHsKICAgICAgICAgICAgdGhyb3cgbmV3'
            . 'IEZpc2NhbEVuZ2luZUV4Y2VwdGlvbigKICAgICAgICAgICAgICAgICRpbXBvc3RvLidPdXRyIGNvbSB2YWxvcmVzIG5lZ2F0aXZvcyAodkJDL3AvdikuIFZl'
            . 'cmlmaXF1ZSBvIGl0ZW0uJywKICAgICAgICAgICAgKTsKICAgICAgICB9CgogICAgICAgIGlmICgkdkJjID4gMCAmJiAkcEFsaXEgPiAwKSB7CiAgICAgICAg'
            . 'ICAgICRlc3BlcmFkbyA9IHJvdW5kKCR2QmMgKiAkcEFsaXEgLyAxMDAsIDIpOwogICAgICAgICAgICBpZiAoYWJzKCRlc3BlcmFkbyAtIHJvdW5kKCR2VHJp'
            . 'YiwgMikpID4gMC4wMikgewogICAgICAgICAgICAgICAgdGhyb3cgbmV3IEZpc2NhbEVuZ2luZUV4Y2VwdGlvbigKICAgICAgICAgICAgICAgICAgICAkaW1w'
            . 'b3N0by4nT3V0ciBpbmNvbnNpc3RlbnRlOiB2QkM9Jy5OdW1iZXJGb3JtYXR0ZXI6OmRlY2ltYWwoJHZCYykKICAgICAgICAgICAgICAgICAgICAuJyBwPScu'
            . 'TnVtYmVyRm9ybWF0dGVyOjpkZWNpbWFsKCRwQWxpcSwgNCkKICAgICAgICAgICAgICAgICAgICAuJyB2PScuTnVtYmVyRm9ybWF0dGVyOjpkZWNpbWFsKCR2'
            . 'VHJpYikKICAgICAgICAgICAgICAgICAgICAuJyAoZXNwZXJhZG8g4omIICcuTnVtYmVyRm9ybWF0dGVyOjpkZWNpbWFsKCRlc3BlcmFkbykuJykuJywKICAg'
            . 'ICAgICAgICAgICAgICk7CiAgICAgICAgICAgIH0KICAgICAgICB9CiAgICB9CgogICAgLyoqCiAgICAgKiBAcGFyYW0gIGFycmF5PHN0cmluZywgZmxvYXQ+'
            . 'ICAkYWNjCiAgICAgKiBAcmV0dXJuIGFycmF5PHN0cmluZywgZmxvYXQ+CiAgICAgKi8KICAgIHB1YmxpYyBzdGF0aWMgZnVuY3Rpb24gc29tYXJUb3RhaXMo'
            . 'SXRlbUltcG9zdG9EdG8gJGltcCwgYXJyYXkgJGFjYyk6IGFycmF5CiAgICB7CiAgICAgICAgJGFjY1sndkZjcCddID0gKGZsb2F0KSAoJGFjY1sndkZjcCdd'
            . 'ID8/IDApOwogICAgICAgICRhY2NbJ3ZCY1N0J10gPSAoZmxvYXQpICgkYWNjWyd2QmNTdCddID8/IDApOwogICAgICAgICRhY2NbJ3ZTdCddID0gKGZsb2F0'
            . 'KSAoJGFjY1sndlN0J10gPz8gMCk7CiAgICAgICAgJGFjY1sndkZjcFN0J10gPSAoZmxvYXQpICgkYWNjWyd2RmNwU3QnXSA/PyAwKTsKICAgICAgICAkYWNj'
            . 'Wyd2RmNwU3RSZXQnXSA9IChmbG9hdCkgKCRhY2NbJ3ZGY3BTdFJldCddID8/IDApOwogICAgICAgICRhY2NbJ3ZGY3BVZkRlc3QnXSA9IChmbG9hdCkgKCRh'
            . 'Y2NbJ3ZGY3BVZkRlc3QnXSA/PyAwKTsKICAgICAgICAkYWNjWyd2SWNtc1VmRGVzdCddID0gKGZsb2F0KSAoJGFjY1sndkljbXNVZkRlc3QnXSA/PyAwKTsK'
            . 'ICAgICAgICAkYWNjWyd2SWNtc1VmUmVtZXQnXSA9IChmbG9hdCkgKCRhY2NbJ3ZJY21zVWZSZW1ldCddID8/IDApOwoKICAgICAgICAkaWNtc1ZhbG9yZXMg'
            . 'PSBzZWxmOjpyZXNvbHZlSWNtc1ZhbG9yZXMoJGltcCk7CiAgICAgICAgaWYgKCRpY21zVmFsb3JlcyAhPT0gbnVsbCkgewogICAgICAgICAgICAkYWNjWyd2'
            . 'QmMnXSArPSAkaWNtc1ZhbG9yZXNbJ3ZCYyddOwogICAgICAgICAgICAkYWNjWyd2SWNtcyddICs9ICRpY21zVmFsb3Jlc1sndkljbXMnXTsKICAgICAgICB9'
            . 'CgogICAgICAgICRhY2NbJ3ZJY21zRGVzb24nXSArPSAkaW1wLT52SWNtc0Rlc29uOwogICAgICAgICRhY2NbJ3ZJY21zRGVzb25EZWR1eml2ZWwnXSA9IChm'
            . 'bG9hdCkgKCRhY2NbJ3ZJY21zRGVzb25EZWR1eml2ZWwnXSA/PyAwKTsKICAgICAgICBpZiAoJGltcC0+ZGVkdXpJY21zRGVzb25Eb1RvdGFsKCkpIHsKICAg'
            . 'ICAgICAgICAgJGFjY1sndkljbXNEZXNvbkRlZHV6aXZlbCddICs9IHJvdW5kKCRpbXAtPnZJY21zRGVzb24sIDIpOwogICAgICAgIH0KICAgICAgICAkYWNj'
            . 'Wyd2SXBpJ10gKz0gJGltcC0+dklwaTsKICAgICAgICAkYWNjWyd2UGlzJ10gKz0gJGltcC0+dlBpczsKICAgICAgICAkYWNjWyd2Q29maW5zJ10gKz0gJGlt'
            . 'cC0+dkNvZmluczsKCiAgICAgICAgLy8gU1QgY29icmFkYSBlIEZDUCBkYSBvcGVyYcOnw6NvIGVudHJhbSBub3MgdG90YWlzLiBTVC9GQ1AgcmV0aWRvcyBO'
            . 'w4NPIGVudHJhbSBlbSB2U1QuCiAgICAgICAgaWYgKCRpbXAtPmhhc1N0Q29icmFkYSgpKSB7CiAgICAgICAgICAgICRhY2NbJ3ZCY1N0J10gKz0gcm91bmQo'
            . 'JGltcC0+dkJjU3QsIDIpOwogICAgICAgICAgICAkYWNjWyd2U3QnXSArPSByb3VuZCgkaW1wLT52SWNtc1N0LCAyKTsKICAgICAgICB9CiAgICAgICAgaWYg'
            . 'KCRpbXAtPmhhc0ZjcFByb3ByaW8oKSkgewogICAgICAgICAgICAkYWNjWyd2RmNwJ10gKz0gcm91bmQoJGltcC0+dkZjcCwgMik7CiAgICAgICAgfQogICAg'
            . 'ICAgIGlmICgkaW1wLT5oYXNGY3BTdCgpKSB7CiAgICAgICAgICAgICRhY2NbJ3ZGY3BTdCddICs9IHJvdW5kKCRpbXAtPnZGY3BTdCwgMik7CiAgICAgICAg'
            . 'fQogICAgICAgIGlmICgkaW1wLT5oYXNGY3BTdFJldCgpKSB7CiAgICAgICAgICAgICRhY2NbJ3ZGY3BTdFJldCddICs9IHJvdW5kKCRpbXAtPnZGY3BTdFJl'
            . 'dCwgMik7CiAgICAgICAgfQoKICAgICAgICAvLyBESUZBTDogdG90YWxpemEgZW0gSUNNU1RvdCwgc2VtIGFsdGVyYXIgdk5GLgogICAgICAgIGlmICgkaW1w'
            . 'LT5oYXNJY21zVWZEZXN0KCkpIHsKICAgICAgICAgICAgJGFjY1sndkZjcFVmRGVzdCddICs9IHJvdW5kKCRpbXAtPnZGY3BVZkRlc3QsIDIpOwogICAgICAg'
            . 'ICAgICAkYWNjWyd2SWNtc1VmRGVzdCddICs9IHJvdW5kKCRpbXAtPnZJY21zVWZEZXN0LCAyKTsKICAgICAgICAgICAgJGFjY1sndkljbXNVZlJlbWV0J10g'
            . 'Kz0gcm91bmQoJGltcC0+dkljbXNVZlJlbWV0LCAyKTsKICAgICAgICB9CgogICAgICAgIHJldHVybiAkYWNjOwogICAgfQoKICAgIC8qKgogICAgICogVmFs'
            . 'b3JlcyBkZSBJQ01TIHF1ZSBlbnRyYW0gbm8gWE1MIGRvIGl0ZW0gZSBubyBJQ01TVG90IChyZWplacOnw6NvIDUzMSBzZSBkaXZlcmdpcikuCiAgICAgKgog'
            . 'ICAgICogQHJldHVybiBhcnJheXt2QmM6IGZsb2F0LCB2SWNtczogZmxvYXQsIHBJY21zOiBmbG9hdH18bnVsbAogICAgICovCiAgICBwdWJsaWMgc3RhdGlj'
            . 'IGZ1bmN0aW9uIHJlc29sdmVJY21zVmFsb3JlcyhJdGVtSW1wb3N0b0R0byAkaW1wKTogP2FycmF5CiAgICB7CiAgICAgICAgaWYgKCEgc2VsZjo6ZGV2ZUVt'
            . 'aXRpckljbXNWYWxvcmVzKCRpbXApKSB7CiAgICAgICAgICAgIHJldHVybiBudWxsOwogICAgICAgIH0KCiAgICAgICAgJHZCYyA9IHJvdW5kKG1heCgwLCAk'
            . 'aW1wLT52QmMpLCAyKTsKICAgICAgICAkcEljbXMgPSByb3VuZChtYXgoMCwgJGltcC0+cEljbXMpLCA0KTsKICAgICAgICAkdkljbXMgPSByb3VuZChtYXgo'
            . 'MCwgJGltcC0+dkljbXMpLCAyKTsKCiAgICAgICAgaWYgKCR2QmMgPD0gMCAmJiAkcEljbXMgPD0gMCAmJiAkdkljbXMgPD0gMCkgewogICAgICAgICAgICBy'
            . 'ZXR1cm4gbnVsbDsKICAgICAgICB9CgogICAgICAgIGlmICgkdkJjIDw9IDAgJiYgJHZJY21zID4gMCAmJiAkcEljbXMgPiAwKSB7CiAgICAgICAgICAgICR2'
            . 'QmMgPSByb3VuZCgkdkljbXMgLyAoJHBJY21zIC8gMTAwKSwgMik7CiAgICAgICAgfSBlbHNlaWYgKCR2QmMgPD0gMCAmJiAkdkljbXMgPiAwKSB7CiAgICAg'
            . 'ICAgICAgICR2QmMgPSAkdkljbXM7CiAgICAgICAgICAgICRwSWNtcyA9IDEwMC4wOwogICAgICAgIH0gZWxzZWlmICgkdkJjID4gMCAmJiAkdkljbXMgPD0g'
            . 'MCAmJiAkcEljbXMgPiAwKSB7CiAgICAgICAgICAgICR2SWNtcyA9IHJvdW5kKCR2QmMgKiAkcEljbXMgLyAxMDAsIDIpOwogICAgICAgIH0gZWxzZWlmICgk'
            . 'dkJjID4gMCAmJiAkdkljbXMgPiAwICYmICRwSWNtcyA8PSAwKSB7CiAgICAgICAgICAgICRwSWNtcyA9IHJvdW5kKCR2SWNtcyAvICR2QmMgKiAxMDAsIDQp'
            . 'OwogICAgICAgIH0gZWxzZWlmICgkdkJjID4gMCAmJiAkdkljbXMgPD0gMCAmJiAkcEljbXMgPD0gMCkgewogICAgICAgICAgICByZXR1cm4gbnVsbDsKICAg'
            . 'ICAgICB9CgogICAgICAgIGlmICgkdkJjIDw9IDAgfHwgJHZJY21zIDw9IDAgfHwgJHBJY21zIDw9IDApIHsKICAgICAgICAgICAgcmV0dXJuIG51bGw7CiAg'
            . 'ICAgICAgfQoKICAgICAgICByZXR1cm4gWwogICAgICAgICAgICAndkJjJyA9PiAkdkJjLAogICAgICAgICAgICAndkljbXMnID0+ICR2SWNtcywKICAgICAg'
            . 'ICAgICAgJ3BJY21zJyA9PiAkcEljbXMsCiAgICAgICAgXTsKICAgIH0KCiAgICBwdWJsaWMgc3RhdGljIGZ1bmN0aW9uIGRldmVFbWl0aXJJY21zVmFsb3Jl'
            . 'cyhJdGVtSW1wb3N0b0R0byAkaW1wKTogYm9vbAogICAgewogICAgICAgIGlmICgkaW1wLT51c2VzU2ltcGxlcygpKSB7CiAgICAgICAgICAgICRjc29zbiA9'
            . 'ICRpbXAtPmNzb3NuUmVzb2x2aWRvKCk7CgogICAgICAgICAgICByZXR1cm4gJGNzb3NuID09PSAnOTAwJwogICAgICAgICAgICAgICAgfHwgKCRpbXAtPmhh'
            . 'c0ljbXNEZXRhbGhlKCkgJiYgISBpbl9hcnJheSgkY3Nvc24sIFsnMTAyJywgJzEwMycsICczMDAnLCAnNDAwJywgJzUwMCddLCB0cnVlKSk7CiAgICAgICAg'
            . 'fQoKICAgICAgICByZXR1cm4gaW5fYXJyYXkoJGltcC0+Y3N0SWNtc1Jlc29sdmlkbygpLCBbJzAwJywgJzEwJywgJzIwJywgJzUxJywgJzcwJywgJzkwJ10s'
            . 'IHRydWUpOwogICAgfQoKICAgIHByaXZhdGUgc3RhdGljIGZ1bmN0aW9uIGFwcGVuZEljbXNTaW1wbGVzKERPTUVsZW1lbnQgJGljbXMsIEl0ZW1JbXBvc3Rv'
            . 'RHRvICRpbXApOiB2b2lkCiAgICB7CiAgICAgICAgJGNzb3NuID0gJGltcC0+Y3Nvc25SZXNvbHZpZG8oKTsKICAgICAgICAkdGFnID0gJ0lDTVNTTicgLiAk'
            . 'Y3Nvc247CiAgICAgICAgJGdydXBvID0gJGljbXMtPm93bmVyRG9jdW1lbnQtPmNyZWF0ZUVsZW1lbnROUyhYbWxIZWxwZXI6Ok5GRV9OUywgJHRhZyk7CiAg'
            . 'ICAgICAgJGljbXMtPmFwcGVuZENoaWxkKCRncnVwbyk7CgogICAgICAgIFhtbEhlbHBlcjo6YXBwZW5kKCRncnVwbywgJ29yaWcnLCAoc3RyaW5nKSAkaW1w'
            . 'LT5vcmlnZW0pOwogICAgICAgIFhtbEhlbHBlcjo6YXBwZW5kKCRncnVwbywgJ0NTT1NOJywgJGNzb3NuKTsKCiAgICAgICAgaWYgKGluX2FycmF5KCRjc29z'
            . 'biwgWycyMDEnLCAnMjAyJywgJzIwMyddLCB0cnVlKSkgewogICAgICAgICAgICBzZWxmOjphcHBlbmRJY21zVmFsb3JlcygkZ3J1cG8sICRpbXApOwogICAg'
            . 'ICAgICAgICBzZWxmOjphcHBlbmRJY21zU3RDb2JyYWRhKCRncnVwbywgJGltcCk7CiAgICAgICAgICAgIHNlbGY6OmFwcGVuZEZjcFN0Q29icmFkYSgkZ3J1'
            . 'cG8sICRpbXApOwoKICAgICAgICAgICAgcmV0dXJuOwogICAgICAgIH0KCiAgICAgICAgaWYgKCRjc29zbiA9PT0gJzUwMCcpIHsKICAgICAgICAgICAgc2Vs'
            . 'Zjo6YXBwZW5kSWNtc1N0UmV0aWRhKCRncnVwbywgJGltcCk7CiAgICAgICAgICAgIHNlbGY6OmFwcGVuZEZjcFN0UmV0aWRhKCRncnVwbywgJGltcCk7Cgog'
            . 'ICAgICAgICAgICByZXR1cm47CiAgICAgICAgfQoKICAgICAgICBpZiAoJGNzb3NuID09PSAnOTAwJyB8fCAoJGltcC0+aGFzSWNtc0RldGFsaGUoKSAmJiAh'
            . 'IGluX2FycmF5KCRjc29zbiwgWycxMDInLCAnMTAzJywgJzMwMCcsICc0MDAnLCAnNTAwJ10sIHRydWUpKSkgewogICAgICAgICAgICBzZWxmOjphcHBlbmRJ'
            . 'Y21zVmFsb3JlcygkZ3J1cG8sICRpbXApOwogICAgICAgICAgICBpZiAoJGltcC0+aGFzU3RDb2JyYWRhKCkpIHsKICAgICAgICAgICAgICAgIHNlbGY6OmFw'
            . 'cGVuZEljbXNTdENvYnJhZGEoJGdydXBvLCAkaW1wKTsKICAgICAgICAgICAgICAgIHNlbGY6OmFwcGVuZEZjcFN0Q29icmFkYSgkZ3J1cG8sICRpbXApOwog'
            . 'ICAgICAgICAgICB9CiAgICAgICAgfQoKICAgICAgICBzZWxmOjphcHBlbmRGY3BQcm9wcmlvU2VBcGxpY2F2ZWwoJGdydXBvLCAkaW1wLCAkY3Nvc24pOwog'
            . 'ICAgfQoKICAgIHByaXZhdGUgc3RhdGljIGZ1bmN0aW9uIGFwcGVuZEljbXNOb3JtYWwoRE9NRWxlbWVudCAkaWNtcywgSXRlbUltcG9zdG9EdG8gJGltcCk6'
            . 'IHZvaWQKICAgIHsKICAgICAgICAkY3N0ID0gJGltcC0+Y3N0SWNtc1Jlc29sdmlkbygpOwogICAgICAgICR0YWcgPSAnSUNNUycgLiAkY3N0OwogICAgICAg'
            . 'ICRncnVwbyA9ICRpY21zLT5vd25lckRvY3VtZW50LT5jcmVhdGVFbGVtZW50TlMoWG1sSGVscGVyOjpORkVfTlMsICR0YWcpOwogICAgICAgICRpY21zLT5h'
            . 'cHBlbmRDaGlsZCgkZ3J1cG8pOwoKICAgICAgICBYbWxIZWxwZXI6OmFwcGVuZCgkZ3J1cG8sICdvcmlnJywgKHN0cmluZykgJGltcC0+b3JpZ2VtKTsKICAg'
            . 'ICAgICBYbWxIZWxwZXI6OmFwcGVuZCgkZ3J1cG8sICdDU1QnLCAkY3N0KTsKCiAgICAgICAgaWYgKCRjc3QgPT09ICc2MCcpIHsKICAgICAgICAgICAgc2Vs'
            . 'Zjo6YXBwZW5kSWNtc1N0UmV0aWRhKCRncnVwbywgJGltcCk7CiAgICAgICAgICAgIHNlbGY6OmFwcGVuZEZjcFN0UmV0aWRhKCRncnVwbywgJGltcCk7Cgog'
            . 'ICAgICAgICAgICByZXR1cm47CiAgICAgICAgfQoKICAgICAgICBpZiAoJGNzdCA9PT0gJzMwJykgewogICAgICAgICAgICAvLyBJc2VudGEgKyBTVDogc2Vt'
            . 'IElDTVMgcHLDs3ByaW87IHPDsyBTVC9GQ1AtU1QuCiAgICAgICAgICAgIHNlbGY6OmFwcGVuZEljbXNTdENvYnJhZGEoJGdydXBvLCAkaW1wKTsKICAgICAg'
            . 'ICAgICAgc2VsZjo6YXBwZW5kRmNwU3RDb2JyYWRhKCRncnVwbywgJGltcCk7CiAgICAgICAgICAgIHNlbGY6OmFwcGVuZEljbXNEZXNvbmVyYWNhbygkZ3J1'
            . 'cG8sICRpbXApOwoKICAgICAgICAgICAgcmV0dXJuOwogICAgICAgIH0KCiAgICAgICAgaWYgKGluX2FycmF5KCRjc3QsIFsnMDAnLCAnMTAnLCAnMjAnLCAn'
            . 'NTEnLCAnNzAnLCAnOTAnXSwgdHJ1ZSkpIHsKICAgICAgICAgICAgc2VsZjo6YXBwZW5kSWNtc1ZhbG9yZXMoJGdydXBvLCAkaW1wKTsKICAgICAgICAgICAg'
            . 'c2VsZjo6YXBwZW5kRmNwUHJvcHJpb1NlQXBsaWNhdmVsKCRncnVwbywgJGltcCwgJGNzdCk7CiAgICAgICAgfQoKICAgICAgICBpZiAoaW5fYXJyYXkoJGNz'
            . 'dCwgWycxMCcsICc3MCcsICc5MCddLCB0cnVlKSAmJiAkaW1wLT5oYXNTdENvYnJhZGEoKSkgewogICAgICAgICAgICBzZWxmOjphcHBlbmRJY21zU3RDb2Jy'
            . 'YWRhKCRncnVwbywgJGltcCk7CiAgICAgICAgICAgIHNlbGY6OmFwcGVuZEZjcFN0Q29icmFkYSgkZ3J1cG8sICRpbXApOwogICAgICAgIH0KCiAgICAgICAg'
            . 'c2VsZjo6YXBwZW5kSWNtc0Rlc29uZXJhY2FvKCRncnVwbywgJGltcCk7CiAgICB9CgogICAgLyoqCiAgICAgKiBOVCAyMDIzLjAwNCB2MS4xMTogdklDTVNE'
            . 'ZXNvbiArIG1vdERlc0lDTVMgKyBpbmREZWR1ekRlc29uLgogICAgICogbW90RGVzSUNNUz03IChTVUZSQU1BKSDihpIgaW5kRGVkdXpEZXNvbiBvYnJpZ2F0'
            . 'b3JpYW1lbnRlIDEuCiAgICAgKiBEZW1haXMgbW90aXZvczogMCBvdSAxOyBhdXNlbnRlIG5vIERUTyDihpIgMCAoRXhjZcOnw6NvIDQgVzE2LTEwKS4KICAg'
            . 'ICAqLwogICAgcHJpdmF0ZSBzdGF0aWMgZnVuY3Rpb24gYXBwZW5kSWNtc0Rlc29uZXJhY2FvKERPTUVsZW1lbnQgJGdydXBvLCBJdGVtSW1wb3N0b0R0byAk'
            . 'aW1wKTogdm9pZAogICAgewogICAgICAgIGlmICgkaW1wLT52SWNtc0Rlc29uIDw9IDAgfHwgISBzZWxmOjpmaWxsZWQoJGltcC0+bW90aXZvRGVzb25lcmFj'
            . 'YW8pKSB7CiAgICAgICAgICAgIHJldHVybjsKICAgICAgICB9CgogICAgICAgICRtb3QgPSBwcmVnX3JlcGxhY2UoJy9cRC8nLCAnJywgKHN0cmluZykgJGlt'
            . 'cC0+bW90aXZvRGVzb25lcmFjYW8pID86ICc5JzsKICAgICAgICAvLyBOb3JtYWxpemEgIjA3IiDihpIgIjciIHBhcmEgYmF0ZXIgYSB0YWJlbGEgU0VGQVou'
            . 'CiAgICAgICAgJG1vdCA9IChzdHJpbmcpICgoaW50KSAkbW90KTsKCiAgICAgICAgWG1sSGVscGVyOjphcHBlbmQoJGdydXBvLCAndklDTVNEZXNvbicsIE51'
            . 'bWJlckZvcm1hdHRlcjo6ZGVjaW1hbCgkaW1wLT52SWNtc0Rlc29uKSk7CiAgICAgICAgWG1sSGVscGVyOjphcHBlbmQoJGdydXBvLCAnbW90RGVzSUNNUycs'
            . 'ICRtb3QpOwogICAgICAgICRpbmQgPSAoJG1vdCA9PT0gJzcnIHx8ICRpbXAtPmluZERlZHV6RGVzb24gPT09IDEpID8gJzEnIDogJzAnOwogICAgICAgIFht'
            . 'bEhlbHBlcjo6YXBwZW5kKCRncnVwbywgJ2luZERlZHV6RGVzb24nLCAkaW5kKTsKICAgIH0KCiAgICBwcml2YXRlIHN0YXRpYyBmdW5jdGlvbiBhcHBlbmRJ'
            . 'Y21zU3RDb2JyYWRhKERPTUVsZW1lbnQgJGdydXBvLCBJdGVtSW1wb3N0b0R0byAkaW1wKTogdm9pZAogICAgewogICAgICAgIFhtbEhlbHBlcjo6YXBwZW5k'
            . 'KCRncnVwbywgJ21vZEJDU1QnLCAkaW1wLT5tb2RCY1N0ICE9PSBudWxsICYmICRpbXAtPm1vZEJjU3QgIT09ICcnID8gJGltcC0+bW9kQmNTdCA6ICc0Jyk7'
            . 'CiAgICAgICAgaWYgKCRpbXAtPnBNdmFTdCA+IDApIHsKICAgICAgICAgICAgWG1sSGVscGVyOjphcHBlbmQoJGdydXBvLCAncE1WQVNUJywgTnVtYmVyRm9y'
            . 'bWF0dGVyOjpkZWNpbWFsKCRpbXAtPnBNdmFTdCwgNCkpOwogICAgICAgIH0KICAgICAgICBpZiAoJGltcC0+cFJlZEJjU3QgPiAwKSB7CiAgICAgICAgICAg'
            . 'IFhtbEhlbHBlcjo6YXBwZW5kKCRncnVwbywgJ3BSZWRCQ1NUJywgTnVtYmVyRm9ybWF0dGVyOjpkZWNpbWFsKCRpbXAtPnBSZWRCY1N0LCA0KSk7CiAgICAg'
            . 'ICAgfQogICAgICAgIFhtbEhlbHBlcjo6YXBwZW5kKCRncnVwbywgJ3ZCQ1NUJywgTnVtYmVyRm9ybWF0dGVyOjpkZWNpbWFsKCRpbXAtPnZCY1N0KSk7CiAg'
            . 'ICAgICAgWG1sSGVscGVyOjphcHBlbmQoJGdydXBvLCAncElDTVNTVCcsIE51bWJlckZvcm1hdHRlcjo6ZGVjaW1hbCgkaW1wLT5wSWNtc1N0LCA0KSk7CiAg'
            . 'ICAgICAgWG1sSGVscGVyOjphcHBlbmQoJGdydXBvLCAndklDTVNTVCcsIE51bWJlckZvcm1hdHRlcjo6ZGVjaW1hbCgkaW1wLT52SWNtc1N0KSk7CiAgICB9'
            . 'CgogICAgcHJpdmF0ZSBzdGF0aWMgZnVuY3Rpb24gYXBwZW5kSWNtc1N0UmV0aWRhKERPTUVsZW1lbnQgJGdydXBvLCBJdGVtSW1wb3N0b0R0byAkaW1wKTog'
            . 'dm9pZAogICAgewogICAgICAgIC8vIFBMXzAxMGY6IHNlcXXDqm5jaWEgb3BjaW9uYWwgKHZCQ1NUUmV0IOKGkiBwU1Qg4oaSIHZJQ01TU3Vic3RpdHV0bz8g'
            . '4oaSIHZJQ01TU1RSZXQpLgogICAgICAgIC8vIFPDsyBhYnJlIG8gYmxvY28gY29tIFNUIHJldGlkYSByZWFsOyBkZW50cm8gZGVsZSBwU1QgZSB2SUNNU1NU'
            . 'UmV0IHPDo28gb2JyaWdhdMOzcmlvcy4KICAgICAgICAvLyBFbWl0aXIgdkJDU1RSZXQvdklDTVNTVFJldD0wLjAwIHNlbSBwU1QgZ2VyYSBjU3RhdCAyMTUv'
            . 'MjI1IGVtIElDTVNTTjUwMC92SUNNU1NUUmV0LgogICAgICAgIGlmICghICRpbXAtPmhhc1N0UmV0aWRhKCkpIHsKICAgICAgICAgICAgcmV0dXJuOwogICAg'
            . 'ICAgIH0KCiAgICAgICAgWG1sSGVscGVyOjphcHBlbmQoJGdydXBvLCAndkJDU1RSZXQnLCBOdW1iZXJGb3JtYXR0ZXI6OmRlY2ltYWwoJGltcC0+dkJjU3RS'
            . 'ZXQpKTsKICAgICAgICBYbWxIZWxwZXI6OmFwcGVuZCgkZ3J1cG8sICdwU1QnLCBOdW1iZXJGb3JtYXR0ZXI6OmRlY2ltYWwoJGltcC0+cFN0UmV0LCA0KSk7'
            . 'CiAgICAgICAgaWYgKCRpbXAtPnZJY21zU3Vic3RpdHV0byA+IDApIHsKICAgICAgICAgICAgWG1sSGVscGVyOjphcHBlbmQoJGdydXBvLCAndklDTVNTdWJz'
            . 'dGl0dXRvJywgTnVtYmVyRm9ybWF0dGVyOjpkZWNpbWFsKCRpbXAtPnZJY21zU3Vic3RpdHV0bykpOwogICAgICAgIH0KICAgICAgICBYbWxIZWxwZXI6OmFw'
            . 'cGVuZCgkZ3J1cG8sICd2SUNNU1NUUmV0JywgTnVtYmVyRm9ybWF0dGVyOjpkZWNpbWFsKCRpbXAtPnZJY21zU3RSZXQpKTsKICAgIH0KCiAgICBwcml2YXRl'
            . 'IHN0YXRpYyBmdW5jdGlvbiBhcHBlbmRGY3BQcm9wcmlvU2VBcGxpY2F2ZWwoRE9NRWxlbWVudCAkZ3J1cG8sIEl0ZW1JbXBvc3RvRHRvICRpbXAsIHN0cmlu'
            . 'ZyAkY3N0T3VDc29zbik6IHZvaWQKICAgIHsKICAgICAgICBpZiAoISAkaW1wLT5oYXNGY3BQcm9wcmlvKCkpIHsKICAgICAgICAgICAgcmV0dXJuOwogICAg'
            . 'ICAgIH0KCiAgICAgICAgLy8gRkNQIHByw7NwcmlvIG5vcyBncnVwb3MgcXVlIG8gbGVpYXV0ZSBhZG1pdGUgY29tIElDTVMgcHLDs3ByaW8uCiAgICAgICAg'
            . 'aWYgKCEgaW5fYXJyYXkoJGNzdE91Q3Nvc24sIFsnMDAnLCAnMTAnLCAnMjAnLCAnNzAnLCAnOTAnLCAnOTAwJ10sIHRydWUpKSB7CiAgICAgICAgICAgIHJl'
            . 'dHVybjsKICAgICAgICB9CgogICAgICAgIGlmICgkaW1wLT52QmNGY3AgPiAwKSB7CiAgICAgICAgICAgIFhtbEhlbHBlcjo6YXBwZW5kKCRncnVwbywgJ3ZC'
            . 'Q0ZDUCcsIE51bWJlckZvcm1hdHRlcjo6ZGVjaW1hbCgkaW1wLT52QmNGY3ApKTsKICAgICAgICB9CiAgICAgICAgWG1sSGVscGVyOjphcHBlbmQoJGdydXBv'
            . 'LCAncEZDUCcsIE51bWJlckZvcm1hdHRlcjo6ZGVjaW1hbCgkaW1wLT5wRmNwLCA0KSk7CiAgICAgICAgWG1sSGVscGVyOjphcHBlbmQoJGdydXBvLCAndkZD'
            . 'UCcsIE51bWJlckZvcm1hdHRlcjo6ZGVjaW1hbCgkaW1wLT52RmNwKSk7CiAgICB9CgogICAgcHJpdmF0ZSBzdGF0aWMgZnVuY3Rpb24gYXBwZW5kRmNwU3RD'
            . 'b2JyYWRhKERPTUVsZW1lbnQgJGdydXBvLCBJdGVtSW1wb3N0b0R0byAkaW1wKTogdm9pZAogICAgewogICAgICAgIGlmICghICRpbXAtPmhhc0ZjcFN0KCkp'
            . 'IHsKICAgICAgICAgICAgcmV0dXJuOwogICAgICAgIH0KCiAgICAgICAgaWYgKCRpbXAtPnZCY0ZjcFN0ID4gMCkgewogICAgICAgICAgICBYbWxIZWxwZXI6'
            . 'OmFwcGVuZCgkZ3J1cG8sICd2QkNGQ1BTVCcsIE51bWJlckZvcm1hdHRlcjo6ZGVjaW1hbCgkaW1wLT52QmNGY3BTdCkpOwogICAgICAgIH0KICAgICAgICBY'
            . 'bWxIZWxwZXI6OmFwcGVuZCgkZ3J1cG8sICdwRkNQU1QnLCBOdW1iZXJGb3JtYXR0ZXI6OmRlY2ltYWwoJGltcC0+cEZjcFN0LCA0KSk7CiAgICAgICAgWG1s'
            . 'SGVscGVyOjphcHBlbmQoJGdydXBvLCAndkZDUFNUJywgTnVtYmVyRm9ybWF0dGVyOjpkZWNpbWFsKCRpbXAtPnZGY3BTdCkpOwogICAgfQoKICAgIHByaXZh'
            . 'dGUgc3RhdGljIGZ1bmN0aW9uIGFwcGVuZEZjcFN0UmV0aWRhKERPTUVsZW1lbnQgJGdydXBvLCBJdGVtSW1wb3N0b0R0byAkaW1wKTogdm9pZAogICAgewog'
            . 'ICAgICAgIC8vIFBMXzAxMGY6IHNlcXXDqm5jaWEgRkNQLVNUIHJldGlkYSB0YW1iw6ltIMOpIG9wY2lvbmFsOyBmaWxob3Mgb2JyaWdhdMOzcmlvcyBzZSBh'
            . 'YmVydGEuCiAgICAgICAgaWYgKCEgJGltcC0+aGFzRmNwU3RSZXQoKSkgewogICAgICAgICAgICByZXR1cm47CiAgICAgICAgfQoKICAgICAgICBYbWxIZWxw'
            . 'ZXI6OmFwcGVuZCgkZ3J1cG8sICd2QkNGQ1BTVFJldCcsIE51bWJlckZvcm1hdHRlcjo6ZGVjaW1hbCgkaW1wLT52QmNGY3BTdFJldCkpOwogICAgICAgIFht'
            . 'bEhlbHBlcjo6YXBwZW5kKCRncnVwbywgJ3BGQ1BTVFJldCcsIE51bWJlckZvcm1hdHRlcjo6ZGVjaW1hbCgkaW1wLT5wRmNwU3RSZXQsIDQpKTsKICAgICAg'
            . 'ICBYbWxIZWxwZXI6OmFwcGVuZCgkZ3J1cG8sICd2RkNQU1RSZXQnLCBOdW1iZXJGb3JtYXR0ZXI6OmRlY2ltYWwoJGltcC0+dkZjcFN0UmV0KSk7CiAgICB9'
            . 'CgogICAgcHJpdmF0ZSBzdGF0aWMgZnVuY3Rpb24gYXBwZW5kSWNtc1ZhbG9yZXMoRE9NRWxlbWVudCAkZ3J1cG8sIEl0ZW1JbXBvc3RvRHRvICRpbXApOiB2'
            . 'b2lkCiAgICB7CiAgICAgICAgJHZhbG9yZXMgPSBzZWxmOjpyZXNvbHZlSWNtc1ZhbG9yZXMoJGltcCk7CgogICAgICAgIGlmICgkdmFsb3JlcyA9PT0gbnVs'
            . 'bCkgewogICAgICAgICAgICByZXR1cm47CiAgICAgICAgfQoKICAgICAgICBYbWxIZWxwZXI6OmFwcGVuZCgkZ3J1cG8sICdtb2RCQycsICRpbXAtPm1vZEJj'
            . 'ICE9PSBudWxsICYmICRpbXAtPm1vZEJjICE9PSAnJyA/ICRpbXAtPm1vZEJjIDogJzMnKTsKCiAgICAgICAgJGVtaXRpclBSZWRCYyA9ICRpbXAtPnBSZWRC'
            . 'YyA+IDAgJiYgKAogICAgICAgICAgICAkaW1wLT5jc3RJY21zUmVzb2x2aWRvKCkgPT09ICcyMCcKICAgICAgICAgICAgfHwgKCRpbXAtPnVzZXNTaW1wbGVz'
            . 'KCkgJiYgJGltcC0+Y3Nvc25SZXNvbHZpZG8oKSA9PT0gJzkwMCcpCiAgICAgICAgKTsKCiAgICAgICAgLy8gWFNEIElDTVNTTjkwMDogbW9kQkMg4oaSIHZC'
            . 'QyDihpIgcFJlZEJDIOKGkiBwSUNNUyDihpIgdklDTVMKICAgICAgICAvLyBYU0QgSUNNUzIwOiAgICAgbW9kQkMg4oaSIHBSZWRCQyDihpIgdkJDIOKGkiBw'
            . 'SUNNUyDihpIgdklDTVMKICAgICAgICAkcFJlZEJjQXBvc1ZCYyA9ICRpbXAtPnVzZXNTaW1wbGVzKCkgJiYgJGltcC0+Y3Nvc25SZXNvbHZpZG8oKSA9PT0g'
            . 'JzkwMCc7CgogICAgICAgIGlmICgkZW1pdGlyUFJlZEJjICYmICEgJHBSZWRCY0Fwb3NWQmMpIHsKICAgICAgICAgICAgWG1sSGVscGVyOjphcHBlbmQoJGdy'
            . 'dXBvLCAncFJlZEJDJywgTnVtYmVyRm9ybWF0dGVyOjpkZWNpbWFsKCRpbXAtPnBSZWRCYywgNCkpOwogICAgICAgIH0KCiAgICAgICAgWG1sSGVscGVyOjph'
            . 'cHBlbmQoJGdydXBvLCAndkJDJywgTnVtYmVyRm9ybWF0dGVyOjpkZWNpbWFsKCR2YWxvcmVzWyd2QmMnXSkpOwoKICAgICAgICBpZiAoJGVtaXRpclBSZWRC'
            . 'YyAmJiAkcFJlZEJjQXBvc1ZCYykgewogICAgICAgICAgICBYbWxIZWxwZXI6OmFwcGVuZCgkZ3J1cG8sICdwUmVkQkMnLCBOdW1iZXJGb3JtYXR0ZXI6OmRl'
            . 'Y2ltYWwoJGltcC0+cFJlZEJjLCA0KSk7CiAgICAgICAgfQoKICAgICAgICBYbWxIZWxwZXI6OmFwcGVuZCgkZ3J1cG8sICdwSUNNUycsIE51bWJlckZvcm1h'
            . 'dHRlcjo6ZGVjaW1hbCgkdmFsb3Jlc1sncEljbXMnXSwgNCkpOwogICAgICAgIFhtbEhlbHBlcjo6YXBwZW5kKCRncnVwbywgJ3ZJQ01TJywgTnVtYmVyRm9y'
            . 'bWF0dGVyOjpkZWNpbWFsKCR2YWxvcmVzWyd2SWNtcyddKSk7CiAgICB9CgogICAgcHJpdmF0ZSBzdGF0aWMgZnVuY3Rpb24gbm9ybWFsaXplQ3N0KD9zdHJp'
            . 'bmcgJHZhbHVlKTogc3RyaW5nCiAgICB7CiAgICAgICAgJGRpZ2l0cyA9IHByZWdfcmVwbGFjZSgnL1xELycsICcnLCAoc3RyaW5nKSAkdmFsdWUpID8/ICcn'
            . 'OwoKICAgICAgICBpZiAoJGRpZ2l0cyA9PT0gJycpIHsKICAgICAgICAgICAgcmV0dXJuICcnOwogICAgICAgIH0KCiAgICAgICAgcmV0dXJuIHN0cl9wYWQo'
            . 'c3Vic3RyKCRkaWdpdHMsIDAsIDIpLCAyLCAnMCcsIFNUUl9QQURfTEVGVCk7CiAgICB9CgogICAgcHJpdmF0ZSBzdGF0aWMgZnVuY3Rpb24gZmlsbGVkKD9z'
            . 'dHJpbmcgJHZhbHVlKTogYm9vbAogICAgewogICAgICAgIHJldHVybiAkdmFsdWUgIT09IG51bGwgJiYgdHJpbSgkdmFsdWUpICE9PSAnJzsKICAgIH0KfQo=';
    }
}
