<?php

namespace App\Support\TikTokShop;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Mídias adicionais (fotos e vídeo) escolhidas no computador para publicar um produto na TikTok Shop.
 *
 * São arquivos TEMPORÁRIOS, só em `storage/app/private/tiktok-midia/{loja}/{produto}/`: não vão para o
 * banco, para o cadastro do produto nem para a pasta de fotos do ERP. O envio à TikTok devolve apenas
 * identificadores (URI da imagem / id do vídeo); depois do envio confirmado a pasta é apagada. Os
 * arquivos originais do usuário nunca são tocados (o navegador envia uma cópia em blocos).
 *
 * Limites da TikTok (Upload Product Image / Upload Product File, 202309):
 * - foto: JPG/JPEG/PNG/WEBP/BMP, até 10 MB, 300 a 4000 px (como imagem principal); `main_images` aceita
 *   no máximo 9 → a foto do ERP + 8 adicionais;
 * - vídeo: MP4/MOV/MKV/WMV/WEBM/AVI/3GP/FLV/MPEG, até 100 MB, proporção entre 9:16 e 16:9 (a TikTok valida).
 */
final class TiktokMidiaTemporaria
{
    public const MAX_FOTOS = 8;

    public const FOTO_MAX_BYTES = 10 * 1024 * 1024;

    public const VIDEO_MAX_BYTES = 100 * 1024 * 1024;

    /** Tamanho dos blocos enviados pelo navegador (abaixo do post_max_size padrão). */
    public const BLOCO_BYTES = 1024 * 1024;

    /** @var list<string> */
    public const FOTO_EXT = ['jpg', 'jpeg', 'png', 'webp', 'bmp'];

    /** @var list<string> */
    public const VIDEO_EXT = ['mp4', 'mov', 'mkv', 'wmv', 'webm', 'avi', '3gp', 'flv', 'mpeg'];

    private const RAIZ = 'tiktok-midia';

    /** Subpasta (dentro da pasta temporária do produto) com miniaturas/capas pequenas, só para a tela. */
    private const PASTA_MINIATURAS = '_thumbs';

    private const PADRAO_ARQUIVO = '/^(foto|video)-[a-f0-9]{12}-[a-z0-9-]{0,40}\.[a-z0-9]{2,4}$/';

    private const PADRAO_UPLOAD = '/^[a-f0-9]{16,64}$/';

