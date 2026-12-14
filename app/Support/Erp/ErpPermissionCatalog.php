<?php

namespace App\Support\Erp;

class ErpPermissionCatalog
{
  /**
   * @return array<string, array{label: string, group: string, menu?: string, actions: array<string, string>}>
   */
  public static function modules(): array
  {
    return [
      'dashboard' => [
        'label' => 'Dashboard',
        'group' => 'Acesso',
        'actions' => [
          'access' => 'Acessar',
        ],
      ],
      'acesso.usuarios' => [
        'label' => 'Usuários',
        'group' => 'Acesso',
        'actions' => [
          'access' => 'Acessar',
          'create' => 'Incluir (F2)',
          'update' => 'Alterar (F3)',
          'delete' => 'Excluir',
        ],
      ],
      'acesso.permissoes' => [
        'label' => 'Permissões',
        'group' => 'Acesso',
        'actions' => [
          'manage' => 'Gerenciar permissões',
        ],
      ],
      'pessoas' => [
        'label' => 'Pessoas / Contatos',
        'group' => 'Pessoas',
        'actions' => [
          ...static::crudPrintActions(),
          'credito_gerar' => 'Gerar crédito do cliente',
          'credito_estornar' => 'Estornar crédito do cliente',
        ],
      ],
      'entregadores' => [
        'label' => 'Entregadores',
        'group' => 'Pessoas',
        'actions' => static::crudPrintActions(),
      ],
      'contadores' => [
        'label' => 'Contadores',
        'group' => 'Pessoas',
        'actions' => static::crudPrintActions(),
      ],
      'aniversariantes' => [
        'label' => 'Aniversariantes',
        'group' => 'Pessoas',
        'actions' => [
          'access' => 'Acessar',
          'print' => 'Imprimir (F4)',
        ],
      ],
      'produtos' => [
        'label' => 'Produtos',
        'group' => 'Estoque',
        'actions' => [
          ...static::crudPrintActions(),
          'cardex' => 'Histórico / Cardex (F7)',
          'duplicate' => 'Duplicar (F8)',
        ],
      ],
      'grupos' => [
        'label' => 'Grupos',
        'group' => 'Estoque',
        'actions' => static::crudPrintActions(),
      ],
      'unidades' => [
        'label' => 'Unidades',
        'group' => 'Estoque',
        'actions' => static::crudPrintActions(),
      ],
      'marcas' => [
        'label' => 'Marcas',
        'group' => 'Estoque',
        'actions' => static::crudPrintActions(),
      ],
      'etiquetas' => [
        'label' => 'Impressão de Etiquetas',
        'group' => 'Estoque',
        'actions' => [
          'access' => 'Acessar',
          'print' => 'Imprimir',
        ],
      ],
      'ajusta_preco' => [
        'label' => 'Ajuste de Preço em Lote',
        'group' => 'Estoque',
        'actions' => [
          'access' => 'Acessar',
          'update' => 'Alterar',
        ],
      ],
      'ajuste_estoque' => [
        'label' => 'Ajusta Estoque',
        'group' => 'Estoque',
        'actions' => [
          'access' => 'Acessar',
          'create' => 'Incluir',
          'update' => 'Alterar',
        ],
      ],
      'inventario' => [
        'label' => 'Inventário',
        'group' => 'Estoque',
        'actions' => [
          'access' => 'Acessar / consultar',
          'contar' => 'Contar nos setores',
          'finalizar' => 'Aplicar ajustes ao salvar',
        ],
      ],
      'compras' => [
        'label' => 'Compras',
        'group' => 'Compras',
        'actions' => [
          ...static::crudPrintActions(),
          'import_xml' => 'Entrada XML (F2)',
          'close_month' => 'Fechar Mês (F9)',
        ],
      ],
      'devolucoes_compra' => [
        'label' => 'Devolução de Compra',
        'group' => 'Compras',
        'actions' => [
          ...static::crudPrintActions(),
          'emit_nfe' => 'Emitir NF-e (F7)',
        ],
      ],
      'orcamentos' => [
        'label' => 'Orçamentos',
        'group' => 'Vendas',
        'actions' => [
          ...static::crudPrintActions(),
          'atualizar_veiculo' => 'Atualizar dados do veículo',
        ],
      ],
      'promocoes' => [
        'label' => 'Promoções',
        'group' => 'Vendas',
        'actions' => static::crudPrintActions(),
      ],
      'lojas_virtuais' => [
        'label' => 'Lojas Virtuais',
        'group' => 'Vendas',
        'actions' => [
          'access' => 'Acessar',
          'create' => 'Incluir',
          'update' => 'Alterar',
          'delete' => 'Excluir',
          'tiktok' => 'Conectar TikTok Shop',
        ],
      ],
      'devolucoes_venda' => [
        'label' => 'Devolução de Venda',
        'group' => 'Vendas',
        'actions' => static::crudPrintActions(),
      ],
      'ordens_servico' => [
        'label' => 'Ordem de Serviço',
        'group' => 'OS',
        'actions' => [
          ...static::crudPrintActions(),
          'atualizar_veiculo' => 'Atualizar dados do veículo',
        ],
      ],
      'pdv' => [
        'label' => 'PDV',
        'group' => 'Vendas',
        'actions' => [
          'access' => 'Acessar',
          'discount' => 'Dar desconto',
          'delete_item' => 'Excluir item',
          'print' => 'Imprimir cupom',
        ],
      ],
      'vendas' => [
        'label' => 'Vendas',
        'group' => 'Vendas',
        'actions' => [
          ...static::crudPrintActions(),
          'cancel' => 'Cancelar venda (F4)',
          'reprint_cupom' => 'Reimprimir cupom PDV',
        ],
      ],
      'formas_pagamento' => [
        'label' => 'Formas de Pagamento',
        'group' => 'Financeiro',
        'actions' => static::crudPrintActions(),
      ],
      'contas_caixa' => [
        'label' => 'Contas Caixa',
        'group' => 'Financeiro',
        'actions' => static::crudPrintActions(),
      ],
      'planos_contas' => [
        'label' => 'Plano de Contas',
        'group' => 'Financeiro',
        'actions' => static::crudPrintActions(),
      ],
      'contas_pagar' => [
        'label' => 'Contas a Pagar',
        'group' => 'Financeiro',
        'actions' => [
          ...static::crudPrintActions(),
          'baixa' => 'Baixar título',
        ],
      ],
      'comissoes' => [
        'label' => 'Comissões',
        'group' => 'Financeiro',
        'actions' => [
          'access' => 'Acessar',
          'create' => 'Calcular',
          'update' => 'Fechar / Cancelar',
          'print' => 'Imprimir',
        ],
      ],
      'contas_receber' => [
        'label' => 'Contas a Receber',
        'group' => 'Financeiro',
        'actions' => [
          ...static::crudPrintActions(),
          'baixa' => 'Baixar título',
        ],
      ],
      'caixa' => [
        'label' => 'Livro Caixa',
        'group' => 'Financeiro',
        'actions' => [
          'access' => 'Acessar',
          'create' => 'Lançar',
          'update' => 'Alterar',
          'delete' => 'Excluir',
          'print' => 'Imprimir (F4)',
        ],
      ],
      'recibos' => [
        'label' => 'Impressão de Recibos',
        'group' => 'Financeiro',
        'actions' => [
          'access' => 'Acessar',
          'create' => 'Incluir (F2)',
          'update' => 'Alterar (F3)',
          'delete' => 'Excluir',
          'print' => 'Imprimir (F6)',
        ],
      ],
      'boletos' => [
        'label' => 'Boletos',
        'group' => 'Financeiro',
        'actions' => [
          'access' => 'Acessar',
          'create' => 'Gerar / Importar',
          'update' => 'Alterar configuração',
          'delete' => 'Excluir',
          'print' => 'Imprimir',
        ],
      ],
      'conciliacao_bancaria' => [
        'label' => 'Conciliação Bancária',
        'group' => 'Financeiro',
        'actions' => [
          'access' => 'Acessar',
          'import' => 'Importar extrato',
          'conciliar' => 'Conciliar',
          'desfazer' => 'Desfazer conciliação',
        ],
      ],
      'tef_liquidacao_destino' => [
        'label' => 'Destinos SuperTEF',
        'group' => 'Financeiro',
        'actions' => [
          'access' => 'Acessar',
          'create' => 'Incluir',
          'update' => 'Alterar',
          'delete' => 'Excluir',
        ],
      ],
      'tef_liquidacao_lote' => [
        'label' => 'Lotes TEF',
        'group' => 'Financeiro',
        'actions' => [
          'access' => 'Acessar',
          'create' => 'Incluir lote',
          'update' => 'Alterar situação',
          'cancel' => 'Cancelar lote',
        ],
      ],
      'dre_gerencial' => [
        'label' => 'DRE Gerencial',
        'group' => 'Financeiro',
        'actions' => [
          'access' => 'Acessar',
        ],
      ],
      'nfce' => [
        'label' => 'NFC-e',
        'group' => 'Fiscal',
        'actions' => [
          'access' => 'Acessar',
          'emit' => 'Emitir',
          'cancel' => 'Cancelar',
          'print' => 'Imprimir',
        ],
      ],
      'cfops' => [
        'label' => 'CFOP',
        'group' => 'Fiscal',
        'actions' => static::crudPrintActions(),
      ],
      'tabela_icms' => [
        'label' => 'Tabela ICMS',
        'group' => 'Fiscal',
        'actions' => [
          'access' => 'Acessar',
          'update' => 'Alterar alíquotas',
        ],
      ],
      'nfe' => [
        'label' => 'NF-e',
        'group' => 'Fiscal',
        'actions' => [
          'access' => 'Acessar',
          'emit' => 'Emitir',
          'cancel' => 'Cancelar (F4)',
          'print' => 'Imprimir DANFE (F7)',
        ],
      ],
      'nfse' => [
        'label' => 'NFS-e',
        'group' => 'Fiscal',
        'actions' => [
          'access' => 'Acessar',
        ],
      ],
      'empresa' => [
        'label' => 'Empresa',
        'group' => 'Configurações',
        'actions' => [
          'access' => 'Acessar',
          'update' => 'Alterar',
        ],
      ],
      'terminais' => [
        'label' => 'Terminais',
        'group' => 'Configurações',
        'actions' => [
          ...static::crudPrintActions(),
          'tef' => 'TEF / SuperTEF',
        ],
      ],
      'config_fiscais' => [
        'label' => 'Config. Fiscais',
        'group' => 'Configurações',
        'actions' => [
          'access' => 'Acessar',
          'update' => 'Alterar',
        ],
      ],
      'balanca' => [
        'label' => 'Balança',
        'group' => 'Configurações',
        'actions' => [
          'access' => 'Acessar',
          'generate' => 'Gerar arquivo',
          'update' => 'Alterar configuração',
        ],
      ],
      'comandos' => [
        'label' => 'Comandos do Sistema',
        'group' => 'Configurações',
        'actions' => [
          'access' => 'Acessar',
          'warm' => 'Aquecer sistema',
          'import_data' => 'Importar dados',
        ],
      ],
      'backup' => [
        'label' => 'Backup',
        'group' => 'Configurações',
        'actions' => [
          'access' => 'Acessar',
          'create' => 'Gerar backup',
          'update' => 'Alterar configuração',
          'restore' => 'Restaurar backup',
        ],
      ],
      'mercado_livre' => [
        'label' => 'Mercado Livre',
        'group' => 'Integrações',
        'actions' => [
          'access' => 'Acessar',
          'config' => 'Conectar conta / config',
        ],
      ],
      'logistica' => [
        'label' => 'Logística',
        'group' => 'Logística',
        'actions' => [
          'access' => 'Acessar',
          'update' => 'Alterar status / operar',
          'print' => 'Imprimir',
        ],
      ],
      'cargas' => [
        'label' => 'Carga / Romaneio',
        'group' => 'Logística',
        'actions' => static::crudPrintActions(),
      ],
      'transportadoras' => [
        'label' => 'Motorista / Transportador',
        'group' => 'Logística',
        'actions' => static::crudPrintActions(),
      ],
      'veiculos' => [
        'label' => 'Veículos',
        'group' => 'Logística',
        'actions' => static::crudPrintActions(),
      ],
      'rh.dashboard' => [
        'label' => 'Painel RH',
        'group' => 'RH',
        'actions' => [
          'access' => 'Acessar',
        ],
      ],
      'rh.funcionarios' => [
        'label' => 'Funcionários',
        'group' => 'RH',
        'actions' => static::crudPrintActions(),
      ],
      'rh.cargos' => [
        'label' => 'Cargos',
        'group' => 'RH',
        'actions' => static::crudPrintActions(),
      ],
      'rh.departamentos' => [
        'label' => 'Departamentos',
        'group' => 'RH',
        'actions' => static::crudPrintActions(),
      ],
      'rh.documentos' => [
        'label' => 'Documentos',
        'group' => 'RH',
        'actions' => static::crudPrintActions(),
      ],
      'rh.epis' => [
        'label' => 'EPIs',
        'group' => 'RH',
        'actions' => static::crudPrintActions(),
      ],
      'rh.uniformes' => [
        'label' => 'Uniformes',
        'group' => 'RH',
        'actions' => static::crudPrintActions(),
      ],
      'rh.exames' => [
        'label' => 'Exames / ASO',
        'group' => 'RH',
        'actions' => static::crudPrintActions(),
      ],
      'rh.ferias' => [
        'label' => 'Férias',
        'group' => 'RH',
        'actions' => static::crudPrintActions(),
      ],
      'rh.holerites' => [
        'label' => 'Holerites',
        'group' => 'RH',
        'actions' => static::crudPrintActions(),
      ],
      'rh.beneficios' => [
        'label' => 'Benefícios',
        'group' => 'RH',
        'actions' => static::crudPrintActions(),
      ],
      'rh.ocorrencias' => [
        'label' => 'Ocorrências',
        'group' => 'RH',
        'actions' => static::crudPrintActions(),
      ],
      'rh.treinamentos' => [
        'label' => 'Treinamentos',
        'group' => 'RH',
        'actions' => static::crudPrintActions(),
      ],
      'rh.escalas' => [
        'label' => 'Escalas',
        'group' => 'RH',
        'actions' => static::crudPrintActions(),
      ],
      'tomadores_servico' => [
        'label' => 'Tomador de Serviço',
        'group' => 'Logística',
        'actions' => static::crudPrintActions(),
      ],
      'logistica_destinatarios' => [
        'label' => 'Destinatário',
        'group' => 'Logística',
        'actions' => static::crudPrintActions(),
      ],
      'logistica_remetentes' => [
        'label' => 'Remetente',
        'group' => 'Logística',
        'actions' => static::crudPrintActions(),
      ],
      'auditoria' => [
        'label' => 'Log de Operações',
        'group' => 'Auditoria',
        'actions' => [
          'access' => 'Acessar',
        ],
      ],
    ];
  }

