<?php
/**
 * Reparo independente — FEIRA DAS TOALHAS BALNEARIO (e bases SCV no mesmo padrão).
 *
 * NÃO altera arquivos do ERP. Só lê o .env e grava no MariaDB/MySQL.
 * Reaproveita a lógica validada no DEV (troco + espelho vendas/venda_itens).
 *
 * Escopo (seguro para base em uso):
 *  - só pdv_vendas.origem = scv (ou --origem=)
 *  - espelho só onde venda_id IS NULL (não duplica; não mexe em vendas novas do ERP)
 *  - troco só onde cabeçalho ainda tem troco 0/nulo
 *  - NÃO toca estoque, financeiro, NFC-e/NF-e, pedidos, monitor
 *
 * Uso no servidor do cliente:
 *   Simular:
 *     C:\UNITECNOLOGIA_WEB\tools\php\php.exe reparar-vendas-migradas-scv.php --erp=C:\UNITECNOLOGIA_WEB
 *   Aplicar:
 *     C:\UNITECNOLOGIA_WEB\tools\php\php.exe reparar-vendas-migradas-scv.php --erp=C:\UNITECNOLOGIA_WEB --aplicar --confirmar=SIM
 */

declare(strict_types=1);

const CHUNK = 200;
const SITUACOES = ['F' => 'fechado', 'C' => 'cancelado'];

$opts = getopt('', ['erp::', 'origem::', 'empresa::', 'aplicar', 'confirmar::', 'help']);
if (isset($opts['help'])) {
    fwrite(STDOUT, "Uso: php reparar-vendas-migradas-scv.php [--erp=C:\\UNITECNOLOGIA_WEB] [--origem=scv] [--empresa=ID] [--aplicar --confirmar=SIM]\n");
    exit(0);
}

$erpRoot = rtrim((string) ($opts['erp'] ?? detectErpRoot()), "\\/");
$origem = trim((string) ($opts['origem'] ?? 'scv'));
$empresaId = isset($opts['empresa']) && $opts['empresa'] !== '' ? (int) $opts['empresa'] : null;
$aplicar = array_key_exists('aplicar', $opts);
$confirmar = strtoupper(trim((string) ($opts['confirmar'] ?? '')));

if ($origem === '') {
    fail('Informe --origem (ex.: scv).');
}
if ($aplicar && $confirmar !== 'SIM') {
    fail('Para gravar, use --aplicar --confirmar=SIM. Sem isso o script só simula.');
}

$envFile = $erpRoot.DIRECTORY_SEPARATOR.'.env';
if (! is_file($envFile)) {
    fail('Arquivo .env não encontrado em: '.$envFile."\nInforme --erp=caminho_da_instalacao");
}

$env = loadEnv($envFile);
$host = $env['DB_HOST'] ?? '127.0.0.1';
$port = $env['DB_PORT'] ?? '3306';
$db = $env['DB_DATABASE'] ?? '';
$user = $env['DB_USERNAME'] ?? 'root';
$pass = $env['DB_PASSWORD'] ?? '';
$prefix = $env['DB_PREFIX'] ?? 'unitec_';

if ($db === '') {
    fail('DB_DATABASE vazio no .env');
}

$pdo = new PDO(
    sprintf('mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4', $host, $port, $db),
    $user,
    $pass,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]
);

$t = static function (string $name) use ($prefix): string {
    return $prefix.$name;
};

echo "=== Reparo vendas migradas SCV (standalone) ===\n";
echo 'ERP: '.$erpRoot."\n";
echo 'Banco: '.$db.' @ '.$host.':'.$port.' | prefixo: '.$prefix."\n";
echo 'Origem: '.$origem.' | modo: '.($aplicar ? 'APLICAR' : 'simulação')."\n";

