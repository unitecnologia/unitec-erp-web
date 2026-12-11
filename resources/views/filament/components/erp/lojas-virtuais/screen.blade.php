@include('filament.components.erp.shared.cadastro-list-screen', [
    'pageClass' => 'erp-unidades',
    'searchFields' => [
        'nome' => 'NOME',
        'url' => 'URL',
    ],
    'uppercaseColumns' => 'nome',
    'wireKeyPrefix' => 'lojas-virtuais',
    'hint' => 'Pressione Enter ou clique em Pesquisa. Use as setas para navegar na lista.',
])
