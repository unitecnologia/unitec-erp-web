<?php

namespace App\Filament\Resources;

use App\Filament\Resources\LojaVirtualResource\Pages;
use App\Models\LojaVirtual;
use App\Support\Erp\ErpAccess;
use App\Support\Erp\ErpContext;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class LojaVirtualResource extends Resource
{
    protected static ?string $model = LojaVirtual::class;

    protected static ?string $slug = 'lojas-virtuais';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeAlt;

    protected static ?string $modelLabel = 'loja virtual';

    protected static ?string $pluralModelLabel = 'lojas virtuais';

    protected static ?string $recordTitleAttribute = 'nome';

    protected static bool $shouldRegisterNavigation = false;

    public static function canAccess(): bool
    {
        return ErpAccess::currentCan('lojas_virtuais.access');
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->with(['empresa', 'priceTable', 'estoque'])
            ->withCount([
                'produtos as produtos_ativos_count' => static fn (Builder $q) => $q->where('ativo', true),
            ]);

        $empresaId = ErpContext::currentEmpresaId();

        if ($empresaId) {
            $query->where('empresa_id', $empresaId);
        } else {
            $ids = ErpContext::accessibleEmpresaIds();
            $query->whereIn('empresa_id', $ids !== [] ? $ids : [-1]);
        }

        return $query;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('nome')
                    ->label('Nome')
                    ->wrap(false)
                    ->weight(FontWeight::Bold)
                    ->searchable(),
                TextColumn::make('url')
                    ->label('Plataforma / URL')
                    ->wrap(false)
                    ->limit(42)
                    ->formatStateUsing(static fn ($state, LojaVirtual $record): string => match (true) {
                        $record->ehTiktokShop() => 'TikTok Shop',
                        $record->ehMercadoLivre() => 'Mercado Livre',
                        default => (string) $state,
                    }),
                TextColumn::make('priceTable.descricao')
                    ->label('Tabela')
                    ->placeholder('Varejo')
                    ->wrap(false),
                TextColumn::make('estoque.nome')
                    ->label('Estoque')
                    ->placeholder('—')
                    ->wrap(false),
                TextColumn::make('produtos_ativos_count')
                    ->label('Produtos')
                    ->alignCenter(),
                TextColumn::make('empresa.nome')
                    ->label('Empresa')
                    ->wrap(false),
                IconColumn::make('ativo')
                    ->label('Ativa')
                    ->boolean()
                    ->alignCenter(),
            ])
            ->defaultSort('nome')
            ->striped()
            ->searchable(false)
            ->defaultPaginationPageOption(50)
            ->paginationPageOptions([25, 50, 100])
            ->selectable(false)
            ->recordActions([])
            ->toolbarActions([])
            ->emptyStateHeading('Nenhuma loja virtual cadastrada');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListLojasVirtuais::route('/'),
        ];
    }
}
