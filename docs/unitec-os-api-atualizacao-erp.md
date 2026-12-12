# Unitec OS — alterações de API/ERP para a próxima atualização oficial

Consolida o que o App Unitec OS (1.0.20+26 em diante) exige do ERP. **Tudo foi feito somente em DEV**;
nada aqui foi publicado na atualização oficial. Ao montar o pacote oficial, levar **todos** os itens
juntos: o app novo depende do conjunto (ETag, paginação do catálogo, `ordens/ids`, validações).

## 1. Arquivos de código (todos em `Api/UnitecOs`, `Support/UnitecOs` e correlatos)

| Arquivo | Resumo |
|---|---|
| `routes/api.php` | `users` só autenticado; `throttle` em `info` e `auth/login`; novas rotas `consulta-placa`, `ordens/ids`, `ordens/{id}/pdf` |
| `config/unitec.php` | chaves `os_token_ttl_days`, `os_login_max_attempts`, `os_login_decay_seconds` (apenas tokens `unitec-os:*`) |
| `Http/Controllers/Api/UnitecOs/AuthController.php` | limite de tentativas por aparelho+usuário; TTL deslizante do token |
| `Http/Controllers/Api/UnitecOs/DeviceController.php`, `InfoController.php` | vínculo aparelho/usuário, resposta de `info` |
| `Http/Controllers/Api/UnitecOs/OrdemServicoController.php` | validação de itens, vínculo de cliente, `data_criacao`, numeração com lock, IMEIs em lote (`index`/`indexSync`), `ids` |
| `Http/Controllers/Api/UnitecOs/OrdemServicoMidiaController.php`, `Support/UnitecOs/OrdemServicoImagemService.php` | upload de foto/assinatura |
| `Http/Controllers/Api/UnitecOs/ProdutoController.php` | saldo físico e preço da empresa **em lote** (sem N+1), `ErpSchema` |
| `Http/Controllers/Api/UnitecOs/SyncController.php` | `sync/pull` paginado por id, ETag |
| `Http/Controllers/Api/UnitecOs/ConsultaPlacaController.php` (novo) | consulta de placa |
| `Http/Middleware/EnsureUnitecOsDeviceApproved.php` | `last_seen_at` gravado no máximo 1x/minuto (antes: 1 UPDATE por requisição) |
| `Http/Middleware/EnsureUnitecOsDeviceUser.php` | vínculo aparelho↔usuário/token |
| `Filament/Resources/UnitecOsDeviceResource/Pages/ListUnitecOsAparelhos.php` | ajustes da lista de aparelhos |
| `Support/Erp/Os/OsEstoqueReservaService.php` | reserva de peças da OS |
| `Support/UnitecOs/CatalogSyncService.php` | pull paginado, preços da empresa em lote, **ETag** (ver 3) |
| `Support/UnitecOs/OrdemServicoApiPayload.php` | `imeisParaOrdens()` (2 consultas para qualquer quantidade de OS) |

## 2. Migrations (ordem cronológica já correta; **nenhuma foi executada pelo assistente**)

Rodar com `php artisan migrate` na janela da atualização:

1. `2026_09_14_120000_add_app_uuid_to_ordens_servico` — agora com guardas (coluna/índice já existentes não falham). Já aplicada em DEV; nada muda lá.
2. `2026_12_10_140000_add_ordem_servico_to_estoque_reservas` — reserva de peças da OS (já tem guardas).
3. `2026_12_12_120000_add_unitec_os_performance_indexes` — **nova**. Somente índices **não únicos**, todos com guarda (`hasTable`/`hasColumn`/índice já existente) e reexecutável:
   - `ordem_servico_itens (ordem_servico_id, tipo)`, `ordem_servico_imagens (ordem_servico_id, tipo)`
   - `unitec_os_devices (current_token_id)`
   - `products (updated_at)`, `people (is_cliente, updated_at)`, `estoque_reservas (updated_at)`,
     `product_estoque_saldos (updated_at)`, `product_empresa_precos (empresa_id, updated_at)`
   - Em bases grandes a criação dos índices em `products`/`people` pode levar alguns segundos; fazer fora do horário de pico.

## 3. ETag do catálogo (`sync/pull`)

O ETag passou a variar por **empresa, usuário, depósito (estoque do usuário), regra de estoque negativo**,
mais contagem/último `updated_at` de clientes, produtos, grupos, reservas, saldos e **preços por empresa**.
Consequência esperada: o app recebe `200` (e não `304`) com mais frequência após mexer em preço/estoque —
é o comportamento correto (antes, um preço de empresa alterado não invalidava o cache).
O pull incremental (`since`) também inclui os produtos cujo preço da empresa mudou.

## 4. Pontos de atenção

- Reiniciar o FrankenPHP/Octane após publicar (cache de rotas/código e memoização do `ErpSchema`).
- Não alterar `config/sanctum.php`, `senha_app_forca_vendas`, `OrdemServico::nextNumero()` nem mecanismos do Força de Vendas/PDV: o Unitec OS usa apenas o que está acima.
- Fotos de produto (`unitecos.produto.foto`) continuam públicas (o app usa `Image.network`); o limite de tamanho/cache é aplicado no app.