$prot = contagemProtecao($pdo, $t, $origem);
echo sprintf(
    "Proteção: %d venda(s) PDV do ERP (origem vazia); %d já com venda_id; %d migrada(s) %s pendente(s).\n",
    $prot['erp_sem_origem'],
    $prot['erp_com_venda_id'],
    $prot['migradas_pendentes'],
    $origem
);
echo "Não altera estoque, financeiro nem documentos fiscais. Não sobrescreve venda_id existente.\n";

$logDir = __DIR__.DIRECTORY_SEPARATOR.'logs';
$csv = $aplicar ? $logDir.DIRECTORY_SEPARATOR.'troco-'.date('Ymd_His').'.csv' : null;
$troco = corrigirTroco($pdo, $t, $origem, $aplicar, $csv);
echo sprintf(
    "Troco: %d candidata(s); %d corrigida(s) (R$ %s); %d sem explicação.\n",
    $troco['candidatas'],
    $troco['corrigiveis'],
    number_format($troco['diferenca_total'], 2, ',', '.'),
    $troco['nao_explicadas']
);
if ($csv !== null && $troco['corrigiveis'] > 0) {
    echo 'Log troco: '.$csv."\n";
}

$esp = espelhar($pdo, $t, $origem, $empresaId, $aplicar);
echo sprintf(
    "Espelho: %d pendente(s)%s\n",
    $esp['pendentes'],
    $aplicar
        ? sprintf(
            '; criadas %d, itens %d, conflitos %d, sem itens %d; sequência=%s',
            $esp['criadas'],
            $esp['itens'],
            $esp['conflitos'],
            $esp['sem_itens'],
            $esp['sequencia'] ?? 'n/d'
        )
        : ' (simulação)'
);

if (! $aplicar) {
    echo "\nSimulação ok. Para aplicar:\n";
    echo '  php reparar-vendas-migradas-scv.php --erp='.$erpRoot." --aplicar --confirmar=SIM\n";
}

exit(0);

// ---------------------------------------------------------------------------

function detectErpRoot(): string
{
    $candidates = [
        'C:\\UNITECNOLOGIA_WEB',
        dirname(__DIR__, 2), // .../unitec-erp-web when script is in suporte/reparo-...
        dirname(__DIR__),
    ];
    foreach ($candidates as $c) {
        if (is_file($c.DIRECTORY_SEPARATOR.'.env')) {
            return $c;
        }
    }

    return 'C:\\UNITECNOLOGIA_WEB';
}

/** @return array<string, string> */
function loadEnv(string $path): array
{
    $out = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
            continue;
        }
        [$k, $v] = explode('=', $line, 2);
        $k = trim($k);
        $v = trim($v);
        if (
            (str_starts_with($v, '"') && str_ends_with($v, '"'))
            || (str_starts_with($v, "'") && str_ends_with($v, "'"))
        ) {
            $v = substr($v, 1, -1);
        }
        $out[$k] = $v;
    }

    return $out;
}

function fail(string $msg): never
{
    fwrite(STDERR, $msg."\n");
    exit(1);
}

/** @param callable(string): string $t */
function contagemProtecao(PDO $pdo, callable $t, string $origem): array
{
    $pv = $t('pdv_vendas');
    $erp = (int) $pdo->query("SELECT COUNT(*) FROM {$pv} WHERE origem IS NULL OR origem = ''")->fetchColumn();
    $erpLinked = (int) $pdo->query("SELECT COUNT(*) FROM {$pv} WHERE (origem IS NULL OR origem = '') AND venda_id IS NOT NULL")->fetchColumn();
    $st = $pdo->prepare("SELECT COUNT(*) FROM {$pv} WHERE origem = ? AND venda_id IS NULL AND situacao IN ('F','C') AND fechado_em IS NOT NULL");
    $st->execute([$origem]);

    return [
        'erp_sem_origem' => $erp,
        'erp_com_venda_id' => $erpLinked,
        'migradas_pendentes' => (int) $st->fetchColumn(),
    ];
}

/**
 * @param callable(string): string $t
 * @return array{candidatas: int, corrigiveis: int, nao_explicadas: int, diferenca_total: float}
 */
