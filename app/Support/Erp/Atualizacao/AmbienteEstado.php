<?php

namespace App\Support\Erp\Atualizacao;

use App\Support\Erp\Database\PendingMigrationsGuard;
use App\Support\Erp\ErpUpdateService;
use App\Support\Erp\Hotfix\HotfixEstado;
use App\Support\Erp\Node\NodeRole;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Estado compartilhado da atualizacao (tabela erp_schema_estado, linha id = 1).
 *
 * O SERVIDOR e a autoridade: so ele escreve a versao do schema aplicada com sucesso e a revisao
 * do HOTFIX. As estacoes apenas leem e, enquanto o codigo local nao bate com o banco,
 * o middleware EnsureAmbienteProtegido bloqueia o uso.
 *
 * Estados: ok | drenando (impede novas operacoes, aguarda as em andamento) |
 *          atualizando (copia/migrate) | falha (ambiente protegido ate recuperacao).
 */
final class AmbienteEstado
{
    public const TABELA = 'erp_schema_estado';

    public const OK = 'ok';

    public const DRENANDO = 'drenando';

    public const ATUALIZANDO = 'atualizando';

    public const FALHA = 'falha';

    /** Sem sinal de vida da drenagem por este tempo, o estado e considerado abandonado. */
    private const DRENAGEM_ABANDONADA_SEGUNDOS = 180;

    private static ?bool $tabela = null;

    /** @var array<string, mixed>|false|null */
    private static array|false|null $memo = null;

    private static float $memoEm = 0.0;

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

    /** Agenda global e sincronizacao so rodam com ambiente liberado. */
    public static function tarefasLiberadas(): bool
    {
        $row = self::ler();
        if ($row === null) {
            return true;
        }

        $estado = (string) ($row['estado'] ?? self::OK);

        return $estado === self::OK || ($estado === self::DRENANDO && self::drenagemAbandonada($row));
    }

    /**
     * Tarefas que ajudam as operacoes em andamento a TERMINAR (ex.: consultar PIX pendente) continuam durante a
     * drenagem; param em atualizando/falha (schema pode estar mudando).
     */
    public static function tarefasDeConclusaoLiberadas(): bool
    {
        $row = self::ler();
        if ($row === null) {
            return true;
        }

        return in_array((string) ($row['estado'] ?? self::OK), [self::OK, self::DRENANDO], true);
    }

    /** true quando o ambiente esta atualizando ou protegido por falha (ha recuperacao pendente). */
    public static function protegido(): bool
    {
        $row = self::ler(true);
        if ($row === null) {
            return false;
        }

        return in_array((string) ($row['estado'] ?? self::OK), [self::ATUALIZANDO, self::FALHA], true);
    }

    public static function versaoLocal(): string
    {
        return trim((string) config('unitec.versao', ''));
    }

    // ----------------------------------------------------------------- bloqueio

    /**
     * Rotas de API que ABREM operacao nova (venda/pedido/OS/cobranca). Durante a drenagem recebem 503 + Retry-After
     * (os apps mantem a fila e reenviam). As demais (login, webhooks, retorno do PDV, travas, fotos/assinatura de OS
     * existente) concluem trabalho que ja existe e seguem liberadas.
     */
    private const API_NOVAS_OPERACOES = [
        'api/v1/mesas/lancamentos',
        'api/v1/forca-vendas/sync/push',
        'api/v1/vendas-internas/sync/push',
        'api/v1/entregas/sync/push',
        'api/v1/forca-vendas/pix',
        'api/v1/unitec-os/ordens',
    ];

    /** true quando a requisicao atual e uma escrita de API que abre operacao nova. */
    public static function apiIniciaNovaOperacao(): bool
    {
        $request = request();
        if (! $request->isMethod('POST')) {
            return false;
        }

        return in_array(trim($request->path(), '/'), self::API_NOVAS_OPERACOES, true);
    }

    /** @return array{codigo: string, titulo: string, mensagem: string} */
    private static function bloqueioDrenando(): array
    {
        return [
            'codigo' => 'drenando',
            'titulo' => 'Atualização do sistema em instantes',
            'mensagem' => 'Novas operações estão pausadas para atualizar o sistema com segurança. '
                .'Aguarde: esta página recarrega sozinha.',
        ];
    }

