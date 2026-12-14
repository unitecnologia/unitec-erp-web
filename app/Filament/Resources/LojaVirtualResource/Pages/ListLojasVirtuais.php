<?php

namespace App\Filament\Resources\LojaVirtualResource\Pages;

use App\Filament\Concerns\InteractsWithErpListPage;
use App\Filament\Concerns\InteractsWithErpSimpleListPage;
use App\Filament\Resources\LojaVirtualResource;
use App\Filament\Resources\LojaVirtualResource\Pages\Concerns\ManagesLojaVirtualFormModal;
use App\Filament\Resources\LojaVirtualResource\Pages\Concerns\ManagesLojaVirtualMercadoLivre;
use App\Filament\Resources\LojaVirtualResource\Pages\Concerns\ManagesLojaVirtualTiktok;
use App\Filament\Resources\LojaVirtualResource\Pages\Concerns\ManagesLojaVirtualTiktokPublicacao;
use App\Support\Erp\ErpScreen;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Livewire\Attributes\Url;

class ListLojasVirtuais extends ListRecords
{
    use InteractsWithErpListPage;
    use InteractsWithErpSimpleListPage;
    use ManagesLojaVirtualFormModal;
    use ManagesLojaVirtualMercadoLivre;
    use ManagesLojaVirtualTiktok;
    use ManagesLojaVirtualTiktokPublicacao;

    protected static string $resource = LojaVirtualResource::class;

    protected static ?string $title = '';

    #[Url(as: 'q')]
    public string $localSearch = '';

    #[Url(as: 'campo')]
    public string $searchColumn = 'nome';

    public function mount(): void
    {
        parent::mount();

        ErpScreen::set('Lojas Virtuais');
        $this->notificarRetornoOAuthMeli();
    }

    protected static function erpListPageClass(): string
    {
        return 'erp-lojas-virtuais-page';
    }

    protected function erpListEntityName(): string
    {
        return 'uma loja virtual';
    }

    protected function erpSimpleListSearchInput(): string
    {
        return '.erp-unidades__input';
    }

    protected function erpSimpleListCreateMethod(): string
    {
        return 'createLojaVirtual';
    }

    protected function erpSimpleListEditMethod(): string
    {
        return 'editLojaVirtual';
    }

    protected function erpSimpleListDeleteMethod(): string
    {
        return 'deleteLojaVirtual';
    }

    protected function customErpListKeyboardConfig(): array
    {
        return $this->buildSimpleListKeyboardConfig();
    }

    public function table(Table $table): Table
    {
        return $this->applyErpListSelection(LojaVirtualResource::table($table));
    }

    protected function getTableQuery(): Builder
    {
        $query = parent::getTableQuery();

        if (filled($this->localSearch)) {
            $this->applySimpleLocalSearch($query, $this->localSearch, ['nome', 'url'], 'nome');
        }

        return $query;
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->gap(false)
            ->components([
                View::make('filament.components.erp.lojas-virtuais.screen'),
                EmbeddedTable::make()->columnSpanFull(),
                View::make('filament.components.erp.lojas-virtuais.action-bar'),
                View::make('filament.components.erp.lojas-virtuais.modal'),
            ]);
    }
}