function corrigirTroco(PDO $pdo, callable $t, string $origem, bool $aplicar, ?string $csvPath): array
{
    $pv = $t('pdv_vendas');
    $pg = $t('pdv_venda_pagamentos');

    $sql = "SELECT p.id, p.total, SUM(g.valor) AS soma
            FROM {$pv} p
            INNER JOIN {$pg} g ON g.pdv_venda_id = p.id
            WHERE p.origem = ? AND p.situacao = 'F' AND COALESCE(p.troco, 0) = 0
            GROUP BY p.id, p.total
            HAVING SUM(g.valor) - p.total > 0.004";
    $st = $pdo->prepare($sql);
    $st->execute([$origem]);
    $candidatas = $st->fetchAll();

    $resumo = ['candidatas' => count($candidatas), 'corrigiveis' => 0, 'nao_explicadas' => 0, 'diferenca_total' => 0.0];
    $csv = null;
    if ($aplicar && $csvPath !== null && $candidatas !== []) {
        if (! is_dir(dirname($csvPath))) {
            mkdir(dirname($csvPath), 0775, true);
        }
        $csv = fopen($csvPath, 'wb');
        fputcsv($csv, ['pagamento_id', 'pdv_venda_id', 'forma', 'valor', 'troco_gravado']);
    }

    $find = $pdo->prepare("SELECT id, forma, valor FROM {$pg}
        WHERE pdv_venda_id = ? AND forma = 'DINHEIRO' AND ABS(valor - ?) < 0.006
        ORDER BY id DESC LIMIT 1");
    $del = $pdo->prepare("DELETE FROM {$pg} WHERE id = ?");
    $upd = $pdo->prepare("UPDATE {$pv} SET troco = ?
        WHERE id = ? AND origem = ? AND COALESCE(troco, 0) = 0");

    foreach ($candidatas as $c) {
        $troco = round(((float) $c['soma'] - (float) $c['total']) / 2, 2);
        $find->execute([(int) $c['id'], $troco]);
        $linha = $find->fetch();
        if ($linha === false) {
            $resumo['nao_explicadas']++;

            continue;
        }
        $resumo['corrigiveis']++;
        $resumo['diferenca_total'] += (float) $linha['valor'];
        if (! $aplicar) {
            continue;
        }
        if ($csv !== null) {
            fputcsv($csv, [$linha['id'], $c['id'], $linha['forma'], $linha['valor'], number_format($troco, 2, '.', '')]);
        }
        $pdo->beginTransaction();
        try {
            $del->execute([(int) $linha['id']]);
            $upd->execute([$troco, (int) $c['id'], $origem]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    if ($csv !== null) {
        fclose($csv);
    }
    $resumo['diferenca_total'] = round($resumo['diferenca_total'], 2);

    return $resumo;
}

/**
 * @param callable(string): string $t
 * @return array{pendentes: int, criadas: int, itens: int, conflitos: int, sem_itens: int, sequencia: int|null}
 */
function espelhar(PDO $pdo, callable $t, string $origem, ?int $empresaId, bool $aplicar): array
{
    $pv = $t('pdv_vendas');
    $pi = $t('pdv_venda_itens');
    $pg = $t('pdv_venda_pagamentos');
    $sx = $t('pdv_caixa_sessoes');
    $vd = $t('vendas');
    $vi = $t('venda_itens');
    $pe = $t('people');
    $sq = $t('venda_numero_sequencias');

    $whereEmp = $empresaId !== null ? ' AND s.empresa_id = '.(int) $empresaId : '';
    $countSql = "SELECT COUNT(*) FROM {$pv} p
        INNER JOIN {$sx} s ON s.id = p.pdv_caixa_sessao_id
        WHERE p.venda_id IS NULL AND p.origem = ? AND p.situacao IN ('F','C') AND p.fechado_em IS NOT NULL{$whereEmp}";
    $st = $pdo->prepare($countSql);
    $st->execute([$origem]);
    $pendentes = (int) $st->fetchColumn();

    $resumo = ['pendentes' => $pendentes, 'criadas' => 0, 'itens' => 0, 'conflitos' => 0, 'sem_itens' => 0, 'sequencia' => null];
    if (! $aplicar || $pendentes === 0) {
        return $resumo;
    }

    $consumidor = null;
    $cf = $pdo->query("SELECT id FROM {$pe} WHERE codigo IN ('CF','000001') ORDER BY CASE WHEN codigo = 'CF' THEN 0 ELSE 1 END, id ASC LIMIT 1");
    $cfRow = $cf ? $cf->fetch() : false;
    if ($cfRow) {
        $consumidor = (int) $cfRow['id'];
    }

    $lastId = 0;
    while (true) {
        $sql = "SELECT p.id, p.numero, p.person_id, p.vendedor_id, p.vendedor_nome, p.total, p.forma_pagamento,
                       p.fiscal, p.situacao, p.fechado_em, p.aberto_em, s.empresa_id
                FROM {$pv} p
                INNER JOIN {$sx} s ON s.id = p.pdv_caixa_sessao_id
                WHERE p.venda_id IS NULL AND p.origem = ? AND p.situacao IN ('F','C') AND p.fechado_em IS NOT NULL
                  AND p.id > ?{$whereEmp}
                ORDER BY p.id
                LIMIT ".CHUNK;
        $st = $pdo->prepare($sql);
        $st->execute([$origem, $lastId]);
        $chunk = $st->fetchAll();
        if ($chunk === []) {
            break;
        }

        $ids = array_map(static fn ($r) => (int) $r['id'], $chunk);
        $lastId = max($ids);

        $numeros = array_map(static fn ($r) => (string) $r['numero'], $chunk);
        $existentes = [];
        if ($numeros !== []) {
            $in = implode(',', array_fill(0, count($numeros), '?'));
            $ex = $pdo->prepare("SELECT numero FROM {$vd} WHERE numero IN ({$in})");
            $ex->execute($numeros);
            foreach ($ex->fetchAll() as $row) {
                $existentes[(string) $row['numero']] = true;
            }
        }

        $formas = [];
        $inIds = implode(',', array_map('intval', $ids));
        $fg = $pdo->query("SELECT pdv_venda_id, forma FROM {$pg} WHERE pdv_venda_id IN ({$inIds}) AND valor > 0 ORDER BY id");
        foreach ($fg->fetchAll() as $row) {
            $pid = (int) $row['pdv_venda_id'];
            $f = trim((string) $row['forma']);
            if ($f === '') {
                continue;
            }
            if (! isset($formas[$pid])) {
                $formas[$pid] = [];
            }
            if (! in_array($f, $formas[$pid], true)) {
                $formas[$pid][] = $f;
            }
        }

        $aceitas = [];
        foreach ($chunk as $p) {
            $numero = (string) $p['numero'];
            if ($numero === '' || isset($existentes[$numero])) {
                $resumo['conflitos']++;

                continue;
            }
            $aceitas[$numero] = $p;
        }

        if ($aceitas === []) {
            continue;
        }

        $pdo->beginTransaction();
        try {
            $insV = $pdo->prepare("INSERT INTO {$vd}
                (empresa_id, numero, data, hora, hora_abertura, cliente_id, vendedor_id, vendedor_nome, total, forma_pagamento, status, tipo, plataforma, created_at, updated_at)
                VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)");

            $vendaPorPdv = [];
            foreach ($aceitas as $numero => $p) {
                $fechado = (string) $p['fechado_em'];
                $abertura = $p['aberto_em'] ? substr((string) $p['aberto_em'], 11, 8) : null;
                $pid = (int) $p['id'];
                $forma = isset($formas[$pid]) ? implode(' / ', $formas[$pid]) : (string) ($p['forma_pagamento'] ?? '');
                $cliente = $p['person_id'] ? (int) $p['person_id'] : $consumidor;
                if ($cliente === null) {
                    throw new RuntimeException('Consumidor final (people.codigo=CF) não encontrado e venda '.$pid.' sem person_id.');
                }
                $insV->execute([
                    (int) $p['empresa_id'],
                    $numero,
                    substr($fechado, 0, 10),
                    substr($fechado, 11, 8),
                    $abertura,
                    $cliente,
                    $p['vendedor_id'] !== null ? (int) $p['vendedor_id'] : null,
                    $p['vendedor_nome'],
                    $p['total'],
                    $forma,
                    SITUACOES[$p['situacao']] ?? 'fechado',
                    ((int) $p['fiscal']) ? 'cupom' : 'pedido',
                    'pdv',
                    $fechado,
                    $fechado,
                ]);
                $vendaPorPdv[$pid] = (int) $pdo->lastInsertId();
            }

            $insI = $pdo->prepare("INSERT INTO {$vi}
                (venda_id, product_id, quantidade, valor_item, total, created_at, updated_at)
                VALUES (?,?,?,?,?,?,?)");
            $pdvIds = array_keys($vendaPorPdv);
            $inPdv = implode(',', array_map('intval', $pdvIds));
            $itensRows = $pdo->query("SELECT pdv_venda_id, product_id, quantidade, preco_unitario, total
                FROM {$pi} WHERE pdv_venda_id IN ({$inPdv}) AND product_id IS NOT NULL ORDER BY id")->fetchAll();

            $fechadoPorPdv = [];
            foreach ($aceitas as $p) {
                $fechadoPorPdv[(int) $p['id']] = (string) $p['fechado_em'];
            }

            $vendasComItem = [];
            foreach ($itensRows as $i) {
                $pdvId = (int) $i['pdv_venda_id'];
                $vendaId = $vendaPorPdv[$pdvId];
                $fechadoEm = $fechadoPorPdv[$pdvId] ?? date('Y-m-d H:i:s');
                $insI->execute([
                    $vendaId,
                    (int) $i['product_id'],
                    $i['quantidade'],
                    $i['preco_unitario'],
                    $i['total'],
                    $fechadoEm,
                    $fechadoEm,
                ]);
                $vendasComItem[$vendaId] = true;
                $resumo['itens']++;
            }

            $link = $pdo->prepare("UPDATE {$pv} SET venda_id = ? WHERE id = ? AND origem = ? AND venda_id IS NULL");
            foreach ($vendaPorPdv as $pdvId => $vendaId) {
                $link->execute([$vendaId, $pdvId, $origem]);
            }

            $resumo['criadas'] += count($vendaPorPdv);
            $resumo['sem_itens'] += count($vendaPorPdv) - count($vendasComItem);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
    }

    $resumo['sequencia'] = atualizarSequencia($pdo, $vd, $sq);

    return $resumo;
}

function atualizarSequencia(PDO $pdo, string $vd, string $sq): ?int
{
    $exists = $pdo->query("SHOW TABLES LIKE ".$pdo->quote($sq))->fetch();
    if ($exists === false) {
        return null;
    }

    $max = (int) $pdo->query("SELECT COALESCE(MAX(CAST(numero AS UNSIGNED)),0) FROM {$vd} WHERE numero REGEXP '^[0-9]+$'")->fetchColumn();
    if ($max <= 0) {
        return null;
    }

    $st = $pdo->query("SELECT ultimo_numero FROM {$sq} WHERE chave = 'global' LIMIT 1");
    $row = $st->fetch();
    $atual = $row ? (int) $row['ultimo_numero'] : 0;
    $novo = max($atual, $max);
    $now = date('Y-m-d H:i:s');

    if ($row === false) {
        $pdo->prepare("INSERT INTO {$sq} (chave, ultimo_numero, created_at, updated_at) VALUES ('global', ?, ?, ?)")
            ->execute([$novo, $now, $now]);
    } elseif ($novo > $atual) {
        $pdo->prepare("UPDATE {$sq} SET ultimo_numero = ?, updated_at = ? WHERE chave = 'global'")
            ->execute([$novo, $now]);
    }

    return $novo;
}
