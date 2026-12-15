-- =============================================================================
-- Reparo vendas migradas SCV — HeidiSQL (FEIRA DAS TOALHAS BALNEARIO)
-- =============================================================================
-- Só dados. Não altera arquivos do ERP.
-- Escopo: pdv_vendas.origem = 'scv' + venda_id nulo.
-- Não mexe em estoque, financeiro, NFC-e/NF-e.
-- Não altera vendas novas do Unitec ERP (origem vazia / já com venda_id).
-- Idempotente: pode rodar de novo (não duplica).
--
-- COMO USAR NO HEIDI:
-- 1) Conecte no banco do cliente (unitec_erp / prefixo unitec_).
-- 2) Rode a seção A (simulação) e confira os números.
-- 3) Backup do banco.
-- 4) Rode a seção B inteira de uma vez (começa com START TRANSACTION).
-- 5) Se os SELECTs finais baterem, COMMIT; senão ROLLBACK.
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET collation_connection = 'utf8mb4_unicode_ci';
SET @origem := CONVERT('scv' USING utf8mb4) COLLATE utf8mb4_unicode_ci;

-- ############################################################################
-- A) SIMULAÇÃO (somente SELECT — seguro)
-- ############################################################################

SELECT 'A1. Proteção — vendas PDV do ERP (origem vazia)' AS passo;
SELECT
  SUM(origem IS NULL OR origem COLLATE utf8mb4_unicode_ci = '') AS erp_origem_vazia,
  SUM((origem IS NULL OR origem COLLATE utf8mb4_unicode_ci = '') AND venda_id IS NOT NULL) AS erp_ja_com_venda_id,
  SUM(origem COLLATE utf8mb4_unicode_ci = @origem AND venda_id IS NULL AND situacao IN ('F','C') AND fechado_em IS NOT NULL) AS scv_pendentes_espelho
FROM unitec_pdv_vendas;

SELECT 'A2. Troco candidatas (pagamentos > total e troco do cabeçalho = 0)' AS passo;
SELECT p.id AS pdv_venda_id, p.numero, p.total,
       ROUND(SUM(g.valor), 2) AS soma_pagamentos,
       ROUND(SUM(g.valor) - p.total, 2) AS excesso,
       ROUND((SUM(g.valor) - p.total) / 2, 2) AS troco_esperado
FROM unitec_pdv_vendas p
INNER JOIN unitec_pdv_venda_pagamentos g ON g.pdv_venda_id = p.id
WHERE p.origem COLLATE utf8mb4_unicode_ci = @origem
  AND p.situacao = 'F'
  AND COALESCE(p.troco, 0) = 0
GROUP BY p.id, p.numero, p.total
HAVING SUM(g.valor) - p.total > 0.004
ORDER BY p.id
LIMIT 50;

SELECT 'A2b. Contagem troco corrigível (linha DINHEIRO = troco esperado)' AS passo;
SELECT COUNT(*) AS corrigiveis
FROM (
  SELECT p.id,
         ROUND((SUM(g.valor) - p.total) / 2, 2) AS troco_esperado
  FROM unitec_pdv_vendas p
  INNER JOIN unitec_pdv_venda_pagamentos g ON g.pdv_venda_id = p.id
  WHERE p.origem COLLATE utf8mb4_unicode_ci = @origem
    AND p.situacao = 'F'
    AND COALESCE(p.troco, 0) = 0
  GROUP BY p.id, p.total
  HAVING SUM(g.valor) - p.total > 0.004
) c
WHERE EXISTS (
  SELECT 1 FROM unitec_pdv_venda_pagamentos x
  WHERE x.pdv_venda_id = c.id
    AND x.forma COLLATE utf8mb4_unicode_ci = 'DINHEIRO'
    AND ABS(x.valor - c.troco_esperado) < 0.006
);

SELECT 'A3. Espelho pendente (F/C scv sem venda_id)' AS passo;
SELECT COUNT(*) AS pendentes,
       ROUND(SUM(p.total), 2) AS soma_totais
