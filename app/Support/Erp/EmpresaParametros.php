<?php

namespace App\Support\Erp;

use App\Models\PlanoConta;
use App\Models\Empresa;
use App\Support\ContadorCloud\ContadorCloudHttpHelper;
use Illuminate\Support\Facades\Storage;

final class EmpresaParametros
{
    public const ATALHO_CONCLUIR_VENDA_DEFAULT = 'F10';

    public const COLUMN_ATALHO_CONCLUIR_VENDA = 'param_pdv_atalho_concluir_venda';

    /** Pergunta se deseja imprimir comprovante após concluir na Tela de Venda (TV). Sem migration: JSON por empresa. */
    public const COLUMN_PERGUNTAR_IMPRIMIR_POS_VENDA_TV = 'param_pdv_perguntar_imprimir_pos_venda_tv';

    /** Permanece na TV após faturar e inicia nova venda (não volta ao Monitor). Sem migration: JSON por empresa. */
    public const COLUMN_PERMANECER_TELA_VENDA_APOS_CONCLUIR = 'param_pdv_permanecer_tela_venda_apos_concluir';

    /** PDV: pede vendedor ativo ao abrir o fechamento de cada venda. Sem migration: JSON por empresa. */
    public const COLUMN_SOLICITAR_VENDEDOR_CADA_VENDA = 'param_pdv_solicitar_vendedor_cada_venda';

    /** Relatório de Pedidos (Monitor/TV): imprimir 2 vias. Sem migration: JSON por empresa. */
    public const COLUMN_MONITOR_PEDIDOS_DUAS_VIAS = 'param_monitor_vendas_imp_duas_vias';

    /** Relatório de Pedidos (Monitor/TV): padronizar em meia folha A4 (A5). Sem migration: JSON por empresa. */
    public const COLUMN_MONITOR_PEDIDOS_MEIA_FOLHA_A4 = 'param_monitor_vendas_imp_meia_folha_a4';

    /** Relatório de Pedidos: exibir dados da empresa no cabeçalho. Sem migration: JSON por empresa. */
    public const COLUMN_PEDIDO_CABECALHO_EMPRESA = 'param_geral_exibir_dados_empresa_cabecalho_pedido';

    /** App Força de Vendas: permitir alterar preço unitário na venda. Sem migration: JSON por empresa. */
    public const COLUMN_FORCA_VENDAS_ALTERAR_PRECO_UNITARIO = 'param_forca_vendas_alterar_preco_unitario';

    /** App Unitec OS: permitir alterar o valor unitário das peças. Sem migration: JSON por empresa. */
    public const COLUMN_UNITEC_OS_ALTERAR_PRECO_PECA = 'param_unitec_os_alterar_preco_peca';

    /** Financeiro: "Ignorar financeiro" — permitir faturar com débitos/pendências. */
    public const COLUMN_FINANCEIRO_AGUARDE = 'param_financeiro_aguarde';

    /** Compras: valor inicial de "Gerar Financeiro" ao abrir nota nova. */
    public const COLUMN_COMPRAS_GERAR_FINANCEIRO_PADRAO = 'param_compras_gerar_financeiro_padrao';

    /** Conta BANCO da empresa usada pela API PIX. */
    public const COLUMN_PIX_CAIXA_CONTA_ID = 'param_pix_caixa_conta_id';

    /**
     * Teclas F compatíveis com Concluir no PDV ERP e na Tela de Venda,
     * sem desativar atalhos fixos nem reservar teclas de meios de pagamento (F3/F4).
     *
     * @var list<string>
     */
    public const ATALHOS_CONCLUIR_VENDA_PERMITIDOS = ['F7', 'F9', 'F10'];

    /**
     * Campos numéricos do topo (3 colunas na tela Delphi).
     *
     * @return array<string, array{label: string, default: int|float|string|null, type: string, decimals?: int}>
     */
    public static function numericFields(): array
    {
        return [
            'param_desconto_maximo' => [
                'label' => 'Desconto Máximo',
                'hint' => 'Percentual máximo de desconto permitido nas vendas.',
                'default' => '0.00',
                'type' => 'decimal',
                'decimals' => 2,
            ],
            'param_carencia_juros' => [
                'label' => 'Carência Juros (dias)',
                'hint' => 'Quantidade de dias após o vencimento antes de iniciar a cobrança de juros/multa.',
                'default' => 0,
                'type' => 'integer',
            ],
            'param_juros_diario_pct' => [
                'label' => '% de Juros Diário',
                'hint' => 'Percentual de juros aplicado por dia de atraso após a carência.',
                'default' => '0.00',
                'type' => 'decimal',
                'decimals' => 2,
            ],
            'param_multa_atraso_pct' => [
                'label' => '% Multa por atraso',
                'hint' => 'Percentual de multa aplicado uma única vez ao título vencido, após a carência.',
                'default' => '0.00',
                'type' => 'decimal',
                'decimals' => 2,
            ],
            'param_lucro_padrao' => [
                'label' => 'Lucro Padrão',
                'hint' => 'Margem/lucro padrão usado como referência nos cadastros e cálculos do sistema.',
                'default' => '0.00',
                'type' => 'decimal',
                'decimals' => 2,
            ],
            'param_meta_vendas_mensal' => [
                'label' => 'Meta Vendas Mensal',
                'hint' => 'Valor de meta mensal usado nos indicadores de vendas.',
                'default' => '0.00',
                'type' => 'decimal',
                'decimals' => 2,
            ],
            'param_pdv_qtd_mesas' => [
                'label' => 'Quantidade de Mesas',
                'hint' => 'Mesas exibidas no PDV (1 a 300). Vazio ou zero usa 20. Para renomear, use Configurações → Mesas (restaurante).',
                'default' => 20,
                'type' => 'integer',
            ],
            'param_pdv_mesa_inatividade_min' => [
                'label' => 'Tempo de inatividade da mesa',
                'hint' => 'Minutos sem tecla/clique com a mesa aberta na tela: salva a comanda, libera a reserva deste terminal e volta ao Balcão (itens permanecem na mesa). Padrão 1; faixa 1 a 120. Vazio ou zero usa 1.',
                'default' => 1,
                'type' => 'integer',
            ],
        ];
    }

    /**
     * @return array<string, array{label: string, default: bool|null, tri?: bool}>
     */
    public static function permissionFields(): array
    {
        return [
            'param_pdv_habilitar_tabela_preco' => ['label' => 'Habilitar Tabela Preço', 'default' => false],
            'param_pdv_exibir_resumo_caixa' => ['label' => 'Exibir Resumo Caixa', 'default' => true],
            'param_pdv_caixa_rapido' => ['label' => 'Caixa Rápido (sem enter)', 'default' => false],
            'param_pdv_checar_limite_cliente' => ['label' => 'Checar Limite de Cliente', 'default' => false],
            'param_pdv_pedido_duas_vias' => ['label' => 'Pedido em Duas Vias (PDV)', 'default' => false],
            'param_pdv_permitir_desconto_item' => ['label' => 'Permitir Desconto Item (PDV)', 'default' => true],
            'param_pdv_habilitar_desconto' => ['label' => 'Habilitar Desconto no PDV', 'default' => false],
            'param_pdv_ativar_som' => ['label' => 'Ativar Som no PDV (bip ao incluir item)', 'default' => false],
            'param_pdv_nfce_descricao_completa' => ['label' => 'NFC-e: Descrição Completa dos Itens (sem abreviar)', 'default' => false],
            self::COLUMN_SOLICITAR_VENDEDOR_CADA_VENDA => [
                'label' => 'Solicitar vendedor a cada venda',
                'hint' => 'PDV: no fechamento exibe o Vendedor ao lado do Cliente e permite trocar (lista ativos da empresa); o padrão é o já vinculado. Tela de Venda e OS: o campo Vendedor/Técnico inicia em Selecione e bloqueia a inclusão de item até escolher. Desmarcado: PDV grava o operador da sessão e o campo fica só leitura.',
                'default' => false,
                'json_fallback' => true,
            ],
            'param_pdv_carga_auto' => ['label' => 'Carga Automática do PDV Offline', 'default' => true],
            // Sem coluna no banco: UI no grupo PDV + JSON em storage (igual atalho concluir).
            self::COLUMN_PERGUNTAR_IMPRIMIR_POS_VENDA_TV => [
                'label' => 'Perguntar se deseja imprimir após concluir venda (TV)',
                'hint' => 'Somente Tela de Venda web. Após faturar com sucesso, pergunta se deseja imprimir o comprovante. Desmarcado: volta ao Monitor sem perguntar.',
                'default' => false,
                'json_fallback' => true,
            ],
            self::COLUMN_PERMANECER_TELA_VENDA_APOS_CONCLUIR => [
                'label' => 'Permanecer na Tela de Venda após concluir',
                'hint' => 'Somente Tela de Venda web. Após faturar com sucesso, inicia uma nova venda na mesma tela (foco no produto) em vez de voltar ao Monitor. Combina com a pergunta de impressão.',
                'default' => false,
                'json_fallback' => true,
            ],
            // Coluna param_geral_* (legado); UI no grupo PDV via permissionGroupForField().
            'param_geral_rateio_pessoa_pdv' => [
                'label' => 'Mostrar divisão da conta por pessoa no fechamento',
                'default' => true,
            ],

            'param_geral_informar_gtin' => ['label' => 'Informar GTIN', 'default' => false],
            'param_geral_desconto_prod_promocao' => ['label' => 'Dar Desconto Prod. Promoção', 'default' => false],
            'param_geral_ratear_preco_custo_xml' => ['label' => 'Ratear Preço de Custo (Compra XML)', 'default' => true],
            'param_geral_bloquear_estoque_negativo' => ['label' => 'Bloquear Estoque Negativo', 'default' => false],
            'param_geral_usar_transportadora' => ['label' => 'Usar Transportadora', 'default' => false],
            'param_geral_cadastrar_produtos_auto' => ['label' => 'Cadastrar Produtos Auto', 'default' => false],
            'param_geral_lancar_cartao_caixa' => [
                'label' => 'Lançar Cartão no Caixa',
                'hint' => 'Marcado: cartão entra no caixa como se já tivesse caído. Desmarcado: cartão vai para Contas a Receber até a operadora depositar.',
                'default' => false,
            ],
            'param_geral_perguntar_replicar_preco_filiais' => [
                'label' => 'Perguntar ao replicar preço nas filiais',
                'default' => false,
            ],
            'param_geral_usar_pdv_erp' => [
                'label' => 'Usar PDV no ERP',
                'hint' => 'Marcado: PDV disponível na retaguarda. Desmarcado: ícone some; use o PDV offline.',
                'default' => true,
            ],
            'param_geral_mostrar_dashboard_inicial' => [
                'label' => 'Mostrar Dashboard na tela inicial',
                'hint' => 'Marcado: exibe indicadores e gráficos na tela inicial. Desmarcado: exibe a logomarca da empresa, sem carregar o Dashboard.',
                'default' => true,
            ],
            // Sem coluna no banco: UI em Ajustes Gerais + JSON em storage.
            self::COLUMN_PEDIDO_CABECALHO_EMPRESA => [
                'label' => 'Exibir dados da empresa no cabeçalho do pedido de venda',
                'hint' => 'Marcado: no Relatório de Pedidos (Visualizar/Imprimir/PDF) exibe razão social, fantasia, CNPJ, IE, endereço e telefone da empresa logada acima dos dados do cliente. Desmarcado: relatório permanece igual ao atual.',
                'default' => false,
                'json_fallback' => true,
            ],

            'param_fiscal_puxar_cfop_produto' => ['label' => 'Puxar CFOP do Produto', 'default' => false],
            'param_fiscal_bloquear_cancelamento_doc' => ['label' => 'Bloquear Cancelamento Venda com Documento Fiscal Emitido', 'default' => true],
            'param_fiscal_motivo_estorno_automatico' => ['label' => 'Motivo de Estorno Automático', 'default' => false],
            'param_fiscal_nfe_baixa_estoque' => [
                'label' => 'NF-e baixa estoque',
                'hint' => 'Marcado: ao transmitir NF-e de saída, baixa o estoque dos produtos. Desmarcado: não movimenta estoque.',
                'default' => true,
            ],
            'param_fiscal_permitir_iniciar_nfe_consumidor_final' => [
                'label' => 'Permitir iniciar NF-e com Consumidor Final',
                'hint' => 'Marcado: no Monitor de Recebimento de Vendas é possível abrir a NF-e de pedido com Consumidor Final para trocar o destinatário antes de transmitir. Não altera o cliente do pedido. Desmarcado: mantém o bloqueio atual de cadastro incompleto.',
                'default' => false,
            ],

            'param_forca_vendas_ver_todos_clientes' => [
                'label' => 'Permitir visualizar todos os clientes',
                'hint' => 'Marcado: no Força de Vendas cada vendedor sincroniza todos os clientes e pode vender para qualquer um. Desmarcado: só a carteira (Vendedor Força de Vendas na Pessoa).',
                'default' => false,
            ],
            // Sem coluna no banco: UI Força de Vendas + JSON em storage.
            self::COLUMN_FORCA_VENDAS_ALTERAR_PRECO_UNITARIO => [
                'label' => 'Permitir alterar preço unitário na venda',
                'hint' => 'Marcado: no App Força de Vendas o vendedor pode digitar o preço unitário do item (somente naquela venda). Desmarcado: o preço permanece só para visualização e a API rejeita valores diferentes do cadastro/tabela.',
                'default' => false,
                'json_fallback' => true,
            ],

            // Sem coluna no banco: UI Ordem de Serviço + JSON em storage (mesmo padrão do Força de Vendas).
            self::COLUMN_UNITEC_OS_ALTERAR_PRECO_PECA => [
                'label' => 'Permitir alterar o valor unitário das peças no App OS',
                'hint' => 'Marcado: no App Unitec OS o técnico pode digitar o valor unitário da peça (somente naquela OS); o preço manual é preservado na sincronização e no faturamento. Desmarcado: o preço da peça fica bloqueado (valor do cadastro/tabela) e a API ignora valores diferentes.',
                'default' => false,
                'json_fallback' => true,
            ],

            'param_forca_vendas_permitir_reabrir_pedido' => [
                'label' => 'Permitir Reabrir Pedido',
                'hint' => 'Marcado: o App Força de Vendas pode reabrir e editar pedidos ainda não faturados (mesmo UUID/DAV, sem duplicar). Desmarcado: mantém o bloqueio atual (push idempotente). Pedidos faturados ou cancelados nunca podem ser reabertos.',
                'default' => false,
            ],

            'param_vendas_internas_fechar_orcamento_auto' => [
                'label' => 'Fechar automaticamente os orçamentos enviados pelo aplicativo',
                'hint' => 'Marcado: orçamentos do App Vendas Internas chegam com status Fechado (prontos para importar no PDV). Desmarcado: chegam Abertos (comportamento atual). Não fatura nem movimenta estoque/financeiro.',
                'default' => false,
            ],

            'param_vendas_internas_permitir_compartilhar' => [
                'label' => 'Permitir compartilhar por WhatsApp e e-mail',
                'hint' => 'Marcado: o App Vendas Internas oferece a opção de compartilhar pedidos e orçamentos por WhatsApp e e-mail (após o envio e no histórico). Desmarcado: oculta o compartilhamento e não gera PDF para envio.',
                'default' => true,
            ],

            'param_vendas_internas_habilitar_equipamento' => [
                'label' => 'Habilitar equipamento no aplicativo',
                'hint' => 'Marcado: o App Vendas Internas exibe o botão Equipamento na Nova Venda (pesquisa, cadastro e consulta de placa). Desmarcado: oculta o botão e bloqueia novos vínculos de equipamento pelo aplicativo.',
                'default' => true,
            ],

            'param_vendas_internas_permitir_reabrir_pedido' => [
                'label' => 'Permitir reabrir pedido ainda não faturado',
                'hint' => 'Marcado: o App Vendas Internas pode reabrir e editar pedidos/orçamentos ainda não faturados (mesmo UUID, sem duplicar). Desmarcado: mantém o bloqueio atual. Pedidos faturados ou cancelados nunca podem ser reabertos.',
                'default' => false,
            ],

            'param_monitor_vendas_escolher_empresa_emitente_nfe' => [
                'label' => 'Escolher empresa emitente da NF-e',
                'hint' => 'Quando habilitado, o Monitor permite escolher qual empresa autorizada emitirá a NF-e.',
                'default' => false,
            ],
            'param_monitor_vendas_exibir_mais_opcoes' => [
                'label' => 'Exibir “Mais opções” na Tela de Venda e Monitor',
                'hint' => 'Na Tela de Venda, libera o menu com “Exibir/Ocultar custo dos produtos” (oculto por padrão) e “Margem da venda”. No Monitor, libera “Mais opções” (margem). Independente do parâmetro de custo nas grades.',
                'default' => false,
            ],
            'param_monitor_vendas_exibir_custo_produto' => [
                'label' => 'Exibir custo dos produtos nas grades',
                'hint' => 'No Monitor, exibe o custo unitário atual dos produtos diretamente na grade quando habilitado. Não controla a Tela de Venda (lá o custo fica em “Mais opções”). Independente do Orçamento.',
                'default' => false,
            ],
            'param_orcamento_permitir_visualizar_margem' => [
                'label' => 'Exibir “Mais opções” na Tela de Orçamento',
                'hint' => 'Quando habilitado, o Lançamento de Orçamento exibe “Mais opções” para mostrar/ocultar o custo dos produtos e a margem da venda. Desabilitado: nenhuma informação de custo/margem no orçamento. Independente do parâmetro da Tela de Venda e Monitor.',
                'default' => false,
            ],
            'param_orcamento_permitir_separadores_grupo' => [
                'label' => 'Permitir separadores de grupo no Orçamento',
                'hint' => 'Quando habilitado, o Lançamento de Orçamento exibe o campo “Título do grupo” para inserir separadores na sequência dos itens. Separadores não são produtos e não entram em totais, custo ou margem. Desabilitado: oculta o campo; orçamentos já gravados mantêm os separadores.',
                'default' => false,
            ],
            'param_monitor_vendas_imp_valor_liquido' => [
                'label' => 'Imprimir valor unitário líquido nos pedidos',
                'default' => false,
            ],
            'param_monitor_vendas_imp_sem_coluna_desconto' => [
                'label' => 'Ocultar coluna de desconto na impressão',
                'default' => true,
            ],
            // Sem coluna no banco: UI no Monitor + JSON em storage (igual params TV).
            self::COLUMN_MONITOR_PEDIDOS_DUAS_VIAS => [
                'label' => 'Imprimir 2 vias do pedido',
                'hint' => 'Na impressão do Relatório de Pedidos (Monitor e Tela de Venda), gera VIA DO ESTABELECIMENTO e VIA DO CLIENTE com os mesmos dados. O Salvar PDF continua em uma via.',
                'default' => false,
                'json_fallback' => true,
            ],
            self::COLUMN_MONITOR_PEDIDOS_MEIA_FOLHA_A4 => [
                'label' => 'Padronizar impressão do pedido em meia folha A4',
                'hint' => 'Quando o pedido cabe em meia folha (A5), reserva essa região na impressão. Com 2 vias, coloca uma via em cada metade da A4. Pedidos maiores seguem a impressão normal. O Salvar PDF não muda.',
                'default' => false,
                'json_fallback' => true,
            ],

            self::COLUMN_FINANCEIRO_AGUARDE => [
                'label' => 'Ignorar financeiro',
                'hint' => 'Marcado: permite faturar mesmo com débitos ou pendências financeiras do cliente (não quita títulos existentes). Desmarcado: mantém o bloqueio/retenção financeira atual.',
                'default' => false,
            ],

            self::COLUMN_COMPRAS_GERAR_FINANCEIRO_PADRAO => [
                'label' => 'Gerar financeiro nas compras por padrão',
                'hint' => 'Marcado: notas novas de compra abrem com Gerar Financeiro marcado. Desmarcado: abrem com Gerar Financeiro desmarcado. Na tela da nota o operador pode alterar a flag. Rascunhos já gravados mantêm o valor salvo.',
                'default' => true,
            ],
        ];
    }

