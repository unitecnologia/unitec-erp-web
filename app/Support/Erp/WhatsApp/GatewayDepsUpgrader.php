<?php

namespace App\Support\Erp\WhatsApp;

use App\Models\Empresa;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * Atualiza as dependencias do gateway WhatsApp (Baileys) a partir do pacote do UPDATE oficial.
 *
 * O update copia index.js/package*.json e traz gateway-deps.zip + gateway-deps.json (node_modules nunca vai solto).
 * Este atualizador (chamado pelo apply e, se algo ficar pendente, no proximo start do gateway):
 *
 *  1. confere manifesto, tamanho e SHA256 do ZIP;
 *  2. verifica o Node (>= 20, exceto 21) e, se faltar, instala o Node 20 oficial (SHA256 fixo) em tools\node;
 *  3. copia sessoes + index.js/package*.json para storage/app/whatsapp/gateway-backups/<data>;
 *  4. extrai o node_modules novo numa pasta paralela e valida (versao + gateway de teste em porta livre,
 *     com sessoes vazias — nunca toca nas sessoes reais);
 *  5. para o gateway (sem logout), troca o node_modules e reinicia;
 *  6. espera as sessoes que estavam conectadas voltarem a "conectado" (sem QR);
 *  7. qualquer falha apos a troca restaura o node_modules antigo e as sessoes e reinicia o gateway.
 *
 * Nunca apaga a pasta de sessoes. Em qualquer falha antes da troca, nada na instalacao viva e alterado.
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

    private const TENTATIVAS_RENAME = 6;

    /** @var array<string, mixed> */
    private array $opcoes;

    private string $backupAtual = '';

    /**
     * @param  array<string, mixed>  $opcoes  Sobrescritas (testes/sandbox): gatewayRoot, whatsappRoot, nodeExecutable,
     *                                         stop, start, isHealthy, sessionStatus (callables), esperaSessao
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
     * Pendente = ha pacote novo (gateway-deps.zip) e o Baileys instalado e diferente do pacote.
     */
    public function pendente(): bool
    {
        try {
            $manifesto = $this->lerManifesto();

            return $manifesto !== null
                && $this->versaoBaileys($this->gatewayRoot().DIRECTORY_SEPARATOR.'node_modules') !== $manifesto['baileys'];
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
        $manifesto = $this->lerManifesto();

        if ($manifesto === null) {
            return $this->resultado('sem_pacote', 'Pacote sem gateway-deps.json; nada a atualizar.');
        }

        $nodeModules = $this->gatewayRoot().DIRECTORY_SEPARATOR.'node_modules';
        $instalada = $this->versaoBaileys($nodeModules);

        if ($instalada === $manifesto['baileys'] && ! $forcar) {
            return $this->resultado('atualizado', 'Gateway WhatsApp já usa o Baileys '.$instalada.'.');
        }

        $estado = $this->lerEstado();

        if (! $forcar && ! $apenasVerificar
            && ($estado['falha']['zip_sha256'] ?? null) === $manifesto['zip_sha256']
            && time() - (int) ($estado['falha']['ts'] ?? 0) < self::ESPERA_APOS_FALHA_SEGUNDOS) {
            return $this->resultado('aguardando', 'Última tentativa falhou ('.($estado['falha']['motivo'] ?? '').'); nova tentativa em até 6 horas.');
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

        $livre = @disk_free_space($this->gatewayRoot());

        if ($livre !== false && $livre < self::ESPACO_MINIMO_BYTES) {
            return $this->falhar($manifesto, 'sem_espaco', 'Espaço em disco insuficiente para atualizar o gateway ('.round($livre / 1048576).' MB livres).', registrar: ! $apenasVerificar);
        }

        if ($apenasVerificar) {
            return $this->resultado('pronto', 'Verificações ok (Node '.$node['versao'].'); atualização pode ser aplicada.');
        }

        $config = $this->configGateway();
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
            $this->testarGatewayNovo($node['executavel']);
        } catch (\Throwable $e) {
            return $this->falhar($manifesto, 'validacao_falhou', $e->getMessage());
        }

        if ($executando) {
            $this->parar($config['port']);

            if ($this->gatewayAtivo($config['port'], tentativas: 3)) {
                // Processo antigo nao encerrou (ex.: iniciado por outro usuario/elevado). Nada foi alterado.
                $this->log('Adiado', 'gateway antigo continua ativo; atualizacao fica pendente');

                return $this->resultado('adiado', 'Não foi possível parar o gateway em execução; a atualização será retomada no próximo início do gateway.');
            }
        }

        try {
            $this->trocarNodeModules();
        } catch (\Throwable $e) {
            $this->reverter($config, $executando, $sessoes);

            return $this->falhar($manifesto, 'troca_falhou', $e->getMessage());
        }

        if (! $executando) {
            $this->registrarSucesso($manifesto);
            $this->limparBackupsAntigos();

            return $this->resultado('atualizado', 'Gateway WhatsApp atualizado para o Baileys '.$manifesto['baileys'].' (gateway estava parado; iniciará sob demanda).');
        }

        $erro = $this->iniciarEVerificar($config, $conectadasAntes);

        if ($erro !== null) {
            $this->log('Falha', $erro.' — revertendo');
            $this->reverter($config, true, $sessoes);

            return $this->falhar($manifesto, 'revertido', $erro);
        }

        $this->registrarSucesso($manifesto);
        $this->limparBackupsAntigos();

        return $this->resultado('atualizado', 'Gateway WhatsApp atualizado para o Baileys '.$manifesto['baileys'].' (sessões preservadas).');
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

        foreach (['index.js', 'package.json'] as $arquivo) {
            if (! @copy($this->gatewayRoot().DIRECTORY_SEPARATOR.$arquivo, $staging.DIRECTORY_SEPARATOR.$arquivo)) {
                throw new \RuntimeException('Falha ao preparar '.$arquivo.' para o teste.');
            }
        }
    }

    /**
     * Sobe o index.js atual com o node_modules novo numa porta livre, com sessoes VAZIAS, e espera /health.
     */
    private function testarGatewayNovo(string $node): void
    {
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

        $p = new Process([$node, 'index.js'], $staging, [
            'ERP_WHATSAPP_CONFIG' => $cfg,
            'NODE_OPTIONS' => '--dns-result-order=ipv4first',
            // O LOG_LEVEL do .env do Laravel (ex.: "warning") vaza pelo Process e quebra o pino do gateway.
            'LOG_LEVEL' => 'warn',
        ]);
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
                        $this->log('Teste', 'gateway novo respondeu /health na porta '.$porta);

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

    private function limparStaging(): void
    {
        try {
            File::deleteDirectory($this->stagingDir());
        } catch (\Throwable) {
        }
    }

    // ------------------------------------------------------------- troca

    private function trocarNodeModules(): void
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
    }

    /**
     * @param  array{port: int, key: string}  $config
     * @param  list<string>  $conectadasAntes
     */
    private function iniciarEVerificar(array $config, array $conectadasAntes): ?string
    {
        if (! $this->iniciar()) {
            return 'Gateway não iniciou com o Baileys novo.';
        }

        $config = $this->configGateway();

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
            $estado['falha'] = ['zip_sha256' => $manifesto['zip_sha256'], 'ts' => time(), 'motivo' => $motivo, 'resultado' => $resultado];
            $this->gravarEstado($estado);
        }

        return $this->resultado($resultado, $motivo);
    }

    /**
     * @param  array{baileys: string}  $manifesto
     */
    private function registrarSucesso(array $manifesto): void
    {
        $this->gravarEstado([
            'baileys' => $manifesto['baileys'],
            'atualizado_em' => date('c'),
            'backup' => $this->backupAtual,
        ]);
        $this->log('Concluido', 'baileys='.$manifesto['baileys'].' backup='.$this->backupAtual);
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