FROM unitec_pdv_vendas p
INNER JOIN unitec_pdv_caixa_sessoes s ON s.id = p.pdv_caixa_sessao_id
WHERE p.venda_id IS NULL
  AND p.origem COLLATE utf8mb4_unicode_ci = @origem
  AND p.situacao IN ('F', 'C')
  AND p.fechado_em IS NOT NULL;

SELECT 'A3b. Conflitos de número (já existe em unitec_vendas)' AS passo;
SELECT COUNT(*) AS conflitos
FROM unitec_pdv_vendas p
WHERE p.venda_id IS NULL
  AND p.origem COLLATE utf8mb4_unicode_ci = @origem
  AND p.situacao IN ('F', 'C')
  AND p.fechado_em IS NOT NULL
  AND EXISTS (
    SELECT 1 FROM unitec_vendas v WHERE v.numero COLLATE utf8mb4_unicode_ci = CONVERT(CAST(p.numero AS CHAR) USING utf8mb4) COLLATE utf8mb4_unicode_ci
  );

SELECT 'A4. Totais atuais unitec_vendas (referência)' AS passo;
SELECT status, COUNT(*) AS qtd, ROUND(SUM(total), 2) AS soma
FROM unitec_vendas
GROUP BY status;


-- ############################################################################
-- B) APLICAR (rode só depois da simulação + backup)
--    No Heidi: execute do START TRANSACTION até o último SELECT de conferência.
--    Depois: COMMIT;   ou, se algo estranho: ROLLBACK;
-- ############################################################################

START TRANSACTION;

SET @origem := CONVERT('scv' USING utf8mb4) COLLATE utf8mb4_unicode_ci;
SET @consumidor := (
  SELECT id FROM unitec_people
  WHERE codigo COLLATE utf8mb4_unicode_ci IN ('CF', '000001')
  ORDER BY CASE WHEN codigo COLLATE utf8mb4_unicode_ci = 'CF' THEN 0 ELSE 1 END, id
  LIMIT 1
);

-- ----- B1. Troco: remove linha DINHEIRO = troco e grava no cabeçalho -----
DROP TEMPORARY TABLE IF EXISTS tmp_scv_troco;
CREATE TEMPORARY TABLE tmp_scv_troco (
  pdv_venda_id BIGINT NOT NULL PRIMARY KEY,
  pagamento_id BIGINT NOT NULL,
  troco DECIMAL(12,2) NOT NULL
);

INSERT INTO tmp_scv_troco (pdv_venda_id, pagamento_id, troco)
SELECT z.pdv_venda_id, z.pagamento_id, z.troco_esperado
FROM (
  SELECT c.id AS pdv_venda_id,
         (
           SELECT x.id
           FROM unitec_pdv_venda_pagamentos x
           WHERE x.pdv_venda_id = c.id
             AND x.forma COLLATE utf8mb4_unicode_ci = 'DINHEIRO'
             AND ABS(x.valor - c.troco_esperado) < 0.006
           ORDER BY x.id DESC
           LIMIT 1
         ) AS pagamento_id,
         c.troco_esperado
  FROM (
    SELECT p.id,
           ROUND((SUM(g.valor) - p.total) / 2, 2) AS troco_esperado
    FROM unitec_pdv_vendas p
    INNER JOIN unitec_pdv_venda_pagamentos g ON g.pdv_venda_id = p.id
    WHERE p.origem COLLATE utf8mb4_unicode_ci = @origem
      AND p.situacao = 'F'
      AND COALESCE(p.troco, 0) = 0
    GROUP BY p.id, p.total
    HAVING SUM(g.valor) - p.total > 0.004
  ) c
) z
WHERE z.pagamento_id IS NOT NULL;

DELETE g
FROM unitec_pdv_venda_pagamentos g
INNER JOIN tmp_scv_troco t ON t.pagamento_id = g.id;

UPDATE unitec_pdv_vendas p
INNER JOIN tmp_scv_troco t ON t.pdv_venda_id = p.id
SET p.troco = t.troco
WHERE p.origem COLLATE utf8mb4_unicode_ci = @origem
  AND COALESCE(p.troco, 0) = 0;

SELECT 'B1. Troco aplicado' AS passo, COUNT(*) AS linhas FROM tmp_scv_troco;

