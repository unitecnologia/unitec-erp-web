# Changelog — Unitec ERP

## 6.4.1.302 (oficial — canal `update`)

Base anterior: **6.4.1.301**. A liberação aos clientes permanece no portal.

### Portal do Contador

- Competência da NFC-e passa a usar o `dhEmi` do XML; na ausência, a data fiscal original do ERP. Não usa data de sincronização, `created_at` nem a data do envio.
- Documento sem data fiscal original deixa de ser enviado, para não cair na competência do dia da transmissão.
- Cancelamento e regularização de contingência reenviam a mesma chave de acesso, sem duplicar o documento.
- NFC-e autorizada após contingência vai ao portal como emitida, mesmo com `tpEmis=9` no XML.
- Originais canceladas por substituição permanecem no histórico e podem ser reenviadas pela chave original.
- Reenvio relê a NFC-e na hora, com competência, situação e XML atuais.
- No DEV (`APP_ENV=local`) o envio, o teste e o vínculo com o portal ficam bloqueados. No cliente (`APP_ENV=production`) o parâmetro da empresa continua valendo.

## 6.4.1.301 (oficial — canal `update`)

Base anterior: **6.4.1.300**. A liberação aos clientes permanece no portal.

### PDV — Acesso Rápido (F3)

- Quantidade digitada no Código antes do F3 (`3*`, `1,5*`) entra no lançamento, com preço/promoção/atacado na quantidade real.
- Não reaproveita quantidade, preço ou tabela do item anterior; fecha o modal e devolve o foco ao Código.
- Abertura atrasada não reabre o F3 depois do lançamento ou do Esc.
- Limpa o Código só se ainda for o valor capturado no F3; não apaga bip ou digitação nova.

## 6.4.1.300 (oficial — canal `update`)

Base anterior: **6.4.1.299**. A liberação aos clientes permanece no portal.

### Caixa (Livro / Caixa Geral)

- Totais da lista (saldo anterior, entrada, saída) em um único passe; rodapé troca o HTML inteiro ao mudar de conta, sem residual da conta anterior.
- Agrupamento visual da grade com uma leitura das chaves da página; consulta PDV e schema com cache por request.
- Não exclui par de transferência quando o período do movimento já está fechado.
- Mensagem de bloqueio do CAIXA GERAL lista terminal, sessão, usuário e conta PDV ainda abertos.

### PDV e terminais

- **Financeiro → Sessões PDV Abertas** (administrador): encerramento oficial da sessão pela retaguarda, com dinheiro contado, motivo e lançamento no Livro Caixa.
- Fechamento F2 do PDV passa pelo mesmo serviço de encerramento (idempotente; bloqueia se houver venda em espera).
- Não inativa nem exclui terminal com caixa PDV aberto.

### Cadastro de produtos

- Após salvar ou incluir, a lista reabre pelo código de barras quando houver, senão pelo código interno.

### Atualização oficial

- Após o apply, o cliente recarrega o login quando o runtime estiver pronto (evita 404 do Livewire no snapshot antigo).
- Cópia do pacote compara arquivo idêntico e não regrava; ignora resíduo `public/%SystemDrive%`.
- Geração do ZIP exclui SQLite local, ZIP avulso na raiz e pasta `%SystemDrive%` do cache do Windows.

## 6.4.1.299 (oficial — canal `update`)

Base anterior: **6.4.1.298** (inclui o hotfix `6.4.1.298` HF1). A liberação aos clientes permanece no portal.

### Cadastro de produtos

- F5 e Salvar gravam as alterações pendentes do formulário (preço, descrição, custo, atacado, especial), inclusive com CEST vazio (consolidado do HF1).
- Depois de salvar ou cancelar, a lista reabre no mesmo contexto e destaca o produto.

### Compras, notas de fornecedor e preços

- Lançamento de compras: grade com colunas configuráveis, lotes, Enter na grade e parâmetro **Gerar financeiro nas compras por padrão**.
- Finalizar e reabrir compra respeitam preços da empresa ativa. Reabrir continua bloqueado se houver devolução vinculada.
- Notas de fornecedor: período inicial dos últimos 30 dias, coluna **Nº Compra** e busca padrão por número.
- Ajusta Preços trabalha no preço da empresa da sessão, limita a seleção a 500 itens e pede confirmação antes de gravar.