    public const DESCONTO_REAIS_ITEM_UNITARIO = 'unitario';

    public const DESCONTO_REAIS_ITEM_LINHA = 'linha';

    public const VI_TIPOS_VENDA_ORCAMENTO_E_PEDIDO = 'orcamento_e_pedido';

    public const VI_TIPOS_VENDA_SOMENTE_ORCAMENTO = 'somente_orcamento';

    public const VI_TIPOS_VENDA_SOMENTE_PEDIDO = 'somente_pedido';

    /**
     * Como PDV / Telas de Vendas / apps interpretam o desconto em R$ do item.
     * Não altera o modo %. Persistência: empresas.param_monitor_vendas_desconto_reais_item_modo.
     *
     * @return array{label: string, hint: string, default: string, options: array<string, string>}
     */
    public static function monitorVendasDescontoReaisItemModoField(): array
    {
        return [
            'label' => 'Desconto em R$ nos itens',
            'hint' => 'Define se o desconto informado em R$ no item será aplicado em cada unidade ou uma única vez sobre o total da linha. Vale para PDV, Tela de Venda, Orçamentos e apps de venda. Não recalcula vendas já concluídas.',
            'default' => self::DESCONTO_REAIS_ITEM_UNITARIO,
            'options' => [
                self::DESCONTO_REAIS_ITEM_UNITARIO => 'Por unidade',
                self::DESCONTO_REAIS_ITEM_LINHA => 'Total da linha',
            ],
        ];
    }

    public static function normalizarDescontoReaisItemModo(mixed $valor): string
    {
        return $valor === self::DESCONTO_REAIS_ITEM_LINHA
            ? self::DESCONTO_REAIS_ITEM_LINHA
            : self::DESCONTO_REAIS_ITEM_UNITARIO;
    }

    /**
     * Modo vigente do desconto em R$ por item (escopo empresa).
     */
    public static function descontoReaisItemModo(?int $empresaId = null): string
    {
        $default = self::monitorVendasDescontoReaisItemModoField()['default'];
        $empresaId = (int) ($empresaId ?: ErpContext::currentEmpresaId());

        if ($empresaId <= 0) {
            return $default;
        }

        if (! ErpSchema::hasColumn((new Empresa)->getTable(), 'param_monitor_vendas_desconto_reais_item_modo')) {
            return $default;
        }

        return self::normalizarDescontoReaisItemModo(
            Empresa::query()->whereKey($empresaId)->value('param_monitor_vendas_desconto_reais_item_modo'),
        );
    }

    public static function descontoReaisItemEhPorUnidade(?int $empresaId = null): bool
    {
        return self::descontoReaisItemModo($empresaId) === self::DESCONTO_REAIS_ITEM_UNITARIO;
    }

    /**
     * Tipos de venda permitidos no App Vendas Internas (seleção exclusiva).
     *
     * @return array{label: string, hint: string, default: string, options: array<string, string>}
     */
    public static function vendasInternasTiposVendaField(): array
    {
        return [
            'label' => 'Tipos de venda permitidos no aplicativo',
            'hint' => 'Define quais botões de envio aparecem no App Vendas Internas. O backend rejeita o tipo não permitido mesmo em versões antigas do app.',
            'default' => self::VI_TIPOS_VENDA_ORCAMENTO_E_PEDIDO,
            'options' => [
                self::VI_TIPOS_VENDA_ORCAMENTO_E_PEDIDO => 'ORÇAMENTO E PEDIDO',
                self::VI_TIPOS_VENDA_SOMENTE_ORCAMENTO => 'SOMENTE ORÇAMENTO',
                self::VI_TIPOS_VENDA_SOMENTE_PEDIDO => 'SOMENTE PEDIDO',
            ],
        ];
    }

    public static function normalizarVendasInternasTiposVenda(mixed $valor): string
    {
        $valor = is_string($valor) ? mb_strtolower(trim($valor), 'UTF-8') : '';

        return match ($valor) {
            self::VI_TIPOS_VENDA_SOMENTE_ORCAMENTO,
            self::VI_TIPOS_VENDA_SOMENTE_PEDIDO => $valor,
            default => self::VI_TIPOS_VENDA_ORCAMENTO_E_PEDIDO,
        };
    }

    public static function vendasInternasTiposVenda(?int $empresaId): string
    {
        $default = self::vendasInternasTiposVendaField()['default'];

        if (! $empresaId || $empresaId <= 0) {
            return $default;
        }

        if (! ErpSchema::hasColumn((new Empresa)->getTable(), 'param_vendas_internas_tipos_venda')) {
            return $default;
        }

        $valor = Empresa::query()
            ->whereKey($empresaId)
            ->value('param_vendas_internas_tipos_venda');

        return self::normalizarVendasInternasTiposVenda($valor);
    }

    public static function vendasInternasPermiteOrcamento(?int $empresaId): bool
    {
        $tipos = self::vendasInternasTiposVenda($empresaId);

        return $tipos === self::VI_TIPOS_VENDA_ORCAMENTO_E_PEDIDO
            || $tipos === self::VI_TIPOS_VENDA_SOMENTE_ORCAMENTO;
    }

    public static function vendasInternasPermitePedido(?int $empresaId): bool
    {
        $tipos = self::vendasInternasTiposVenda($empresaId);

        return $tipos === self::VI_TIPOS_VENDA_ORCAMENTO_E_PEDIDO
            || $tipos === self::VI_TIPOS_VENDA_SOMENTE_PEDIDO;
    }

    /**
     * Payload de configuração do App Vendas Internas (login/me/pull).
     *
     * @return array{tipos_venda: string, permite_orcamento: bool, permite_pedido: bool, fechar_orcamento_auto: bool, permitir_compartilhar: bool, habilitar_equipamento: bool, permitir_reabrir_pedido: bool, desconto_reais_item_modo: string}
     */
    public static function vendasInternasAppConfig(?int $empresaId): array
    {
        $tipos = self::vendasInternasTiposVenda($empresaId);

        return [
            'tipos_venda' => $tipos,
            'permite_orcamento' => $tipos === self::VI_TIPOS_VENDA_ORCAMENTO_E_PEDIDO
                || $tipos === self::VI_TIPOS_VENDA_SOMENTE_ORCAMENTO,
            'permite_pedido' => $tipos === self::VI_TIPOS_VENDA_ORCAMENTO_E_PEDIDO
                || $tipos === self::VI_TIPOS_VENDA_SOMENTE_PEDIDO,
            'fechar_orcamento_auto' => self::vendasInternasFecharOrcamentoAuto($empresaId),
            'permitir_compartilhar' => self::vendasInternasPermitirCompartilhar($empresaId),
            'habilitar_equipamento' => self::vendasInternasHabilitarEquipamento($empresaId),
            'permitir_reabrir_pedido' => self::vendasInternasPermitirReabrirPedido($empresaId),
            'desconto_reais_item_modo' => self::descontoReaisItemModo($empresaId),
        ];
    }

    /**
     * App Vendas Internas pode oferecer compartilhamento por WhatsApp/e-mail.
     */
    public static function vendasInternasPermitirCompartilhar(?int $empresaId): bool
    {
        $default = (bool) (self::permissionFields()['param_vendas_internas_permitir_compartilhar']['default'] ?? true);

        if (! $empresaId || $empresaId <= 0) {
            return $default;
        }

        if (! ErpSchema::hasColumn((new Empresa)->getTable(), 'param_vendas_internas_permitir_compartilhar')) {
            return $default;
        }

        $valor = Empresa::query()
            ->whereKey($empresaId)
            ->value('param_vendas_internas_permitir_compartilhar');

        return $valor === null ? $default : (bool) $valor;
    }

