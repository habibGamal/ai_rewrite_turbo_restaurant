<?php

namespace App\Filament\Resources\Stocktakings;

use App\Filament\Actions\CloseStocktakingAction;
use App\Filament\Actions\Forms\StocktakingProductImporterAction;
use App\Filament\Actions\PrintStocktakingAction;
use App\Filament\Components\Forms\BarcodeScanInput;
use App\Filament\Components\Forms\DocumentBarcodeField;
use App\Filament\Components\Forms\StocktakingProductSelector;
use App\Filament\Resources\Stocktakings\Pages\CreateStocktaking;
use App\Filament\Resources\Stocktakings\Pages\EditStocktaking;
use App\Filament\Resources\Stocktakings\Pages\ListStocktakings;
use App\Filament\Resources\Stocktakings\Pages\ViewStocktaking;
use App\Models\Product;
use App\Models\Stocktaking;
use App\Models\StocktakingItem;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Products\ProductLookupResult;
use App\Services\Resources\StocktakingCalculatorService;
use App\Services\StockService;
use App\Support\StocktakingVisibility;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class StocktakingResource extends Resource
{
    protected static ?string $model = Stocktaking::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-clipboard-document-check';

    protected static ?string $navigationLabel = 'الجرد';

    protected static ?string $modelLabel = 'جرد';

    protected static ?string $pluralModelLabel = 'الجرد';

    protected static string|\UnitEnum|null $navigationGroup = 'إدارة المخزون';

    public static function form(Schema $schema): Schema
    {
        $showStock = StocktakingVisibility::canViewStockQuantity();

        return $schema
            ->components([
                Section::make('معلومات الجرد')
                    ->schema(array_values(array_filter([
                        Select::make('user_id')
                            ->label('المستخدم')
                            ->options(User::all()->pluck('name', 'id'))
                            ->searchable()
                            ->required()
                            ->default(auth()->id()),

                        Select::make('warehouse_id')
                            ->label('المخزن')
                            ->relationship(
                                'warehouse',
                                'name',
                                fn (Builder $query): Builder => $query->where('is_active', true),
                            )
                            ->default(fn (): int => Warehouse::default()->id)
                            ->searchable()
                            ->preload()
                            ->required()
                            ->live()
                            ->afterStateUpdated(function ($state, Set $set, Get $get) use ($showStock): void {
                                if (! $showStock) {
                                    return;
                                }

                                $warehouseId = (int) ($state ?: Warehouse::default()->id);
                                $items = $get('items') ?? [];
                                $stockService = app(StockService::class);
                                $stocktakingTotal = 0.0;

                                foreach ($items as $key => $item) {
                                    $productId = (int) ($item['product_id'] ?? 0);
                                    if ($productId <= 0) {
                                        continue;
                                    }

                                    $stockQty = $stockService->getCurrentStock($productId, $warehouseId);
                                    $realQty = (float) ($item['real_quantity'] ?? 0);
                                    $price = (float) ($item['price'] ?? 0);
                                    $total = ($realQty - $stockQty) * $price;

                                    $items[$key]['stock_quantity'] = $stockQty;
                                    $items[$key]['total'] = $total;
                                    $stocktakingTotal += $total;
                                }

                                $set('items', $items);
                                $set('total', $stocktakingTotal);
                            })
                            ->disabled(fn (?Stocktaking $record): bool => $record?->closed_at !== null),

                        $showStock ? TextInput::make('total')
                            ->label('إجمالي الفرق (ج.م)')
                            ->numeric()
                            ->prefix('ج.م')
                            ->disabled()
                            ->dehydrated(false)
                            ->default(0) : null,

                        Textarea::make('notes')
                            ->label('ملاحظات')
                            ->required(false)
                            ->columnSpanFull(),
                    ])))
                    ->columns(2),

                Section::make('أصناف الجرد')
                    ->extraAttributes($showStock ? [
                        'x-init' => StocktakingCalculatorService::getJavaScriptCalculation(),
                    ] : [])
                    ->schema([
                        Actions::make([
                            StocktakingProductImporterAction::make('importProducts'),
                        ])
                            ->key('stocktakingImportActions')
                            ->alignStart(),
                        BarcodeScanInput::make()
                            ->onScanned(fn (ProductLookupResult $result, $set, $get) => StocktakingProductSelector::addScannedProduct($result->product, $result->quantity, $set, $get))
                            ->columnSpanFull(),
                        StocktakingProductSelector::make()
                            ->columnSpanFull(),
                        Repeater::make('items')
                            ->label('الأصناف')
                            ->relationship('items', fn ($query) => $query->with('product'))
                            ->table(array_values(array_filter([
                                TableColumn::make('المنتج')
                                    ->width('150px'),
                                DocumentBarcodeField::enabled()
                                    ? TableColumn::make('الباركود')->width('140px')
                                    : null,
                                TableColumn::make('الوحدة')
                                    ->width('100px'),
                                $showStock ? TableColumn::make('الكمية الأصلية')
                                    ->width('120px') : null,
                                TableColumn::make('الكمية الفعلية')
                                    ->width('120px'),
                                TableColumn::make('سعر الوحدة (ج.م)')
                                    ->width('120px'),
                                $showStock ? TableColumn::make('الفرق (ج.م)')
                                    ->width('120px') : null,
                            ])))
                            ->schema(array_values(array_filter([
                                Hidden::make('product_id'),

                                TextInput::make('product_name')
                                    ->label('المنتج')
                                    ->formatStateUsing(function ($record, $state) {
                                        return $state ?? ($record?->product?->name ?? 'غير محدد');
                                    })
                                    ->dehydrated(false)
                                    ->disabled(),

                                ...DocumentBarcodeField::whenEnabled(),

                                TextInput::make('unit')
                                    ->label('الوحدة')
                                    ->formatStateUsing(function ($record, $state) {
                                        return Product::formatUnit($state ?? $record?->product?->unit);
                                    })
                                    ->disabled()
                                    ->dehydrated(false),

                                $showStock ? TextInput::make('stock_quantity')
                                    ->label('الكمية الأصلية')
                                    ->numeric()
                                    ->default(0)
                                    ->disabled()
                                    ->dehydrated(true) : null,

                                TextInput::make('real_quantity')
                                    ->label('الكمية الفعلية')
                                    ->numeric()
                                    ->step(0.001)
                                    ->required()
                                    ->default(0)
                                    ->minValue(0),

                                TextInput::make('price')
                                    ->label('سعر الوحدة (ج.م)')
                                    ->numeric()
                                    ->required()
                                    ->minValue(0)
                                    ->prefix('ج.م')
                                    ->disabled()
                                    ->dehydrated(true),

                                $showStock ? TextInput::make('total')
                                    ->label('الفرق (ج.م)')
                                    ->numeric()
                                    ->prefix('ج.م')
                                    ->disabled()
                                    ->dehydrated(false) : null,
                            ])))
                            ->defaultItems(0)
                            ->reorderableWithButtons()
                            ->dehydrated(true)
                            ->mutateRelationshipDataBeforeFillUsing(function (array $data) use ($showStock): array {
                                if (! $showStock) {
                                    unset($data['stock_quantity'], $data['total']);
                                }

                                return $data;
                            })
                            ->mutateRelationshipDataBeforeCreateUsing(function (array $data, Get $get) use ($showStock): array {
                                if (! $showStock) {
                                    $data['stock_quantity'] = self::currentStock((int) ($data['product_id'] ?? 0), $get('warehouse_id'));
                                }

                                return StocktakingCalculatorService::prepareItemData($data);
                            })
                            ->mutateRelationshipDataBeforeSaveUsing(function (array $data, StocktakingItem $record, Get $get) use ($showStock): array {
                                if (! $showStock) {
                                    $warehouseId = (int) ($get('warehouse_id') ?: Warehouse::default()->id);
                                    $sameProduct = (int) ($data['product_id'] ?? $record->product_id) === (int) $record->product_id;
                                    $sameWarehouse = (int) $record->stocktaking()->value('warehouse_id') === $warehouseId;

                                    $data['stock_quantity'] = $sameProduct && $sameWarehouse
                                        ? (float) $record->stock_quantity
                                        : self::currentStock((int) ($data['product_id'] ?? $record->product_id), $warehouseId);
                                }

                                return StocktakingCalculatorService::prepareItemData($data);
                            })
                            ->collapsible(),
                    ]),
            ])->columns(1);
    }

    /**
     * System quantity of a product in the stocktaking's warehouse, read on the server
     * so a blind count never sends it to the browser.
     */
    private static function currentStock(int $productId, mixed $warehouseId): float
    {
        if ($productId <= 0) {
            return 0.0;
        }

        return (float) app(StockService::class)->getCurrentStock($productId, (int) ($warehouseId ?: Warehouse::default()->id));
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('معلومات الجرد')
                    ->schema([
                        TextEntry::make('id')
                            ->label('رقم الجرد'),

                        TextEntry::make('user.name')
                            ->label('المستخدم'),

                        TextEntry::make('total')
                            ->label('إجمالي الفرق')
                            ->money('EGP'),

                        TextEntry::make('closed_at')
                            ->label('الحالة')
                            ->formatStateUsing(function ($state) {
                                return $state ? 'مغلق' : 'مفتوح';
                            })
                            ->badge()
                            ->color(fn ($state): string => $state ? 'success' : 'warning'),

                        TextEntry::make('created_at')
                            ->label('تاريخ الإنشاء')
                            ->dateTime('d/m/Y H:i'),

                        TextEntry::make('notes')
                            ->label('ملاحظات'),
                    ])
                    ->columns(3),
            ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('id')
                    ->label('رقم الجرد')
                    ->sortable()
                    ->searchable(),

                TextColumn::make('user.name')
                    ->label('المستخدم')
                    ->sortable()
                    ->searchable(),

                TextColumn::make('warehouse.name')
                    ->label('المخزن')
                    ->sortable()
                    ->searchable(),

                TextColumn::make('items_count')
                    ->label('عدد الأصناف')
                    ->counts('items')
                    ->sortable(),

                TextColumn::make('total')
                    ->label('إجمالي الفرق')
                    ->money('EGP')
                    ->sortable(),

                TextColumn::make('notes')
                    ->label('ملاحظات')
                    ->limit(50)
                    ->tooltip(fn ($state): ?string => $state),

                TextColumn::make('closed_at')
                    ->label('الحالة')
                    ->formatStateUsing(function ($state) {
                        return $state ? 'مغلق' : 'مفتوح';
                    })
                    ->badge()
                    ->color(fn ($state): string => $state ? 'success' : 'warning')
                    ->sortable(),

                TextColumn::make('created_at')
                    ->label('تاريخ الإنشاء')
                    ->dateTime('d/m/Y H:i')
                    ->sortable(),
            ])
            ->filters([
                SelectFilter::make('user_id')
                    ->label('المستخدم')
                    ->relationship('user', 'name'),

                Filter::make('created_at')
                    ->label('تاريخ الإنشاء')
                    ->schema([
                        DatePicker::make('created_from')
                            ->label('من تاريخ'),
                        DatePicker::make('created_until')
                            ->label('إلى تاريخ'),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                $data['created_from'],
                                fn (Builder $query, $date): Builder => $query->whereDate('created_at', '>=', $date),
                            )
                            ->when(
                                $data['created_until'],
                                fn (Builder $query, $date): Builder => $query->whereDate('created_at', '<=', $date),
                            );
                    }),

                TernaryFilter::make('closed_at')
                    ->label('الحالة')
                    ->placeholder('جميع الحالات')
                    ->trueLabel('مغلق')
                    ->falseLabel('مفتوح')
                    ->queries(
                        true: fn (Builder $query) => $query->whereNotNull('closed_at'),
                        false: fn (Builder $query) => $query->whereNull('closed_at'),
                        blank: fn (Builder $query) => $query,
                    ),
            ])
            ->recordActions([
                CloseStocktakingAction::table(),
                PrintStocktakingAction::table(),
                ViewAction::make(),

                EditAction::make()
                    ->visible(fn (Stocktaking $record): bool => is_null($record->closed_at)),

                DeleteAction::make()
                    ->visible(fn (Stocktaking $record): bool => is_null($record->closed_at)),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getEditAuthorizationResponse(Model $record): Response
    {
        return (is_null($record->closed_at)) ? Response::allow() : Response::deny();
    }

    public static function getDeleteAuthorizationResponse(Model $record): Response
    {
        return (is_null($record->closed_at)) ? Response::allow() : Response::deny();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListStocktakings::route('/'),
            'create' => CreateStocktaking::route('/create'),
            'view' => ViewStocktaking::route('/{record}'),
            'edit' => EditStocktaking::route('/{record}/edit'),
        ];
    }
}