### NF-e, NFC-e e DANFE

- DANFE e espelho da NF-e passam a exibir IBS/CBS/IS a partir do XML autorizado (RTC).
- Cupom, DANFE A4 e impressão da NFC-e leem os totais RTC do XML gravado.
- Informações complementares da NF-e incluem o texto da Lei 12.741 quando houver tributo aproximado, sem duplicar o que o operador já escreveu.
- **F11 Enviar Transportadora**: ZIP das NF-e autorizadas por transportadora e período, com envio por e-mail ou WhatsApp.

### PDV, início e atualização

- Barra do PDV com a marca Unitecnologia, **Busca Preço** na barra e **Resumo de Caixa** em Opções.
- A home mostra a marca Unitecnologia.
- A atualização oficial não fica presa em 99% pelo gateway do WhatsApp: espera até 60 s e, se ainda estiver em andamento, conclui o ERP e deixa o upgrade seguir com backup e rollback.
- Livewire atualizado para 3.8.12.

## 6.4.1.298 (oficial — canal `update`)

Base anterior: **6.4.1.297** (inclui o hotfix `6.4.1.297` HF1). A liberação aos clientes permanece no portal.

### PDV

- Pesquisa inicia sempre por **código de barras**. **Insert** alterna BARRAS → REFERÊNCIA → CÓDIGO INTERNO, com busca exclusiva pelo tipo, título atualizado na hora e foco no campo.
- Cada leitura vai para a fila junto com o seu tipo. Código ambíguo (inclusive barras × barras da caixa) nunca é lançado automaticamente.
- Etiqueta de balança no Caixa Rápido (modo BARRAS, com leitura de etiqueta habilitada) volta a lançar o produto pesado.
- Bip, F6 e demais ações do PDV não se sobrescrevem mais na sessão: requisições do PDV são serializadas, a grade e o TOTAL seguem sempre o cupom do servidor.
- F7: atalhos de pagamento em fila, sessão de fechamento por abertura e valores automáticos que somem ao digitar.
- Terminal com PDV habilitado/desabilitado no cadastro de Terminais.
- Portal do Contador fora do fechamento do PDV, log de tempos da NFC-e e descrição do item no cupom conforme parâmetro (consolidado do HF1).

### NFC-e

- Tempo máximo de resposta da NFC-e no PDV configurável (7 a 30 s) em Config. Fiscais.
- NFC-e substituída por contingência no fechamento: a substituta é transmitida e a original cancelada/inutilizada fora do caixa (tarefa agendada).

### Notas de fornecedores e compras

- Importação de XML com progresso, valor comercial do item do XML e custos/lotes do XML na compra gerada.

### Backup

- Envio ao portal com retomada e trava entre operações de backup; backup pré-update espera outra operação em andamento e confere espaço em disco.

## 6.4.1.297 (oficial — canal `update`)

Base anterior: **6.4.1.296**. Substitui o hotfix `6.4.1.296-hf2` no canal oficial. A liberação automática aos clientes permanece no portal.

### SuperTEF

- Log dedicado em `storage/logs/supertef.log`, sem chave, token nem cartão.
- A requisição HTTPS usa o `cacert.pem` do ERP, com validação SSL ligada.

### PDV

- Acréscimo no fechamento fica sempre disponível. A migration remove `param_pdv_habilitar_acrescimo` e `param_acrescimo_maximo`. O repasse de taxa continua pela forma de pagamento.
- Cartão manual: coluna **Total a cobrar**, parcelas recalculadas ao mudar a quantidade, consulta de taxas com setas locais e repasse reconciliado ao trocar finalizadora ou totais.

### NFC-e

- Falha ao montar, assinar ou gravar antes do envio à SEFAZ fica na aba **Gravados**, com o motivo no rodapé.
- Série **0** vale nos caixas (0–889). A numeração só avança com terminal apto a emitir.
- Índices em `pdv_vendas.fechado_em` e em `pdv_venda_nfce (empresa_id, status, autorizada_em)` para listagem e pacote do contador.

### NF-e, inutilização e contador