  /**
   * @return array<string, string>
   */
  protected static function crudPrintActions(): array
  {
    return [
      'access' => 'Acessar',
      'create' => 'Incluir (F2)',
      'update' => 'Alterar (F3)',
      'delete' => 'Excluir',
      'print' => 'Imprimir (F4)',
    ];
  }

  /**
   * @return list<string>
   */
  public static function allKeys(): array
  {
    $keys = [];

    foreach (static::modules() as $module => $meta) {
      foreach (array_keys($meta['actions']) as $action) {
        $keys[] = static::key($module, $action);
      }
    }

    sort($keys);

    return $keys;
  }

  public static function key(string $module, string $action): string
  {
    return $module . '.' . $action;
  }

  /**
   * @return array<string, array{label: string, modules: array<string, array{label: string, actions: array<string, string>}>}>
   */
  public static function groupedForUi(): array
  {
    $groups = [];

    foreach (static::modules() as $module => $meta) {
      $group = $meta['group'];
      $groups[$group]['label'] = $group;
      $groups[$group]['modules'][$module] = [
        'label' => $meta['label'],
        'actions' => $meta['actions'],
      ];
    }

    return $groups;
  }

  public static function labelForKey(string $key): string
  {
    foreach (static::modules() as $module => $meta) {
      foreach ($meta['actions'] as $action => $label) {
        if (static::key($module, $action) === $key) {
          return $meta['label'] . ' — ' . $label;
        }
      }
    }

    return $key;
  }