    /**
     * Decide se esta requisicao deve ser bloqueada.
     *
     * @param  bool  $api  chamadas de app (Mesas/FV): durante a drenagem so as que abrem operacao nova sao barradas
     * @return array{codigo: string, titulo: string, mensagem: string}|null
     */
    public static function bloqueio(?int $userId, bool $api = false): ?array
    {
        $local = self::localEmCurso();
        if ($local !== null) {
            return [
                'codigo' => 'local_incompleto',
                'titulo' => 'Atualizando esta estação…',
                'mensagem' => 'A atualização deste computador está em andamento ou ficou incompleta. '
                    .'O uso fica bloqueado até concluir; se persistir, chame o suporte.',
            ];
        }

        $row = self::ler();
        if ($row === null) {
            return null;
        }

        $estado = (string) ($row['estado'] ?? self::OK);
        $versaoSchema = trim((string) ($row['versao_schema'] ?? ''));
        $versaoLocal = self::versaoLocal();

        if ($estado === self::ATUALIZANDO) {
            return [
                'codigo' => 'atualizando',
                'titulo' => 'Atualizando o sistema…',
                'mensagem' => 'O servidor está atualizando o sistema. Aguarde: esta página recarrega sozinha.',
            ];
        }

        if ($estado === self::FALHA) {
            return [
                'codigo' => 'falha',
                'titulo' => 'Atualização incompleta',
                'mensagem' => 'A última atualização não terminou. O sistema permanece protegido até a recuperação. '
                    .'Peça ao administrador para entrar no servidor e concluir a atualização.',
            ];
        }

        if ($estado === self::DRENANDO) {
            if (self::drenagemAbandonada($row)) {
                return null;
            }
            if ($api) {
                // App/integracao: segue so o que conclui trabalho existente (webhook, retorno, login, travas...).
                return self::apiIniciaNovaOperacao() ? self::bloqueioDrenando() : null;
            }
            if ($userId !== null && in_array($userId, OperacoesEmAndamento::usuariosComOperacao(), true)) {
                return null; // termina o que estava fazendo (operacao no banco ou cupom em andamento)
            }

            return self::bloqueioDrenando();
        }

        if ($versaoSchema === '' || $versaoLocal === '') {
            return null;
        }

        $cmp = AtualizacaoPasta::compareVersions($versaoLocal, $versaoSchema);
        if ($cmp === 0) {
            return null;
        }

        if ($cmp > 0 && NodeRole::servidor()) {
            // Servidor com arquivos novos e banco ainda nao confirmado: tenta confirmar (migrate completo) sem esperar o agendador.
            if (self::promoverSeSchemaOk()) {
                return null;
            }
        }

        if ($cmp < 0) {
            return [
                'codigo' => 'versao_antiga',
                'titulo' => 'Atualizando esta estação…',
                'mensagem' => 'O servidor já está na versão '.$versaoSchema.'. Esta estação será atualizada automaticamente; '
                    .'aguarde, esta página recarrega sozinha.',
            ];
        }

        return [
            'codigo' => 'versao_nova',
            'titulo' => 'Aguardando o servidor',
            'mensagem' => 'Esta instalação ('.$versaoLocal.') está à frente do banco ('.$versaoSchema.'). '
                .'Aguarde o servidor concluir a atualização do banco de dados.',
        ];
    }

    // ---------------------------------------------------------------- transicoes (servidor)

    public static function garantirTabela(): void
    {
        if (self::tabelaExiste() && self::colunasCompletas()) {
            return;
        }

        // Mesmas migrations do fluxo normal (ambas idempotentes): rede de seguranca se o migrate ainda nao rodou.
        foreach (['2026_12_14_220000_create_erp_schema_estado_table.php', '2026_12_14_230000_complete_erp_schema_estado_and_create_cupons_ativos.php'] as $arquivo) {
            $migration = database_path('migrations'.DIRECTORY_SEPARATOR.$arquivo);
            if (is_file($migration)) {
                (require $migration)->up();
            }
        }

        self::$tabela = null;
        self::esquecer();

        if (! self::tabelaExiste() || ! self::colunasCompletas()) {
            throw new \RuntimeException('Não foi possível criar a tabela de estado da atualização.');
        }
    }