- Inutilização de NF-e grava protocolo e XML `procInutNFe` em `nfe_inutilizacoes` a partir desta versão.
- Pacote mensal e relatório de NF-e passam a incluir as faixas inutilizadas. NFC-e exporta o pacote em lotes e registra divergência de `dhEmi`.
- O ERP envia inutilização confirmada (cStat 102/563) ao Portal do Contador. Se o portal ainda recusar o tipo `NF_INUTILIZADA`, o envio fica marcado como ignorado e o ZIP/e-mail do contador segue com o XML.

### Força de Vendas, OS e relatórios

- Tela de Venda: a trava de edição permanece com pulso periódico; perder a trava ou pedido já faturado interrompe a edição. Repasse de cartão e desconto importado seguem o fechamento.
- Faturamento da OS sincroniza desconto e acréscimo com a tela, valida o teto de desconto e mantém o acréscimo disponível.
- Histórico / Vendas Geral: filtro fiscal por NF-e, NFC-e e Pedido, em combinação livre.

### Instalação e desempenho

- Instalação nova do MariaDB 11.4 leva o runtime ICU 72 (`icuin`/`icuuc`) para o `mysqld` subir em PC sem essas DLLs.
- Login e checagem de schema memorizam o resultado no mesmo request. Listagem NFC-e usa uma consulta para abas e rodapé. Livewire estático em `public/livewire` após `unitec:filament-cache`.

## 6.4.1.296 (oficial — canal `update`)

Base anterior: **6.4.1.295**. Substitui o hotfix `6.4.1.295-hf1` no canal oficial.

### SuperTEF

- A cobrança não consulta `UNITEC_SUPERTEF_PDV` nem `UNITEC_SUPERTEF_PDV_ALLOW_LOCAL`. Ligar ou desligar fica só no cadastro do terminal: ativo, provedor SuperTEF, POS, chave do cliente e token da software house.
- Se a cobrança nem sai, o PDV mostra `Antes do envio:` com o motivo (cadastro incompleto ou segredo gravado que esta instalação não lê).
- Se a API recusar, o PDV mostra `Resposta da API SuperTEF (HTTP n):` com o texto da API. Falha de rede avisa que não houve novo envio.
- A mensagem não inclui chave, token nem texto cifrado. Continua um único POST. Cartão manual permanece fora do SuperTEF.

## 6.4.1.295 (oficial — canal `update`)

Base anterior: **6.4.1.294**. Hotfixes anteriores permanecem no canal próprio (não misturados neste ZIP).

### SuperTEF

- Padrão ligado em qualquer ambiente. `UNITEC_SUPERTEF_PDV=false` bloqueia globalmente, inclusive no DEV.
- O PDV só cobra se o terminal estiver ativo, no provedor SuperTEF, com POS_ID, chave do cliente e token da software house.
- Cartão manual (canhoto) permanece fora desse fluxo.

### Caixa PDV

- Retaguarda → Caixa volta a abrir a conta CAIXA PDV. A consulta virtual passa a expor `forma_pagamento_id` (NULL nos movimentos de sessão) para o resumo de meios.
- Migration adiciona `user_id` opcional em `pdv_caixa_movimentos`. Lançamentos novos gravam o operador; sessões e saldos existentes não são recalculados nem fechados.
- Sessão do PDV fica presa ao navegador (cookie) e à conta Caixa PDV. Duplicata ou sessão antiga sem conta bloqueia o uso e não escolhe outra sessão.

### Preço de venda

- Preço de varejo `0,00` é gravado como zero. Valor negativo continua inválido.
- Produto sem preço pede o valor no PDV. Mesas e Força de Vendas não aceitam item com preço zerado.

### Ordem de Serviço

- OS histórica importada (`roilson-csv`) não reabre, não cancela, não recalcula e não é alterada pelo aplicativo.
- Peça sem preço de venda no app só entra se a empresa permitir informar o valor.

### Cadastro de pessoa

- Inativar o cadastro não exige CEP.

## 6.4.1.294 (oficial — canal `update`)

Base anterior: **6.4.1.293**. Hotfixes anteriores permanecem no canal próprio (não misturados neste ZIP). Pacote FULL: inclui as correções da 293 (NFC-e 537, PDV/F7, desconto por finalizadora, atalhos).

### WhatsApp Gateway (Baileys 7.2.2)

