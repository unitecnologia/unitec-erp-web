# Changelog — Unitec ERP

## 6.4.1.287 (oficial — canal `update`)

Publicação oficial completa com o DEV consolidado (base 6.4.1.286). Hotfixes anteriores preservados (canal próprio).
App OS (canal próprio `unitec-os-app`) não faz parte do ZIP do ERP.

### Devolução de Compra (auditoria completa)
- Segurança, permissões e integridade: gravação/finalização/cancelamento/reabertura sob lock e releitura de situação; numeração própria; log de operações (`ErpOperacaoLog`).
- Estoque: baixa e estorno exatos por depósito/lote (política de estorno); sem estorno inventado em devolução migrada sem movimento.
- Financeiro: abatimento nas contas a pagar e reversão exata na reabertura; base da operação a partir da nota original.
- NF-e de devolução: valores a partir do snapshot/XML da nota original (sem contar IPI/ST/desconto em duplicidade, proporcional em devolução parcial); bloqueio de transmissão de rascunho desatualizado ou sem conferência (fail-closed, tolerâncias de arredondamento).
- Reabrir (F8) e Cancelar (F4): NF-e em rascunho nunca transmitido é descartada localmente (sem SEFAZ/certificado), desvinculada e oculta (status interno `descartada`); o número fica guardado e é marcado como inutilizado pela rotina de inutilização por faixa (F5). NF-e autorizada, em contingência ou com transmissão pendente bloqueia a operação.
- Listagem: coluna "Nº Nota Compra" com visualizador da nota original (somente leitura), busca por Nº Nota Compra, alinhamento de colunas e desempenho (sem consulta por linha).

### Lojas Virtuais / Marketplaces / Expedição
- Mercado Livre movido para Lojas Virtuais; integração TikTok Shop direta (publicação de produtos, mídias, pedidos, NF-e, pacotes/expedição e repasses); coluna/ações de plataforma na Expedição.
- Produtos: dimensões de embalagem. Novas migrations (aplicadas no login após confirmar a atualização).

### Unitec OS API (já na base anterior ao fechamento)
- Histórico: filtros em `GET /api/v1/unitec-os/ordens`
  (`cliente_id`, `cliente`, `equipamento`, `placa`, `excluir_id`), sempre dentro do `scopedQuery` (empresa + técnico).
- Payload OS: campo `cliente_id` em `OrdemServicoApiPayload`.
- Auth `/auth/login` e `/auth/me`: `empresa_nome`, `estoque_id`, `estoque_nome` para o cabeçalho do App OS.

### Já publicado em 6.4.1.286 (mantido no pacote FULL; clientes com 286 já têm)

- Reserva de peças de OS em `estoque_reservas` (`plataforma=os`) via `OsEstoqueReservaService`.
- Migration `2026_12_10_140000_add_ordem_servico_to_estoque_reservas` (obrigatória se o cliente ainda não aplicou 286).
- Bloqueio de status `Finalizada`/`Cancelada` sem fluxo oficial (`statusProibidoSemFluxoOficial`).
- Sync de catálogo com ETag / `since` (`CatalogSyncService` + `SyncController`).
- Auth/device: `EnsureUnitecOsDeviceUser`, flag `bloquear_estoque_negativo` no login.
- Travas fiscais da OS na API (`OsFiscalLock`) e demais contratos `/api/v1/unitec-os`.

### Escopo preservado (fora do App OS / sem regressão)

- Faturamento, financeiro, NFC-e/NF-e/NFS-e, cancelar/reabrir OS: só ERP Filament.
- Força de Vendas, Vendas Internas, Entregas e demais apps: canais/tabelas distintos; reservas compartilham a tabela com plataformas separadas (`mobile` vs `os`).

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
