-- =============================================================================
-- Correção reforçada (HeidiSQL) — FEIRA DAS TOALHAS BALNEARIO
-- =============================================================================
-- Use se o script anterior "processou" mas o Relatório de Vendas Geral ficou vazio.
-- Não usa TEMPORARY TABLE (mais confiável no Heidi).
-- Só origem=scv + venda_id nulo. Não mexe estoque/financeiro/fiscal.
--
-- 1) Rode 0-DIAGNOSTICO.sql antes.
-- 2) Backup.
-- 3) Rode ESTE arquivo inteiro.
-- 4) No fim: COMMIT;  (ou ROLLBACK;)
-- 5) No relatório: período de 01/01/2024 a 31/12/2026, situação FECHADO, Gerar.
-- =============================================================================

SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;
SET collation_connection = 'utf8mb4_unicode_ci';

START TRANSACTION;

SET @origem := CONVERT('scv' USING utf8mb4) COLLATE utf8mb4_unicode_ci;
SET @consumidor := (
  SELECT id FROM unitec_people
  WHERE codigo COLLATE utf8mb4_unicode_ci IN ('CF', '000001')
  ORDER BY CASE WHEN codigo COLLATE utf8mb4_unicode_ci = 'CF' THEN 0 ELSE 1 END, id
  LIMIT 1
);

-- Tabela auxiliar física (não TEMPORARY)
DROP TABLE IF EXISTS unitec__tmp_scv_espelho;
CREATE TABLE unitec__tmp_scv_espelho (
  pdv_venda_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
  numero VARCHAR(20) NOT NULL,
  empresa_id BIGINT UNSIGNED NOT NULL,
  person_id BIGINT UNSIGNED NULL,
  vendedor_id BIGINT UNSIGNED NULL,
  vendedor_nome VARCHAR(191) NULL,
  total DECIMAL(12,2) NOT NULL,
  forma_pagamento VARCHAR(191) NULL,
  fiscal TINYINT NOT NULL DEFAULT 0,
  situacao CHAR(1) NOT NULL,
  fechado_em DATETIME NOT NULL,
  aberto_em DATETIME NULL,
  UNIQUE KEY uq_numero (numero)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 1) Religa pdv já espelhado cujo venda_id ficou nulo (número com/sem espaços)
UPDATE unitec_pdv_vendas p
INNER JOIN unitec_vendas v
  ON TRIM(v.numero) COLLATE utf8mb4_unicode_ci = TRIM(CAST(p.numero AS CHAR CHARACTER SET utf8mb4)) COLLATE utf8mb4_unicode_ci
SET p.venda_id = v.id
WHERE p.origem COLLATE utf8mb4_unicode_ci = @origem
  AND p.venda_id IS NULL
  AND p.situacao IN ('F', 'C');

SELECT 'Relink feitos' AS passo, ROW_COUNT() AS linhas;

-- 2) Candidatos ainda sem venda_id
INSERT INTO unitec__tmp_scv_espelho (
  pdv_venda_id, numero, empresa_id, person_id, vendedor_id, vendedor_nome,
  total, forma_pagamento, fiscal, situacao, fechado_em, aberto_em
)
SELECT
  p.id,
  TRIM(CAST(p.numero AS CHAR CHARACTER SET utf8mb4)),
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
  AND TRIM(CAST(p.numero AS CHAR CHARACTER SET utf8mb4)) <> ''
  AND NOT EXISTS (
    SELECT 1 FROM unitec_vendas v
    WHERE TRIM(v.numero) COLLATE utf8mb4_unicode_ci
        = TRIM(CAST(p.numero AS CHAR CHARACTER SET utf8mb4)) COLLATE utf8mb4_unicode_ci
  );

UPDATE unitec__tmp_scv_espelho e
LEFT JOIN (
  SELECT pdv_venda_id,
         GROUP_CONCAT(DISTINCT TRIM(forma) ORDER BY id SEPARATOR ' / ') AS formas
  FROM unitec_pdv_venda_pagamentos
  WHERE valor > 0
  GROUP BY pdv_venda_id
) f ON f.pdv_venda_id = e.pdv_venda_id
SET e.forma_pagamento = NULLIF(TRIM(COALESCE(f.formas, '')), '');