-- ----- B2. Espelho: cria unitec_vendas só para scv sem venda_id -----
DROP TEMPORARY TABLE IF EXISTS tmp_scv_espelho;
CREATE TEMPORARY TABLE tmp_scv_espelho (
  pdv_venda_id BIGINT NOT NULL PRIMARY KEY,
  numero VARCHAR(20) NOT NULL,
  empresa_id BIGINT NOT NULL,
  person_id BIGINT NULL,
  vendedor_id BIGINT NULL,
  vendedor_nome VARCHAR(191) NULL,
  total DECIMAL(12,2) NOT NULL,
  forma_pagamento VARCHAR(191) NULL,
  fiscal TINYINT NOT NULL,
  situacao CHAR(1) NOT NULL,
  fechado_em DATETIME NOT NULL,
  aberto_em DATETIME NULL,
  UNIQUE KEY uq_numero (numero)
);

INSERT INTO tmp_scv_espelho (
  pdv_venda_id, numero, empresa_id, person_id, vendedor_id, vendedor_nome,
  total, forma_pagamento, fiscal, situacao, fechado_em, aberto_em
)
SELECT
  p.id,
  CAST(p.numero AS CHAR),
  s.empresa_id,
  p.person_id,
  p.vendedor_id,
  p.vendedor_nome,
  p.total,
  NULL,
  COALESCE(p.fiscal, 0),
  p.situacao,
  p.fechado_em,
  p.aberto_em
FROM unitec_pdv_vendas p
INNER JOIN unitec_pdv_caixa_sessoes s ON s.id = p.pdv_caixa_sessao_id
WHERE p.venda_id IS NULL
  AND p.origem COLLATE utf8mb4_unicode_ci = @origem
  AND p.situacao IN ('F', 'C')
  AND p.fechado_em IS NOT NULL
  AND CONVERT(CAST(p.numero AS CHAR) USING utf8mb4) COLLATE utf8mb4_unicode_ci <> ''
  AND NOT EXISTS (
    SELECT 1 FROM unitec_vendas v WHERE v.numero COLLATE utf8mb4_unicode_ci = CONVERT(CAST(p.numero AS CHAR) USING utf8mb4) COLLATE utf8mb4_unicode_ci
  );

-- Formas a partir dos pagamentos (após correção do troco)
UPDATE tmp_scv_espelho e
LEFT JOIN (
  SELECT pdv_venda_id,
         GROUP_CONCAT(DISTINCT TRIM(forma) ORDER BY id SEPARATOR ' / ') AS formas
  FROM unitec_pdv_venda_pagamentos
  WHERE valor > 0
  GROUP BY pdv_venda_id
) f ON f.pdv_venda_id = e.pdv_venda_id
SET e.forma_pagamento = NULLIF(TRIM(COALESCE(f.formas, '')), '');

UPDATE tmp_scv_espelho e
INNER JOIN unitec_pdv_vendas p ON p.id = e.pdv_venda_id
SET e.forma_pagamento = COALESCE(NULLIF(e.forma_pagamento, ''), p.forma_pagamento, '');

SELECT 'B2. Candidatos a espelho (sem conflito de número)' AS passo, COUNT(*) AS qtd FROM tmp_scv_espelho;

INSERT INTO unitec_vendas (
  empresa_id, numero, data, hora, hora_abertura, cliente_id, vendedor_id, vendedor_nome,
  total, forma_pagamento, status, tipo, plataforma, created_at, updated_at
)
SELECT
  e.empresa_id,
  e.numero,
  DATE(e.fechado_em),
  TIME(e.fechado_em),
  IF(e.aberto_em IS NULL, NULL, TIME(e.aberto_em)),
  COALESCE(e.person_id, @consumidor),
  e.vendedor_id,
  e.vendedor_nome,
  e.total,
  e.forma_pagamento,
  IF(e.situacao = 'C', 'cancelado', 'fechado'),
  IF(e.fiscal <> 0, 'cupom', 'pedido'),
  'pdv',
  e.fechado_em,
  e.fechado_em
FROM tmp_scv_espelho e;

