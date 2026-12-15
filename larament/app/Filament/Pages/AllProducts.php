<?php

namespace App\Filament\Pages;

use App\Enums\ProductType;
use App\Filament\Components\Forms\ProductBarcodeSearch;
use App\Filament\Components\Tables\ProductBarcodeColumn;
use App\Filament\Products\ProductTypeScreens;
use App\Models\Category;
use App\Models\Product;
use App\Services\FeatureService;
use App\Support\AdminUi;
use Filament\Actions\Action;
use Filament\Forms\Components\Select;
use Filament\Pages\Page;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * «كل المنتجات»: one list of every product type for the new admin UI, with a
 * type badge, a type filter and search by name (and barcode while that feature
 * is on). It replaces the three per-type product links in the new sidebar; those
 * screens and their routes stay.
 *
 * It is a page with a table, not a resource: the three product resources already
 * own the Product model, its policy and the create/edit/view pages, and this
 * screen only lists and routes to them. A type appears only if the user can open
 * its screen (module, feature and permission), and a row opens that type's edit
 * (or view) page only if the user may. Costs and profit are never shown.
 *
 * A user on the old UI who opens the URL is sent to the panel home.
 */
class AllProducts extends Page implements HasTable
{
    use InteractsWithTable;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-squares-2x2';

    protected static string|\UnitEnum|null $navigationGroup = 'المنتجات';

    protected static ?string $navigationLabel = 'كل المنتجات';

    protected static ?string $title = 'كل المنتجات';

    protected static ?int $navigationSort = 0;

    protected static string $routePath = 'products';

    protected string $view = 'filament.pages.all-products';

    public static function canAccess(): bool
    {
        return ProductTypeScreens::open() !== [];
    }

    public static function shouldRegisterNavigation(): bool
    {
        return AdminUi::usesNewUi() && static::canAccess();
    }

    public function mount(): void
    {
        if (! AdminUi::usesNewUi()) {
            $this->redirect(filament()->getUrl());
        }
    }

    public function table(Table $table): Table
    {
        $open = ProductTypeScreens::open();
        $types = array_map(fn (string $type): string => ProductType::from($type)->getLabel() ?? $type, array_keys($open));

        return $table
            ->query(fn (): Builder => $this->productsQuery(array_keys($open)))
            ->columns([
                TextColumn::make('name')
                    ->label('اسم المنتج')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $this->searchName($query, $search))
                    ->sortable(),
                TextColumn::make('type')
                    ->label('النوع')
                    ->badge()
                    ->icon(fn (?ProductType $state): ?string => $state?->getIcon())
                    ->sortable(),
                ProductBarcodeColumn::make('barcode', searchable: false),
                TextColumn::make('category.name')
                    ->label('الفئة')
                    ->placeholder('بدون فئة')
                    ->sortable(),
                TextColumn::make('price')
                    ->label('السعر')
                    ->money('EGP')
                    ->sortable(),
                IconColumn::make('legacy')
                    ->label('غير نشط')
                    ->boolean(),
            ])
            ->filters([
                SelectFilter::make('type')
                    ->label('النوع')
                    ->options(array_combine(array_keys($open), $types) ?: []),
                SelectFilter::make('category_id')
                    ->label('الفئة')
                    ->options(fn (): array => Category::query()->orderBy('name')->pluck('name', 'id')->all()),
                // Variant SKUs are managed from their model (الموديلات); hidden here by default, as in the per-type lists.
                TernaryFilter::make('variants')
                    ->label('مقاسات/ألوان الموديلات')
                    ->placeholder('الكل')
                    ->trueLabel('المتغيرات فقط')
                    ->falseLabel('بدون المتغيرات')
                    ->default(false)
                    ->queries(
                        true: fn (Builder $query) => $query->whereNotNull('product_group_id'),
                        false: fn (Builder $query) => $query->whereNull('product_group_id'),
                        blank: fn (Builder $query) => $query,
                    )
                    ->visible(fn (): bool => app(FeatureService::class)->variantsEnabled()),
            ])
            ->recordUrl(fn (Product $record): ?string => ProductTypeScreens::recordUrl($record, $open))
            ->headerActions([$this->createAction()])
            ->defaultSort('name')
            ->searchPlaceholder(ProductBarcodeSearch::enabled() ? 'ابحث بالاسم أو الباركود' : 'ابحث بالاسم')
            ->emptyStateHeading('لا توجد منتجات')
            ->paginated([10, 25, 50]);
    }

    /**
     * «منتج جديد»: asks for the type first (only types the user may create),
     * then opens that type's create page.
     */
    private function createAction(): Action
    {
        return Action::make('createProduct')
            ->label('منتج جديد')
            ->icon('heroicon-o-plus')
            ->visible(fn (): bool => ProductTypeScreens::creatable() !== [])
            ->modalHeading('اختر نوع المنتج')
            ->modalSubmitActionLabel('متابعة')
            ->schema([
                Select::make('type')
                    ->label('نوع المنتج')
                    ->options(fn (): array => collect(ProductTypeScreens::creatable())
                        ->mapWithKeys(fn (string $resource, string $type): array => [$type => ProductType::from($type)->getLabel() ?? $type])
                        ->all())
                    ->required(),
            ])
            ->action(function (array $data): void {
                $resource = ProductTypeScreens::creatable()[$data['type'] ?? ''] ?? null;

                if ($resource !== null) {
                    $this->redirect($resource::getUrl('create'));
                }
            });
    }

    /**
     * @param  list<string>  $types
     * @return Builder<Product>
     */
    private function productsQuery(array $types): Builder
    {
        return Product::query()
            ->with('category:id,name')
            ->whereIn('type', $types);
    }

    /**
     * @param  Builder<Product>  $query
     * @return Builder<Product>
     */
    private function searchName(Builder $query, string $search): Builder
    {
        if (ProductBarcodeSearch::enabled()) {
            ProductBarcodeSearch::whereMatches($query, $search);

            return $query;
        }

        return $query->where('products.name', 'like', "%{$search}%");
    }
}