  /**
   * @return list<string>
   */
  public static function accessKeysForMenu(): array
  {
    $keys = [];

    foreach (static::modules() as $module => $meta) {
      if (isset($meta['actions']['access'])) {
        $keys[] = static::key($module, 'access');
      }

      if (isset($meta['actions']['manage'])) {
        $keys[] = static::key($module, 'manage');
      }
    }

    return $keys;
  }

  /**
   * Árvore da aba Permissões, na ordem do menu.
   * Só entram ações que o ERP consulta hoje.
   *
   * @return list<array<string, mixed>>
   */
  public static function editorTree(?\App\Models\Empresa $empresa = null): array
  {
    $groups = [];

    foreach (static::editorDefinition() as $group) {
      $filtered = static::filterEditorGroup($group, $empresa);

      if ($filtered !== null) {
        $groups[] = $filtered;
      }
    }

    return $groups;
  }

  /**
   * @param  array<string, mixed>  $group
   * @return array<string, mixed>|null
   */
  protected static function filterEditorGroup(array $group, ?\App\Models\Empresa $empresa): ?array
  {
    $items = [];

    foreach ($group['items'] ?? [] as $item) {
      $module = (string) ($item['module'] ?? '');

      if ($module !== '' && ! EmpresaModulos::enabled($empresa, $module)) {
        continue;
      }

      unset($item['module']);
      $items[] = $item;
    }

    $children = [];

    foreach ($group['children'] ?? [] as $child) {
      $filtered = static::filterEditorGroup($child, $empresa);

      if ($filtered !== null) {
        $children[] = $filtered;
      }
    }

    if ($items === [] && $children === []) {
      return null;
    }

    $group['items'] = $items;

    if ($children === []) {
      unset($group['children']);
    } else {
      $group['children'] = $children;
    }

    return $group;
  }