    /**
     * App Vendas Internas exibe Equipamento na Nova Venda.
     */
    public static function vendasInternasHabilitarEquipamento(?int $empresaId): bool
    {
        $default = (bool) (self::permissionFields()['param_vendas_internas_habilitar_equipamento']['default'] ?? true);

        if (! $empresaId || $empresaId <= 0) {
            return $default;
        }

        if (! ErpSchema::hasColumn((new Empresa)->getTable(), 'param_vendas_internas_habilitar_equipamento')) {
            return $default;
        }

        $valor = Empresa::query()
            ->whereKey($empresaId)
            ->value('param_vendas_internas_habilitar_equipamento');

        return $valor === null ? $default : (bool) $valor;
    }

    /**
     * App Vendas Internas pode reabrir/editar pedido ainda não faturado (mesmo UUID).
     */
    public static function vendasInternasPermitirReabrirPedido(?int $empresaId): bool
    {
        $default = (bool) (self::permissionFields()['param_vendas_internas_permitir_reabrir_pedido']['default'] ?? false);

        if (! $empresaId || $empresaId <= 0) {
            return $default;
        }

        if (! ErpSchema::hasColumn((new Empresa)->getTable(), 'param_vendas_internas_permitir_reabrir_pedido')) {
            return $default;
        }

        $valor = Empresa::query()
            ->whereKey($empresaId)
            ->value('param_vendas_internas_permitir_reabrir_pedido');

        return $valor === null ? $default : (bool) $valor;
    }

    /**
     * Módulos opcionais da empresa. Eles definem o que existe para todos os
     * usuários; as permissões de usuário definem quem pode operar cada módulo.
     *
     * @return array<string, array{label: string, description: string, default: bool}>
     */
    public static function moduleEnableFields(): array
    {
        return [
            'param_modulo_pdv' => [
                'label' => 'PDV',
                'description' => 'Ponto de venda, caixa e NFC-e no balcão.',
                'default' => true,
            ],
            'param_modulo_ordens_servico' => [
                'label' => 'Ordens de serviço',
                'description' => 'Cadastro e acompanhamento de serviços.',
                'default' => false,
            ],
            'param_modulo_logistica' => [
                'label' => 'Logística e expedição',
                'description' => 'Expedição, transportadores, veículos e rotas.',
                'default' => false,
            ],
            'param_modulo_rh' => [
                'label' => 'Recursos humanos',
                'description' => 'Funcionários, cargos, departamentos e painel RH.',
                'default' => true,
            ],
            'param_modulo_mercado_livre' => [
                'label' => 'Mercado Livre',
                'description' => 'Integração e configuração do Mercado Livre.',
                'default' => false,
            ],
        ];
    }

    /**
     * @return array<string, array{label: string, default: int|float|string|null, type: string, decimals?: int}>
     */
    public static function impostoFields(): array
    {
        return [
            // ICMS Interno
            'param_imp_cfop_venda' => ['label' => 'CFOP Interno', 'default' => '5102', 'type' => 'string'],
            'param_imp_origem' => ['label' => 'Origem', 'default' => '0', 'type' => 'string'],
            'param_imp_icms_cst' => ['label' => 'CST ICMS', 'default' => '000', 'type' => 'string'],
            'param_imp_csosn' => ['label' => 'CSOSN', 'default' => '102', 'type' => 'string'],
            'param_imp_icms_aliquota' => ['label' => 'Alíq. ICMS %', 'default' => '0.00', 'type' => 'decimal', 'decimals' => 2],
            // ICMS Externo
            'param_imp_cfop_externo' => ['label' => 'CFOP Externo', 'default' => '6102', 'type' => 'string'],
            'param_imp_icms_cst_externo' => ['label' => 'CST ICMS Ext.', 'default' => '000', 'type' => 'string'],
            'param_imp_csosn_externo' => ['label' => 'CSOSN Ext.', 'default' => '102', 'type' => 'string'],
            'param_imp_icms_aliquota_externo' => ['label' => 'Alíq. ICMS Ext. %', 'default' => '0.00', 'type' => 'decimal', 'decimals' => 2],
            // PIS/COFINS — no Simples a NT oficial recomenda CST 99 (outras operações) com alíq. 0
            'param_imp_pis_cst' => ['label' => 'CST Ent.', 'default' => '99', 'type' => 'string'],
            'param_imp_cofins_cst' => ['label' => 'CST Saída', 'default' => '99', 'type' => 'string'],
            'param_imp_cst_cofins' => ['label' => 'CST COFINS', 'default' => '99', 'type' => 'string'],
            'param_imp_pis_aliquota' => ['label' => 'PIS %', 'default' => '0.00', 'type' => 'decimal', 'decimals' => 2],
            'param_imp_cofins_aliquota' => ['label' => 'COFINS %', 'default' => '0.00', 'type' => 'decimal', 'decimals' => 2],
            // IPI
            'param_imp_ipi_cst' => ['label' => 'CST IPI', 'default' => '99', 'type' => 'string'],
            'param_imp_ipi_aliquota' => ['label' => 'Alíquota IPI', 'default' => '0.00', 'type' => 'decimal', 'decimals' => 2],
            'param_imp_cod_enq_ipi' => ['label' => 'Cód. Enq. IPI', 'default' => '', 'type' => 'string'],
            // Outros
            'param_imp_fcp_pct' => ['label' => '% FCP', 'default' => '0.00', 'type' => 'decimal', 'decimals' => 2],
            'param_imp_mva_pct' => ['label' => '% MVA', 'default' => '0.00', 'type' => 'decimal', 'decimals' => 2],
            'param_imp_mva_normal' => ['label' => '% MVA N.', 'default' => '0.00', 'type' => 'decimal', 'decimals' => 2],
            'param_imp_reducao_base_pct' => ['label' => '% Base Red.', 'default' => '0.00', 'type' => 'decimal', 'decimals' => 2],
            'param_imp_cod_beneficio' => ['label' => 'Cód. Benef.', 'default' => '', 'type' => 'string'],
            // Fiscal avançado
            'param_imp_tipo_tributacao' => ['label' => 'Tipo Trib.', 'default' => '', 'type' => 'string'],
            'param_imp_icms_diferido' => ['label' => 'ICMS Dif.', 'default' => '0.00', 'type' => 'decimal', 'decimals' => 2],
            'param_imp_aliq_deson' => ['label' => 'Alíq. Deson.', 'default' => '0.00', 'type' => 'decimal', 'decimals' => 2],
            'param_imp_motivo_desoneracao' => ['label' => 'Mot. Deson.', 'default' => '0', 'type' => 'string'],
            // IVA / IBS / CBS — padrão Simples + alíquotas-teste 2026 (LC 214/2025): IBS 0,1% + CBS 0,9%
            'param_imp_iva_cst' => ['label' => 'CST IBS/CBS', 'default' => '000', 'type' => 'string'],
            'param_imp_cclass_trib' => ['label' => 'Classificação Tributária', 'default' => '000001', 'type' => 'string'],
            'param_imp_aliq_ibs_uf' => ['label' => 'Aliq IBS UF', 'default' => '0.1000', 'type' => 'decimal', 'decimals' => 4],
            'param_imp_aliq_cbs' => ['label' => 'Aliq CBS', 'default' => '0.9000', 'type' => 'decimal', 'decimals' => 4],
            'param_imp_aliq_ibs_mun' => ['label' => 'Aliq IBS Mun', 'default' => '0.0000', 'type' => 'decimal', 'decimals' => 4],
            'param_imp_aliq_adrem_ibs' => ['label' => 'Aliq Adrem IBS', 'default' => '0.0000', 'type' => 'decimal', 'decimals' => 4],
            'param_imp_aliq_adrem_cbs' => ['label' => 'Aliq Adrem CBS', 'default' => '0.0000', 'type' => 'decimal', 'decimals' => 4],
            'param_imp_reducao_cbs' => ['label' => 'Redução CBS', 'default' => '0.0000', 'type' => 'decimal', 'decimals' => 4],
            'param_imp_reducao_ibs' => ['label' => 'Redução IBS', 'default' => '0.0000', 'type' => 'decimal', 'decimals' => 4],
            // Compra (fora do layout do produto, mas útil no padrão da empresa)
            'param_imp_cfop_compra' => ['label' => 'CFOP Compra', 'default' => '1102', 'type' => 'string'],
        ];
    }

    /**
     * Campos NFS-e da tabela empresas (colunas próprias, não param_*).
     * Mantidos fora de defaultFormValues()/allFieldNames() para não virar fillable
     * e zerar a config ao gravar o cadastro sem esses inputs na tela.
     *
     * @return array<string, array{label: string, default: string, type: string}>
     */
    public static function nfseFields(): array
    {
        return [
            'nfse_provedor' => ['label' => 'Provedor NFS-e', 'default' => 'nacional', 'type' => 'string'],
            'nfse_ambiente' => ['label' => 'Ambiente NFS-e', 'default' => '', 'type' => 'string'],
            'nfse_reg_esp_trib' => ['label' => 'Regime especial de tributação', 'default' => '', 'type' => 'string'],
            'nfse_reg_ap_trib_sn' => ['label' => 'Regime de apuração do Simples', 'default' => '', 'type' => 'string'],
            'nfse_serie_dps' => ['label' => 'Série DPS', 'default' => '', 'type' => 'string'],
            'nfse_serie_rps' => ['label' => 'Série RPS', 'default' => '', 'type' => 'string'],
            'nfse_proximo_rps' => ['label' => 'Próximo Nº RPS', 'default' => '', 'type' => 'string'],
            'nfse_tipo_rps' => ['label' => 'Tipo RPS', 'default' => '1', 'type' => 'string'],
            'nfse_aliquota_iss' => ['label' => 'Alíquota ISS (%)', 'default' => '', 'type' => 'string'],
            'nfse_p_tot_trib_sn' => ['label' => 'Alíquota aproximada SN (%)', 'default' => '', 'type' => 'string'],
            'nfse_ws_usuario' => ['label' => 'Usuário WebService', 'default' => '', 'type' => 'string'],
            'nfse_ws_senha' => ['label' => 'Senha WebService', 'default' => '', 'type' => 'string'],
            'nfse_url_producao' => ['label' => 'URL Produção', 'default' => '', 'type' => 'string'],
            'nfse_url_homologacao' => ['label' => 'URL Homologação', 'default' => '', 'type' => 'string'],
        ];
    }

    /**
     * @return array<string, array{label: string, default: int|float|string|null, type: string, decimals?: int}>
     */
    public static function difalFields(): array
    {
        return [
            'param_difal_aliquota_interna' => ['label' => 'Alíquota Interna UF (%)', 'default' => '0.00', 'type' => 'decimal', 'decimals' => 2],
            'param_difal_aliquota_interestadual' => ['label' => 'Alíquota Interestadual (%)', 'default' => '0.00', 'type' => 'decimal', 'decimals' => 2],
            'param_difal_fcp_pct' => ['label' => 'FCP (%)', 'default' => '0.00', 'type' => 'decimal', 'decimals' => 2],
            'param_difal_base_calculo' => ['label' => 'Base de Cálculo DIFAL', 'default' => '0.00', 'type' => 'decimal', 'decimals' => 2],
        ];
    }

    /**
     * @return array<string, array{label: string, default: int|float|string|null, type: string}>
     */
    public static function pixFields(): array
    {
        return [
            'param_pix_provedor' => ['label' => 'Provedor Pix', 'default' => 'mercadopago', 'type' => 'string'],
            self::COLUMN_PIX_CAIXA_CONTA_ID => ['label' => 'Conta Bancária Vinculada', 'default' => null, 'type' => 'integer'],
            'param_pix_mp_access_token' => ['label' => 'Mercado Pago — Access Token', 'default' => '', 'type' => 'string'],
            'param_pix_chave' => ['label' => 'Chave PIX', 'default' => '', 'type' => 'string'],
            'param_pix_client_id' => ['label' => 'Client ID', 'default' => '', 'type' => 'string'],
            'param_pix_client_secret' => ['label' => 'Client Secret', 'default' => '', 'type' => 'string'],
            'param_pix_certificado' => ['label' => 'Certificado (.pfx)', 'default' => '', 'type' => 'string'],
            'param_pix_ambiente' => ['label' => 'Ambiente', 'default' => 'homologacao', 'type' => 'string'],
            'param_pix_webhook_url' => ['label' => 'URL Webhook', 'default' => '', 'type' => 'string'],
        ];
    }

    /**
     * Provedores Pix suportados (para o seletor da aba API PIX).
     *
     * @return array<string, string>
     */
    public static function pixProvedorOptions(): array
    {
        return [
            'mercadopago' => 'Mercado Pago',
            'ailos' => 'Ailos',
        ];
    }

    /** Código COMPE do Ailos / Cecred. */
    public const BOLETO_BANCO_AILOS = '085';

    /** Código COMPE do Sicredi. */
    public const BOLETO_BANCO_SICREDI = '748';

    public const BOLETO_POS_VENCIMENTO_NENHUMA = 'nenhuma';

    public const BOLETO_POS_VENCIMENTO_PROTESTO = 'protesto';

    public const BOLETO_POS_VENCIMENTO_NEGATIVACAO = 'negativacao';

    /**
     * Callback central de autenticação Ailos (JWT) na infraestrutura Unitecnologia.
     * Não depende de Cloudflare Tunnel / URL pública de cada cliente.
     */
    public const BOLETO_AILOS_AUTH_CALLBACK_URL = 'https://unitecnologia.unierp.uk/api/integracoes/ailos/auth/callback';

    /**
     * URL de callback Ailos usada em todos os clientes (central Unitecnologia).
     *
     * @param  string|null  $erpPublicUrl  Ignorado — mantido só por compatibilidade de assinatura.
     */
    public static function boletoAilosAuthCallbackUrl(?string $erpPublicUrl = null): string
    {
        return self::BOLETO_AILOS_AUTH_CALLBACK_URL;
    }

    /** Webhook padrão Ailos Pix (preenchido no campo Webhook ao selecionar Ailos). */
    public const PIX_AILOS_WEBHOOK_URL = 'https://unitecnologiasc.digital/api/webhooks/ailos';

