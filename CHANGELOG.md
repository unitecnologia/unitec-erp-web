# Changelog — Unitec ERP

## Próxima oficial (DEV — ainda não publicar)

Pendências já no código DEV para o próximo pacote `update` (quando autorizado):

- Unitec OS API: filtros de histórico em `GET /api/v1/unitec-os/ordens` (`cliente_id`, `cliente`, `equipamento`, `placa`, `excluir_id`) e `cliente_id` no payload.
- Migration de reservas OS `2026_12_10_140000_add_ordem_servico_to_estoque_reservas` **já foi** incluída em 6.4.1.286; clientes com essa versão já a aplicam. Próximas oficiais mantêm o arquivo no pacote FULL (pasta `database/migrations`).

## 6.4.1.286 (oficial — canal `update`)

Publicação oficial completa com as melhorias e correções homologadas em DEV (base 6.4.1.285).

### PDV
- Acesso Rápido (F3): abas Favoritos/grupos com até 30 atalhos; fotos; modal Livewire isolado (sem remorph do PDV); preços/promoções em lote; miniaturas com cache (fallback para foto original); grupos só na edição.
- Tabela de preços: abertura e novo cupom em VAREJO; troca manual preservada; suspensão grava/restaura tabela; mesa grava/restaura tabela junto da comanda.
- Correções de auditoria: repasse de taxa POS sincronizado com DOM/confirm; limpeza de estado residual de lançamento (F3 e `resetLaunchFlow`); combo de vendedor no finalizar; proteção de preço/tabela residual.
- HotPath / bip: lookup exato de produto; cupom ESC/POS e fechamento alinhados às rotinas atuais.
- Parâmetro de acréscimo no PDV; canhoto POS com taxas de cartão e repasse.

### Financeiro / Cartão
- Cadastro e cálculo de taxas de cartão (formas de pagamento).
- Repasse de taxa no canhoto (PDV, Tela de Venda, OS, Contas a Receber).
- Snapshot de taxa em pagamentos da venda PDV.

### Fiscal
- Ajustes NFC-e/NF-e (payload, DANFE, ICMSSN500, conflitos/consulta).
- Mensagens e fluxos de emissão/simulação PDV.

### OS / Estoque / Apps
- Reserva de estoque vinculada à ordem de serviço; sincronização de reservas.
- Unitec OS: auth/device user, payload de status, sync de catálogo.

### Cadastros / Impressão / Outros
- Lojas virtuais (cadastro/catálogo).
- Editor/modelos de etiquetas e impressão (Device Service / GDI/PDF).
- Licença: tolerância emergencial de comunicação (`emergency_days`).
- Seletores de vendedor/estoque na barra do PDV; combo compartilhado de vendedor.

### Migrations (aplicadas no update oficial)
- `2026_11_25_220000_create_lojas_virtuais_tables`
- `2026_11_26_140000_create_etiqueta_modelos_table`
- `2026_12_09_120000_add_controle_taxas_cartao_and_cartao_taxas_table`
- `2026_12_09_140000_add_cartao_taxa_snapshot_to_pdv_venda_pagamentos`
- `2026_12_09_160000_add_repasse_taxa_cartao_fields`
- `2026_12_09_170000_add_param_pdv_habilitar_acrescimo_to_empresas`
- `2026_12_10_140000_add_ordem_servico_to_estoque_reservas`
- `2026_12_10_220000_add_abas_to_pdv_acesso_rapido_table`

## 6.4.1.285
Snapshot DEV consolidado (PDV, cartão, fiscal, OS, lojas, etiquetas). Substituído no canal `update` pela 6.4.1.286.
