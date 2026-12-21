<?php

namespace App\Support\Erp\WhatsApp;

use App\Models\Empresa;
use App\Support\Erp\Node\NodeRole;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * Atualiza código + dependências do gateway WhatsApp a partir de gateway-deps.zip (instalador e UPDATE).
 *
 *  1. confere manifesto e SHA256;
 *  2. Node >= 20, exceto 21;
 *  3. backup de sessões e do código vivo (sem apagar sessões);
 *  4. testa o par novo (index.js incoming + node_modules) em porta livre, sessões vazias;
 *  5. para o processo antigo, troca código e node_modules juntos, sobe o novo;
 *  6. só marca atualizado se /health reportar o Baileys esperado;
 *  7. falha: rollback completo (código + node_modules + sessões sem creds).
 */
final class GatewayDepsUpgrader
{
    public const MANIFESTO = 'gateway-deps.json';

    public const NODE_FALLBACK_VERSAO = '20.19.2';

    public const NODE_FALLBACK_URL = 'https://nodejs.org/dist/v20.19.2/node-v20.19.2-win-x64.zip';

    public const NODE_FALLBACK_SHA256 = '8735c9940b97548f6d9d4dda7cf5fd4471c062f15f44c2b890c9b0b430460feb';

    private const ESPERA_APOS_FALHA_SEGUNDOS = 6 * 3600;

    private const ESPACO_MINIMO_BYTES = 450 * 1024 * 1024;

    private const BACKUPS_MANTIDOS = 2;

    private const ESPERA_SESSAO_SEGUNDOS = 90;

    private const ESPERA_SERVICO_SEGUNDOS = 30;

    private const MARCA_TROCA = 'gateway-troca-em-andamento.json';

    private const TENTATIVAS_RENAME = 6;

    /** @var array<string, mixed> */
    private array $opcoes;

    private string $backupAtual = '';

    /** @var array<string, string> arquivo do .incoming usado nesta execução => sha256 */
    private array $incomingUsado = [];

    /**
     * @param  array<string, mixed>  $opcoes  Sobrescritas (testes/sandbox): gatewayRoot, whatsappRoot, nodeExecutable,
     *                                         stop, start, isHealthy, sessionStatus (callables), esperaSessao, esperaServico
     */
    public function __construct(
        private readonly WhatsAppGatewayManager $manager,
        array $opcoes = [],
    ) {
        $this->opcoes = $opcoes;
    }

    // ------------------------------------------------------------------ API

    /**
     * @return array{resultado: string, mensagem: string}
     */
    public function executar(bool $forcar = false, bool $apenasVerificar = false): array
    {
        $this->garantirPasta($this->whatsappRoot());
        $lock = @fopen($this->whatsappRoot().DIRECTORY_SEPARATOR.'gateway-upgrade.lock', 'c');

        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            return $this->resultado('em_andamento', 'Outra atualização do gateway WhatsApp já está em andamento.');
        }