    public static function pixAilosWebhookUrl(): string
    {
        return self::PIX_AILOS_WEBHOOK_URL;
    }

    /**
     * Opções do select "Após vencimento" (conta de cobrança / parâmetros de boleto).
     *
     * @return array<string, string>
     */
    public static function boletoPosVencimentoOptions(): array
    {
        return [
            self::BOLETO_POS_VENCIMENTO_NENHUMA => 'Nenhuma (sem protesto/negativação automática)',
            self::BOLETO_POS_VENCIMENTO_PROTESTO => 'Protesto em cartório',
            self::BOLETO_POS_VENCIMENTO_NEGATIVACAO => 'Negativação (Serasa)',
        ];
    }

    /**
     * Ação pós-vencimento normalizada (empresa ou objeto com param_boleto_pos_vencimento).
     */
    public static function boletoPosVencimentoAcao(?object $empresa): string
    {
        $raw = mb_strtolower(trim((string) ($empresa->param_boleto_pos_vencimento ?? '')), 'UTF-8');

        return match ($raw) {
            self::BOLETO_POS_VENCIMENTO_PROTESTO, 'cartorio', 'cartório' => self::BOLETO_POS_VENCIMENTO_PROTESTO,
            self::BOLETO_POS_VENCIMENTO_NEGATIVACAO, 'serasa', 'negativar' => self::BOLETO_POS_VENCIMENTO_NEGATIVACAO,
            default => self::BOLETO_POS_VENCIMENTO_NENHUMA,
        };
    }

    /**
     * Campos da aba "API Boleto" (cobrança registrada via API do banco).
     *
     * Os campos cobrem o que os principais bancos exigem: identificação da
     * conta/convênio, credenciais OAuth2 (client id/secret + chave de app),
     * certificado mTLS (Itaú/Bradesco/Santander) e parâmetros do título.
     * Nem todo banco usa todos os campos — preencha conforme o manual do banco.
     *
     * @return array<string, array{label: string, default: int|float|string|null, type: string}>
     */
    public static function boletoFields(): array
    {
        return [
            'param_boleto_banco' => ['label' => 'Banco', 'default' => '', 'type' => 'string'],
            'param_boleto_ambiente' => ['label' => 'Ambiente', 'default' => 'homologacao', 'type' => 'string'],
            'param_boleto_convenio' => ['label' => 'Convênio / Código do Cedente', 'default' => '', 'type' => 'string'],
            'param_boleto_carteira' => ['label' => 'Carteira', 'default' => '', 'type' => 'string'],
            'param_boleto_variacao_carteira' => ['label' => 'Variação da Carteira', 'default' => '', 'type' => 'string'],
            'param_boleto_agencia' => ['label' => 'Agência', 'default' => '', 'type' => 'string'],
            'param_boleto_agencia_dv' => ['label' => 'Dígito da Agência', 'default' => '', 'type' => 'string'],
            'param_boleto_conta' => ['label' => 'Conta', 'default' => '', 'type' => 'string'],
            'param_boleto_conta_dv' => ['label' => 'Dígito da Conta', 'default' => '', 'type' => 'string'],
            'param_boleto_beneficiario_codigo' => ['label' => 'Código do Beneficiário', 'default' => '', 'type' => 'string'],
            'param_boleto_client_id' => ['label' => 'Client ID (OAuth)', 'default' => '', 'type' => 'string'],
            'param_boleto_client_secret' => ['label' => 'Client Secret (OAuth)', 'default' => '', 'type' => 'string'],
            'param_boleto_dev_app_key' => ['label' => 'Chave de Aplicação (Developer/App Key)', 'default' => '', 'type' => 'string'],
            'param_boleto_oauth_scope' => ['label' => 'Escopo OAuth (scope)', 'default' => '', 'type' => 'string'],
            'param_boleto_api_url' => ['label' => 'URL base da API (opcional)', 'default' => '', 'type' => 'string'],
            'param_boleto_certificado' => ['label' => 'Certificado (.pfx/.pem)', 'default' => '', 'type' => 'string'],
            'param_boleto_certificado_senha' => ['label' => 'Senha do Certificado', 'default' => '', 'type' => 'string'],
            'param_boleto_nosso_numero_inicial' => ['label' => 'Nosso Número inicial', 'default' => '', 'type' => 'string'],
            'param_boleto_especie_documento' => ['label' => 'Espécie do Documento', 'default' => 'DM', 'type' => 'string'],
            'param_boleto_local_pagamento' => ['label' => 'Local de Pagamento', 'default' => '', 'type' => 'string'],
            'param_boleto_instrucao1' => ['label' => 'Instrução (linha 1)', 'default' => '', 'type' => 'string'],
            'param_boleto_instrucao2' => ['label' => 'Instrução (linha 2)', 'default' => '', 'type' => 'string'],
            'param_boleto_juros_pct' => ['label' => 'Juros (% ao mês)', 'default' => '', 'type' => 'string'],
            'param_boleto_multa_pct' => ['label' => 'Multa (%)', 'default' => '', 'type' => 'string'],
            'param_boleto_desconto_pct' => ['label' => 'Desconto (%)', 'default' => '', 'type' => 'string'],
            'param_boleto_carencia_dias' => ['label' => 'Carência após vencimento (dias)', 'default' => '', 'type' => 'string'],
            'param_boleto_protesto_dias' => ['label' => 'Protestar após (dias)', 'default' => '', 'type' => 'string'],
            'param_boleto_pos_vencimento' => ['label' => 'Após vencimento', 'default' => 'nenhuma', 'type' => 'string'],
            'param_boleto_baixa_dias' => ['label' => 'Baixar/Devolver após (dias)', 'default' => '', 'type' => 'string'],
        ];
    }

