<?php

namespace App\Support\Erp\Atualizacao;

use App\Support\Erp\Database\PendingMigrationsGuard;
use App\Support\Erp\ErpUpdateService;
use App\Support\Erp\Hotfix\HotfixEstado;
use App\Support\Erp\Node\NodeRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * O que o SERVIDOR publica para as estacoes (tabela erp_schema_estado, linha id = 1): versao aplicada com
 * sucesso (banco ja migrado), revisao do HOTFIX e assinatura do pacote exato (SHA256/tamanho/token).
 *
 * So o servidor escreve; a estacao so le e acompanha. Nao existe estado de bloqueio: a coluna "estado"
 * permanece apenas por compatibilidade (valores antigos drenando/atualizando/falha sao ignorados).
 */
final class AmbienteEstado
{
    public const TABELA = 'erp_schema_estado';

    public const OK = 'ok';

    private static ?bool $tabela = null;

    /** @var array<string, mixed>|false|null */
    private static array|false|null $memo = null;

    private static float $memoEm = 0.0;

    private static ?bool $colunasOk = null;

    // ------------------------------------------------------------------ leitura

    public static function tabelaExiste(): bool
    {
        if (self::$tabela === true) {
            return true;
        }

        try {
            return self::$tabela = Schema::hasTable(self::TABELA);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * @return array<string, mixed>|null null = sem tabela/linha (comportamento legado: nao bloqueia)
     */
    public static function ler(bool $fresh = false): ?array
    {
        if (! $fresh && self::$memo !== null && (microtime(true) - self::$memoEm) < 3.0) {
            return self::$memo ?: null;
        }

        try {
            if (! self::tabelaExiste()) {
                self::$memo = false;
                self::$memoEm = microtime(true);

                return null;
            }

            $row = DB::table(self::TABELA)->where('id', 1)->first();
            self::$memo = $row !== null ? (array) $row : false;
        } catch (Throwable) {
            // Banco inacessivel: nao inventa estado; o resto do ERP ja reporta a falha de conexao.
            self::$memo = false;
        }

        self::$memoEm = microtime(true);

        return self::$memo ?: null;
    }

    public static function esquecer(): void
    {
        self::$memo = null;
        self::$memoEm = 0.0;
        self::$tabela = null;
        self::$colunasOk = null;
    }

    public static function versaoLocal(): string
    {
        return trim((string) config('unitec.versao', ''));
    }

    // ----------------------------------------------------------------- bloqueio

    /**
     * Unica incompatibilidade real tratada aqui: ESTACAO com codigo mais antigo que a versao que o servidor ja
     * aplicou no banco compartilhado. Servidor e PC unico nunca bloqueiam (nem consultam o banco).
     *
     * @return array{codigo: string, titulo: string, mensagem: string}|null
     */
    public static function bloqueio(): ?array
    {
        if (! NodeRole::estacao()) {
            return null;
        }

        $row = self::ler();
        if ($row === null) {
            return null;
        }

        $versaoSchema = trim((string) ($row['versao_schema'] ?? ''));
        $versaoLocal = self::versaoLocal();
        if ($versaoSchema === '' || $versaoLocal === '') {
            return null;
        }

        if (AtualizacaoPasta::compareVersions($versaoLocal, $versaoSchema) >= 0) {
            return null;
        }

        return [
            'codigo' => 'versao_antiga',
            'titulo' => 'Atualizando esta estação…',
            'mensagem' => 'O servidor já está na versão '.$versaoSchema.'. Esta estação será atualizada automaticamente; '
                .'aguarde, esta página recarrega sozinha.',
        ];
    }

    // ----------------------------------------------------- pacote exato do servidor

    public static function pacoteDiretorio(?string $appPath = null): string
    {
        $sub = 'app'.DIRECTORY_SEPARATOR.'private'.DIRECTORY_SEPARATOR.'updates'.DIRECTORY_SEPARATOR.'pacote-servidor';

        return $appPath
            ? rtrim($appPath, '\\/').DIRECTORY_SEPARATOR.'storage'.DIRECTORY_SEPARATOR.$sub
            : storage_path($sub);
    }

    public static function pacoteCaminho(string $versao, ?string $appPath = null): string
    {
        $seguro = preg_replace('/[^0-9A-Za-z._-]/', '', $versao) ?: 'x';

        return self::pacoteDiretorio($appPath).DIRECTORY_SEPARATOR.'Unitec-ERP-Update-'.$seguro.'.zip';
    }

    /**
     * ZIP exato retido pelo servico ao baixar/extrair a versao (com .json de integridade gravado la).
     * Devolve a assinatura somente se o arquivo existe com o tamanho registrado.
     *
     * @return array{versao: string, sha256: string, size: int}|null
     */
    public static function pacoteRetido(string $versao, ?string $appPath = null): ?array
    {
        $zip = self::pacoteCaminho($versao, $appPath);
        $meta = $zip.'.json';
        if (! is_file($zip) || ! is_file($meta)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($meta), true);
        if (! is_array($data)
            || trim((string) ($data['versao'] ?? '')) !== $versao
            || ! preg_match('/^[a-f0-9]{64}$/', strtolower((string) ($data['sha256'] ?? '')))
            || (int) ($data['size'] ?? 0) <= 1024
            || (int) ($data['size'] ?? 0) !== (int) @filesize($zip)) {
            return null;
        }

        return ['versao' => $versao, 'sha256' => strtolower((string) $data['sha256']), 'size' => (int) $data['size']];
    }

    /**
     * Campos do pacote exato aplicado neste servidor (token novo por versao). Sem ZIP retido = nulos
     * (a estacao cai no canal oficial quando ele ainda esta nesta versao).
     *
     * @return array<string, mixed>
     */
    private static function camposPacote(string $versao): array
    {
        $pacote = self::pacoteRetido($versao);
        if ($pacote === null) {
            return ['pacote_versao' => null, 'pacote_sha256' => null, 'pacote_size' => null, 'pacote_token' => null];
        }

        return [
            'pacote_versao' => $versao,
            'pacote_sha256' => $pacote['sha256'],
            'pacote_size' => $pacote['size'],
            'pacote_token' => bin2hex(random_bytes(24)),
        ];
    }

    // ---------------------------------------------------------- publicacao (servidor)

    /** Atualizacao completa no servidor (arquivos + banco + runtime): publica a versao para as estacoes. */
    public static function concluir(string $versao): void
    {
        if (! self::tabelaExiste() || ! self::colunasCompletas()) {
            return;
        }

        self::gravar(array_merge([
            'estado' => self::OK,
            'versao_schema' => $versao,
            'versao_alvo' => null,
            'mensagem' => null,
        ], self::camposHotfix($versao), self::camposPacote($versao)));
    }

    /**
     * Servidor: publica no banco a versao (so se nao ha migration pendente), o pacote exato e o hotfix em vigor.
     * Barato: uma leitura por minuto; so grava quando algo mudou. Tambem limpa estado antigo (drenando/falha).
     */
    public static function sincronizarServidor(): void
    {
        if (! NodeRole::servidor() || ! self::tabelaExiste() || ! self::colunasCompletas()) {
            return;
        }

        $row = self::ler(true);
        $versao = ErpUpdateService::readInstalledVersion();
        if ($versao === '') {
            return;
        }

        $mudancas = [];
        $estadoAntigo = $row !== null && (string) ($row['estado'] ?? self::OK) !== self::OK;
        if ($row === null || trim((string) ($row['versao_schema'] ?? '')) !== $versao || $estadoAntigo) {
            if (! self::schemaCompleto()) {
                return; // nao anuncia versao com migration pendente
            }
            $mudancas = ['versao_schema' => $versao, 'estado' => self::OK, 'versao_alvo' => null, 'mensagem' => null];
        }

        // Pacote exato desta versao (se o servico reteve o ZIP): publica uma vez por versao.
        if ($row === null || trim((string) ($row['pacote_versao'] ?? '')) !== $versao || ($row['pacote_token'] ?? '') === '') {
            $pacote = self::camposPacote($versao);
            if ($pacote['pacote_versao'] !== null || trim((string) ($row['pacote_versao'] ?? '')) !== '') {
                $mudancas = array_merge($mudancas, $pacote);
            }
        }

        $hotfix = self::camposHotfix($versao);
        foreach ($hotfix as $coluna => $valor) {
            if (($row[$coluna] ?? null) !== $valor) {
                $mudancas = array_merge($mudancas, $hotfix);
                break;
            }
        }

        if ($mudancas !== []) {
            self::gravar($mudancas);
        }
    }

    /**
     * Estacao: hotfix que o servidor tem em vigor para a versao instalada.
     *
     * @return array{revisao: int, id: ?string, sha256: ?string}|null null = servidor ainda nao publicou esta versao
     */
    public static function hotfixDoServidor(string $versaoLocal): ?array
    {
        $row = self::ler(true);
        if ($row === null) {
            return null;
        }
        if (trim((string) ($row['versao_schema'] ?? '')) !== $versaoLocal) {
            return null;
        }

        $base = (string) ($row['hotfix_versao_base'] ?? '');
        $revisao = (int) ($row['hotfix_revisao'] ?? 0);
        if ($base !== $versaoLocal || $revisao < 1) {
            return ['revisao' => 0, 'id' => null, 'sha256' => null];
        }

        return [
            'revisao' => $revisao,
            'id' => (($row['hotfix_id'] ?? '') !== '') ? (string) $row['hotfix_id'] : null,
            'sha256' => (($row['hotfix_sha256'] ?? '') !== '') ? (string) $row['hotfix_sha256'] : null,
        ];
    }

    // ----------------------------------------------------------------- internos

    /**
     * @param  array<string, mixed>  $campos
     */
    private static function gravar(array $campos): void
    {
        DB::table(self::TABELA)->insertOrIgnore([
            'id' => 1,
            'estado' => self::OK,
            'atualizado_em' => now(),
        ]);

        $campos['atualizado_em'] = now();
        $campos['node_id'] = self::nodeId();

        DB::table(self::TABELA)->where('id', 1)->update($campos);

        self::$memo = null;
        self::$memoEm = 0.0;
    }

    /**
     * @return array<string, mixed>
     */
    private static function camposHotfix(string $versao): array
    {
        $estado = HotfixEstado::ler();
        $revisao = (int) ($estado['revisao'] ?? 0);
        $ativo = $revisao >= 1 && ($estado['versao_base'] ?? null) === $versao;

        return [
            'hotfix_versao_base' => $ativo ? $versao : null,
            'hotfix_revisao' => $ativo ? $revisao : null,
            'hotfix_id' => $ativo ? ((string) ($estado['id'] ?? '') ?: null) : null,
            'hotfix_sha256' => $ativo ? ((string) ($estado['sha256_pacote'] ?? '') ?: null) : null,
        ];
    }

    private static function colunasCompletas(): bool
    {
        if (self::$colunasOk === true) {
            return true;
        }

        try {
            foreach (['pacote_sha256', 'pacote_token'] as $coluna) {
                if (! Schema::hasColumn(self::TABELA, $coluna)) {
                    return false;
                }
            }

            return self::$colunasOk = true;
        } catch (Throwable) {
            return false;
        }
    }

    private static function schemaCompleto(): bool
    {
        try {
            return (bool) (new PendingMigrationsGuard)->check(true)['ok'];
        } catch (Throwable) {
            return false;
        }
    }

    private static function nodeId(): string
    {
        return mb_substr(strtolower((string) gethostname()).':'.NodeRole::role(), 0, 64);
    }
}