- Instalador e UPDATE usam o mesmo `gateway-deps.zip` + `gateway-deps.json` (SHA256). Cliente não executa `npm`.
- Código (`index.js`) e `node_modules` só entram juntos, depois de parar o processo antigo; rollback restaura os dois.
- `/health` informa gateway, Baileys e Node (sem credenciais). Só marca atualizado se a versão em execução bater com o manifesto.
- `LOG_LEVEL=warning` do Laravel mapeado para `warn` (pino). Start real força `warn`.
- Espera de 6 h só no mesmo ZIP e mesma versão do ERP; `--apply` no UPDATE, `--force` e versão nova tentam na hora. Processo que não parou (`adiado`) não entra nessa espera.
- Sessões preservadas; 401 continua em quarentena. Falha do gateway não impede o apply do ERP (log `NAO atualizado`).

## 6.4.1.293 (oficial — canal `update`)

Base anterior: **6.4.1.292**. Hotfixes anteriores permanecem no canal próprio (não misturados neste ZIP).

### NFC-e — rejeição 537 (desconto)

- Rateio fiscal do desconto de cabeçalho nas `vDesc` dos itens (sem duplicar desconto de produto). `ICMSTot/vDesc` = soma dos itens; total da venda inalterado.
- F5 consulta a chave antes de regenerar. Autorizada/cancelada/denegada não remonta. cStat 217 libera regeneração. **464/703/704** e falha de comunicação interrompem (nada é regenerado nem enviado).
- XML original arquivado. Número, série e chave preservados no mesmo mês. `dhEmi` original da venda no XML 537.
- NFC-e 13279: `vTroco` a partir do POS já registrado, sem inventar pagamento.
- Validação local dos totais antes do envio. Travas de concorrência no F5.

### PDV / Tela de Vendas (F7)

- Isolamento de atalhos com modal aberto; letras em campos de dinheiro/% não disparam finalizadora.
- Desconto automático por finalizadora (cadastro, desligado por padrão).

## 6.4.1.291 (oficial — canal `update`)

Base anterior: **6.4.1.290**. Hotfixes anteriores preservados (canal próprio).

### Barra superior: papel e endereço de rede

- Servidor: a barra mostra `Servidor: <IP de rede>`. Estação (banco remoto): mostra `Estação: servidor <endereço do servidor>`. Substitui o IP do navegador (127.0.0.1). Usa só a configuração existente, sem consulta ao banco.

### NFC-e: ordenação padrão

- A listagem abre ordenada pela data e hora de emissão (Dt.Emissão) decrescente, com o ID decrescente como desempate, independente de série e número, em todas as abas. Filtros, paginação e a ordenação por clique no cabeçalho continuam iguais.

## 6.4.1.290 (oficial — canal `update`)

Base anterior: **6.4.1.289**. Hotfixes anteriores preservados (canal próprio).

### Atualização simplificada (servidor → estações)

- O servidor atualiza normalmente, como antes da 6.4.1.288, e ao concluir publica a versão e o pacote para as estações baixarem pela rede local.
- As estações acompanham automaticamente a versão e o HOTFIX do servidor, sem confirmação individual e sem executar migrations. Migrations rodam só no servidor, com proteção contra concorrência.
- Removidas as travas das versões 288/289: drenagem de operações, bloqueios por NFC-e, vendas, caixas abertos, PIX, TEF e cupons ativos, estados persistentes de bloqueio e contadores de retomada.
- Servidor e computador único nunca são bloqueados durante a atualização. Só uma estação com versão menor que a do servidor aguarda a própria atualização.
- Mantidos: validação SHA256/tamanho do pacote, autorização do portal (somente no servidor), preservação de `.env`/`storage`/`tools` e recuperação em caso de falha.
- Clientes presos nas versões 288/289 destravam assim que os arquivos desta versão entram; estados antigos (`drenando`, `falha`) são ignorados. Nenhum dado é apagado e nenhum registro fiscal é alterado ou transmitido.

## 6.4.1.289 (oficial — canal `update`)

Base anterior: **6.4.1.288**. Hotfixes anteriores preservados (canal próprio).

### Correção da drenagem da atualização (NFC-e)