    /** Impede novas operacoes (estado "drenando"). */
    public static function iniciarDrenagem(string $versaoAlvo): void
    {
        self::gravar([
            'estado' => self::DRENANDO,
            'versao_alvo' => $versaoAlvo,
            'mensagem' => 'Aguardando conclusão das operações em andamento.',
            'iniciado_em' => now(),
        ]);
    }

    /**
     * Recuperacao de atualizacao interrompida (queda de energia/falha parcial): o ambiente JA esta protegido
     * (atualizando/falha). Nao ha o que drenar — volta direto a "atualizando" sem liberar ninguem.
     */
    public static function retomarAtualizacao(string $versaoAlvo): void
    {
        self::gravar([
            'estado' => self::ATUALIZANDO,
            'versao_alvo' => $versaoAlvo,
            'mensagem' => 'Retomando atualização interrompida.',
        ]);
    }

    /** Versao-alvo registrada quando o ambiente foi protegido (atualizando/falha), ou null. */
    public static function versaoAlvoProtegida(): ?string
    {
        $row = self::ler(true);
        if ($row === null || ! in_array((string) ($row['estado'] ?? self::OK), [self::ATUALIZANDO, self::FALHA], true)) {
            return null;
        }
        $alvo = trim((string) ($row['versao_alvo'] ?? ''));

        return $alvo !== '' ? $alvo : null;
    }