    /**
     * Recebe um bloco do arquivo (o navegador envia em sequência). No último bloco valida e grava o arquivo.
     *
     * @return array{ok: bool, http: int, message: string, concluido: bool, arquivo: string}
     */
    public static function receberBloco(int $lojaId, int $produtoId, string $tipo, string $uploadId, string $nome, int $total, int $offset, string $conteudo): array
    {
        $falha = static fn (string $m, int $http = 422): array => ['ok' => false, 'http' => $http, 'message' => $m, 'concluido' => false, 'arquivo' => ''];

        if (! in_array($tipo, ['foto', 'video'], true) || $lojaId <= 0 || $produtoId <= 0 || preg_match(self::PADRAO_UPLOAD, $uploadId) !== 1) {
            return $falha('Requisição de mídia inválida.');
        }

        $extensao = strtolower((string) pathinfo($nome, PATHINFO_EXTENSION));
        $permitidas = $tipo === 'foto' ? self::FOTO_EXT : self::VIDEO_EXT;

        if (! in_array($extensao, $permitidas, true)) {
            return $falha($tipo === 'foto'
                ? 'A foto precisa ser JPG, PNG, WEBP ou BMP.'
                : 'O vídeo precisa ser MP4, MOV, MKV, WMV, WEBM, AVI, 3GP, FLV ou MPEG.');
        }

        $maximo = $tipo === 'foto' ? self::FOTO_MAX_BYTES : self::VIDEO_MAX_BYTES;

        if ($total <= 0 || $total > $maximo) {
            return $falha($tipo === 'foto' ? 'A foto passa de 10 MB (limite da TikTok).' : 'O vídeo passa de 100 MB (limite da TikTok).');
        }

        $tamanhoBloco = strlen($conteudo);

        if ($tamanhoBloco === 0 || $offset < 0 || $offset + $tamanhoBloco > $total) {
            return $falha('Bloco do arquivo inválido.');
        }

        $disco = Storage::disk('local');
        $dir = self::dir($lojaId, $produtoId);
        $disco->makeDirectory($dir);
        $parte = $disco->path($dir.'/'.$uploadId.'.part');

        if ($offset === 0) {
            if ($tipo === 'foto' && count(self::listar($lojaId, $produtoId)['fotos']) >= self::MAX_FOTOS) {
                return $falha('Limite de '.self::MAX_FOTOS.' fotos adicionais por produto.');
            }

            @unlink($parte);
        } elseif (! is_file($parte) || filesize($parte) !== $offset) {
            @unlink($parte);

            return $falha('Envio fora de ordem; escolha o arquivo novamente.', 409);
        }

        if (@file_put_contents($parte, $conteudo, $offset === 0 ? LOCK_EX : FILE_APPEND | LOCK_EX) === false) {
            @unlink($parte);

            return $falha('Não foi possível gravar o arquivo temporário.', 500);
        }

        if ($offset + $tamanhoBloco < $total) {
            return ['ok' => true, 'http' => 200, 'message' => 'OK', 'concluido' => false, 'arquivo' => ''];
        }

        // Último bloco: confere o conteúdo antes de aceitar.
        clearstatcache(true, $parte);

        if ((int) filesize($parte) !== $total) {
            @unlink($parte);

            return $falha('O arquivo chegou incompleto; tente novamente.');
        }

        if ($tipo === 'foto') {
            $erro = self::validarFoto($parte);

            if ($erro !== null) {
                @unlink($parte);

                return $falha($erro);
            }
        } elseif (($anterior = self::listar($lojaId, $produtoId)['video']) !== null) {
            @unlink($anterior['caminho']); // só 1 vídeo por produto: o novo substitui o anterior
            @unlink($disco->path($dir.'/'.self::PASTA_MINIATURAS.'/'.$anterior['arquivo'].'.jpg'));
        }

        $slug = Str::limit(Str::slug((string) pathinfo($nome, PATHINFO_FILENAME)), 40, '');
        $slug = rtrim($slug, '-');
        // O nome começa pelo instante da conclusão (ms): a ordem das fotos na listagem = ordem em que foram anexadas.
        $ordem = substr(str_pad(dechex((int) floor(microtime(true) * 1000)).bin2hex(random_bytes(1)), 12, '0', STR_PAD_LEFT), 0, 12);
        $arquivo = $tipo.'-'.$ordem.'-'.$slug.'.'.$extensao;

        if (! @rename($parte, $disco->path($dir.'/'.$arquivo))) {
            @unlink($parte);

            return $falha('Não foi possível concluir o arquivo temporário.', 500);
        }

        return ['ok' => true, 'http' => 200, 'message' => 'OK', 'concluido' => true, 'arquivo' => $arquivo];
    }

    /**
     * Fotos e vídeo temporários do produto na loja (somente leitura do disco; nada vem do navegador).
     *
     * @return array{fotos: list<array{arquivo: string, nome: string, tamanho: int, caminho: string}>, video: array{arquivo: string, nome: string, tamanho: int, caminho: string}|null}
     */
    public static function listar(int $lojaId, int $produtoId): array
    {
        $resultado = ['fotos' => [], 'video' => null];
        $disco = Storage::disk('local');
        $dir = self::dir($lojaId, $produtoId);

        if (! $disco->exists($dir)) {
            return $resultado;
        }

        $itens = [];

        foreach ($disco->files($dir) as $relativo) {
            $arquivo = basename($relativo);

            if (preg_match(self::PADRAO_ARQUIVO, $arquivo) !== 1 || ! is_file($disco->path($relativo))) {
                continue;
            }

            $caminho = $disco->path($relativo);
            $itens[] = [
                'arquivo' => $arquivo,
                'nome' => preg_replace('/^(foto|video)-[a-f0-9]{12}-/', '', $arquivo) ?? $arquivo,
                'tamanho' => (int) filesize($caminho),
                'caminho' => $caminho,
                'tipo' => str_starts_with($arquivo, 'video-') ? 'video' : 'foto',
            ];
        }

        usort($itens, static fn (array $a, array $b): int => strcmp($a['arquivo'], $b['arquivo']));

        foreach ($itens as $item) {
            $tipo = $item['tipo'];
            unset($item['tipo']);

            if ($tipo === 'video') {
                $resultado['video'] = $item;
            } elseif (count($resultado['fotos']) < self::MAX_FOTOS) {
                $resultado['fotos'][] = $item;
            }
        }

        return $resultado;
    }