        try {
            return $this->executarComLock($forcar, $apenasVerificar);
        } catch (\Throwable $e) {
            $this->log('Erro', $e->getMessage());

            return $this->resultado('erro', $e->getMessage());
        } finally {
            $this->limparStaging();
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Pendente = há manifesto e o disco/incoming ainda não conferem com o pacote.
     */
    public function pendente(): bool
    {
        try {
            $manifesto = $this->lerManifesto();

            if ($manifesto === null) {
                return false;
            }

            if ($this->temIncoming()) {
                return true;
            }

            return $this->versaoBaileys($this->gatewayRoot().DIRECTORY_SEPARATOR.'node_modules') !== $manifesto['baileys'];
        } catch (\Throwable) {
            return false;
        }
    }

    public static function nodeCompativel(string $saida, string $minima = '20.0.0'): bool
    {
        if (preg_match('/v?(\d+)\.(\d+)\.(\d+)/', trim($saida), $m) !== 1) {
            return false;
        }

        $maior = (int) $m[1];

        // lru-cache 11 (dependencia do Baileys 7) declara "20 || >=22": Node 21 nao e suportado.
        if ($maior === 21) {
            return false;
        }

        return version_compare($m[1].'.'.$m[2].'.'.$m[3], $minima, '>=');
    }

    public static function entradaZipSegura(string $nome): bool
    {
        $nome = str_replace('\\', '/', $nome);

        return $nome !== ''
            && str_starts_with($nome, 'node_modules/')
            && ! str_starts_with($nome, '/')
            && preg_match('/^[A-Za-z]:/', $nome) !== 1
            && ! in_array('..', explode('/', $nome), true)
            && ! str_contains($nome, "\0");
    }

    // ------------------------------------------------------------ fluxo

    /**
     * @return array{resultado: string, mensagem: string}
     */
    private function executarComLock(bool $forcar, bool $apenasVerificar): array
    {
        if (! $apenasVerificar) {
            $this->recuperarTrocaInterrompida();
        }

        $manifesto = $this->lerManifesto();

        if ($manifesto === null) {
            return $this->resultado('sem_pacote', 'Pacote sem gateway-deps.json; nada a atualizar.');
        }

        $nodeModules = $this->gatewayRoot().DIRECTORY_SEPARATOR.'node_modules';
        $instalada = $this->versaoBaileys($nodeModules);
        $config = $this->configGateway();

        if ($instalada === $manifesto['baileys'] && ! $this->temIncoming() && ! $forcar) {
            if ($apenasVerificar) {
                return $this->resultado('pronto', 'Disco já está no Baileys '.$instalada.'.');
            }

            $erro = $this->confirmarVersaoExecutada($manifesto, $config, []);

            if ($erro === null) {
                $this->registrarSucesso($manifesto, executado: true);

                return $this->resultado('atualizado', 'Gateway WhatsApp já executa o Baileys '.$instalada.'.');
            }

            return $this->falhar($manifesto, 'execucao_divergente', $erro, registrar: true);
        }

        $estado = $this->lerEstado();

        if ($this->deveEsperarBackoff($estado, $manifesto, $forcar, $apenasVerificar)) {
            return $this->resultado('aguardando', 'Última tentativa falhou ('.($estado['falha']['motivo'] ?? '').'); nova tentativa em até 6 horas (--force para tentar agora).');
        }

        $zip = $this->gatewayRoot().DIRECTORY_SEPARATOR.$manifesto['zip'];

        if (! is_file($zip) || (int) filesize($zip) !== $manifesto['zip_size']
            || hash_file('sha256', $zip) !== $manifesto['zip_sha256']) {
            return $this->falhar($manifesto, 'recusado', 'gateway-deps.zip ausente, incompleto ou com SHA256 divergente; gateway mantido.', registrar: ! $apenasVerificar);
        }

        $this->log('Inicio', 'instalada='.($instalada ?: 'nenhuma').' pacote='.$manifesto['baileys']);

        $node = $this->garantirNode($manifesto, $apenasVerificar);

        if (! $node['ok']) {
            return $this->falhar($manifesto, 'node_incompativel', $node['mensagem'], registrar: ! $apenasVerificar);
        }

        $livre = array_key_exists('espacoLivre', $this->opcoes)
            ? $this->opcoes['espacoLivre']
            : @disk_free_space($this->gatewayRoot());

        if ($livre !== false && $livre !== null && (int) $livre < self::ESPACO_MINIMO_BYTES) {
            return $this->falhar($manifesto, 'sem_espaco', 'Espaço em disco insuficiente para atualizar o gateway ('.round(((int) $livre) / 1048576).' MB livres).', registrar: ! $apenasVerificar);
        }

        if ($apenasVerificar) {
            return $this->resultado('pronto', 'Verificações ok (Node '.$node['versao'].'); atualização pode ser aplicada.');
        }

        $executando = $this->gatewayAtivo($config['port']);
        $sessoes = $this->sessoesComCredenciais();
        $conectadasAntes = [];

        if ($executando) {
            foreach ($sessoes as $id) {
                if ($this->statusSessao($config, $id) === WhatsAppConfig::STATUS_CONECTADO) {
                    $conectadasAntes[] = $id;
                }
            }
        }

        $this->backupAtual = $this->criarBackup($instalada);
        $this->log('Backup', $this->backupAtual.' sessoes='.implode(',', $sessoes).' conectadas='.implode(',', $conectadasAntes));

        try {
            $this->prepararStaging($zip, $manifesto);
            $this->testarGatewayNovo($node['executavel'], $manifesto);
        } catch (\Throwable $e) {
            return $this->falhar($manifesto, 'validacao_falhou', $e->getMessage());
        }

        if ($executando) {
            $this->parar($config['port']);

            if ($this->gatewayAtivo($config['port'], tentativas: 3)) {
                $this->log('Adiado', 'gateway antigo continua ativo; codigo vivo e node_modules nao foram alterados');

                return $this->resultado('adiado', 'Não foi possível parar o gateway em execução; a atualização será retomada no próximo início (sem espera de 6 horas).');
            }
        }

        try {
            $this->gravarMarcaTroca();
            $this->trocarCodigoENodeModules();
        } catch (\Throwable $e) {
            $this->reverter($config, $executando, $sessoes);

            return $this->falhar($manifesto, 'troca_falhou', $e->getMessage());
        }

        $erro = $this->iniciarEVerificar($config, $conectadasAntes, $manifesto);

        if ($erro !== null) {
            $this->log('Falha', $erro.' — revertendo');
            $this->reverter($config, $executando, $sessoes);

            return $this->falhar($manifesto, 'revertido', $erro);
        }

        $this->limparMarcaTroca();
        $this->limparIncoming();
        $this->registrarSucesso($manifesto, executado: true);
        $this->limparBackupsAntigos();

        return $this->resultado('atualizado', 'Gateway WhatsApp executando Baileys '.$manifesto['baileys'].' (sessões preservadas).');
    }

    // --------------------------------------------------------- manifesto

    /**
     * @return array{baileys: string, node_min: string, zip: string, zip_sha256: string, zip_size: int}|null
     */
    private function lerManifesto(): ?array
    {
        $path = $this->gatewayRoot().DIRECTORY_SEPARATOR.self::MANIFESTO;

        if (! is_file($path)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($path), true);

        if (! is_array($data) || ($data['tipo'] ?? null) !== 'unitec-gateway-deps') {
            throw new \RuntimeException('gateway-deps.json inválido.');
        }

        $zip = (string) ($data['zip'] ?? '');
        $sha = strtolower((string) ($data['zip_sha256'] ?? ''));
        $baileys = (string) ($data['baileys'] ?? '');

        if ($zip !== basename($zip) || $zip === '' || preg_match('/^[a-f0-9]{64}$/', $sha) !== 1
            || preg_match('/^\d+\.\d+\.\d+$/', $baileys) !== 1 || (int) ($data['zip_size'] ?? 0) <= 0) {
            throw new \RuntimeException('gateway-deps.json com campos inválidos.');
        }

        return [
            'baileys' => $baileys,
            'node_min' => preg_match('/^\d+\.\d+\.\d+$/', (string) ($data['node_min'] ?? '')) === 1 ? (string) $data['node_min'] : '20.0.0',
            'zip' => $zip,
            'zip_sha256' => $sha,
            'zip_size' => (int) $data['zip_size'],
        ];
    }

    private function versaoBaileys(string $nodeModules): ?string
    {
        $pkg = $nodeModules.DIRECTORY_SEPARATOR.'@whiskeysockets'.DIRECTORY_SEPARATOR.'baileys'.DIRECTORY_SEPARATOR.'package.json';

        if (! is_file($pkg)) {
            return null;
        }

        $data = json_decode((string) file_get_contents($pkg), true);

        return is_array($data) && isset($data['version']) ? (string) $data['version'] : null;
    }

    // -------------------------------------------------------------- Node

    /**
     * @param  array{node_min: string}  $manifesto
     * @return array{ok: bool, mensagem: string, executavel?: string, versao?: string}
     */
    private function garantirNode(array $manifesto, bool $apenasVerificar): array
    {
        $executavel = $this->nodeExecutavel();
        $saida = $executavel !== null ? $this->versaoNode($executavel) : null;

        if ($saida !== null && self::nodeCompativel($saida, $manifesto['node_min'])) {
            return ['ok' => true, 'mensagem' => '', 'executavel' => $executavel, 'versao' => trim($saida)];
        }

        $motivo = $executavel === null
            ? 'Node.js não encontrado'
            : 'Node.js '.trim((string) $saida).' incompatível (Baileys exige >= '.$manifesto['node_min'].', exceto 21)';

        if ($apenasVerificar || PHP_OS_FAMILY !== 'Windows' || ($this->opcoes['semInstalarNode'] ?? false)) {
            return ['ok' => false, 'mensagem' => $motivo.'.'];
        }

        $this->log('Node', $motivo.'; instalando Node '.self::NODE_FALLBACK_VERSAO.' em tools\\node');
        $novo = $this->instalarNodeFallback();

        if ($novo === null) {
            return ['ok' => false, 'mensagem' => $motivo.'; não foi possível instalar o Node '.self::NODE_FALLBACK_VERSAO.' (sem internet ou download recusado).'];
        }

        $versao = $this->versaoNode($novo);

        if ($versao === null || ! self::nodeCompativel($versao, $manifesto['node_min'])) {
            return ['ok' => false, 'mensagem' => $motivo.'; o Node instalado não respondeu corretamente.'];
        }

        $this->gravarNodeNaConfig($novo);

        return ['ok' => true, 'mensagem' => '', 'executavel' => $novo, 'versao' => trim($versao)];
    }

    private function nodeExecutavel(): ?string
    {
        $forcado = $this->opcoes['nodeExecutable'] ?? null;

        return is_string($forcado) && $forcado !== '' ? $forcado : $this->manager->nodeExecutable();
    }

    private function versaoNode(string $executavel): ?string
    {
        try {
            $p = new Process([$executavel, '-v']);
            $p->setTimeout(15);
            $p->run();

            return $p->isSuccessful() ? trim($p->getOutput()) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function instalarNodeFallback(): ?string
    {
        $destinoRaiz = (string) ($this->opcoes['nodeDestino'] ?? base_path('tools'.DIRECTORY_SEPARATOR.'node'));
        $pasta = $destinoRaiz.DIRECTORY_SEPARATOR.'node-v'.self::NODE_FALLBACK_VERSAO.'-win-x64';
        $exe = $pasta.DIRECTORY_SEPARATOR.'node.exe';

        if (is_file($exe)) {
            return $exe;
        }

        $tmpZip = $this->whatsappRoot().DIRECTORY_SEPARATOR.'node-download.zip';

        try {
            $this->garantirPasta($destinoRaiz);
            @unlink($tmpZip);
            $resposta = Http::timeout(300)->connectTimeout(15)->withOptions(['sink' => $tmpZip])->get(self::NODE_FALLBACK_URL);

            if (! $resposta->successful() || ! is_file($tmpZip) || hash_file('sha256', $tmpZip) !== self::NODE_FALLBACK_SHA256) {
                $this->log('Node', 'download recusado (HTTP '.$resposta->status().' ou SHA256 divergente)');

                return null;
            }

            $zip = new ZipArchive;

            if ($zip->open($tmpZip) !== true) {
                return null;
            }

            $parcial = $destinoRaiz.DIRECTORY_SEPARATOR.'.node-parcial';
            File::deleteDirectory($parcial);

            for ($i = 0; $i < $zip->numFiles; $i++) {
                $nome = str_replace('\\', '/', (string) $zip->getNameIndex($i));

                if (str_contains($nome, '..') || str_starts_with($nome, '/') || preg_match('/^[A-Za-z]:/', $nome) === 1) {
                    $zip->close();
                    File::deleteDirectory($parcial);

                    return null;
                }
            }

            $zip->extractTo($parcial);
            $zip->close();
            $extraida = $parcial.DIRECTORY_SEPARATOR.'node-v'.self::NODE_FALLBACK_VERSAO.'-win-x64';

            if (! is_file($extraida.DIRECTORY_SEPARATOR.'node.exe') || ! $this->renomear($extraida, $pasta)) {
                File::deleteDirectory($parcial);

                return null;
            }

            File::deleteDirectory($parcial);

            return is_file($exe) ? $exe : null;
        } catch (\Throwable $e) {
            $this->log('Node', 'falha ao instalar: '.$e->getMessage());

            return null;
        } finally {
            @unlink($tmpZip);
        }
    }

    private function gravarNodeNaConfig(string $executavel): void
    {
        $path = (string) ($this->opcoes['configPath'] ?? $this->manager->configPath());

        if (! is_file($path)) {
            return;
        }

        $raw = json_decode((string) file_get_contents($path), true);

        if (! is_array($raw)) {
            return;
        }

        $raw['nodeExecutable'] = $executavel;
        file_put_contents($path, json_encode($raw, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    // ------------------------------------------------------------ backup

    private function criarBackup(?string $versaoAtual): string
    {
        $dir = $this->whatsappRoot().DIRECTORY_SEPARATOR.'gateway-backups'.DIRECTORY_SEPARATOR
            .date('Ymd-His').'-baileys-'.($versaoAtual ?: 'nenhum');
        $this->garantirPasta($dir);

        $sessoes = $this->sessionsPath();

        if (is_dir($sessoes)) {
            File::copyDirectory($sessoes, $dir.DIRECTORY_SEPARATOR.'sessions');

            if ($this->contarArquivos($sessoes) !== $this->contarArquivos($dir.DIRECTORY_SEPARATOR.'sessions')) {
                throw new \RuntimeException('Backup das sessões incompleto; atualização cancelada.');
            }
        }

        foreach (['index.js', 'package.json', 'package-lock.json'] as $arquivo) {
            $origem = $this->gatewayRoot().DIRECTORY_SEPARATOR.$arquivo;

            if (is_file($origem) && ! @copy($origem, $dir.DIRECTORY_SEPARATOR.$arquivo)) {
                throw new \RuntimeException('Falha ao copiar '.$arquivo.' para o backup.');
            }
        }

        file_put_contents($dir.DIRECTORY_SEPARATOR.'backup.json', json_encode([
            'baileys_anterior' => $versaoAtual,
            'criado_em' => date('c'),
        ], JSON_PRETTY_PRINT));

        return $dir;
    }

    private function limparBackupsAntigos(): void
    {
        try {
            $dirs = glob($this->whatsappRoot().DIRECTORY_SEPARATOR.'gateway-backups'.DIRECTORY_SEPARATOR.'*', GLOB_ONLYDIR) ?: [];
            rsort($dirs);

            foreach (array_slice($dirs, self::BACKUPS_MANTIDOS) as $antigo) {
                File::deleteDirectory($antigo);
            }
        } catch (\Throwable) {
        }
    }

    // ----------------------------------------------------------- staging

    private function stagingDir(): string
    {
        return $this->gatewayRoot().DIRECTORY_SEPARATOR.'.stg';
    }

    /**
     * @param  array{baileys: string}  $manifesto
     */
    private function prepararStaging(string $zipPath, array $manifesto): void
    {
        $staging = $this->stagingDir();
        File::deleteDirectory($staging);
        $this->garantirPasta($staging);

        $zip = new ZipArchive;

        if ($zip->open($zipPath) !== true) {
            throw new \RuntimeException('Não foi possível abrir gateway-deps.zip.');
        }

        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $nome = (string) $zip->getNameIndex($i);

                if (! self::entradaZipSegura($nome)) {
                    throw new \RuntimeException('Entrada insegura no gateway-deps.zip: '.$nome);
                }
            }

            if (! $zip->extractTo($staging)) {
                throw new \RuntimeException('Falha ao extrair gateway-deps.zip.');
            }
        } finally {
            $zip->close();
        }

        $nm = $staging.DIRECTORY_SEPARATOR.'node_modules';

        if ($this->versaoBaileys($nm) !== $manifesto['baileys']) {
            throw new \RuntimeException('Baileys extraído não confere com o manifesto ('.$manifesto['baileys'].').');
        }

        foreach (GatewayUpdateLayout::CODIGO_VIVO as $arquivo) {
            $origem = $this->arquivoCodigoNovo($arquivo);

            if (! is_file($origem)) {
                if ($arquivo === 'package-lock.json') {
                    continue;
                }

                throw new \RuntimeException('Arquivo '.$arquivo.' ausente para o teste do gateway.');
            }

            if (! @copy($origem, $staging.DIRECTORY_SEPARATOR.$arquivo)) {
                throw new \RuntimeException('Falha ao preparar '.$arquivo.' para o teste.');
            }

            if (dirname($origem) === $this->incomingDir()) {
                $this->incomingUsado[$arquivo] = (string) hash_file('sha256', $origem);
            }
        }
    }

    /**
     * Sobe o index.js NOVO com o node_modules novo numa porta livre, com sessoes VAZIAS, e espera /health.
     *
     * @param  array{baileys: string}  $manifesto
     */
    private function testarGatewayNovo(string $node, array $manifesto): void
    {
        if ($this->opcoes['pularTeste'] ?? false) {
            $this->log('Teste', 'pulado (opção de teste)');

            return;
        }

        $staging = $this->stagingDir();
        $porta = $this->portaLivre();
        $sessoesVazias = $staging.DIRECTORY_SEPARATOR.'sessions-teste';
        $this->garantirPasta($sessoesVazias);
        $cfg = $staging.DIRECTORY_SEPARATOR.'config-teste.json';
        $chave = bin2hex(random_bytes(16));
        file_put_contents($cfg, json_encode([
            'port' => $porta,
            'key' => $chave,
            'sessionsPath' => $sessoesVazias,
            'host' => '127.0.0.1',
        ], JSON_UNESCAPED_SLASHES));

        $check = new Process([$node, '--check', $staging.DIRECTORY_SEPARATOR.'index.js']);
        $check->setTimeout(30);
        $check->run();

        if (! $check->isSuccessful()) {
            throw new \RuntimeException('index.js com erro de sintaxe: '.mb_substr(trim($check->getErrorOutput()), 0, 300));
        }

        $env = WhatsAppGatewayManager::gatewayChildEnv();
        $env['ERP_WHATSAPP_CONFIG'] = $cfg;
        $env['LOG_LEVEL'] = 'warning';

        $p = new Process([$node, 'index.js'], $staging, $env);
        $p->setTimeout(null);
        $p->start();

        try {
            for ($i = 0; $i < 40; $i++) {
                usleep(500_000);

                if (! $p->isRunning()) {
                    throw new \RuntimeException('Gateway de teste encerrou: '.mb_substr(trim($p->getErrorOutput().' '.$p->getOutput()), 0, 300));
                }

                try {
                    $r = Http::timeout(2)->get('http://127.0.0.1:'.$porta.'/health');

                    if ($r->successful() && ($r->json('ok') === true)) {
                        $baileys = (string) $r->json('baileys', '');

                        if ($baileys !== $manifesto['baileys']) {
                            throw new \RuntimeException(
                                'Health do teste reportou Baileys '.($baileys !== '' ? $baileys : '(vazio)').', esperado '.$manifesto['baileys'].'.'
                            );
                        }

                        $this->log('Teste', 'gateway novo respondeu /health baileys='.$baileys.' node='.(string) $r->json('node', ''));

                        return;
                    }
                } catch (\Throwable) {
                }
            }

            throw new \RuntimeException('Gateway de teste não respondeu /health em 20 s.');
        } finally {
            if ($p->isRunning()) {
                $p->stop(5);
            }
        }
    }

    // ------------------------------------------- troca interrompida

    /**
     * Marca gravada antes de mexer no node_modules/código vivo e removida só após sucesso ou rollback.
     * Se o processo morrer no meio (queda de energia, encerramento), a próxima execução restaura a
     * versão anterior a partir do backup desta tentativa.
     */
    private function gravarMarcaTroca(): void
    {
        $ok = @file_put_contents($this->marcaTrocaPath(), json_encode([
            'backup' => $this->backupAtual,
            'criado_em' => date('c'),
        ], JSON_UNESCAPED_SLASHES));

        if ($ok === false) {
            throw new \RuntimeException('Não foi possível gravar a marca de troca; gateway mantido.');
        }
    }

    private function limparMarcaTroca(): void
    {
        @unlink($this->marcaTrocaPath());
    }

    private function marcaTrocaPath(): string
    {
        return $this->whatsappRoot().DIRECTORY_SEPARATOR.self::MARCA_TROCA;
    }

    /**
     * Sessões: a troca não mexe na pasta de sessões; aqui nenhuma é sobrescrita nem reposta
     * (sessão desconectada pelo usuário não volta).
     * Sem reinício aqui: no servidor o UnitecErpServer religa o gateway, e o fluxo seguinte
     * (upgrade de novo ou confirmação da versão) também o sobe.
     */
    private function recuperarTrocaInterrompida(): void
    {
        $marca = $this->marcaTrocaPath();

        if (! is_file($marca)) {
            return;
        }

        $dados = json_decode((string) @file_get_contents($marca), true);
        $backup = is_array($dados) ? (string) ($dados['backup'] ?? '') : '';

        if ($backup === '' || ! is_dir($backup)) {
            $this->log('Recuperacao', 'marca de troca sem backup valido; removida');
            $this->limparMarcaTroca();

            return;
        }

        $this->log('Recuperacao', 'troca interrompida; restaurando a versao anterior de '.$backup);
        $this->backupAtual = $backup;
        $this->reverter($this->configGateway(), false, $this->sessoesComCredenciais());
    }

    private function limparStaging(): void
    {
        try {
            File::deleteDirectory($this->stagingDir());
        } catch (\Throwable) {
        }
    }

    // ------------------------------------------------------------- troca

    private function trocarCodigoENodeModules(): void
    {
        $vivo = $this->gatewayRoot().DIRECTORY_SEPARATOR.'node_modules';
        $guardado = $this->backupAtual.DIRECTORY_SEPARATOR.'node_modules';
        $novo = $this->stagingDir().DIRECTORY_SEPARATOR.'node_modules';

        if (is_dir($vivo) && ! $this->renomear($vivo, $guardado)) {
            throw new \RuntimeException('Não foi possível mover o node_modules atual para o backup.');
        }

        if (! $this->renomear($novo, $vivo)) {
            if (is_dir($guardado) && ! is_dir($vivo)) {
                $this->renomear($guardado, $vivo);
            }

            throw new \RuntimeException('Não foi possível ativar o node_modules novo.');
        }

        foreach (GatewayUpdateLayout::CODIGO_VIVO as $arquivo) {
            $origem = $this->stagingDir().DIRECTORY_SEPARATOR.$arquivo;

            if (! is_file($origem)) {
                continue;
            }

            $destino = $this->gatewayRoot().DIRECTORY_SEPARATOR.$arquivo;

            if (! @copy($origem, $destino)) {
                throw new \RuntimeException('Não foi possível ativar '.$arquivo.' novo.');
            }
        }
    }

    /**
     * @param  array{port: int, key: string}  $config
     * @param  list<string>  $conectadasAntes
     * @param  array{baileys: string}  $manifesto
     */
    private function iniciarEVerificar(array $config, array $conectadasAntes, array $manifesto): ?string
    {
        if (! $this->iniciar()) {
            return 'Gateway não iniciou com o Baileys novo.';
        }

        $config = $this->configGateway();
        $healthErro = $this->aguardarHealthEsperado($config, $manifesto);

        if ($healthErro !== null) {
            return $healthErro;
        }

        $limite = (int) ($this->opcoes['esperaSessao'] ?? self::ESPERA_SESSAO_SEGUNDOS);
        $pendentes = $conectadasAntes;
        $inicio = time();

        while ($pendentes !== [] && time() - $inicio < $limite) {
            foreach ($pendentes as $k => $id) {
                if ($this->statusSessao($config, $id) === WhatsAppConfig::STATUS_CONECTADO) {
                    unset($pendentes[$k]);
                }
            }

            if ($pendentes !== []) {
                sleep(3);
            }
        }

        return $pendentes === []
            ? null
            : 'Sessão(ões) '.implode(',', $pendentes).' não voltaram a "conectado" em '.$limite.' s.';
    }

    /**
     * @param  array{port: int, key: string}  $config
     * @param  list<string>  $sessoes
     */
    private function reverter(array $config, bool $reiniciar, array $sessoes): void
    {
        try {
            $this->parar($config['port']);

            $vivo = $this->gatewayRoot().DIRECTORY_SEPARATOR.'node_modules';
            $guardado = $this->backupAtual.DIRECTORY_SEPARATOR.'node_modules';

            if (is_dir($guardado)) {
                $falhou = $this->gatewayRoot().DIRECTORY_SEPARATOR.'.node_modules-falhou';
                File::deleteDirectory($falhou);

                if (is_dir($vivo)) {
                    $this->renomear($vivo, $falhou);
                }

                if (! $this->renomear($guardado, $vivo)) {
                    $this->log('Rollback', 'FALHOU ao restaurar node_modules antigo; backup em '.$guardado);
                }

                File::deleteDirectory($falhou);
            }

            foreach (GatewayUpdateLayout::CODIGO_VIVO as $arquivo) {
                $copia = $this->backupAtual.DIRECTORY_SEPARATOR.$arquivo;
                $destino = $this->gatewayRoot().DIRECTORY_SEPARATOR.$arquivo;

                if (is_file($copia) && ! @copy($copia, $destino)) {
                    $this->log('Rollback', 'FALHOU ao restaurar '.$arquivo);
                }
            }

            // Sessoes: restaura apenas o que sumiu (ex.: 401 -> quarentena). Nunca sobrescreve sessao existente.
            foreach ($sessoes as $id) {
                $destino = $this->sessionsPath().DIRECTORY_SEPARATOR.$id;
                $copia = $this->backupAtual.DIRECTORY_SEPARATOR.'sessions'.DIRECTORY_SEPARATOR.$id;

                if (is_dir($copia) && ! is_file($destino.DIRECTORY_SEPARATOR.'creds.json')) {
                    File::deleteDirectory($destino);
                    File::copyDirectory($copia, $destino);
                    $this->log('Rollback', 'sessao '.$id.' restaurada do backup');
                }
            }

            if ($reiniciar) {
                $this->iniciar();
            }

            $this->limparMarcaTroca();
            $this->log('Rollback', 'concluido');
        } catch (\Throwable $e) {
            $this->log('Rollback', 'ERRO: '.$e->getMessage().' backup='.$this->backupAtual);
        }
    }

    // ----------------------------------------------- gateway (stop/start)

    private function parar(int $porta): void
    {
        if (isset($this->opcoes['stop']) && is_callable($this->opcoes['stop'])) {
            ($this->opcoes['stop'])($porta);

            return;
        }

        $this->manager->stopGatewayProcess(WhatsAppConfig::fromFormData(['param_whatsapp_gateway_port' => $porta]));
    }

    private function iniciar(): bool
    {
        if (isset($this->opcoes['start']) && is_callable($this->opcoes['start'])) {
            return (bool) ($this->opcoes['start'])();
        }

        $empresa = Empresa::query()->withoutGlobalScopes()->orderBy('id')->first();

        if (! $empresa) {
            return false;
        }

        return (bool) ($this->manager->restartGateway($empresa)['ok'] ?? false);
    }

    /**
     * No servidor o UnitecErpServer religa o gateway sozinho (ciclo de 5 s), inclusive logo após o
     * reinício do serviço na etapa de runtime. Esperar evita derrubar e subir de novo o Node dele.
     * Dois Node ao mesmo tempo não conectam as sessões: o index.js só restaura sessões depois do
     * listen, e o segundo cai com EADDRINUSE antes disso.
     */
    private function aguardarGatewayDoServico(int $porta): bool
    {
        $limite = (int) ($this->opcoes['esperaServico']
            ?? (isset($this->opcoes['isHealthy']) || ! NodeRole::servidor() ? 0 : self::ESPERA_SERVICO_SEGUNDOS));

        if ($limite <= 0) {
            return false;
        }

        $inicio = time();

        while (time() - $inicio < $limite) {
            if ($this->gatewayAtivo($porta)) {
                $this->log('Servico', 'gateway religado pelo UnitecErpServer em '.(time() - $inicio).' s');

                return true;
            }

            sleep(2);
        }

        $this->log('Servico', 'gateway nao voltou em '.$limite.' s; iniciando pelo upgrade');

        return false;
    }

    private function gatewayAtivo(int $porta, int $tentativas = 1): bool
    {
        for ($i = 0; $i < $tentativas; $i++) {
            if ($i > 0) {
                usleep(700_000);
            }

            if (isset($this->opcoes['isHealthy']) && is_callable($this->opcoes['isHealthy'])) {
                if (($this->opcoes['isHealthy'])($porta)) {
                    return true;
                }

                continue;
            }

            if ($this->manager->isHealthy(WhatsAppConfig::fromFormData(['param_whatsapp_gateway_port' => $porta]))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array{port: int, key: string}  $config
     */
    private function statusSessao(array $config, string $empresaId): ?string
    {
        if (isset($this->opcoes['sessionStatus']) && is_callable($this->opcoes['sessionStatus'])) {
            return ($this->opcoes['sessionStatus'])($config, $empresaId);
        }

        try {
            $r = Http::timeout(4)
                ->withHeaders(['X-Erp-Gateway-Key' => $config['key']])
                ->get('http://127.0.0.1:'.$config['port'].'/sessions/'.$empresaId.'/status');

            return $r->successful() ? (string) $r->json('status') : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array{port: int, key: string}
     */
    private function configGateway(): array
    {
        $path = (string) ($this->opcoes['configPath'] ?? $this->manager->configPath());
        $raw = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return [
            'port' => is_array($raw) ? max(1024, (int) ($raw['port'] ?? 8091)) : 8091,
            'key' => is_array($raw) ? (string) ($raw['key'] ?? '') : '',
        ];
    }

    /**
     * @return list<string>
     */
    private function sessoesComCredenciais(): array
    {
        $ids = [];

        foreach (glob($this->sessionsPath().DIRECTORY_SEPARATOR.'*', GLOB_ONLYDIR) ?: [] as $dir) {
            $id = basename($dir);

            if (ctype_digit($id) && is_file($dir.DIRECTORY_SEPARATOR.'creds.json')) {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * @param  array<string, mixed>  $estado
     * @param  array{zip_sha256: string}  $manifesto
     */
    private function deveEsperarBackoff(array $estado, array $manifesto, bool $forcar, bool $apenasVerificar): bool
    {
        if ($forcar || $apenasVerificar || ($this->opcoes['ignorarEspera'] ?? false)) {
            return false;
        }

        $falha = $estado['falha'] ?? null;

        if (! is_array($falha)) {
            return false;
        }

        if (($falha['zip_sha256'] ?? null) !== $manifesto['zip_sha256']) {
            return false;
        }

        if ((string) ($falha['erp_versao'] ?? '') !== $this->versaoErp()) {
            return false;
        }

        return time() - (int) ($falha['ts'] ?? 0) < self::ESPERA_APOS_FALHA_SEGUNDOS;
    }

    private function temIncoming(): bool
    {
        $dir = $this->incomingDir();

        return is_file($dir.DIRECTORY_SEPARATOR.'index.js') || is_file($dir.DIRECTORY_SEPARATOR.'package.json');
    }

    private function incomingDir(): string
    {
        return $this->gatewayRoot().DIRECTORY_SEPARATOR.GatewayUpdateLayout::INCOMING_DIR;
    }

    private function arquivoCodigoNovo(string $arquivo): string
    {
        $incoming = $this->incomingDir().DIRECTORY_SEPARATOR.$arquivo;

        if (is_file($incoming)) {
            return $incoming;
        }

        return $this->gatewayRoot().DIRECTORY_SEPARATOR.$arquivo;
    }

    /**
     * Remove só os arquivos que esta execução instalou. Se um UPDATE seguinte gravou código novo no
     * .incoming enquanto o upgrade rodava em segundo plano, ele fica para a próxima execução.
     */
    private function limparIncoming(): void
    {
        try {
            $dir = $this->incomingDir();

            foreach ($this->incomingUsado as $arquivo => $hash) {
                $path = $dir.DIRECTORY_SEPARATOR.$arquivo;

                if (is_file($path) && hash_file('sha256', $path) === $hash) {
                    @unlink($path);
                }
            }

            if (is_dir($dir) && (glob($dir.DIRECTORY_SEPARATOR.'*') ?: []) === []) {
                @rmdir($dir);
            }
        } catch (\Throwable) {
        }
    }

    /**
     * @param  array{baileys: string}  $manifesto
     * @param  array{port: int, key: string}  $config
     * @param  list<string>  $conectadasAntes
     */
    private function confirmarVersaoExecutada(array $manifesto, array $config, array $conectadasAntes): ?string
    {
        if (! $this->gatewayAtivo($config['port'])) {
            $this->aguardarGatewayDoServico($config['port']);
        }

        if ($this->gatewayAtivo($config['port'])) {
            $info = $this->healthInfo($config);

            if ((string) ($info['baileys'] ?? '') === $manifesto['baileys']) {
                return null;
            }

            $this->parar($config['port']);

            if ($this->gatewayAtivo($config['port'], tentativas: 3)) {
                return 'Processo antigo continua ativo; versão em execução '.$this->resumoHealth($info).'.';
            }
        }

        return $this->iniciarEVerificar($config, $conectadasAntes, $manifesto);
    }

    /**
     * @param  array{port: int, key: string}  $config
     * @param  array{baileys: string}  $manifesto
     */
    private function aguardarHealthEsperado(array $config, array $manifesto): ?string
    {
        $ultimo = null;

        for ($i = 0; $i < 20; $i++) {
            if ($i > 0) {
                usleep(400_000);
            }

            $info = $this->healthInfo($config);
            $ultimo = $info;

            if ((string) ($info['baileys'] ?? '') === $manifesto['baileys'] && ($info['ok'] ?? false) === true) {
                $this->log('Health', 'baileys='.$info['baileys'].' node='.($info['node'] ?? '').' gateway='.($info['gateway'] ?? ''));

                return null;
            }
        }

        return 'Versão em execução não confere com o pacote (esperado Baileys '.$manifesto['baileys'].', obtido '.$this->resumoHealth($ultimo).').';
    }

    /**
     * @param  array{port: int, key: string}  $config
     * @return array<string, mixed>
     */
    private function healthInfo(array $config): array
    {
        if (isset($this->opcoes['healthInfo']) && is_callable($this->opcoes['healthInfo'])) {
            $raw = ($this->opcoes['healthInfo'])($config);

            return is_array($raw) ? $raw : [];
        }

        try {
            $r = Http::timeout(2)->acceptJson()->get('http://127.0.0.1:'.$config['port'].'/health');

            if (! $r->successful()) {
                return [];
            }

            $json = $r->json();

            return is_array($json) ? $json : [];
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @param  array<string, mixed>|null  $info
     */
    private function resumoHealth(?array $info): string
    {
        if ($info === null || $info === []) {
            return 'sem /health';
        }

        $baileys = (string) ($info['baileys'] ?? '');

        return $baileys !== '' ? $baileys : 'health sem baileys';
    }

    private function versaoErp(): string
    {
        return (string) ($this->opcoes['erpVersao'] ?? config('unitec.versao', ''));
    }

    // ----------------------------------------------------------- estado

    /**
     * @param  array{baileys: string, zip_sha256: string}  $manifesto
     * @return array{resultado: string, mensagem: string}
     */
    private function falhar(array $manifesto, string $resultado, string $motivo, bool $registrar = true): array
    {
        $this->log('Falha', $resultado.': '.$motivo);

        if ($registrar) {
            $estado = $this->lerEstado();
            $estado['falha'] = [
                'zip_sha256' => $manifesto['zip_sha256'],
                'ts' => time(),
                'motivo' => $motivo,
                'resultado' => $resultado,
                'erp_versao' => $this->versaoErp(),
            ];
            $this->gravarEstado($estado);
        }

        return $this->resultado($resultado, $motivo);
    }

    /**
     * @param  array{baileys: string}  $manifesto
     */
    private function registrarSucesso(array $manifesto, bool $executado = false): void
    {
        $this->gravarEstado([
            'baileys' => $manifesto['baileys'],
            'atualizado_em' => date('c'),
            'backup' => $this->backupAtual,
            'executado' => $executado,
            'erp_versao' => $this->versaoErp(),
        ]);
        $this->log('Concluido', 'baileys='.$manifesto['baileys'].' executado='.($executado ? 'sim' : 'nao').' backup='.$this->backupAtual);
    }

    /**
     * @return array<string, mixed>
     */
    private function lerEstado(): array
    {
        $path = $this->whatsappRoot().DIRECTORY_SEPARATOR.'gateway-upgrade.json';
        $data = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

        return is_array($data) ? $data : [];
    }

    /**
     * @param  array<string, mixed>  $estado
     */
    private function gravarEstado(array $estado): void
    {
        file_put_contents(
            $this->whatsappRoot().DIRECTORY_SEPARATOR.'gateway-upgrade.json',
            json_encode($estado, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
        );
    }

    private function log(string $etapa, string $mensagem): void
    {
        try {
            $arquivo = $this->opcoes['logPath'] ?? storage_path('logs'.DIRECTORY_SEPARATOR.'whatsapp-gateway-upgrade.log');
            $this->garantirPasta(dirname((string) $arquivo));
            file_put_contents((string) $arquivo, date('Y-m-d H:i:s').' ['.$etapa.'] '.$mensagem.PHP_EOL, FILE_APPEND);
        } catch (\Throwable) {
        }
    }

    // ----------------------------------------------------------- helpers

    private function gatewayRoot(): string
    {
        return (string) ($this->opcoes['gatewayRoot'] ?? $this->manager->gatewayRoot());
    }

    private function whatsappRoot(): string
    {
        return (string) ($this->opcoes['whatsappRoot'] ?? dirname($this->manager->configPath()));
    }

    private function sessionsPath(): string
    {
        return $this->whatsappRoot().DIRECTORY_SEPARATOR.'sessions';
    }

    private function garantirPasta(string $dir): void
    {
        if (! is_dir($dir)) {
            @mkdir($dir, 0775, true);
        }
    }

    private function renomear(string $de, string $para): bool
    {
        $this->garantirPasta(dirname($para));

        for ($i = 0; $i < self::TENTATIVAS_RENAME; $i++) {
            if (@rename($de, $para)) {
                return true;
            }

            usleep(500_000);
        }

        return false;
    }

    private function contarArquivos(string $dir): int
    {
        $n = 0;

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $f) {
            $n += $f->isFile() ? 1 : 0;
        }

        return $n;
    }

    private function portaLivre(): int
    {
        $s = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

        if ($s === false) {
            return random_int(20000, 40000);
        }

        $nome = (string) stream_socket_get_name($s, false);
        fclose($s);

        return (int) substr($nome, (int) strrpos($nome, ':') + 1);
    }

    /**
     * @return array{resultado: string, mensagem: string}
     */
    private function resultado(string $resultado, string $mensagem): array
    {
        return ['resultado' => $resultado, 'mensagem' => $mensagem];
    }
}