-- Vincula pdv → vendas pelo número (só onde ainda null e origem scv)
UPDATE unitec_pdv_vendas p
INNER JOIN unitec_vendas v ON v.numero COLLATE utf8mb4_unicode_ci = CONVERT(CAST(p.numero AS CHAR) USING utf8mb4) COLLATE utf8mb4_unicode_ci
INNER JOIN tmp_scv_espelho e ON e.pdv_venda_id = p.id
SET p.venda_id = v.id
WHERE p.origem COLLATE utf8mb4_unicode_ci = @origem
  AND p.venda_id IS NULL;

-- Itens
INSERT INTO unitec_venda_itens (
  venda_id, product_id, quantidade, valor_item, total, created_at, updated_at
)
SELECT
  p.venda_id,
  i.product_id,
  i.quantidade,
  i.preco_unitario,
  i.total,
  e.fechado_em,
  e.fechado_em
FROM tmp_scv_espelho e
INNER JOIN unitec_pdv_vendas p ON p.id = e.pdv_venda_id
INNER JOIN unitec_pdv_venda_itens i ON i.pdv_venda_id = e.pdv_venda_id
WHERE p.venda_id IS NOT NULL
  AND i.product_id IS NOT NULL;

SELECT 'B3. Espelho criado' AS passo,
       (SELECT COUNT(*) FROM tmp_scv_espelho) AS vendas_esperadas,
       (SELECT COUNT(*) FROM unitec_pdv_vendas p
          INNER JOIN tmp_scv_espelho e ON e.pdv_venda_id = p.id
         WHERE p.venda_id IS NOT NULL) AS pdv_vinculadas,
       (SELECT COUNT(*) FROM unitec_venda_itens vi
          INNER JOIN unitec_pdv_vendas p ON p.venda_id = vi.venda_id
          INNER JOIN tmp_scv_espelho e ON e.pdv_venda_id = p.id) AS itens_criados;

-- Sequência global (evita colisão com novas vendas do ERP)
INSERT INTO unitec_venda_numero_sequencias (chave, ultimo_numero, created_at, updated_at)
SELECT 'global',
       COALESCE(MAX(CAST(numero AS UNSIGNED)), 0),
       NOW(), NOW()
FROM unitec_vendas
WHERE numero REGEXP '^[0-9]+$'
ON DUPLICATE KEY UPDATE
  ultimo_numero = GREATEST(ultimo_numero, VALUES(ultimo_numero)),
  updated_at = VALUES(updated_at);

SELECT 'B4. Conferência pós-reparo' AS passo;
SELECT
  (SELECT COUNT(*) FROM unitec_pdv_vendas
    WHERE origem COLLATE utf8mb4_unicode_ci = @origem AND venda_id IS NULL AND situacao IN ('F','C') AND fechado_em IS NOT NULL) AS scv_ainda_pendentes,
  (SELECT COUNT(*) FROM (
      SELECT p.id
      FROM unitec_pdv_vendas p
      INNER JOIN unitec_pdv_venda_pagamentos g ON g.pdv_venda_id = p.id
      WHERE p.origem COLLATE utf8mb4_unicode_ci = @origem AND p.situacao = 'F' AND COALESCE(p.troco,0) = 0
      GROUP BY p.id, p.total
      HAVING SUM(g.valor) - p.total > 0.004
   ) x) AS ainda_com_excesso_pagto,
  (SELECT ROUND(SUM(p.total),2) FROM unitec_pdv_vendas p
     INNER JOIN unitec_vendas v ON v.id = p.venda_id
    WHERE p.origem COLLATE utf8mb4_unicode_ci = @origem AND p.situacao = 'F') AS soma_scv_f,
  (SELECT ROUND(SUM(v.total),2) FROM unitec_pdv_vendas p
     INNER JOIN unitec_vendas v ON v.id = p.venda_id
    WHERE p.origem COLLATE utf8mb4_unicode_ci = @origem AND p.situacao = 'F') AS soma_vendas_f;

SELECT 'B5. Se estiver ok: COMMIT;   Se não: ROLLBACK;' AS instrucao;

-- COMMIT;
-- ROLLBACK;