    /** Remove um arquivo temporário (o nome precisa ter o padrão gerado aqui; nada de caminhos livres). */
    public static function remover(int $lojaId, int $produtoId, string $arquivo): bool
    {
        if (preg_match(self::PADRAO_ARQUIVO, $arquivo) !== 1) {
            return false;
        }

        $disco = Storage::disk('local');
        $disco->delete(self::dir($lojaId, $produtoId).'/'.self::PASTA_MINIATURAS.'/'.$arquivo.'.jpg');

        return $disco->delete(self::dir($lojaId, $produtoId).'/'.$arquivo);
    }

    // ------------------------------------------------------------------ visualização (miniaturas e arquivo completo)

    /** Caminho absoluto do arquivo temporário (só nomes no padrão gerado aqui) ou null se não existir. */
    public static function caminho(int $lojaId, int $produtoId, string $arquivo): ?string
    {
        if (preg_match(self::PADRAO_ARQUIVO, $arquivo) !== 1) {
            return null;
        }

        $caminho = Storage::disk('local')->path(self::dir($lojaId, $produtoId).'/'.$arquivo);

        return is_file($caminho) ? $caminho : null;
    }

    /**
     * Miniatura quadrada (JPEG pequeno) de uma foto, gerada sob demanda e guardada na pasta temporária do
     * produto (some junto com as mídias). `$chave` identifica a origem (mtime incluso). Null se não der.
     */
    public static function miniaturaFoto(int $lojaId, int $produtoId, string $chave, string $origem, int $lado = 140): ?string
    {
        if (! is_file($origem)) {
            return null;
        }

        $disco = Storage::disk('local');
        $relativo = self::dir($lojaId, $produtoId).'/'.self::PASTA_MINIATURAS.'/'.$chave.'.jpg';
        $destino = $disco->path($relativo);

        if (is_file($destino)) {
            return $destino;
        }

        $info = @getimagesize($origem);

        // Evita estourar a memória em computador fraco com imagens gigantes (≈ 4000x4000 é o teto da TikTok).
        if ($info === false || ($info[0] * $info[1]) > 20_000_000) {
            return null;
        }

        $img = match ((int) $info[2]) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($origem),
            IMAGETYPE_PNG => @imagecreatefrompng($origem),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($origem) : false,
            IMAGETYPE_BMP => function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($origem) : false,
            default => false,
        };

        if (! $img) {
            return null;
        }

        $largura = imagesx($img);
        $altura = imagesy($img);
        $corte = min($largura, $altura);
        $mini = imagecreatetruecolor($lado, $lado);
        imagefill($mini, 0, 0, (int) imagecolorallocate($mini, 255, 255, 255));
        imagecopyresampled($mini, $img, 0, 0, intdiv($largura - $corte, 2), intdiv($altura - $corte, 2), $lado, $lado, $corte, $corte);
        imagedestroy($img);

        $disco->makeDirectory(dirname($relativo));
        $ok = @imagejpeg($mini, $destino, 80);
        imagedestroy($mini);

