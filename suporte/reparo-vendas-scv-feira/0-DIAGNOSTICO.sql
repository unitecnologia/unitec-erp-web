-- Rode no Heidi (banco do cliente) e confira os resultados.
SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci;

SELECT '1) PDV SCV sem espelho' AS info;
SELECT
  SUM(origem COLLATE utf8mb4_unicode_ci = 'scv') AS total_scv,
  SUM(origem COLLATE utf8mb4_unicode_ci = 'scv' AND venda_id IS NULL) AS scv_sem_venda_id,
  SUM(origem COLLATE utf8mb4_unicode_ci = 'scv' AND venda_id IS NOT NULL) AS scv_com_venda_id,
  SUM(origem IS NULL OR origem COLLATE utf8mb4_unicode_ci = '') AS erp_origem_vazia
FROM unitec_pdv_vendas;

SELECT '2) unitec_vendas por status' AS info;
SELECT status, COUNT(*) qtd, ROUND(SUM(total),2) soma, MIN(data) de, MAX(data) ate
FROM unitec_vendas
GROUP BY status;

SELECT '3) Espelhadas SCV x totais' AS info;
SELECT
  COUNT(*) qtd,
  ROUND(SUM(p.total),2) soma_pdv,
  ROUND(SUM(v.total),2) soma_vendas
FROM unitec_pdv_vendas p
INNER JOIN unitec_vendas v ON v.id = p.venda_id
WHERE p.origem COLLATE utf8mb4_unicode_ci = 'scv' AND p.situacao = 'F';

SELECT '4) Por empresa (o relatório filtra a empresa logada)' AS info;
SELECT v.empresa_id, COUNT(*) qtd, ROUND(SUM(v.total),2) soma
FROM unitec_vendas v
WHERE v.status = 'fechado'
GROUP BY v.empresa_id;

SELECT '5) Fechadas no mês atual (padrão do relatório)' AS info;
SELECT COUNT(*) qtd, ROUND(SUM(total),2) soma
FROM unitec_vendas
WHERE status = 'fechado'
  AND data >= DATE_FORMAT(CURDATE(), '%Y-%m-01')
  AND data <= CURDATE();

SELECT '6) Fechadas 2024-2026 (amplie o período no relatório)' AS info;
SELECT YEAR(data) ano, COUNT(*) qtd, ROUND(SUM(total),2) soma
FROM unitec_vendas
WHERE status = 'fechado'
GROUP BY YEAR(data)
ORDER BY 1;

SELECT '7) Amostra' AS info;
SELECT id, numero, data, status, empresa_id, total, plataforma
FROM unitec_vendas
ORDER BY id DESC
LIMIT 15;
