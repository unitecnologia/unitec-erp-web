-- =============================================================================
-- Importar transportadoras SCV → UNI ERP (HeidiSQL / MySQL do cliente)
-- Origem: C:\SCV\Dados\SCV.FDB (6 registros)
-- Destino: unitec_transportadoras
--
-- Como usar no HeidiSQL:
--   1) Conecte no banco do ERP (ex.: unitec_erp)
--   2) Abra este arquivo (Arquivo → Carregar arquivo SQL…)
--   3) Execute (F9)
--
-- Seguro para reexecução: atualiza se o codigo já existir (UNIQUE codigo).
-- Não fixa o id (usa AUTO_INCREMENT).
-- =============================================================================

START TRANSACTION;

INSERT INTO `unitec_transportadoras`
(
    `codigo`,
    `tipo_pessoa`,
    `cnpj_cpf`,
    `rg_ie`,
    `cep`,
    `proprietario`,
    `apelido`,
    `whatsapp`,
    `endereco`,
    `numero`,
    `bairro`,
    `cidade`,
    `codigo_municipio`,
    `uf`,
    `ativo`,
    `created_at`,
    `updated_at`
)
VALUES
(
    '1', 'J', '04353469002966', '254962980', '88308620',
    'B.TRANSPORTES LTDA', 'B.TRANSPORTES LTDA', '473380282',
    'Rodovia BR-101', '9555', 'Cidade Nova',
    'ITAJAI', '4208203', 'SC', 1, NOW(), NOW()
),
(
    '2', 'J', '00428307000864', NULL, '89070270',
    'EXPRESSO SAO MIGUEL LTDA', 'EXPRESSO SAO MIGUEL LTDA', '4733219700',
    'R BERNARDINO JOSE DE OLIVEIRA', '100', 'BADENFURT',
    'BLUMENAU', '4202404', 'SC', 1, NOW(), NOW()
),
(
    '3', 'J', '52661634002051', '202045360113', '17340000',
    'TRANSPORTADORA RISSO LTDA', 'TRANSPORTADORA RISSO LTDA', '1436043000',
    'RUA THOMAZ PETRI', '140', 'PIS DOMINGOS',
    'BARRA BONITA', '3505302', 'SP', 1, NOW(), NOW()
),
(
    '4', 'J', '34028316000103', NULL, '70002900',
    'EMPRESA BRASILEIRA DE CORREIOS E TELEGRAFOS', 'CORREIOS SEDE', '6132144316',
    'SBN QUADRA 1 BLOCO A', 'S/N', 'ASA NORTE',
    'BRASILIA', '5300108', 'DF', 1, NOW(), NOW()
),
(
    '5', 'J', '46918010000101', '261766937', '88355240',
    'DISK E TENHA LOGISTICA LTDA', 'DISK E TENHA LOGISTICA LTDA', NULL,
    'RUA AUGUSTO STEFFEN', '185', 'STEFFEN',
    'JARAGUA DO SUL', '4208906', 'SC', 1, NOW(), NOW()
),
(
    '6', 'J', '48740351003776', '9032290474', '84043450',
    'BRASPRESS TRANSPORTES URGENTES LTDA', 'BRASPRESS TRANSPORTES URGENTES LTDA', NULL,
    'RODOVIA BR-376', 'S/N', 'COLONIA DONA LUIZA',
    'PONTA GROSSA', '4119905', 'PR', 1, NOW(), NOW()
)
ON DUPLICATE KEY UPDATE
    `tipo_pessoa` = VALUES(`tipo_pessoa`),
    `cnpj_cpf` = VALUES(`cnpj_cpf`),
    `rg_ie` = VALUES(`rg_ie`),
    `cep` = VALUES(`cep`),
    `proprietario` = VALUES(`proprietario`),
    `apelido` = VALUES(`apelido`),
    `whatsapp` = VALUES(`whatsapp`),
    `endereco` = VALUES(`endereco`),
    `numero` = VALUES(`numero`),
    `bairro` = VALUES(`bairro`),
    `cidade` = VALUES(`cidade`),
    `codigo_municipio` = VALUES(`codigo_municipio`),
    `uf` = VALUES(`uf`),
    `ativo` = VALUES(`ativo`),
    `updated_at` = NOW();

COMMIT;

-- Conferência
SELECT `id`, `codigo`, `proprietario`, `apelido`, `cnpj_cpf`, `rg_ie`, `cidade`, `uf`, `ativo`
FROM `unitec_transportadoras`
ORDER BY CAST(`codigo` AS UNSIGNED);