        return $ok ? $destino : null;
    }

    /** Remove miniaturas antigas de uma origem (mesmo prefixo, mtime diferente). */
    public static function limparMiniaturasAntigas(int $lojaId, int $produtoId, string $prefixo, string $manter): void
    {
        $dir = Storage::disk('local')->path(self::dir($lojaId, $produtoId).'/'.self::PASTA_MINIATURAS);

        foreach (glob($dir.'/'.$prefixo.'-*.jpg') ?: [] as $arquivo) {
            if (basename($arquivo) !== $manter.'.jpg') {
                @unlink($arquivo);
            }
        }
    }

    /** Caminho da capa (miniatura) do vídeo, se já enviada pelo navegador. */
    public static function capaVideo(int $lojaId, int $produtoId, string $arquivo): ?string
    {
        if (preg_match(self::PADRAO_ARQUIVO, $arquivo) !== 1) {
            return null;
        }

        $caminho = Storage::disk('local')->path(self::dir($lojaId, $produtoId).'/'.self::PASTA_MINIATURAS.'/'.$arquivo.'.jpg');

        return is_file($caminho) ? $caminho : null;
    }

    /**
     * Guarda a capa do vídeo (JPEG pequeno gerado no navegador a partir do arquivo escolhido).
     *
     * @return array{ok: bool, message: string}
     */
    public static function salvarCapaVideo(int $lojaId, int $produtoId, string $arquivo, string $jpeg): array
    {
        if (preg_match(self::PADRAO_ARQUIVO, $arquivo) !== 1 || ! str_starts_with($arquivo, 'video-') || self::caminho($lojaId, $produtoId, $arquivo) === null) {
            return ['ok' => false, 'message' => 'Vídeo não encontrado.'];
        }

        $info = $jpeg !== '' && strlen($jpeg) <= 200 * 1024 ? @getimagesizefromstring($jpeg) : false;

        if ($info === false || (int) $info[2] !== IMAGETYPE_JPEG || $info[0] > 400 || $info[1] > 400) {
            return ['ok' => false, 'message' => 'Capa inválida.'];
        }

        $disco = Storage::disk('local');
        $relativo = self::dir($lojaId, $produtoId).'/'.self::PASTA_MINIATURAS.'/'.$arquivo.'.jpg';
        $disco->makeDirectory(dirname($relativo));

        return @file_put_contents($disco->path($relativo), $jpeg, LOCK_EX) === false
            ? ['ok' => false, 'message' => 'Não foi possível gravar a capa.']
            : ['ok' => true, 'message' => 'OK'];
    }

    /** Apaga todas as mídias temporárias do produto. Retorna se havia algo a apagar. */
    public static function excluirTudo(int $lojaId, int $produtoId): bool
    {
        $disco = Storage::disk('local');
        $dir = self::dir($lojaId, $produtoId);
        $havia = $disco->exists($dir) && $disco->files($dir) !== [];

        if ($disco->exists($dir)) {
            $disco->deleteDirectory($dir);
        }

        return $havia;
    }

    /** Apaga temporários esquecidos (aba fechada, envio abandonado, etc.). */
    public static function limparAntigas(int $horas = 12): void
    {
        $disco = Storage::disk('local');

        if (! $disco->exists(self::RAIZ)) {
            return;
        }

        $limite = time() - ($horas * 3600);

        foreach ($disco->allFiles(self::RAIZ) as $relativo) {
            if ($disco->lastModified($relativo) < $limite) {
                $disco->delete($relativo);
            }
        }

        foreach (array_reverse($disco->allDirectories(self::RAIZ)) as $pasta) {
            if ($disco->allFiles($pasta) === [] && $disco->directories($pasta) === []) {
                $disco->deleteDirectory($pasta);
            }
        }
    }

    /** Valida tipo, dimensões e tamanho da foto como a TikTok exige para imagem principal. */
    public static function validarFoto(string $caminho): ?string
    {
        $info = @getimagesize($caminho);

        if ($info === false || ! in_array((int) $info[2], [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP, IMAGETYPE_BMP], true)) {
            return 'A foto precisa ser JPG, PNG, WEBP ou BMP.';
        }

        if ($info[0] < 300 || $info[1] < 300) {
            return 'A foto tem '.$info[0].'x'.$info[1].' px; a TikTok exige no mínimo 300x300.';
        }

        if ($info[0] > 4000 || $info[1] > 4000) {
            return 'A foto tem '.$info[0].'x'.$info[1].' px; a TikTok aceita no máximo 4000x4000.';
        }

        if ((int) filesize($caminho) > self::FOTO_MAX_BYTES) {
            return 'A foto passa de 10 MB (limite da TikTok).';
        }

        return null;
    }

    private static function dir(int $lojaId, int $produtoId): string
    {
        return self::RAIZ.'/'.$lojaId.'/'.$produtoId;
    }
}