- A proteção da atualização deixou de contar `nfce_tentativas` (histórico imutável de tentativas arquivadas) como transmissão em andamento. Isso travava a atualização em 85% aguardando "tentativas de NFC-e pendentes" que já eram NFC-e autorizadas.
- NFC-e pendente em `pdv_venda_nfce` só conta como transmissão em execução se foi gravada dentro da janela de uma requisição à SEFAZ (`unitec.atualizacao.nfce_em_execucao_segundos`, padrão 300 s / `UNITEC_UPDATE_NFCE_EM_EXECUCAO`). NFC-e "gravada, não confirmada" parada, aguardando nova transmissão pelo operador, não segura mais a atualização.
- Nenhum registro fiscal é alterado, excluído ou transmitido; não há consulta à SEFAZ. Vendas abertas, TEF e PIX continuam protegidos pelo estado.

## 6.4.1.288 (oficial — canal `update`)

Base anterior: **6.4.1.287**. Hotfixes anteriores preservados (canal próprio).

### Atualização coordenada servidor × estações (banco MariaDB remoto compartilhado)

- **Papel do PC**: `UNITEC_NODE_ROLE` = `servidor` | `estacao` | `auto` (padrão). Em `auto`, banco local = servidor e banco remoto = estação. Instalação de PC único e acesso por navegador/Cloudflare Tunnel continuam como antes.
- **Somente o servidor** executa migrations (`migrate`, `unitec:migrate-tolerante`, apply) e as tarefas agendadas globais. A estação nunca migra o banco compartilhado, nem na primeira atualização feita pelo atualizador antigo.
- **Estado compartilhado** (`erp_schema_estado`): versão do schema aplicada com sucesso, estado (`ok`, `drenando`, `atualizando`, `falha`), revisão do HOTFIX e assinatura (versão, SHA256, tamanho) do pacote exato aplicado pelo servidor. O servidor é a autoridade.
- **Estações acompanham o servidor** sem confirmação individual: baixam o pacote exato da versão do servidor (com SHA256 e tamanho), aplicam os arquivos e preservam `.env`, impressoras, balanças, terminais e séries fiscais. Estação fora da versão fica protegida com a tela "Atualizando esta estação…" até alinhar.
- **Drenagem antes do migrate**: novas operações pausam; o que está em andamento termina (vendas abertas, cupom em andamento no PDV, NFC-e, TEF e PIX pendentes). O critério é o estado da operação, nunca o tempo ocioso. Novos cupons/aberturas de caixa ficam bloqueados; APIs que abrem operação nova (Mesas, FV, Vendas Internas, Entregas, Pix, OS) respondem 503 com `Retry-After` e os apps mantêm a fila local para reenviar.
- **Falha parcial/queda de energia**: o ambiente fica protegido até a recuperação; retomada automática no servidor. Sincronização da revisão exata do HOTFIX, inclusive após rollback.
- **Portal**: bloqueio e liberação de atualização são decididos no servidor; a estação acompanha uma versão já autorizada sem nova autorização.
- **Serviço C# (UnitecErpServer/Launcher)**: corrigida a inicialização com banco remoto (não sobe MariaDB local, porta padrão 3306) e o download do pacote do servidor com validação.
- **Instalador (modo estação)**: `DB_PORT` vazio passa a ser `3306`; banco remoto não importa base padrão nem roda seed; firewall do MariaDB só para banco local.
- **Migrations novas**: `2026_12_14_220000` (estado) e `2026_12_14_230000` (colunas do pacote + `erp_cupons_ativos`), ambas idempotentes. Sem alterar o layout das telas.

### Força de Vendas — Reabrir pedido não faturado (acabamento)

Complementa a reabertura já publicada (parâmetro **Permitir Reabrir Pedido**, bloqueio `EM EDIÇÃO NO FV`, mesmo UUID/DAV, sync sem duplicar). Com o parâmetro desligado nada muda para o app nem para o Monitor.