UPDATE unitec__tmp_scv_espelho e
INNER JOIN unitec_pdv_vendas p ON p.id = e.pdv_venda_id
SET e.forma_pagamento = COALESCE(NULLIF(e.forma_pagamento, ''), p.forma_pagamento, '');

SELECT 'Candidatos novos' AS passo, COUNT(*) AS qtd FROM unitec__tmp_scv_espelho;

-- 3) Cria vendas
INSERT INTO unitec_vendas (
  empresa_id, numero, data, hora, hora_abertura, cliente_id, vendedor_id, vendedor_nome,
  total, forma_pagamento, status, tipo, plataforma, requer_entrega, created_at, updated_at
)
SELECT
  e.empresa_id,
  e.numero,
  DATE(e.fechado_em),
  TIME_FORMAT(e.fechado_em, '%H:%i:%s'),
  IF(e.aberto_em IS NULL, NULL, TIME_FORMAT(e.aberto_em, '%H:%i:%s')),
  COALESCE(e.person_id, @consumidor),
  e.vendedor_id,
  e.vendedor_nome,
  e.total,
  e.forma_pagamento,
  IF(e.situacao = 'C', 'cancelado', 'fechado'),
  IF(e.fiscal <> 0, 'cupom', 'pedido'),
  'pdv',
  0,
  e.fechado_em,
  e.fechado_em
FROM unitec__tmp_scv_espelho e;

-- 4) Vincula
UPDATE unitec_pdv_vendas p
INNER JOIN unitec__tmp_scv_espelho e ON e.pdv_venda_id = p.id
INNER JOIN unitec_vendas v
  ON TRIM(v.numero) COLLATE utf8mb4_unicode_ci = e.numero COLLATE utf8mb4_unicode_ci
SET p.venda_id = v.id
WHERE p.origem COLLATE utf8mb4_unicode_ci = @origem
  AND p.venda_id IS NULL;

-- 5) Itens (só os que ainda não têm item na venda)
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
FROM unitec__tmp_scv_espelho e
INNER JOIN unitec_pdv_vendas p ON p.id = e.pdv_venda_id
INNER JOIN unitec_pdv_venda_itens i ON i.pdv_venda_id = e.pdv_venda_id
WHERE p.venda_id IS NOT NULL
  AND i.product_id IS NOT NULL
  AND NOT EXISTS (
    SELECT 1 FROM unitec_venda_itens vi
    WHERE vi.venda_id = p.venda_id AND vi.product_id = i.product_id
      AND vi.quantidade = i.quantidade AND vi.total = i.total
  );

-- 6) Sequência
INSERT INTO unitec_venda_numero_sequencias (chave, ultimo_numero, created_at, updated_at)
SELECT 'global', COALESCE(MAX(CAST(TRIM(numero) AS UNSIGNED)), 0), NOW(), NOW()
FROM unitec_vendas
WHERE TRIM(numero) REGEXP '^[0-9]+$'
ON DUPLICATE KEY UPDATE
  ultimo_numero = GREATEST(ultimo_numero, VALUES(ultimo_numero)),
  updated_at = VALUES(updated_at);

-- 7) Conferência
SELECT 'Conferência' AS passo;
SELECT
  (SELECT COUNT(*) FROM unitec_pdv_vendas
    WHERE origem COLLATE utf8mb4_unicode_ci = @origem
      AND venda_id IS NULL AND situacao IN ('F','C') AND fechado_em IS NOT NULL) AS scv_ainda_pendentes,
  (SELECT COUNT(*) FROM unitec_vendas WHERE status = 'fechado') AS vendas_fechadas,
  (SELECT COUNT(*) FROM unitec_vendas
    WHERE status = 'fechado'
      AND data >= DATE_FORMAT(CURDATE(), '%Y-%m-01')) AS fechadas_mes_atual,
  (SELECT empresa_id FROM unitec_vendas WHERE status='fechado' GROUP BY empresa_id ORDER BY COUNT(*) DESC LIMIT 1) AS empresa_mais_vendas;

DROP TABLE IF EXISTS unitec__tmp_scv_espelho;

SELECT 'Se scv_ainda_pendentes=0 e vendas_fechadas>0: COMMIT;  Senão: ROLLBACK;' AS instrucao;
SELECT 'No relatório: período 01/01/2024 a 31/12/2026, situação FECHADO, empresa correta, Gerar.' AS dica;

-- COMMIT;
-- ROLLBACK;
