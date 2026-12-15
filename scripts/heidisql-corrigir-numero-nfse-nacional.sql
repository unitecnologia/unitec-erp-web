-- =============================================================================
-- HeidiSQL: corrigir numero_nfse de NFS-e Nacional a partir do XML autorizado
-- =============================================================================
-- Seguro / idempotente:
--   - Altera SOMENTE a coluna numero_nfse
--   - Fonte: tag <nNFSe> do xml_nfse
--   - Não mexe em DPS, XML, chave, status, valores, notas IPM
--   - Pode rodar várias vezes: só atualiza se estiver vazio ou diferente do XML
--
-- Uso recomendado:
--   1) Rode o bloco 1 (SELECT) e confira
--   2) Rode o bloco 2 (UPDATE) só se a conferência estiver correta
--   3) Rode o bloco 3 (SELECT) para validar
-- =============================================================================

-- Prefixo padrão Unitec: unitec_
-- Se a sua base usar outro prefixo, ajuste o nome da tabela.

-- -----------------------------------------------------------------------------
-- 1) CONFERÊNCIA PRÉVIA (não altera nada)
-- -----------------------------------------------------------------------------
SELECT
    id,
    empresa_id,
    status,
    numero_dps AS dps,
    serie_dps,
    numero_nfse AS numero_nfse_banco,
    TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(xml_nfse, '<nNFSe>', -1), '</nNFSe>', 1)) AS nNFSe_xml,
    CASE
        WHEN xml_nfse IS NULL OR xml_nfse = '' THEN 'sem_xml'
        WHEN xml_nfse NOT LIKE '%sped.fazenda.gov.br/nfse%'
             AND xml_nfse NOT LIKE '%<nNFSe>%' THEN 'nao_nacional'
        WHEN TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(xml_nfse, '<nNFSe>', -1), '</nNFSe>', 1)) = '' THEN 'xml_sem_nNFSe'
        WHEN numero_nfse IS NULL OR TRIM(numero_nfse) = '' THEN 'precisa_preencher'
        WHEN TRIM(numero_nfse) <> TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(xml_nfse, '<nNFSe>', -1), '</nNFSe>', 1)) THEN 'precisa_corrigir'
        ELSE 'ok'
    END AS situacao,
    chave_acesso,
    total
FROM unitec_nfses
WHERE xml_nfse LIKE '%sped.fazenda.gov.br/nfse%'
   OR xml_nfse LIKE '%<nNFSe>%'
ORDER BY id;

-- Só as que realmente precisam de ajuste:
SELECT
    id,
    numero_dps AS dps,
    numero_nfse AS numero_nfse_banco,
    TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(xml_nfse, '<nNFSe>', -1), '</nNFSe>', 1)) AS nNFSe_xml
FROM unitec_nfses
WHERE xml_nfse LIKE '%sped.fazenda.gov.br/nfse%'
  AND xml_nfse LIKE '%<nNFSe>%'
  AND TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(xml_nfse, '<nNFSe>', -1), '</nNFSe>', 1)) <> ''
  AND (
        numero_nfse IS NULL
        OR TRIM(numero_nfse) = ''
        OR TRIM(numero_nfse) <> TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(xml_nfse, '<nNFSe>', -1), '</nNFSe>', 1))
      )
ORDER BY id;

-- -----------------------------------------------------------------------------
-- 2) CORREÇÃO (somente numero_nfse)
--    Descomente as linhas do UPDATE abaixo para executar.
-- -----------------------------------------------------------------------------
/*
UPDATE unitec_nfses
SET numero_nfse = TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(xml_nfse, '<nNFSe>', -1), '</nNFSe>', 1))
WHERE xml_nfse LIKE '%sped.fazenda.gov.br/nfse%'
  AND xml_nfse LIKE '%<nNFSe>%'
  AND TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(xml_nfse, '<nNFSe>', -1), '</nNFSe>', 1)) <> ''
  AND (
        numero_nfse IS NULL
        OR TRIM(numero_nfse) = ''
        OR TRIM(numero_nfse) <> TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(xml_nfse, '<nNFSe>', -1), '</nNFSe>', 1))
      );
*/

-- -----------------------------------------------------------------------------
-- 2b) Alternativa: só IDs específicos (ex.: DEV 7,12,13,14)
-- -----------------------------------------------------------------------------
/*
UPDATE unitec_nfses
SET numero_nfse = TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(xml_nfse, '<nNFSe>', -1), '</nNFSe>', 1))
WHERE id IN (7, 12, 13, 14)
  AND xml_nfse LIKE '%<nNFSe>%'
  AND TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(xml_nfse, '<nNFSe>', -1), '</nNFSe>', 1)) <> ''
  AND (
        numero_nfse IS NULL
        OR TRIM(numero_nfse) = ''
        OR TRIM(numero_nfse) <> TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(xml_nfse, '<nNFSe>', -1), '</nNFSe>', 1))
      );
*/

-- -----------------------------------------------------------------------------
-- 3) VALIDAÇÃO PÓS-CORREÇÃO
-- -----------------------------------------------------------------------------
SELECT
    id,
    numero_dps AS dps,
    numero_nfse AS numero_nfse_banco,
    TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(xml_nfse, '<nNFSe>', -1), '</nNFSe>', 1)) AS nNFSe_xml,
    CASE
        WHEN TRIM(numero_nfse) = TRIM(SUBSTRING_INDEX(SUBSTRING_INDEX(xml_nfse, '<nNFSe>', -1), '</nNFSe>', 1))
            THEN 'ok'
        ELSE 'divergente'
    END AS situacao
FROM unitec_nfses
WHERE xml_nfse LIKE '%sped.fazenda.gov.br/nfse%'
ORDER BY id;