- **Monitor FV**: pedido reaberto no app mostra o status **EM EDIÇÃO NO FV** (somente apresentação; a situação interna do pedido não muda).
- **Bloqueios no ERP enquanto o pedido está EM EDIÇÃO NO FV**: cancelar, reabrir (estorno), negar e liberar financeiro passam a ser recusados, além de editar na Tela de Venda e faturar (já bloqueados). O pedido volta a ficar livre ao sincronizar a edição ou ao cancelar a edição no app.
- **Dados completos na reabertura**: `sync/pull` (`pedidos_fv`) e a resposta de `POST orders/{uuid}/edicao/lock` passam a devolver `extra` (tabela de preços, frete, transportadora, prazo, forma de pagamento, % de desconto) e, por item, `price_table_id`, `tabela_nivel`, `preco_original`, `desconto_unitario` e `desconto_reais_modo` (estes só quando o item não foi alterado no ERP). O lock devolve o pedido (`pedido`) como está no ERP sob o bloqueio, sem consulta extra do app.
- Reabertura aplicada no ERP mantém no `payload` os itens como enviados pelo app (formato do envio inicial), preservando o desconto unitário e o preço original em reaberturas seguintes.
- Situações reabríveis alinhadas entre ERP e app: **pendente, financeiro e confirmado** (faturado e cancelado nunca; "aguardando" deixa de ser oferecido no app).
- **Liberar edição FV (Monitor)**: administrador com um único pedido EM EDIÇÃO NO FV marcado vê o botão **Liberar edição FV** (com confirmação). A liberação é gravada no histórico de operações (`FV_EDICAO_LIBERADA_ADMIN`: usuário, aparelho e horário do bloqueio). A edição antiga do aparelho **nunca é aplicada** depois disso: o push recusa (mesmo que outro aparelho ou o ERP passe a editar o pedido) com `codigo: fv_edicao_liberada` e o app descarta a edição local, sem retentar.
- **Pix na reabertura**: o lock devolve `extra.pix_pago`, `pix_cobranca_id` e `pix_valor` quando o pedido já foi pago via Pix. O ERP recusa a reabertura se o total (itens − desconto + frete) deixar de bater com o Pix pago e `POST pix` (origem pedido) responde `pix_ja_pago` em vez de criar nova cobrança, evitando pagamento duplicado e diferença entre recebido e vendido.
- Testes: bloqueio EM EDIÇÃO NO FV isolado do cache estático de colunas (`PreparaEdicaoFvSchema`), sem depender da ordem dos testes.
- **App FV 1.4.36 (build 88) — publicado no GitHub Releases** (Latest em 14/12/2026): "Cancelar edição" também para pedidos da fila local; reabertura a partir da cópia do ERP com tabela de preços, preços dos itens, frete, transportadora e prazo; situações reabríveis alinhadas ao ERP; Pix já pago preservado (sem nova cobrança, total/forma travados); edição liberada pelo administrador é descartada com o aviso "A edição deste pedido foi liberada pelo administrador. As alterações locais não foram aplicadas.".
- **Pull do FV: `permitir_reabrir_pedido` no `meta`** (mesmo padrão de `alterar_preco_unitario`): ligar/desligar **Permitir Reabrir Pedido** passa a atualizar o menu "Reabrir Pedido" do app na próxima sincronização, sem novo login. ERP antigo sem a chave não altera o valor guardado no app.
- **ETag do pull**: a assinatura (`pullSignature`) passou a incluir `permitir_reabrir_pedido` e `alterar_preco_unitario`; antes, mudar esses parâmetros no ERP podia ser escondido por `304 Not Modified` até algum dado do catálogo mudar.
- **App FV 1.4.37 (build 89)** — publicado no GitHub Releases (Latest): aplica `permitir_reabrir_pedido` do `meta` do pull (menu Reabrir Pedido sem novo login). Requer o ERP com o `meta`/ETag acima para refletir mudanças de parâmetro sem novo login; com ERP antigo comporta-se como a 1.4.36.
- **Reabertura mais rápida ao salvar**: o bloqueio de edição (`POST orders/{uuid}/edicao/lock`) deixou de alterar o `updated_at` do pedido, que entra no ETag do pull. Antes, ao reabrir, o ETag mudava e o app baixava o catálogo inteiro no meio da edição (e de novo ao salvar). O bloqueio continua gravado e visível no Monitor FV. No app (próxima versão), um pedido salvo durante uma sincronização em andamento passa a ser enviado logo ao fim dela, em vez de esperar o próximo ciclo (~30s).
- **App FV 1.4.38 (build 90)** — publicado no GitHub Releases (Latest): pedido salvo durante uma sincronização em andamento é enviado logo ao fim dela (sem esperar ~30s). Combina com o bloqueio sem alteração de ETag descrito acima. Verificado: o bloqueio entre aparelhos e ERP não depende do `updated_at` (outro aparelho recusado, ERP bloqueado, push de aparelho sem o bloqueio descartado, liberação do administrador respeitada).
- Sem nova migration, sem polling novo.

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