    /**
     * @return array<string, array{label: string, default: bool}>
     */
    public static function boletoBooleanFields(): array
    {
        return [
            'param_boleto_habilitar' => ['label' => 'Habilitar API Boleto', 'default' => false],
            'param_boleto_registrar_automatico' => ['label' => 'Registrar boleto automaticamente na geração', 'default' => false],
            'param_boleto_pix_hibrido' => ['label' => 'Gerar PIX no boleto (híbrido)', 'default' => false],
            'param_boleto_protestar_automatico' => ['label' => 'Enviar para protesto automaticamente', 'default' => false],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function boletoAmbienteOptions(): array
    {
        return [
            'homologacao' => 'Homologação',
            'producao' => 'Produção',
        ];
    }

    /**
     * Espécies de documento aceitas pela maioria dos bancos.
     *
     * @return array<string, string>
     */
    public static function boletoEspecieOptions(): array
    {
        return [
            'DM' => 'DM - Duplicata Mercantil',
            'DS' => 'DS - Duplicata de Serviço',
            'NP' => 'NP - Nota Promissória',
            'NS' => 'NS - Nota de Seguro',
            'RC' => 'RC - Recibo',
            'FAT' => 'FAT - Fatura',
            'ND' => 'ND - Nota de Débito',
            'AP' => 'AP - Apólice de Seguro',
            'CH' => 'CH - Cheque',
            'DD' => 'DD - Documento de Dívida',
            'BDP' => 'BDP - Boleto de Proposta',
            'OUTROS' => 'Outros',
        ];
    }

    /**
     * Bancos brasileiros por código de compensação (COMPE), para o seletor da
     * aba API Boleto.
     *
     * @return array<string, string>
     */
    public static function boletoBancoOptions(): array
    {
        $bancos = [
            '001' => 'Banco do Brasil',
            '003' => 'Banco da Amazônia',
            '004' => 'Banco do Nordeste',
            '021' => 'Banestes',
            '025' => 'Banco Alfa',
            '033' => 'Santander',
            '036' => 'Banco Bradesco BBI',
            '037' => 'Banpará',
            '041' => 'Banrisul',
            '047' => 'Banese',
            '062' => 'Hipercard',
            '069' => 'Banco Crefisa',
            '070' => 'BRB - Banco de Brasília',
            '074' => 'Banco J. Safra',
            '077' => 'Banco Inter',
            '079' => 'Banco Original do Agronegócio',
            '081' => 'BancoSeguro',
            '082' => 'Banco Topázio',
            '083' => 'Banco da China Brasil',
            '084' => 'Uniprime Norte do Paraná',
            '085' => 'Ailos / Cecred',
            '089' => 'Cooperativa Credisan',
            '091' => 'Unicred Central RS',
            '093' => 'Pólocred',
            '094' => 'Banco Finaxis',
            '095' => 'Banco Confidence de Câmbio',
            '096' => 'Banco B3',
            '097' => 'Credisis',
            '098' => 'Credialiança',
            '099' => 'Uniprime Central',
            '104' => 'Caixa Econômica Federal',
            '107' => 'Banco BOCOM BBM',
            '108' => 'PortoCred',
            '114' => 'Central Cooperativa de Crédito (Cecoop)',
            '119' => 'Banco Western Union',
            '120' => 'Banco Rodobens',
            '121' => 'Banco Agibank',
            '122' => 'Banco Bradesco BERJ',
            '124' => 'Banco Woori Bank do Brasil',
            '125' => 'Banco Genial (Plural)',
            '126' => 'BR Partners Banco de Investimento',
            '129' => 'UBS Brasil Banco de Investimento',
            '130' => 'Caruana SCFI',
            '132' => 'ICBC do Brasil',
            '133' => 'Cresol Confederação',
            '136' => 'Unicred',
            '138' => 'Get Money Corretora de Câmbio',
            '139' => 'Intesa Sanpaolo Brasil',
            '143' => 'Treviso Corretora de Câmbio',
            '144' => 'Bexs Banco de Câmbio',
            '169' => 'Banco Olé Bonsucesso Consignado',
            '174' => 'Pernambucanas Financiadora',
            '177' => 'Guide Investimentos',
            '180' => 'CM Capital Markets',
            '183' => 'Socred',
            '184' => 'Banco Itaú BBA',
            '188' => 'Ativa Investimentos',
            '189' => 'HS Financeira',
            '190' => 'Servicoop',
            '191' => 'Nova Futura Corretora',
            '194' => 'Parmetal DTVM',
            '197' => 'Stone',
            '208' => 'Banco BTG Pactual',
            '212' => 'Banco Original',
            '213' => 'Banco Arbi',
            '217' => 'Banco John Deere',
            '218' => 'Banco BS2',
            '222' => 'Banco Credit Agricole Brasil',
            '224' => 'Banco Fibra',
            '233' => 'Banco Cifra',
            '237' => 'Bradesco',
            '241' => 'Banco Clássico',
            '243' => 'Banco Master',
            '246' => 'Banco ABC Brasil',
            '249' => 'Banco Investcred Unibanco',
            '250' => 'BCV - Banco de Crédito e Varejo',
            '253' => 'Bexs Corretora de Câmbio',
            '254' => 'Paraná Banco',
            '260' => 'Nubank',
            '265' => 'Banco Fator',
            '266' => 'Banco Cédula',
            '268' => 'Bari (Barigui)',
            '269' => 'Banco HSBC',
            '270' => 'Sagitur Corretora de Câmbio',
            '271' => 'IB Corretora de Câmbio',
            '272' => 'AGK Corretora de Câmbio',
            '273' => 'CCR de São Miguel do Oeste',
            '274' => 'Money Plus',
            '276' => 'Senff',
            '278' => 'Genial Investimentos',
            '279' => 'Cooperativa de Crédito Primavera do Leste',
            '280' => 'Will Financeira (Avista)',
            '281' => 'Cooperativa Sicoob Credialiança',
            '283' => 'RB Capital Investimentos',
            '285' => 'Frente Corretora de Câmbio',
            '286' => 'Cooperativa Sicoob Sul',
            '288' => 'Carol DTVM',
            '290' => 'PagBank (PagSeguro)',
            '292' => 'BS2 DTVM',
            '293' => 'Banco Lecca',
            '296' => 'Vision DTVM',
            '298' => 'Vips Corretora de Câmbio',
            '299' => 'Banco Sorocred',
            '300' => 'Banco de la Nación Argentina',
            '301' => 'BPP Instituição de Pagamento',
            '306' => 'Portopar DTVM',
            '307' => 'Terra Investimentos',
            '309' => 'Cambionet Corretora de Câmbio',
            '310' => 'VORTX DTVM',
            '311' => 'Dourada Corretora de Câmbio',
            '312' => 'HSCM Cooperativa de Crédito',
            '313' => 'Amazônia Corretora de Câmbio',
            '315' => 'PI DTVM',
            '318' => 'Banco BMG',
            '319' => 'OM DTVM',
            '320' => 'China Construction Bank (CCB Brasil)',
            '321' => 'Crefaz SCMEPP',
            '322' => 'Cooperativa de Crédito Rio Grande do Sul',
            '323' => 'Mercado Pago',
            '325' => 'Órama DTVM',
            '326' => 'Parati - Crédito Financiamento',
            '329' => 'QI Sociedade de Crédito Direto',
            '330' => 'Banco Bari',
            '331' => 'Fram Capital DTVM',
            '332' => 'Acesso Soluções de Pagamento',
            '335' => 'Banco Digio',
            '336' => 'Banco C6',
            '340' => 'Super Pagamentos (Superdigital)',
            '341' => 'Itaú Unibanco',
            '342' => 'Creditas SCD',
            '343' => 'FFA SCMEPP',
            '348' => 'Banco XP',
            '349' => 'AMAGGI Crédito Financiamento',
            '352' => 'Toro CTVM',
            '354' => 'Necton Investimentos',
            '355' => 'Ótimo SCD',
            '358' => 'Midway',
            '359' => 'Zema CFI',
            '360' => 'Trinus Capital DTVM',
            '362' => 'Cielo',
            '363' => 'Singulare CTVM (Socopa)',
            '364' => 'Efí (Gerencianet)',
            '365' => 'Solidus CCVM',
            '366' => 'Banco Société Générale Brasil',
            '367' => 'Vitreo DTVM',
            '368' => 'Banco CSF (Carrefour)',
            '370' => 'Banco Mizuho do Brasil',
            '376' => 'Banco J.P. Morgan',
            '377' => 'BMS SCD',
            '378' => 'Banco Brasileiro de Crédito',
            '379' => 'CooperForte',
            '380' => 'PicPay',
            '381' => 'Banco Mercedes-Benz',
            '382' => 'Fidúcia SCMEPP',
            '383' => 'Juno (Boletobancário/Ebanx)',
            '384' => 'Global Finanças SCMEPP',
            '385' => 'Cooperativa Eup. Nordeste (Cecm)',
            '386' => 'Nu Financeira SCFI',
            '387' => 'Banco Toyota do Brasil',
            '389' => 'Banco Mercantil do Brasil',
            '390' => 'Banco GM',
            '391' => 'Cooperativa de Crédito Capal',
            '393' => 'Banco Volkswagen',
            '394' => 'Banco Bradesco Financiamentos',
            '395' => 'F.D. Gold DTVM',
            '396' => 'Hub Pagamentos',
            '397' => 'Listo SCD',
            '398' => 'Ideal CTVM',
            '399' => 'Kirton Bank (HSBC)',
            '400' => 'Cooperativa Coopcredi (Jacarezinho)',
            '401' => 'Iugu Instituição de Pagamento',
            '402' => 'Cobuccio SCD',
            '403' => 'Cora SCD',
            '404' => 'Sumup SCD',
            '406' => 'Accredito SCD',
            '407' => 'Índigo Investimentos DTVM',
            '408' => 'Bonuspago SCD',
            '410' => 'Planner SCM',
            '411' => 'Via Certa Financiadora',
            '412' => 'Banco Capital',
            '413' => 'Banco BV',
            '414' => 'Work SCD',
            '416' => 'Lamara SCD',
            '418' => 'Zipdin SCD',
            '419' => 'Numbrs SCD',
            '421' => 'LAR Cooperativa de Crédito',
            '422' => 'Banco Safra',
            '425' => 'Socinal Crédito Financiamento',
            '426' => 'Biorc Financeira',
            '427' => 'Cooperativa Cresol (Crednossa)',
            '428' => 'Cred-System SCD',
            '429' => 'Crediare CFI',
            '430' => 'Cooperativa de Crédito Rural Seara',
            '433' => 'BR-Capital DTVM',
            '435' => 'Delcred SCD',
            '438' => 'Planner Trustee DTVM',
            '439' => 'ID CTVM',
            '440' => 'Credibrf Cooperativa de Crédito',
            '442' => 'Magnetis DTVM',
            '443' => 'Credihome SCD',
            '444' => 'Trinus SCD',
            '445' => 'Plantae CFI',
            '447' => 'Mirae Asset CCTVM',
            '448' => 'Hemera DTVM',
            '449' => 'Dmcard SCD',
            '450' => 'Fitbank Pagamentos Eletrônicos',
            '451' => 'J17 DTVM',
            '452' => 'Credifit SCD',
            '454' => 'Open Co SCD (Rebel)',
            '456' => 'Banco MUFG Brasil',
            '457' => 'Uy3 SCD',
            '458' => 'Hedge Investments DTVM',
            '459' => 'Cooperativa de Crédito Municípios (Credcrea)',
            '460' => 'Unavanti SCD',
            '461' => 'Asaas IP',
            '462' => 'Stark SCD',
            '463' => 'Azumi DTVM',
            '464' => 'Banco Sumitomo Mitsui',
            '465' => 'Capital Consig SCD',
            '467' => 'Master S/A CCTVM',
            '468' => 'PortoPay',
            '469' => 'Levycam CCV',
            '470' => 'CDC SCD',
            '471' => 'Cecm Servidores do Estado do ES',
            '473' => 'Banco Caixa Geral Brasil',
            '477' => 'Citibank N.A.',
            '478' => 'Gazincred',
            '479' => 'Banco ItauBank',
            '481' => 'Superlógica SCD',
            '482' => 'Sbcash SCD',
            '484' => 'Maf DTVM',
            '487' => 'Deutsche Bank',
            '488' => 'JPMorgan Chase Bank',
            '489' => 'Euroinvest CVMC',
            '492' => 'ING Bank N.V.',
            '494' => 'Banco de La Republica Oriental del Uruguay',
            '495' => 'Banco de La Provincia de Buenos Aires',
            '505' => 'Banco Credit Suisse Brasil',
            '506' => 'RJI Corretora de Títulos',
            '508' => 'Avenue Securities DTVM',
            '509' => 'Celcoin Instituição de Pagamento',
            '511' => 'Magnum SCD',
            '512' => 'Captalys DTVM',
            '513' => 'ATF Crédito e Financiamento',
            '514' => 'Efí (Gerencianet) S.A.',
            '516' => 'QISTA Crédito Financiamento',
            '518' => 'Mercado Crédito SCFI',
            '519' => 'Liga Invest DTVM',
            '520' => 'Somapay SCD',
            '522' => 'Rede Confiança Cooperativa',
            '525' => 'Interpag IP',
            '527' => 'ATICCA SCD',
            '528' => 'Reag DTVM',
            '529' => 'Pinbank IP',
            '530' => 'Ser Finance SCD',
            '531' => 'BMP SCMEPP',
            '532' => 'Eaglepoint SCD',
            '534' => 'Evertec do Brasil IP',
            '535' => 'Marú SCD',
            '536' => 'Neon Pagamentos',
            '537' => 'Microcash SCMEPP',
            '538' => 'Sudacred SCMEPP',
            '539' => 'Santinvest CFI',
            '540' => 'PagPrest SCD',
            '541' => 'Fundo Garantidor de Créditos',
            '542' => 'Cloud Walk IP',
            '543' => 'Comeici Cooperativa',
            '545' => 'Senso CCVM',
            '546' => 'U4Crypto SCD',
            '547' => 'Hbi SCD',
            '548' => 'RPW S.A. SCFI',
            '549' => 'Intercam Corretora de Câmbio',
            '550' => 'BeeTech IP',
            '551' => 'Vero SCD',
            '552' => 'UY3 IP',
            '553' => 'Perfin SCD',
            '554' => 'Stark Banco',
            '555' => 'Pagar.me IP',
            '556' => 'Bndes',
            '560' => 'Mag IP',
            '561' => 'Pague Veloz IP',
            '562' => 'Azimut Brasil DTVM',
            '563' => 'Pinbank Brasil IP',
            '565' => 'Áurea SCD',
            '566' => 'Lifepay IP',
            '600' => 'Banco Luso Brasileiro',
            '604' => 'Banco Industrial do Brasil',
            '610' => 'Banco VR',
            '611' => 'Banco Paulista',
            '612' => 'Banco Guanabara',
            '613' => 'Omni Banco',
            '623' => 'Banco PAN',
            '626' => 'Banco C6 Consignado (Ficsa)',
            '630' => 'Banco Smartbank (Intercap)',
            '633' => 'Banco Rendimento',
            '634' => 'Banco Triângulo (Tribanco)',
            '637' => 'Banco Sofisa',
            '643' => 'Banco Pine',
            '652' => 'Itaú Unibanco Holding',
            '653' => 'Banco Voiter (Indusval)',
            '654' => 'Banco Digimais',
            '655' => 'Banco Votorantim (BV)',
            '707' => 'Banco Daycoval',
            '712' => 'Banco Ourinvest',
            '720' => 'Banco RNX (Maxima)',
            '739' => 'Banco Cetelem',
            '741' => 'Banco Ribeirão Preto',
            '743' => 'Banco Semear',
            '745' => 'Banco Citibank',
            '746' => 'Banco Modal',
            '747' => 'Banco Rabobank International Brasil',
            '748' => 'Sicredi',
            '751' => 'Scotiabank Brasil',
            '752' => 'BNP Paribas Brasil',
            '753' => 'Novo Banco Continental',
            '754' => 'Banco Sistema',
            '755' => 'Bank of America Merrill Lynch',
            '756' => 'Sicoob (Bancoob)',
            '757' => 'Banco KEB Hana do Brasil',
        ];

        $options = ['' => 'Selecione...'];

        foreach ($bancos as $codigo => $nome) {
            $options[$codigo] = $codigo . ' - ' . $nome;
        }

        return $options;
    }

    public static function normalizeCcgConsGtinUrl(mixed $url): string
    {
        $url = trim((string) $url);

        if ($url === '' || self::isLegacyCosmosApiUrl($url)) {
            return \App\Support\Erp\Ccg\CcgConsGtinEndpoints::URL;
        }

        return $url;
    }

    public static function isLegacyCosmosApiUrl(string $url): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $haystack = strtolower($url);

        return str_contains($host, 'bluesoft.com.br')
            || str_contains($haystack, 'cosmos.bluesoft')
            || str_contains($haystack, 'api.cosmos');
    }

    /**
     * @return array<string, array{label: string, default: int|float|string|null, type: string}>
     */
    public static function apiServicosFields(): array
    {
        return [
            'param_api_servicos_url' => ['label' => 'URL da API', 'default' => \App\Support\Erp\Ccg\CcgConsGtinEndpoints::URL, 'type' => 'string'],
            'param_api_servicos_timeout' => ['label' => 'Timeout (segundos)', 'default' => 30, 'type' => 'integer'],
            'param_api_servicos_serper_url' => ['label' => 'URL API Imagens', 'default' => 'https://google.serper.dev/images', 'type' => 'string'],
            'param_api_servicos_serper_key' => ['label' => 'API Key Serper', 'default' => '', 'type' => 'string'],
        ];
    }

    /**
     * Links públicos (Cloudflare Tunnel / acesso remoto).
     *
     * @return array<string, array{label: string, default: string, type: string}>
     */
    public static function acessoRemotoFields(): array
    {
        return [
            'param_erp_public_url' => [
                'label' => 'URL pública do ERP',
                'default' => 'https://sua-loja.unierp.uk',
                'type' => 'text',
            ],
            'param_gestor_public_url' => [
                'label' => 'URL pública do Gestor',
                'default' => 'https://sua-loja.unierp.uk/gestor',
                'type' => 'text',
            ],
        ];
    }

    /**
     * Credenciais / estado do provisionamento Cloudflare (acesso remoto).
     *
     * @return array<string, array{label: string, default: string, type: string}>
     */
    public static function cloudflareAcessoFields(): array
    {
        $cfg = (array) config('unitec.cloudflare', []);

        return [
            'param_cf_api_token' => [
                'label' => 'Token Cloudflare',
                'default' => trim((string) ($cfg['api_token'] ?? '')),
                'type' => 'string',
            ],
            'param_cf_account_id' => [
                'label' => 'Account ID',
                'default' => trim((string) ($cfg['account_id'] ?? '')),
                'type' => 'string',
            ],
            'param_cf_zone_id' => [
                'label' => 'Zone ID',
                'default' => trim((string) ($cfg['zone_id'] ?? '')),
                'type' => 'string',
            ],
            'param_cf_base_domain' => [
                'label' => 'Domínio base',
                'default' => trim((string) ($cfg['base_domain'] ?? 'unierp.uk')) ?: 'unierp.uk',
                'type' => 'string',
            ],
            'param_cf_subdomain' => [
                'label' => 'Subdomínio',
                'default' => '',
                'type' => 'string',
            ],
            'param_cf_tunnel_id' => [
                'label' => 'Tunnel ID',
                'default' => '',
                'type' => 'string',
            ],
            'param_cf_hostname' => [
                'label' => 'Hostname',
                'default' => '',
                'type' => 'string',
            ],
        ];
    }

    /**
     * @return array<string, array{label: string, default: bool}>
     */
    public static function acessoRemotoBooleanFields(): array
    {
        return [
            'param_acesso_remoto_habilitar' => [
                'label' => 'Habilitar acesso remoto',
                'default' => true,
            ],
        ];
    }

    /**
     * @return array<string, bool|null>
     */
    public static function difalBooleanFields(): array
    {
        return [
            'param_difal_usar' => ['label' => 'Utilizar DIFAL', 'default' => false],
            'param_difal_destacar_nfe' => ['label' => 'Destacar DIFAL na NFe', 'default' => false],
        ];
    }

    /**
     * @return array<string, bool|null>
     */
    public static function pixBooleanFields(): array
    {
        return [
            'param_pix_habilitar' => ['label' => 'Habilitar API PIX', 'default' => false],
        ];
    }

    /**
     * @return array<string, bool|null>
     */
    public static function apiServicosBooleanFields(): array
    {
        return [
            'param_api_servicos_habilitar' => ['label' => 'Habilitar Busca Produto Auto', 'default' => false],
        ];
    }

    /**
     * Consulta de veículo por placa (Verifica Online). Gravado na empresa.
     *
     * @return array<string, array{label: string, default: int|string, type: string}>
     */
    public static function consultaPlacaFields(): array
    {
        return [
            'param_consulta_placa_url' => [
                'label' => 'URL da API',
                'default' => (string) config('unitec.consulta_placa.base_url', 'https://api.verifica-online.com.br'),
                'type' => 'string',
            ],
            'param_consulta_placa_token' => [
                'label' => 'Token / API Key',
                'default' => (string) config('unitec.consulta_placa.token', ''),
                'type' => 'string',
            ],
            'param_consulta_placa_timeout' => [
                'label' => 'Timeout',
                'default' => (int) config('unitec.consulta_placa.timeout', 10),
                'type' => 'integer',
            ],
        ];
    }

    /**
     * Token Bearer da software house SuperTEF (único por instalação; cifrado).
     *
     * @return array<string, array{label: string, default: string, type: string}>
     */
    public static function tefSuperTefFields(): array
    {
        return [
            'param_tef_supertef_softhouse_token' => [
                'label' => 'SuperTEF — Token software house',
                'default' => '',
                'type' => 'string',
            ],
        ];
    }

    /**
     * @return array<string, array{label: string, default: bool}>
     */
    public static function consultaPlacaBooleanFields(): array
    {
        return [
            'param_consulta_placa_habilitar' => [
                'label' => 'Habilitar consulta por placa',
                'default' => (bool) config('unitec.consulta_placa.enabled', true),
            ],
        ];
    }

    /**
     * Timeout da API de licença (URL do portal é nativa em config/unitec.php).
     *
     * @return array<string, array{label: string, default: int|float|string|null, type: string}>
     */
    public static function licencaApiFields(): array
    {
        return [
            'param_licenca_api_timeout' => [
                'label' => 'Timeout (segundos)',
                'default' => 8,
                'type' => 'integer',
            ],
        ];
    }

    /**
     * @return array<string, array{label: string, default: bool}>
     */
    public static function licencaApiBooleanFields(): array
    {
        return [];
    }

    /**
     * @return array<string, array{label: string, default: int|float|string|null, type: string}>
     */
    public static function whatsAppFields(): array
    {
        return [
            'param_whatsapp_gateway_port' => ['label' => 'Porta do serviço interno', 'default' => 8091, 'type' => 'integer'],
            'param_whatsapp_interno_chave' => ['label' => 'Chave interna do gateway', 'default' => '', 'type' => 'string'],
            'param_whatsapp_status' => ['label' => 'Status da conexão', 'default' => 'desconectado', 'type' => 'string'],
            'param_whatsapp_numero' => ['label' => 'Número conectado', 'default' => '', 'type' => 'string'],
            'param_whatsapp_timeout' => ['label' => 'Timeout (segundos)', 'default' => 30, 'type' => 'integer'],
            'param_whatsapp_limite_dia' => ['label' => 'Limite de mensagens por dia', 'default' => 100, 'type' => 'integer'],
            'param_whatsapp_msgs_hoje' => ['label' => 'Mensagens enviadas hoje', 'default' => 0, 'type' => 'integer'],
            'param_whatsapp_msgs_data' => ['label' => 'Data do contador diário', 'default' => null, 'type' => 'date'],
        ];
    }

    /**
     * @return array<string, array{label: string, default: bool}>
     */
    public static function whatsAppBooleanFields(): array
    {
        return [
            'param_whatsapp_habilitar' => ['label' => 'Habilitar envio de WhatsApp pelo ERP', 'default' => false],
            'param_whatsapp_enviar_orcamento' => ['label' => 'Permitir envio de orçamentos', 'default' => true],
            'param_whatsapp_enviar_cobranca' => ['label' => 'Permitir envio de cobranças', 'default' => true],
            'param_whatsapp_enviar_nfe' => ['label' => 'Permitir envio de NF-e', 'default' => true],
        ];
    }

    public static function defaultPortalContadorUrl(): string
    {
        return ContadorCloudHttpHelper::resolvePortalBaseUrl();
    }

    /**
     * @return array<string, array{label: string, default: int|float|string|null, type: string}>
     */
    public static function portalContadorFields(): array
    {
        return [
            'param_portal_contador_url' => ['label' => 'URL da API (nuvem)', 'default' => '', 'type' => 'string'],
            'param_portal_contador_empresa_id' => ['label' => 'ID da empresa na nuvem', 'default' => '', 'type' => 'string'],
            'param_portal_contador_token' => ['label' => 'Token / API Key', 'default' => '', 'type' => 'string'],
            'param_portal_contador_ambiente' => ['label' => 'Ambiente', 'default' => 'homologacao', 'type' => 'string'],
            'param_portal_contador_timeout' => ['label' => 'Timeout (segundos)', 'default' => 30, 'type' => 'integer'],
            'param_portal_contador_contador_id' => ['label' => 'Contador vinculado', 'default' => null, 'type' => 'integer'],
            'param_portal_contador_sistema_contabil' => ['label' => 'Sistema Contábil', 'default' => 'nao_definido', 'type' => 'string'],
            'param_portal_contador_email' => ['label' => 'E-mail do escritório contábil', 'default' => '', 'type' => 'string'],
            'param_portal_contador_vinculo_id' => ['label' => 'ID do vínculo no portal', 'default' => '', 'type' => 'string'],
            'param_portal_contador_contador_nome_portal' => ['label' => 'Contador no portal', 'default' => '', 'type' => 'string'],
        ];
    }

    /**
     * Campos preenchidos automaticamente após vínculo — não exibir no formulário manual.
     *
     * @return list<string>
     */
    public static function portalContadorAutoFields(): array
    {
        return [
            'param_portal_contador_url',
            'param_portal_contador_empresa_id',
            'param_portal_contador_token',
            'param_portal_contador_vinculo_id',
            'param_portal_contador_contador_nome_portal',
        ];
    }

    /**
     * @return array<string, array{label: string, default: int|float|string|null, type: string}>
     */
    public static function portalContadorManualFields(): array
    {
        return array_diff_key(
            self::portalContadorFields(),
            array_flip(self::portalContadorAutoFields()),
        );
    }

    /**
     * Todas as flags booleanas persistidas (inclui legados não exibidos na UI).
     *
     * @return array<string, array{label: string, default: bool}>
     */
    public static function portalContadorBooleanFields(): array
    {
        return [
            'param_portal_contador_habilitar' => ['label' => 'Habilitar Portal do Contador', 'default' => false],
            'param_portal_contador_enviar_compras' => ['label' => 'Enviar compras (NF-e entrada)', 'default' => true],
            'param_portal_contador_enviar_vendas' => ['label' => 'Enviar vendas (NF-e / NFC-e saída)', 'default' => false],
            'param_portal_contador_enviar_nfse' => ['label' => 'Enviar NFS-e (Notas de Serviço)', 'default' => true],
            'param_portal_contador_enviar_xml' => ['label' => 'Enviar XML completo', 'default' => true],
            'param_portal_contador_enviar_canceladas' => ['label' => 'Enviar cancelamentos', 'default' => true],
            // Legado: ZIP por e-mail é outro fluxo (telas fiscais). Mantido no DB, fora da UI do portal.
            'param_portal_contador_enviar_pacote_mensal' => ['label' => 'Gerar pacote mensal (ZIP)', 'default' => false],
        ];
    }

    /**
     * Flags exibidas na tela simplificada do Portal do Contador.
     *
     * @return array<string, array{label: string, default: bool}>
     */
    public static function portalContadorClientBooleanFields(): array
    {
        return array_diff_key(
            self::portalContadorBooleanFields(),
            array_flip(['param_portal_contador_enviar_pacote_mensal']),
        );
    }

    /**
     * @return array<string, string>
     */
    public static function portalContadorAmbienteOptions(): array
    {
        return [
            'homologacao' => 'Homologação',
            'producao' => 'Produção',
        ];
    }

    /**
     * Identificadores internos estáveis do sistema contábil da empresa.
     *
     * @return array<string, string>
     */
    public static function portalContadorSistemaContabilOptions(): array
    {
        return [
            'nao_definido' => 'Não definido',
            'dominio' => 'Domínio Sistemas',
            'sci' => 'SCI Sistemas',
            'questor' => 'Questor',
            'alterdata' => 'Alterdata',
            'contmatic_phoenix' => 'Contmatic Phoenix',
            'prosoft' => 'Prosoft',
        ];
    }

    public static function portalContadorSistemaContabilDefault(): string
    {
        return 'nao_definido';
    }

    /**
     * Campos da aba API iFood (Merchant API — OAuth).
     *
     * @return array<string, array{label: string, default: int|float|string|null, type: string}>
     */
    public static function ifoodFields(): array
    {
        return [
            'param_ifood_client_id' => ['label' => 'Client ID', 'default' => '', 'type' => 'string'],
            'param_ifood_client_secret' => ['label' => 'Client Secret', 'default' => '', 'type' => 'string'],
            'param_ifood_merchant_id' => ['label' => 'Merchant ID', 'default' => '', 'type' => 'string'],
            'param_ifood_ambiente' => ['label' => 'Ambiente', 'default' => 'sandbox', 'type' => 'string'],
            'param_ifood_access_token' => ['label' => 'Access Token', 'default' => '', 'type' => 'string'],
            'param_ifood_refresh_token' => ['label' => 'Refresh Token', 'default' => '', 'type' => 'string'],
            'param_ifood_webhook_secret' => ['label' => 'Webhook Secret', 'default' => '', 'type' => 'string'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function ifoodAmbienteOptions(): array
    {
        return [
            'sandbox' => 'Sandbox',
            'producao' => 'Produção',
        ];
    }

    /**
     * @return array<string, array{label: string, default: bool}>
     */
    public static function ifoodBooleanFields(): array
    {
        return [
            'param_ifood_habilitar' => ['label' => 'Habilitar integração iFood', 'default' => false],
        ];
    }

    /**
     * Campos da aba "Atualização e Backup" (parâmetros de sistema).
     *
     * @return array<string, array{label: string, default: int|float|string|null, type: string}>
     */
    public static function sistemaFields(): array
    {
        return [
            'param_update_download_url' => [
                'label' => 'Link do arquivo de atualização (Unitec-ERP-Update.zip)',
                'default' => \App\Support\Erp\ErpSystemConfig::DEFAULT_UPDATE_DOWNLOAD_URL,
                'type' => 'text',
            ],
            'param_backup_pasta_destino' => [
                'label' => 'Pasta de destino do backup',
                'default' => '',
                'type' => 'string',
            ],
            'param_balanca_modelo' => [
                'label' => 'Modelo padrão da balança (arquivo)',
                'default' => 'modFilizola',
                'type' => 'string',
            ],
            'param_balanca_diretorio' => [
                'label' => 'Diretório de arquivos da balança',
                'default' => 'C:\\UNITECNOLOGIA_WEB\\balanca',
                'type' => 'string',
            ],
            'param_balanca_etiqueta_modelo' => [
                'label' => 'Modelo da etiqueta de balança (01–05)',
                'default' => 4,
                'type' => 'integer',
            ],
            'param_balanca_prefixo_barra' => [
                'label' => 'Prefixo do código de barras da balança',
                'default' => '2',
                'type' => 'string',
            ],
            'param_balanca_digitos' => [
                'label' => 'Dígitos do código do produto na etiqueta',
                'default' => 6,
                'type' => 'integer',
            ],
            'param_backup_intervalo_horas' => [
                'label' => 'Intervalo entre backups (horas)',
                'default' => 24,
                'type' => 'integer',
            ],
            'param_backup_ultimo_em' => [
                'label' => 'Último backup em',
                'default' => '',
                'type' => 'string',
            ],
            'param_backup_ultimo_status' => [
                'label' => 'Status do último backup',
                'default' => '',
                'type' => 'string',
            ],
            'param_portal_bkp_token' => [
                'label' => 'Token do Portal para Log de BKP',
                'default' => '',
                'type' => 'string',
            ],
            'param_ui_density' => [
                'label' => 'Tamanho da letra',
                'default' => '14',
                'type' => 'string',
            ],
        ];
    }

    /**
     * @return array<string, array{label: string, default: bool}>
     */
    public static function sistemaBooleanFields(): array
    {
        return [
            'param_backup_habilitar' => [
                'label' => 'Habilitar backup automático',
                'default' => false,
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function sistemaBackupStatusOptions(): array
    {
        return [
            '' => 'Nunca executado',
            'ok' => 'Concluído',
            'running' => 'Em andamento',
            'failed' => 'Falhou',
        ];
    }

    /**
     * Tamanhos de letra (px) disponíveis na raiz do HTML.
     *
     * @return array<string, string>
     */
    public static function sistemaUiDensityOptions(): array
    {
        $options = [];

        foreach ([12, 13, 14, 15, 16, 17, 18, 19, 20, 22] as $px) {
            $suffix = $px === 14 ? ' (padrão)' : '';
            $options[(string) $px] = $px.' px'.$suffix;
        }

        return $options;
    }

    /**
     * @return list<string>
     */
    public static function permissionGroups(): array
    {
        return [
            'pdv' => 'Ajustes do PDV e Telas de Vendas',
            'geral' => 'Ajustes Gerais',
            'fiscal' => 'Ajustes Fiscais',
            'financeiro' => 'Financeiro',
            'compras' => 'Compras',
            'forca_vendas' => 'Força de Vendas',
            'vendas_internas' => 'Vendas Internas',
            'ordem_servico' => 'Ordem de Serviço',
            'monitor_vendas' => 'Monitor de vendas',
            'orcamento' => 'Orçamento',
        ];
    }

    /**
     * Atalho de tecla para CONCLUIR na finalização (PDV ERP + Tela de Venda).
     * Padrão F10. Persistência: coluna empresas se existir; senão JSON em storage
     * (sem migration — escopo empresa).
     *
     * @return array{label: string, hint: string, default: string, options: array<string, string>}
     */
    public static function atalhoConcluirVendaField(): array
    {
        return [
            'label' => 'Atalho para Concluir Venda',
            'hint' => 'Tecla exibida no botão Concluir (PDV e Tela de Venda). Padrão F10. Opções: F7, F9 e F10. Só essa tecla conclui — sem F7 paralelo por legado. Em F9, a Transportadora fica só no clique. Meios de pagamento não usam F3/F4 (fiscais PDV), F8 (PDV/OS) nem F9 (Transportadora).',
            'default' => self::ATALHO_CONCLUIR_VENDA_DEFAULT,
            'options' => [
                'F10' => 'F10 (padrão)',
                'F7' => 'F7',
                'F9' => 'F9',
            ],
        ];
    }

    /**
     * Opções do select Concluir (rótulos). Preferir opcoesSelectConcluirDetalhadas na UI.
     *
     * @return array<string, string>
     */
    public static function atalhoConcluirVendaOptionsComConflitos(?int $empresaId = null): array
    {
        $options = [];

        foreach (FormaPagamentoAtalho::opcoesSelectConcluirDetalhadas(
            self::atalhoConcluirVenda($empresaId),
            $empresaId,
        ) as $opt) {
            $options[$opt['value']] = $opt['label'];
        }

        return $options;
    }

    public static function normalizarAtalhoConcluirVenda(mixed $valor): string
    {
        $key = strtoupper(trim((string) $valor));

        return in_array($key, self::ATALHOS_CONCLUIR_VENDA_PERMITIDOS, true)
            ? $key
            : self::ATALHO_CONCLUIR_VENDA_DEFAULT;
    }

    public static function atalhoConcluirVenda(?int $empresaId = null): string
    {
        $default = self::ATALHO_CONCLUIR_VENDA_DEFAULT;
        $empresaId = (int) ($empresaId ?: ErpContext::currentEmpresaId());

        if ($empresaId <= 0) {
            return $default;
        }

        if (ErpSchema::hasColumn((new Empresa)->getTable(), self::COLUMN_ATALHO_CONCLUIR_VENDA)) {
            $valor = Empresa::query()
                ->whereKey($empresaId)
                ->value(self::COLUMN_ATALHO_CONCLUIR_VENDA);

            if ($valor !== null && trim((string) $valor) !== '') {
                return self::normalizarAtalhoConcluirVenda($valor);
            }
        }

        $fromFile = self::lerAtalhoConcluirVendaDoArquivo($empresaId);

        return $fromFile !== null
            ? self::normalizarAtalhoConcluirVenda($fromFile)
            : $default;
    }

    public static function gravarAtalhoConcluirVenda(int $empresaId, mixed $valor): string
    {
        $atalho = self::normalizarAtalhoConcluirVenda($valor);
        $empresaId = (int) $empresaId;

        if ($empresaId <= 0) {
            return $atalho;
        }

        if (ErpSchema::hasColumn((new Empresa)->getTable(), self::COLUMN_ATALHO_CONCLUIR_VENDA)) {
            Empresa::query()
                ->whereKey($empresaId)
                ->update([self::COLUMN_ATALHO_CONCLUIR_VENDA => $atalho]);
        }

        self::gravarEmpresaParamNoArquivo($empresaId, 'atalho_concluir_venda', $atalho);

        return $atalho;
    }

    /**
     * TV: perguntar se deseja imprimir comprovante após faturar (não altera PDV/OS).
     */
    public static function perguntarImprimirPosVendaTv(?int $empresaId = null): bool
    {
        return self::lerPermissionBoolJson(
            self::COLUMN_PERGUNTAR_IMPRIMIR_POS_VENDA_TV,
            $empresaId,
        );
    }

    public static function gravarPerguntarImprimirPosVendaTv(int $empresaId, mixed $valor): bool
    {
        return self::gravarPermissionBoolJson(
            self::COLUMN_PERGUNTAR_IMPRIMIR_POS_VENDA_TV,
            $empresaId,
            $valor,
        );
    }

    /**
     * TV: permanecer na tela após faturar e abrir nova venda (não altera PDV/OS).
     */
    public static function permanecerTelaVendaAposConcluir(?int $empresaId = null): bool
    {
        return self::lerPermissionBoolJson(
            self::COLUMN_PERMANECER_TELA_VENDA_APOS_CONCLUIR,
            $empresaId,
        );
    }

    public static function gravarPermanecerTelaVendaAposConcluir(int $empresaId, mixed $valor): bool
    {
        return self::gravarPermissionBoolJson(
            self::COLUMN_PERMANECER_TELA_VENDA_APOS_CONCLUIR,
            $empresaId,
            $valor,
        );
    }

    /**
     * PDV: solicitar vendedor ativo ao abrir o fechamento de cada venda.
     */
    public static function solicitarVendedorCadaVenda(?int $empresaId = null): bool
    {
        return self::lerPermissionBoolJson(
            self::COLUMN_SOLICITAR_VENDEDOR_CADA_VENDA,
            $empresaId,
        );
    }

    public static function gravarSolicitarVendedorCadaVenda(int $empresaId, mixed $valor): bool
    {
        return self::gravarPermissionBoolJson(
            self::COLUMN_SOLICITAR_VENDEDOR_CADA_VENDA,
            $empresaId,
            $valor,
        );
    }

    /**
     * Relatório de Pedidos (Monitor/TV): imprimir duas vias (estabelecimento + cliente).
     */
    public static function monitorPedidosImprimirDuasVias(?int $empresaId = null): bool
    {
        return self::lerPermissionBoolJson(
            self::COLUMN_MONITOR_PEDIDOS_DUAS_VIAS,
            $empresaId,
        );
    }

    public static function gravarMonitorPedidosImprimirDuasVias(int $empresaId, mixed $valor): bool
    {
        return self::gravarPermissionBoolJson(
            self::COLUMN_MONITOR_PEDIDOS_DUAS_VIAS,
            $empresaId,
            $valor,
        );
    }

    /**
     * Relatório de Pedidos (Monitor/TV): padronizar impressão em meia folha A4 (A5).
     */
    public static function monitorPedidosImprimirMeiaFolhaA4(?int $empresaId = null): bool
    {
        return self::lerPermissionBoolJson(
            self::COLUMN_MONITOR_PEDIDOS_MEIA_FOLHA_A4,
            $empresaId,
        );
    }

    public static function gravarMonitorPedidosImprimirMeiaFolhaA4(int $empresaId, mixed $valor): bool
    {
        return self::gravarPermissionBoolJson(
            self::COLUMN_MONITOR_PEDIDOS_MEIA_FOLHA_A4,
            $empresaId,
            $valor,
        );
    }

    /**
     * Relatório de Pedidos: exibir dados cadastrais da empresa no cabeçalho.
     */
    public static function pedidoExibirCabecalhoEmpresa(?int $empresaId = null): bool
    {
        return self::lerPermissionBoolJson(
            self::COLUMN_PEDIDO_CABECALHO_EMPRESA,
            $empresaId,
        );
    }

    public static function gravarPedidoExibirCabecalhoEmpresa(int $empresaId, mixed $valor): bool
    {
        return self::gravarPermissionBoolJson(
            self::COLUMN_PEDIDO_CABECALHO_EMPRESA,
            $empresaId,
            $valor,
        );
    }

    /**
     * App Força de Vendas: permitir alterar preço unitário na venda.
     */
    public static function forcaVendasAlterarPrecoUnitario(?int $empresaId = null): bool
    {
        return self::lerPermissionBoolJson(
            self::COLUMN_FORCA_VENDAS_ALTERAR_PRECO_UNITARIO,
            $empresaId,
        );
    }

    /**
     * App Força de Vendas pode reabrir/editar pedido ainda não faturado (mesmo UUID).
     */
    public static function forcaVendasPermitirReabrirPedido(?int $empresaId): bool
    {
        $default = (bool) (self::permissionFields()['param_forca_vendas_permitir_reabrir_pedido']['default'] ?? false);

        if (! $empresaId || $empresaId <= 0) {
            return $default;
        }

        if (! ErpSchema::hasColumn((new Empresa)->getTable(), 'param_forca_vendas_permitir_reabrir_pedido')) {
            return $default;
        }

        $valor = Empresa::query()
            ->whereKey($empresaId)
            ->value('param_forca_vendas_permitir_reabrir_pedido');

        return $valor === null ? $default : (bool) $valor;
    }

    /**
     * App Unitec OS: permitir alterar o valor unitário das peças. Padrão: desabilitado.
     */
    public static function unitecOsAlterarPrecoPeca(?int $empresaId = null): bool
    {
        return self::lerPermissionBoolJson(
            self::COLUMN_UNITEC_OS_ALTERAR_PRECO_PECA,
            $empresaId,
        );
    }

    public static function gravarUnitecOsAlterarPrecoPeca(int $empresaId, mixed $valor): bool
    {
        return self::gravarPermissionBoolJson(
            self::COLUMN_UNITEC_OS_ALTERAR_PRECO_PECA,
            $empresaId,
            $valor,
        );
    }

    public static function gravarForcaVendasAlterarPrecoUnitario(int $empresaId, mixed $valor): bool
    {
        return self::gravarPermissionBoolJson(
            self::COLUMN_FORCA_VENDAS_ALTERAR_PRECO_UNITARIO,
            $empresaId,
            $valor,
        );
    }

    private static function lerPermissionBoolJson(string $coluna, ?int $empresaId = null): bool
    {
        $default = (bool) (self::permissionFields()[$coluna]['default'] ?? false);
        $empresaId = (int) ($empresaId ?: ErpContext::currentEmpresaId());

        if ($empresaId <= 0) {
            return $default;
        }

        if (ErpSchema::hasColumn((new Empresa)->getTable(), $coluna)) {
            $valor = Empresa::query()->whereKey($empresaId)->value($coluna);

            if ($valor !== null) {
                return (bool) $valor;
            }
        }

        $fromFile = self::lerEmpresaParamDoArquivo($empresaId, $coluna);

        if ($fromFile === null) {
            return $default;
        }

        return filter_var($fromFile, FILTER_VALIDATE_BOOLEAN);
    }

    private static function gravarPermissionBoolJson(string $coluna, int $empresaId, mixed $valor): bool
    {
        $ligado = filter_var($valor, FILTER_VALIDATE_BOOLEAN);
        $empresaId = (int) $empresaId;

        if ($empresaId <= 0) {
            return $ligado;
        }

        if (ErpSchema::hasColumn((new Empresa)->getTable(), $coluna)) {
            Empresa::query()->whereKey($empresaId)->update([$coluna => $ligado]);
        }

        self::gravarEmpresaParamNoArquivo($empresaId, $coluna, $ligado);

        return $ligado;
    }

    /**
     * @return list<string>
     */
    public static function permissionFieldsJsonFallback(): array
    {
        $out = [];

        foreach (self::permissionFields() as $field => $meta) {
            if (($meta['json_fallback'] ?? false) === true) {
                $out[] = $field;
            }
        }

        return $out;
    }

    private static function arquivoEmpresaParams(int $empresaId): string
    {
        return 'erp/empresa-params/'.$empresaId.'.json';
    }

    private static function lerEmpresaParamsArquivo(int $empresaId): array
    {
        $path = self::arquivoEmpresaParams($empresaId);

        if (! Storage::disk('local')->exists($path)) {
            return [];
        }

        try {
            $raw = Storage::disk('local')->get($path);
            $data = is_string($raw) ? json_decode($raw, true) : null;
        } catch (\Throwable) {
            return [];
        }

        return is_array($data) ? $data : [];
    }

    private static function lerEmpresaParamDoArquivo(int $empresaId, string $chave): mixed
    {
        $data = self::lerEmpresaParamsArquivo($empresaId);

        return $data[$chave] ?? null;
    }

    private static function lerAtalhoConcluirVendaDoArquivo(int $empresaId): ?string
    {
        $data = self::lerEmpresaParamsArquivo($empresaId);
        $valor = $data['atalho_concluir_venda'] ?? $data[self::COLUMN_ATALHO_CONCLUIR_VENDA] ?? null;

        return is_string($valor) || is_numeric($valor) ? (string) $valor : null;
    }

    private static function gravarEmpresaParamNoArquivo(int $empresaId, string $chave, mixed $valor): void
    {
        $data = self::lerEmpresaParamsArquivo($empresaId);
        $data[$chave] = $valor;

        Storage::disk('local')->put(
            self::arquivoEmpresaParams($empresaId),
            (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT),
        );
    }

    /**
     * @return list<string>
     */
    public static function permissionGroupForField(string $field): string
    {
        if ($field === 'param_geral_rateio_pessoa_pdv') {
            return 'pdv';
        }

        if (str_starts_with($field, 'param_pdv_')) {
            return 'pdv';
        }

        if (str_starts_with($field, 'param_geral_')) {
            return 'geral';
        }

        if (str_starts_with($field, 'param_financeiro_')) {
            return 'financeiro';
        }

        if (str_starts_with($field, 'param_compras_')) {
            return 'compras';
        }

        if (str_starts_with($field, 'param_forca_vendas_')) {
            return 'forca_vendas';
        }

        if (str_starts_with($field, 'param_vendas_internas_')) {
            return 'vendas_internas';
        }

        if (str_starts_with($field, 'param_unitec_os_')) {
            return 'ordem_servico';
        }

        if (str_starts_with($field, 'param_monitor_vendas_')) {
            return 'monitor_vendas';
        }

        if (str_starts_with($field, 'param_orcamento_')) {
            return 'orcamento';
        }

        return 'fiscal';
    }

    /**
     * Financeiro → "Ignorar financeiro": permite faturar com débitos/pendências do cliente.
     * Default false = comportamento atual (retenção/bloqueio).
     */
    public static function aguardeFinanceiro(?int $empresaId = null): bool
    {
        $default = (bool) (self::permissionFields()[self::COLUMN_FINANCEIRO_AGUARDE]['default'] ?? false);
        $empresaId = (int) ($empresaId ?: ErpContext::currentEmpresaId());

        if ($empresaId <= 0) {
            return $default;
        }

        if (! ErpSchema::hasColumn((new Empresa)->getTable(), self::COLUMN_FINANCEIRO_AGUARDE)) {
            return $default;
        }

        $valor = Empresa::query()
            ->whereKey($empresaId)
            ->value(self::COLUMN_FINANCEIRO_AGUARDE);

        return $valor === null ? $default : (bool) $valor;
    }

    /**
     * Compras → "Gerar financeiro nas compras por padrão".
     * Default true = notas novas abrem com Gerar Financeiro marcado.
     * Não altera rascunho já gravado nem o parâmetro Financeiro → "Ignorar financeiro".
     */
    public static function gerarFinanceiroComprasPadrao(?int $empresaId = null): bool
    {
        $default = (bool) (self::permissionFields()[self::COLUMN_COMPRAS_GERAR_FINANCEIRO_PADRAO]['default'] ?? true);
        $empresaId = (int) ($empresaId ?: ErpContext::currentEmpresaId());

        if ($empresaId <= 0) {
            return $default;
        }

        if (! ErpSchema::hasColumn((new Empresa)->getTable(), self::COLUMN_COMPRAS_GERAR_FINANCEIRO_PADRAO)) {
            return $default;
        }

        $valor = Empresa::query()
            ->whereKey($empresaId)
            ->value(self::COLUMN_COMPRAS_GERAR_FINANCEIRO_PADRAO);

        return $valor === null ? $default : (bool) $valor;
    }

    /**
     * Fiscal → permite abrir rascunho de NF-e no Monitor com Consumidor Final
     * (troca de destinatário antes de transmitir). Default false = bloqueio atual.
     */
    public static function permitirIniciarNfeConsumidorFinal(?int $empresaId = null): bool
    {
        $coluna = 'param_fiscal_permitir_iniciar_nfe_consumidor_final';
        $default = (bool) (self::permissionFields()[$coluna]['default'] ?? false);
        $empresaId = (int) ($empresaId ?: ErpContext::currentEmpresaId());

        if ($empresaId <= 0) {
            return $default;
        }

        if (! ErpSchema::hasColumn((new Empresa)->getTable(), $coluna)) {
            return $default;
        }

        $valor = Empresa::query()
            ->whereKey($empresaId)
            ->value($coluna);

        return $valor === null ? $default : (bool) $valor;
    }

    /**
     * Orçamentos do App Vendas Internas já nascem Fechados (importáveis no PDV).
     */
    public static function vendasInternasFecharOrcamentoAuto(?int $empresaId): bool
    {
        $default = (bool) (self::permissionFields()['param_vendas_internas_fechar_orcamento_auto']['default'] ?? false);

        if (! $empresaId || $empresaId <= 0) {
            return $default;
        }

        if (! ErpSchema::hasColumn((new Empresa)->getTable(), 'param_vendas_internas_fechar_orcamento_auto')) {
            return $default;
        }

        $valor = Empresa::query()
            ->whereKey($empresaId)
            ->value('param_vendas_internas_fechar_orcamento_auto');

        return $valor === null ? $default : (bool) $valor;
    }

    /**
     * @return array<string, array{label: string, default: int|float|string|null, type: string, decimals?: int}>
     */
    public static function impostoTextFields(): array
    {
        return [
            'param_imp_observacao' => [
                'label' => 'Observação — Consulte seu contador',
                'default' => '',
                'type' => 'text',
            ],
            'param_imp_cclass_trib_arquivo' => [
                'label' => 'Arquivo Classificação Tributária IVA',
                'default' => '',
                'type' => 'string',
            ],
            'param_imp_cclass_trib_arquivo_nome' => [
                'label' => 'Nome Classificação Tributária IVA',
                'default' => '',
                'type' => 'string',
            ],
            'param_imp_cclass_trib_importado_em' => [
                'label' => 'Importado em — Classificação Tributária IVA',
                'default' => '',
                'type' => 'string',
            ],
            'param_imp_ipbtax_arquivo' => [
                'label' => 'Arquivo IPBTAX',
                'default' => '',
                'type' => 'string',
            ],
            'param_imp_ipbtax_arquivo_nome' => [
                'label' => 'Nome IPBTAX',
                'default' => '',
                'type' => 'string',
            ],
            'param_imp_ipbtax_importado_em' => [
                'label' => 'Importado em — IPBTAX',
                'default' => '',
                'type' => 'string',
            ],
            'param_imp_ibpt_token' => [
                'label' => 'Token API IBPT (De Olho no Imposto)',
                'default' => '',
                // TEXT: evita estourar o limite de row size do InnoDB em unitec_empresas.
                'type' => 'text',
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function defaultFormValues(): array
    {
        $defaults = [];

        foreach (self::numericFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::planoContaFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::permissionFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        $defaults['param_monitor_vendas_desconto_reais_item_modo'] = self::monitorVendasDescontoReaisItemModoField()['default'];
        $defaults['param_vendas_internas_tipos_venda'] = self::vendasInternasTiposVendaField()['default'];
        $defaults[self::COLUMN_ATALHO_CONCLUIR_VENDA] = self::atalhoConcluirVendaField()['default'];

        foreach (self::moduleEnableFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::impostoFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::impostoTextFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::difalFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::difalBooleanFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::pixFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::pixBooleanFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::boletoFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::boletoBooleanFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::apiServicosFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::apiServicosBooleanFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::consultaPlacaFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::consultaPlacaBooleanFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::tefSuperTefFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::acessoRemotoFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::acessoRemotoBooleanFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::cloudflareAcessoFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::licencaApiFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::licencaApiBooleanFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::whatsAppFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::whatsAppBooleanFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::portalContadorFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::portalContadorBooleanFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::ifoodFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::ifoodBooleanFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::sistemaFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::sistemaBooleanFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::expedicaoBooleanFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        foreach (self::expedicaoFields() as $field => $meta) {
            $defaults[$field] = $meta['default'];
        }

        return $defaults;
    }

    /**
     * @return list<string>
     */
    public static function allFieldNames(): array
    {
        return array_keys(self::defaultFormValues());
    }

    /**
     * Plano de venda da empresa (crédito) para Livro Caixa e títulos a receber.
     *
     * @return array{id: int, nome: string}|null
     */
    public static function planoVendaLancamento(?int $empresaId): ?array
    {
        $empresaId = (int) ($empresaId ?: ErpContext::currentEmpresaId());

        if ($empresaId <= 0) {
            return null;
        }

        $planoId = (int) (Empresa::query()
            ->whereKey($empresaId)
            ->value('param_plano_conta_venda_id') ?? 0);

        if ($planoId <= 0) {
            return null;
        }

        $plano = PlanoConta::query()
            ->whereKey($planoId)
            ->where('ativo', true)
            ->where('dc', 'C')
            ->first(['id', 'descricao']);

        if ($plano === null) {
            return null;
        }

        return [
            'id' => (int) $plano->id,
            'nome' => mb_substr(mb_strtoupper((string) $plano->descricao, 'UTF-8'), 0, 120),
        ];
    }

    /**
     * Id do plano de venda (crédito) da empresa, ou null se inválido/ausente.
     */
    public static function planoVendaId(?int $empresaId): ?int
    {
        $plano = self::planoVendaLancamento($empresaId);

        return $plano['id'] ?? null;
    }

    /**
     * Plano de compra da empresa (débito) para baixas geradas na finalização da compra.
     */
    public static function planoCompraId(?int $empresaId): ?int
    {
        $empresaId = (int) ($empresaId ?: ErpContext::currentEmpresaId());

        if ($empresaId <= 0) {
            return null;
        }

        $planoId = (int) (Empresa::query()
            ->whereKey($empresaId)
            ->value('param_plano_conta_compra_id') ?? 0);

        if ($planoId <= 0) {
            return null;
        }

        $ativo = PlanoConta::query()
            ->whereKey($planoId)
            ->where('ativo', true)
            ->where('dc', 'D')
            ->exists();

        return $ativo ? $planoId : null;
    }

    /**
     * Plano de débito padrão para baixas de Contas a Pagar (sem código legado fixo).
     * Ordem: parâmetro de compra da empresa → descrição com FORNECEDOR → primeiro débito ativo.
     *
     * @param  list<int>|null  $idsPermitidos  Quando informado, restringe aos ids da lista (ex.: opções da tela).
     */
    public static function planoDebitoPadraoId(?int $empresaId = null, ?array $idsPermitidos = null): ?int
    {
        $compraId = self::planoCompraId($empresaId);

        if ($compraId && ($idsPermitidos === null || in_array($compraId, $idsPermitidos, true))) {
            return $compraId;
        }

        $query = PlanoConta::query()
            ->where('ativo', true)
            ->where('dc', 'D')
            ->orderBy('codigo');

        if ($idsPermitidos !== null) {
            if ($idsPermitidos === []) {
                return null;
            }

            $query->whereIn('id', $idsPermitidos);
        }

        $planos = $query->get(['id', 'descricao']);

        foreach ($planos as $plano) {
            $descricao = mb_strtoupper((string) $plano->descricao, 'UTF-8');

            if (str_contains($descricao, 'FORNECEDOR')) {
                return (int) $plano->id;
            }
        }

        $primeiro = $planos->first();

        return $primeiro ? (int) $primeiro->id : null;
    }

    /**
     * Planos padrão gravados na empresa.
     * Venda: Livro Caixa e títulos a receber. Compra: compras à vista e sugestão de baixa a pagar.
     * Taxa cartão: cadastrado para uso futuro nos lançamentos de taxa.
     *
     * @return array<string, array{label: string, hint: string, dc: string, default: null}>
     */
    public static function planoContaFields(): array
    {
        return [
            'param_plano_conta_venda_id' => [
                'label' => 'Plano de Contas de Venda',
                'hint' => 'Plano padrão utilizado nos lançamentos financeiros originados de vendas. Somente planos de crédito.',
                'dc' => 'C',
                'default' => null,
            ],
            'param_plano_conta_compra_id' => [
                'label' => 'Plano de Contas de Compra',
                'hint' => 'Plano padrão utilizado nos lançamentos financeiros originados de compras. Somente planos de débito.',
                'dc' => 'D',
                'default' => null,
            ],
            'param_plano_conta_taxa_cartao_id' => [
                'label' => 'Plano de Contas Taxa Cartão',
                'hint' => 'Plano utilizado para registrar taxas/descontos cobrados pelas operadoras de cartão. Somente planos de débito.',
                'dc' => 'D',
                'default' => null,
            ],
        ];
    }

    /**
     * @return list<array{id: int, label: string}>
     */
    public static function planoContaOptions(string $dc, ?int $selectedId = null): array
    {
        return PlanoConta::query()
            ->where('dc', $dc)
            ->where(function ($query) use ($selectedId): void {
                $query->where('ativo', true);

                if ($selectedId) {
                    $query->orWhere('id', $selectedId);
                }
            })
            ->orderBy('codigo')
            ->get(['id', 'codigo', 'descricao'])
            ->map(fn (PlanoConta $plano): array => [
                'id' => (int) $plano->id,
                'label' => trim((string) $plano->codigo).' — '.mb_strtoupper((string) $plano->descricao, 'UTF-8'),
            ])
            ->values()
            ->all();
    }

    /**
     * Blocos do topo da aba Parâmetros.
     *
     * @return list<array{title: string, numeric?: list<string>, planos?: list<string>, density?: bool}>
     */
    public static function parametrosTopoBlocos(): array
    {
        return [
            [
                'title' => 'Comercial',
                'numeric' => [
                    'param_desconto_maximo',
                    'param_lucro_padrao',
                    'param_meta_vendas_mensal',
                ],
            ],
            [
                'title' => 'Juros e cobrança',
                'numeric' => [
                    'param_carencia_juros',
                    'param_juros_diario_pct',
                    'param_multa_atraso_pct',
                ],
            ],
            [
                'title' => 'PDV',
                'numeric' => [
                    'param_pdv_qtd_mesas',
                    'param_pdv_mesa_inatividade_min',
                ],
            ],
            [
                'title' => 'Plano de contas',
                'planos' => array_keys(self::planoContaFields()),
            ],
            [
                'title' => 'Interface',
                'density' => true,
            ],
        ];
    }

    /**
     * @return array<string, list<string>>
     */
    public static function numericColumnsByGroup(): array
    {
        // 3 colunas equilibradas (mesmo padrão compacto label + input).
        return [
            'col1' => [
                'param_desconto_maximo',
            ],
            'col2' => [
                'param_carencia_juros',
                'param_juros_diario_pct',
                'param_multa_atraso_pct',
            ],
            'col3' => [
                'param_lucro_padrao',
                'param_meta_vendas_mensal',
            ],
        ];
    }

    /**
     * @return array<string, array{label: string, default: bool}>
     */
    public static function expedicaoBooleanFields(): array
    {
        return [
            'param_expedicao_ativar' => ['label' => 'Ativar Expedição', 'default' => false],
            'param_expedicao_pedir_quantidade' => ['label' => 'Pedir Quantidade', 'default' => false],
            'param_expedicao_origem_pdv' => ['label' => 'Gerar expedição — PDV', 'default' => true],
            'param_expedicao_origem_monitor' => ['label' => 'Gerar expedição — Monitor / Força de Vendas', 'default' => true],
            'param_expedicao_origem_vi' => ['label' => 'Gerar expedição — Vendas Internas', 'default' => true],
            'param_expedicao_origem_erp' => ['label' => 'Gerar expedição — ERP / Retaguarda', 'default' => true],
        ];
    }

    /**
     * @return array<string, array{label: string, default: int|float|string|null, type: string, decimals?: int}>
     */
    public static function expedicaoFields(): array
    {
        return [
            'param_expedicao_max_pedidos_controle' => [
                'label' => 'Qtd. máxima de pedidos no Controle',
                'default' => 5,
                'type' => 'integer',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function parametrosSubTabs(): array
    {
        return [
            'permissoes' => 'Permissões',
            'expedicao' => 'Expedição',
            'imposto' => 'Imposto Padrão - Consulte seu contador',
            'difal' => 'DIFAL',
            'pix' => 'API PIX',
            'boleto' => 'API Boleto',
            'api_servicos' => 'API de Serviços',
            'whatsapp' => 'WhatsApp',
            'email' => 'E-mail',
            'portal_contador' => 'Portal do Contador',
            'ifood' => 'API iFood',
            'estoques' => 'Cadastro de Estoque',
            'sistema' => 'Atualização e Backup',
        ];
    }

    /**
     * Exibe o Dashboard na tela inicial (por empresa).
     * Null / coluna ausente → default do catálogo (true).
     */
    public static function mostrarDashboardInicial(?Empresa $empresa = null): bool
    {
        $empresa ??= ErpContext::currentEmpresa();
        $default = (bool) (self::permissionFields()['param_geral_mostrar_dashboard_inicial']['default'] ?? true);

        if ($empresa === null) {
            return $default;
        }

        if (! ErpSchema::hasColumn((new Empresa)->getTable(), 'param_geral_mostrar_dashboard_inicial')) {
            return $default;
        }

        $raw = $empresa->getRawOriginal('param_geral_mostrar_dashboard_inicial');

        if ($raw === null) {
            return $default;
        }

        return (bool) $raw;
    }
}