    /**
     * Impede INICIAR operacao nova (abrir caixa, abrir venda) enquanto o ambiente esta drenando, atualizando
     * ou protegido. Chamada pelos eventos creating dos modelos; chamadas de API/console nao sao barradas aqui.
     *
     * @throws \RuntimeException
     */
    public static function garantirNovaOperacao(string $descricao): void
    {
        try {
            if (app()->runningInConsole() || request()->is('api/*')) {
                return;
            }

            $row = self::ler();
            if ($row === null) {
                return;
            }

            $estado = (string) ($row['estado'] ?? self::OK);
            $bloqueia = in_array($estado, [self::ATUALIZANDO, self::FALHA], true)
                || ($estado === self::DRENANDO && ! self::drenagemAbandonada($row));
        } catch (Throwable) {
            return;
        }

        if ($bloqueia) {
            throw new \RuntimeException(
                'Não é possível '.$descricao.' agora: o sistema está sendo atualizado. '
                .'Conclua o que está em andamento e aguarde a atualização terminar.'
            );
        }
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

    public static function batimentoDrenagem(string $mensagem): void
    {
        self::gravar(['mensagem' => mb_substr($mensagem, 0, 480)], false);
    }

    /** Drenagem cancelada antes de alterar arquivos: volta ao normal. */
    public static function cancelarDrenagem(string $mensagem = ''): void
    {
        self::gravar([
            'estado' => self::OK,
            'versao_alvo' => null,
            'mensagem' => $mensagem !== '' ? mb_substr($mensagem, 0, 480) : null,
        ]);
    }

    public static function entrarAtualizando(string $versaoAlvo): void
    {
        self::gravar([
            'estado' => self::ATUALIZANDO,
            'versao_alvo' => $versaoAlvo,
            'mensagem' => 'Aplicando arquivos e banco de dados.',
        ]);
    }

    /** Atualizacao completa no servidor: libera estacoes e agenda. */
    public static function concluir(string $versao): void
    {
        self::gravar(array_merge([
            'estado' => self::OK,
            'versao_schema' => $versao,
            'versao_alvo' => null,
            'mensagem' => null,
        ], self::camposHotfix($versao), self::camposPacote($versao)));
        @unlink(AtualizacaoRetomada::caminho());
    }

    /** Falha parcial: ambiente permanece protegido ate recuperar. */
    public static function falhar(string $mensagem): void
    {
        self::gravar([
            'estado' => self::FALHA,
            'mensagem' => mb_substr($mensagem, 0, 480),
        ]);
    }

    /** Liberacao manual pelo administrador (apos reparo). */
    public static function liberarManual(?string $versao = null): void
    {
        $versao = $versao ?: ErpUpdateService::readInstalledVersion();

        self::gravar(array_merge([
            'estado' => self::OK,
            'versao_schema' => $versao,
            'versao_alvo' => null,
            'mensagem' => null,
        ], self::camposHotfix($versao), self::camposPacote($versao)));
        @unlink(AtualizacaoRetomada::caminho());
    }

    /**
     * Servidor: publica no banco a versao do schema (so se nao ha migration pendente) e o hotfix em vigor.
     * Barato: uma leitura; o resto so quando algo mudou.
     */
    public static function sincronizarServidor(): void
    {
        if (! NodeRole::servidor() || ! self::tabelaExiste() || ! self::colunasCompletas()) {
            return;
        }

        $row = self::ler(true);
        if ($row !== null && ($row['estado'] ?? self::OK) !== self::OK) {
            return; // o atualizador cuida das demais transicoes
        }

        $versao = ErpUpdateService::readInstalledVersion();
        if ($versao === '') {
            return;
        }

        $mudancas = [];
        if ($row === null || trim((string) ($row['versao_schema'] ?? '')) !== $versao) {
            if (! self::schemaCompleto()) {
                return; // nao anuncia versao com migration pendente
            }
            $mudancas['versao_schema'] = $versao;
            $mudancas['estado'] = self::OK;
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
     * @return array{revisao: int, id: ?string, sha256: ?string}|null null = estado do servidor indisponivel/em atualizacao
     */
    public static function hotfixDoServidor(string $versaoLocal): ?array
    {
        $row = self::ler(true);
        if ($row === null || ($row['estado'] ?? self::OK) !== self::OK) {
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

    // ----------------------------------------------------------- marcador local

    public static function marcadorLocalPath(): string
    {
        return storage_path('framework'.DIRECTORY_SEPARATOR.'atualizacao-em-curso.json');
    }

    public static function marcarLocalEmCurso(string $versaoAlvo): void
    {
        File::ensureDirectoryExists(dirname(self::marcadorLocalPath()));
        File::put(self::marcadorLocalPath(), json_encode([
            'versao_alvo' => $versaoAlvo,
            'papel' => NodeRole::role(),
            'em' => now()->toIso8601String(),
        ], JSON_UNESCAPED_SLASHES));
    }

    public static function limparLocalEmCurso(): void
    {
        @unlink(self::marcadorLocalPath());
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function localEmCurso(): ?array
    {
        $path = self::marcadorLocalPath();
        if (! is_file($path)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($path), true);

        return is_array($data) ? $data : ['versao_alvo' => null];
    }

    // ----------------------------------------------------------------- internos

    /**
     * @param  array<string, mixed>  $campos
     */
    private static function gravar(array $campos, bool $esquecerMemo = true): void
    {
        DB::table(self::TABELA)->insertOrIgnore([
            'id' => 1,
            'estado' => self::OK,
            'atualizado_em' => now(),
        ]);

        $campos['atualizado_em'] = now();
        $campos['node_id'] = self::nodeId();

        DB::table(self::TABELA)->where('id', 1)->update($campos);

        if ($esquecerMemo) {
            self::$memo = null;
            self::$memoEm = 0.0;
        }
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

    /**
     * Drenagem sem sinal de vida (atualizador morreu antes de tocar nos arquivos): nao prende o ambiente.
     *
     * @param  array<string, mixed>  $row
     */
    private static function drenagemAbandonada(array $row): bool
    {
        $em = strtotime((string) ($row['atualizado_em'] ?? '')) ?: 0;

        return $em > 0 && (time() - $em) > self::DRENAGEM_ABANDONADA_SEGUNDOS;
    }

    private static ?bool $colunasOk = null;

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
            if (! Schema::hasTable(CupomAtivo::TABELA)) {
                return false;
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

    /** Servidor com arquivos novos: confirma o banco e publica a versao (no maximo a cada 20 s). */
    private static function promoverSeSchemaOk(): bool
    {
        try {
            if (! Cache::add('erp.ambiente.promover', 1, 20)) {
                return false;
            }
            self::sincronizarServidor();
            $row = self::ler(true);

            return $row !== null
                && ($row['estado'] ?? self::OK) === self::OK
                && trim((string) ($row['versao_schema'] ?? '')) === self::versaoLocal();
        } catch (Throwable) {
            return false;
        }
    }

    private static function nodeId(): string
    {
        return mb_substr(strtolower((string) gethostname()).':'.NodeRole::role(), 0, 64);
    }
}