  /**
   * @return list<array<string, mixed>>
   */
  protected static function editorDefinition(): array
  {
    return [
      [
        'id' => 'acesso',
        'label' => 'Acesso',
        'items' => [
          [
            'label' => 'Dashboard',
            'module' => 'dashboard',
            'access' => 'dashboard.access',
          ],
          [
            'label' => 'Permissões / Usuários',
            'module' => 'acesso.permissoes',
            'actions' => [
              ['label' => 'Gerenciar', 'key' => 'acesso.permissoes.manage'],
              ['label' => 'Incluir', 'key' => 'acesso.usuarios.create'],
              ['label' => 'Alterar', 'key' => 'acesso.usuarios.update'],
              ['label' => 'Excluir', 'key' => 'acesso.usuarios.delete'],
            ],
          ],
        ],
      ],
      [
        'id' => 'pessoas',
        'label' => 'Pessoas',
        'items' => [
          [
            'label' => 'Contatos',
            'module' => 'pessoas',
            'access' => 'pessoas.access',
            'actions' => [
              ['label' => 'Incluir', 'key' => 'pessoas.create'],
              ['label' => 'Alterar', 'key' => 'pessoas.update'],
              ['label' => 'Excluir', 'key' => 'pessoas.delete'],
              ['label' => 'Imprimir', 'key' => 'pessoas.print'],
              ['label' => 'Gerar crédito', 'key' => 'pessoas.credito_gerar'],
              ['label' => 'Estornar crédito', 'key' => 'pessoas.credito_estornar'],
            ],
          ],
          [
            'label' => 'Lista Aniversariantes',
            'module' => 'aniversariantes',
            'access' => 'aniversariantes.access',
          ],
        ],
        'children' => [
          [
            'id' => 'rh',
            'label' => 'RH',
            'items' => [
              ['label' => 'Painel RH', 'module' => 'rh.dashboard', 'access' => 'rh.dashboard.access'],
              ['label' => 'Funcionários', 'module' => 'rh.funcionarios', 'access' => 'rh.funcionarios.access'],
              ['label' => 'Contador', 'module' => 'contadores', 'access' => 'contadores.access'],
              ['label' => 'Cargos', 'module' => 'rh.cargos', 'access' => 'rh.cargos.access'],
              ['label' => 'Departamentos', 'module' => 'rh.departamentos', 'access' => 'rh.departamentos.access'],
              ['label' => 'Documentos', 'module' => 'rh.documentos', 'access' => 'rh.documentos.access'],
              ['label' => 'EPIs', 'module' => 'rh.epis', 'access' => 'rh.epis.access'],
              ['label' => 'Uniformes', 'module' => 'rh.uniformes', 'access' => 'rh.uniformes.access'],
              ['label' => 'Exames / ASO', 'module' => 'rh.exames', 'access' => 'rh.exames.access'],
              ['label' => 'Férias', 'module' => 'rh.ferias', 'access' => 'rh.ferias.access'],
              ['label' => 'Holerites', 'module' => 'rh.holerites', 'access' => 'rh.holerites.access'],
              ['label' => 'Benefícios', 'module' => 'rh.beneficios', 'access' => 'rh.beneficios.access'],
              ['label' => 'Ocorrências', 'module' => 'rh.ocorrencias', 'access' => 'rh.ocorrencias.access'],
              ['label' => 'Treinamentos', 'module' => 'rh.treinamentos', 'access' => 'rh.treinamentos.access'],
              ['label' => 'Escalas', 'module' => 'rh.escalas', 'access' => 'rh.escalas.access'],
            ],
          ],
        ],
      ],
      [
        'id' => 'estoque',
        'label' => 'Estoque',
        'items' => [
          [
            'label' => 'Produtos',
            'module' => 'produtos',
            'access' => 'produtos.access',
            'actions' => [
              ['label' => 'Incluir', 'key' => 'produtos.create'],
              ['label' => 'Alterar', 'key' => 'produtos.update'],
              ['label' => 'Excluir', 'key' => 'produtos.delete'],
              ['label' => 'Imprimir', 'key' => 'produtos.print'],
              ['label' => 'Cardex', 'key' => 'produtos.cardex'],
              ['label' => 'Duplicar', 'key' => 'produtos.duplicate'],
            ],
          ],
          ['label' => 'Grupo', 'module' => 'grupos', 'access' => 'grupos.access'],
          ['label' => 'Unidades', 'module' => 'unidades', 'access' => 'unidades.access'],
          ['label' => 'Marcas', 'module' => 'marcas', 'access' => 'marcas.access'],
          ['label' => 'Impressão Etiquetas', 'module' => 'etiquetas', 'access' => 'etiquetas.access'],
          [
            'label' => 'Ajuste de Preço em Lote',
            'module' => 'ajusta_preco',
            'access' => 'ajusta_preco.access',
            'actions' => [
              ['label' => 'Alterar', 'key' => 'ajusta_preco.update'],
            ],
          ],
          [
            'label' => 'Ajusta estoque, ajuste por grupo, zera negativo, transferência e outras saídas',
            'module' => 'ajuste_estoque',
            'access' => 'ajuste_estoque.access',
            'actions' => [
              ['label' => 'Incluir', 'key' => 'ajuste_estoque.create'],
            ],
          ],
          [
            'label' => 'Transferência de Estoque',
            'module' => 'transferencia_estoque',
            'access' => 'transferencia_estoque.access',
            'actions' => [
              ['label' => 'Confirmar transferência', 'key' => 'transferencia_estoque.create'],
            ],
          ],
          [
            'label' => 'Inventário (contagem física)',
            'module' => 'inventario',
            'access' => 'inventario.access',
            'actions' => [
              ['label' => 'Contar nos setores', 'key' => 'inventario.contar'],
              ['label' => 'Aplicar ajustes ao salvar', 'key' => 'inventario.finalizar'],
            ],
          ],
        ],
      ],
      [
        'id' => 'compras',
        'label' => 'Compras',
        'items' => [
          [
            'label' => 'Lista Compras, análise e notas de fornecedores',
            'module' => 'compras',
            'access' => 'compras.access',
            'actions' => [
              ['label' => 'Incluir', 'key' => 'compras.create'],
              ['label' => 'Entrada XML', 'key' => 'compras.import_xml'],
              ['label' => 'Fechar mês', 'key' => 'compras.close_month'],
              ['label' => 'Imprimir', 'key' => 'compras.print'],
            ],
          ],
          [
            'label' => 'Devolução de Compra',
            'module' => 'devolucoes_compra',
            'access' => 'devolucoes_compra.access',
            'actions' => [
              ['label' => 'Incluir', 'key' => 'devolucoes_compra.create'],
              ['label' => 'Alterar', 'key' => 'devolucoes_compra.update'],
            ],
          ],
        ],
      ],
      [
        'id' => 'vendas',
        'label' => 'Vendas',
        'items' => [
          [
            'label' => 'Orçamento',
            'module' => 'orcamentos',
            'access' => 'orcamentos.access',
            'actions' => [
              ['label' => 'Incluir', 'key' => 'orcamentos.create'],
              ['label' => 'Alterar', 'key' => 'orcamentos.update'],
              ['label' => 'Excluir', 'key' => 'orcamentos.delete'],
              ['label' => 'Imprimir', 'key' => 'orcamentos.print'],
              ['label' => 'Atualizar veículo', 'key' => 'orcamentos.atualizar_veiculo'],
            ],
          ],
          [
            'label' => 'Promoções',
            'module' => 'promocoes',
            'access' => 'promocoes.access',
            'actions' => [
              ['label' => 'Incluir', 'key' => 'promocoes.create'],
              ['label' => 'Alterar', 'key' => 'promocoes.update'],
              ['label' => 'Excluir', 'key' => 'promocoes.delete'],
            ],
          ],
          [
            'label' => 'Lojas Virtuais',
            'module' => 'lojas_virtuais',
            'access' => 'lojas_virtuais.access',
            'actions' => [
              ['label' => 'Incluir', 'key' => 'lojas_virtuais.create'],
              ['label' => 'Alterar', 'key' => 'lojas_virtuais.update'],
              ['label' => 'Excluir', 'key' => 'lojas_virtuais.delete'],
              ['label' => 'Conectar TikTok Shop', 'key' => 'lojas_virtuais.tiktok'],
            ],
          ],
          ['label' => 'PDV', 'module' => 'pdv', 'access' => 'pdv.access'],
          [
            'label' => 'Lista de Vendas, Tela de Venda e Monitor',
            'module' => 'vendas',
            'access' => 'vendas.access',
            'actions' => [
              ['label' => 'Incluir', 'key' => 'vendas.create'],
              ['label' => 'Alterar', 'key' => 'vendas.update'],
              ['label' => 'Cancelar', 'key' => 'vendas.cancel'],
              ['label' => 'Reimprimir cupom', 'key' => 'vendas.reprint_cupom'],
              ['label' => 'Imprimir', 'key' => 'vendas.print'],
            ],
          ],
          [
            'label' => 'Devolução de Venda',
            'module' => 'devolucoes_venda',
            'access' => 'devolucoes_venda.access',
            'actions' => [
              ['label' => 'Incluir', 'key' => 'devolucoes_venda.create'],
              ['label' => 'Alterar', 'key' => 'devolucoes_venda.update'],
            ],
          ],
        ],
      ],
      [
        'id' => 'logistica',
        'label' => 'Logística',
        'items' => [
          [
            'label' => 'Controle de Expedição',
            'module' => 'logistica',
            'access' => 'logistica.access',
            'actions' => [
              ['label' => 'Alterar', 'key' => 'logistica.update'],
              ['label' => 'Imprimir', 'key' => 'logistica.print'],
            ],
          ],
          [
            'label' => 'Carga / Romaneio e Entregas',
            'module' => 'cargas',
            'access' => 'cargas.access',
            'actions' => [
              ['label' => 'Imprimir', 'key' => 'cargas.print'],
            ],
          ],
          ['label' => 'Motorista / Transportador', 'module' => 'transportadoras', 'access' => 'transportadoras.access'],
          ['label' => 'Veículos', 'module' => 'veiculos', 'access' => 'veiculos.access'],
          ['label' => 'Tomador de Serviço', 'module' => 'tomadores_servico', 'access' => 'tomadores_servico.access'],
          ['label' => 'Destinatário', 'module' => 'logistica_destinatarios', 'access' => 'logistica_destinatarios.access'],
          ['label' => 'Remetente', 'module' => 'logistica_remetentes', 'access' => 'logistica_remetentes.access'],
        ],
      ],
      [
        'id' => 'financeiro',
        'label' => 'Financeiro',
        'items' => [
          ['label' => 'Forma de Pagamentos', 'module' => 'formas_pagamento', 'access' => 'formas_pagamento.access'],
          [
            'label' => 'Contas',
            'module' => 'contas_caixa',
            'access' => 'contas_caixa.access',
            'actions' => [
              ['label' => 'Incluir', 'key' => 'contas_caixa.create'],
              ['label' => 'Alterar', 'key' => 'contas_caixa.update'],
              ['label' => 'Excluir', 'key' => 'contas_caixa.delete'],
              ['label' => 'Imprimir', 'key' => 'contas_caixa.print'],
            ],
          ],
          [
            'label' => 'Plano de Contas',
            'module' => 'planos_contas',
            'access' => 'planos_contas.access',
            'actions' => [
              ['label' => 'Imprimir', 'key' => 'planos_contas.print'],
            ],
          ],
          [
            'label' => 'Contas a Pagar',
            'module' => 'contas_pagar',
            'access' => 'contas_pagar.access',
            'actions' => [
              ['label' => 'Alterar', 'key' => 'contas_pagar.update'],
              ['label' => 'Imprimir', 'key' => 'contas_pagar.print'],
              ['label' => 'Baixar título', 'key' => 'contas_pagar.baixa'],
            ],
          ],
          [
            'label' => 'Contas a Receber',
            'module' => 'contas_receber',
            'access' => 'contas_receber.access',
            'actions' => [
              ['label' => 'Alterar', 'key' => 'contas_receber.update'],
              ['label' => 'Imprimir', 'key' => 'contas_receber.print'],
              ['label' => 'Baixar título', 'key' => 'contas_receber.baixa'],
            ],
          ],
          [
            'label' => 'Comissões',
            'module' => 'comissoes',
            'access' => 'comissoes.access',
            'actions' => [
              ['label' => 'Calcular', 'key' => 'comissoes.create'],
              ['label' => 'Fechar / Cancelar', 'key' => 'comissoes.update'],
            ],
          ],
          [
            'label' => 'Livro Caixa',
            'module' => 'caixa',
            'access' => 'caixa.access',
            'actions' => [
              ['label' => 'Lançar', 'key' => 'caixa.create'],
              ['label' => 'Alterar', 'key' => 'caixa.update'],
              ['label' => 'Excluir', 'key' => 'caixa.delete'],
              ['label' => 'Imprimir', 'key' => 'caixa.print'],
              ['label' => 'Abrir Caixa', 'key' => 'caixa.abrir'],
              ['label' => 'Fechar Caixa', 'key' => 'caixa.fechar'],
              ['label' => 'Reabrir Fechamento', 'key' => 'caixa.reabrir'],
            ],
          ],
          [
            'label' => 'Impressão de Recibos',
            'module' => 'recibos',
            'access' => 'recibos.access',
            'actions' => [
              ['label' => 'Incluir', 'key' => 'recibos.create'],
              ['label' => 'Alterar', 'key' => 'recibos.update'],
              ['label' => 'Excluir', 'key' => 'recibos.delete'],
              ['label' => 'Imprimir', 'key' => 'recibos.print'],
            ],
          ],
          [
            'label' => 'Boleto',
            'module' => 'boletos',
            'access' => 'boletos.access',
            'actions' => [
              ['label' => 'Gerar / Importar', 'key' => 'boletos.create'],
              ['label' => 'Alterar configuração', 'key' => 'boletos.update'],
            ],
          ],
          [
            'label' => 'Conciliação Bancária',
            'module' => 'conciliacao_bancaria',
            'access' => 'conciliacao_bancaria.access',
            'actions' => [
              ['label' => 'Importar extrato', 'key' => 'conciliacao_bancaria.import'],
              ['label' => 'Conciliar', 'key' => 'conciliacao_bancaria.conciliar'],
              ['label' => 'Desfazer conciliação', 'key' => 'conciliacao_bancaria.desfazer'],
            ],
          ],
          [
            'label' => 'Destinos SuperTEF',
            'module' => 'tef_liquidacao_destino',
            'access' => 'tef_liquidacao_destino.access',
            'actions' => [
              ['label' => 'Incluir', 'key' => 'tef_liquidacao_destino.create'],
              ['label' => 'Alterar', 'key' => 'tef_liquidacao_destino.update'],
              ['label' => 'Excluir', 'key' => 'tef_liquidacao_destino.delete'],
            ],
          ],
          [
            'label' => 'Lotes TEF',
            'module' => 'tef_liquidacao_lote',
            'access' => 'tef_liquidacao_lote.access',
            'actions' => [
              ['label' => 'Incluir lote', 'key' => 'tef_liquidacao_lote.create'],
              ['label' => 'Alterar situação', 'key' => 'tef_liquidacao_lote.update'],
              ['label' => 'Cancelar lote', 'key' => 'tef_liquidacao_lote.cancel'],
            ],
          ],
          [
            'label' => 'DRE Gerencial',
            'module' => 'dre_gerencial',
            'access' => 'dre_gerencial.access',
            'actions' => [],
          ],
        ],
      ],
      [
        'id' => 'fiscal',
        'label' => 'Fiscal',
        'items' => [
          [
            'label' => 'NFC-e',
            'module' => 'nfce',
            'access' => 'nfce.access',
            'actions' => [
              ['label' => 'Cancelar', 'key' => 'nfce.cancel'],
            ],
          ],
          [
            'label' => 'NF-e',
            'module' => 'nfe',
            'access' => 'nfe.access',
            'actions' => [
              ['label' => 'Emitir', 'key' => 'nfe.emit'],
              ['label' => 'Cancelar', 'key' => 'nfe.cancel'],
            ],
          ],
          ['label' => 'NFS-e', 'module' => 'nfse', 'access' => 'nfse.access'],
          [
            'label' => 'CFOP e Operações fiscais',
            'module' => 'cfops',
            'access' => 'cfops.access',
            'actions' => [
              ['label' => 'Incluir', 'key' => 'cfops.create'],
              ['label' => 'Alterar', 'key' => 'cfops.update'],
            ],
          ],
          [
            'label' => 'Tabela ICMS',
            'module' => 'tabela_icms',
            'access' => 'tabela_icms.access',
            'actions' => [
              ['label' => 'Alterar alíquotas', 'key' => 'tabela_icms.update'],
            ],
          ],
        ],
      ],
      [
        'id' => 'os',
        'label' => 'OS',
        'items' => [
          [
            'label' => 'Ordem de Serviço',
            'module' => 'ordens_servico',
            'access' => 'ordens_servico.access',
            'actions' => [
              ['label' => 'Incluir', 'key' => 'ordens_servico.create'],
              ['label' => 'Alterar', 'key' => 'ordens_servico.update'],
              ['label' => 'Imprimir', 'key' => 'ordens_servico.print'],
              ['label' => 'Atualizar veículo', 'key' => 'ordens_servico.atualizar_veiculo'],
            ],
          ],
        ],
      ],
      [
        'id' => 'auditoria',
        'label' => 'Auditoria',
        'items' => [
          [
            'label' => 'Log de Operações',
            'module' => 'auditoria',
            'access' => 'auditoria.access',
          ],
        ],
      ],
      [
        'id' => 'configuracoes',
        'label' => 'Configurações',
        'items' => [
          [
            'label' => 'Empresa',
            'module' => 'empresa',
            'access' => 'empresa.access',
            'actions' => [
              ['label' => 'Alterar', 'key' => 'empresa.update'],
            ],
          ],
          [
            'label' => 'Terminais',
            'module' => 'terminais',
            'access' => 'terminais.access',
            'actions' => [
              ['label' => 'Alterar', 'key' => 'terminais.update'],
              ['label' => 'TEF / SuperTEF', 'key' => 'terminais.tef'],
            ],
          ],
          ['label' => 'Config. Fiscais', 'module' => 'config_fiscais', 'access' => 'config_fiscais.access'],
          [
            'label' => 'Balança',
            'module' => 'balanca',
            'access' => 'balanca.access',
            'actions' => [
              ['label' => 'Gerar arquivo', 'key' => 'balanca.generate'],
              ['label' => 'Alterar configuração', 'key' => 'balanca.update'],
            ],
          ],
          [
            'label' => 'Comandos',
            'module' => 'comandos',
            'access' => 'comandos.access',
            'actions' => [
              ['label' => 'Aquecer', 'key' => 'comandos.warm'],
              ['label' => 'Importar dados', 'key' => 'comandos.import_data'],
            ],
          ],
          [
            'label' => 'Backup',
            'module' => 'backup',
            'access' => 'backup.access',
            'actions' => [
              ['label' => 'Gerar', 'key' => 'backup.create'],
              ['label' => 'Alterar configuração', 'key' => 'backup.update'],
              ['label' => 'Restaurar', 'key' => 'backup.restore'],
            ],
          ],
          [
            'label' => 'Mercado Livre',
            'module' => 'mercado_livre',
            'actions' => [
              ['label' => 'Conectar conta (Lojas Virtuais)', 'key' => 'mercado_livre.config'],
            ],
          ],
        ],
      ],
    ];
  }
}
