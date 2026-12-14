<?php

/*
|--------------------------------------------------------------------------
| TikTok Shop — integração direta ERP ↔ API oficial
|--------------------------------------------------------------------------
| Cada cliente usa o PRÓPRIO app (App Key, App Secret e Service ID do app personalizado criado no
| Partner Center dele). Essas credenciais ficam no cadastro da Loja Virtual (banco local, App Secret
| e tokens criptografados) — nunca neste arquivo, no .env ou no Git. O app público da Unitec e o seu
| App Secret não são distribuídos (Developer Terms da TikTok, cláusula 4).
*/

return [

    // Fora dos EUA a entrada de autorização do vendedor é services.tiktokshop.com (Brasil incluído).
    'authorize_url' => env('TIKTOK_AUTHORIZE_URL', 'https://services.tiktokshop.com/open/authorize'),

    'auth_api_url' => env('TIKTOK_AUTH_API_URL', 'https://auth.tiktok-shops.com'),

    'open_api_url' => env('TIKTOK_OPEN_API_URL', 'https://open-api.tiktokglobalshop.com'),

    // O código de autorização expira em 30 min e é de uso único.
    'oauth_state_ttl_minutes' => (int) env('TIKTOK_OAUTH_STATE_TTL_MINUTES', 30),

    // O access token vale 7 dias; só é renovado quando faltar menos que isto (sob demanda, sem agendador).
    'token_margem_minutos' => 10,

    'http_timeout' => (int) env('TIKTOK_HTTP_TIMEOUT', 20),

    // Sincronização de produtos: limites por rodada (mantém o ERP leve e dentro do limite de taxa).
    'sync_max_produtos' => (int) env('TIKTOK_SYNC_MAX_PRODUTOS', 100),
    'sync_max_paginas' => (int) env('TIKTOK_SYNC_MAX_PAGINAS', 20),
    // O agendador roda a cada minuto e só olha o que mudou; a cada tantos minutos faz uma conferência completa (rede de segurança).
    'sync_completa_minutos' => (int) env('TIKTOK_SYNC_COMPLETA_MINUTOS', 30),
    // Consulta da situação de produtos "Em análise" (separada do preço/estoque): no máximo a cada tantos minutos.
    'sync_situacao_minutos' => (int) env('TIKTOK_SYNC_SITUACAO_MINUTOS', 10),

    // Importação de pedidos (a cada minuto, só os alterados desde a última rodada). Na primeira vez olha tantos dias para trás;
    // por rodada lê até tantas páginas de 100 pedidos (o restante fica para a rodada seguinte, sem perder nada).
    'pedidos_janela_inicial_dias' => (int) env('TIKTOK_PEDIDOS_JANELA_INICIAL_DIAS', 7),
    'pedidos_max_paginas' => (int) env('TIKTOK_PEDIDOS_MAX_PAGINAS', 10),
    // Após falha na consulta de pedidos, espera tantos minutos antes de tentar de novo (poupa a API e o log).
    'pedidos_espera_erro_minutos' => (int) env('TIKTOK_PEDIDOS_ESPERA_ERRO_MINUTOS', 3),

    // Contas a Receber da TikTok Shop (repasse da plataforma): o vencimento é só uma previsão, em dias a partir do
    // faturamento. A conciliação do repasse real (taxas, comissões, data efetiva) é uma etapa posterior.
    'repasse_dias' => (int) env('TIKTOK_REPASSE_DIAS', 0),

    // Envio automático do XML da NF-e (modelo 55 autorizada) exigida pela TikTok (Brasil). Roda na rotina de 1 minuto,
    // só quando há NF-e pendente. Tentativas com espera crescente (minutos); depois de esgotadas vira "Erro" (reenvio manual).
    'nfe_max_tentativas' => (int) env('TIKTOK_NFE_MAX_TENTATIVAS', 6),
    'nfe_espera_minutos' => [1, 5, 15, 60, 180],
    // NF-e por rodada (mantém o ERP leve) e janela (dias, a partir da importação do pedido) considerada.
    'nfe_max_por_rodada' => (int) env('TIKTOK_NFE_MAX_POR_RODADA', 5),
    'nfe_janela_dias' => (int) env('TIKTOK_NFE_JANELA_DIAS', 30),
    // Depois do envio, a TikTok valida o XML: se o pedido ainda exigir nota após tantos minutos, considera rejeitada.
    'nfe_confirmacao_minutos' => (int) env('TIKTOK_NFE_CONFIRMACAO_MINUTOS', 10),

    // Publicação de produtos: limite por clique (mantém o ERP leve e dentro do limite de taxa) e envio de imagens.
    'publicar_max_por_rodada' => (int) env('TIKTOK_PUBLICAR_MAX_POR_RODADA', 10),
    'upload_timeout' => (int) env('TIKTOK_UPLOAD_TIMEOUT', 60),
    // Vídeo do produto (até 100 MB): upload demora mais que imagem.
    'upload_video_timeout' => (int) env('TIKTOK_UPLOAD_VIDEO_TIMEOUT', 240),

    // Repasses financeiros (Etapa 5.1, somente consulta e armazenamento). A TikTok gera 1 repasse por dia (00:00 UTC):
    // consulta a cada tantos minutos (padrao 3 h), incremental, e acompanha os pendentes ate o pagamento.
    'repasses_intervalo_minutos' => (int) env('TIKTOK_REPASSES_INTERVALO_MINUTOS', 180),
    // Com trabalho represado (primeira carga), a rodada seguinte vem antes, ate zerar o que falta.
    'repasses_intervalo_represado_minutos' => (int) env('TIKTOK_REPASSES_INTERVALO_REPRESADO_MINUTOS', 10),
    // Apos falha na API, espera tantos minutos antes de tentar de novo.
    'repasses_espera_erro_minutos' => (int) env('TIKTOK_REPASSES_ESPERA_ERRO_MINUTOS', 30),
    // Primeira consulta: olha tantos dias para tras (o restante e incremental).
    'repasses_janela_inicial_dias' => (int) env('TIKTOK_REPASSES_JANELA_INICIAL_DIAS', 30),
    // Repasse nao pago (PROCESSING/FAILED) e acompanhado por ate tantos dias.
    'repasses_acompanhar_dias' => (int) env('TIKTOK_REPASSES_ACOMPANHAR_DIAS', 60),
    // Limite de requisicoes por rodada (lista + paginas de transacoes); o que sobrar fica para a rodada seguinte.
    'repasses_max_requisicoes' => (int) env('TIKTOK_REPASSES_MAX_REQUISICOES', 25),

    // Escopos que o app deve ter selecionado no Partner Center.
    'required_scopes' => [
        'seller.finance.info',
        'seller.fulfillment.basic',
        'seller.logistics',
        'seller.order.info',
        'seller.product.basic',
        'seller.product.write',
        'seller.return_refund.basic',
        'seller.authorization.info',
    ],

];
