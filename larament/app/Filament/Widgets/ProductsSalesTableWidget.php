<?php

namespace App\Filament\Widgets;

use App\Enums\ProductType;
use App\Filament\Components\Forms\ProductBarcodeSearch;
use App\Filament\Components\Tables\ProductBarcodeColumn;
use App\Filament\Exports\ProductsSalesTableExporter;
use App\Filament\Pages\Reports\ProductSalesDetails;
use App\Filament\Widgets\Concerns\ScopesReportToTerminal;
use App\Services\FeatureService;
use App\Services\ProductsSalesReportService;
use App\Services\Reports\ReportTerminalScope;
use App\Support\ReportVisibility;
use Filament\Actions\ExportAction;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;

class ProductsSalesTableWidget extends BaseWidget
{
    use InteractsWithPageFilters;
    use ScopesReportToTerminal;

    protected int|string|array $columnSpan = 'full';

    protected static bool $isLazy = false;

    protected static ?string $heading = 'تفاصيل أداء المنتجات';

    protected ProductsSalesReportService $productsReportService;

    public function boot(): void
    {
        $this->productsReportService = app(ProductsSalesReportService::class);
    }

    public function table(Table $table): Table
    {
        $terminal = $this->reportTerminal();

        $filterType = $this->pageFilters['filterType'] ?? 'period';
        $startDate = $this->pageFilters['startDate'] ?? now()->subDays(30)->startOfDay()->toDateString();
        $endDate = $this->pageFilters['endDate'] ?? now()->endOfDay()->toDateString();
        $shiftIds = $filterType === 'shifts' ? ($this->pageFilters['shifts'] ?? []) : null;
        $mainCategoryId = ProductsSalesReportService::nullableFilterId($this->pageFilters['mainCategoryId'] ?? null);
        $subCategoryId = ProductsSalesReportService::nullableFilterId($this->pageFilters['subCategoryId'] ?? null);

        return $table
            ->query(
                $this->productsReportService->getProductsSalesPerformanceQuery(
                    $startDate,
                    $endDate,
                    $shiftIds,
                    $mainCategoryId,
                    $subCategoryId,
                )
            )
            ->headerActions([
                ExportAction::make()
                    ->label('تصدير تقرير أداء المنتجات')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('success')
                    ->exporter(ProductsSalesTableExporter::class)
                    ->modifyQueryUsing(function (Builder $query, array $options): Builder {
                        app(ReportTerminalScope::class)->set(isset($options['terminal']) ? (int) $options['terminal'] : null);

                        // Return a fresh query from the service instead of modifying the table's query
                        return app(ProductsSalesReportService::class)->getProductsSalesPerformanceQuery(
                            $options['startDate'] ?? now()->subDays(30)->startOfDay()->toDateString(),
                            $options['endDate'] ?? now()->endOfDay()->toDateString(),
                            $options['shiftIds'] ?? null,
                            ProductsSalesReportService::nullableFilterId($options['mainCategoryId'] ?? null),
                            ProductsSalesReportService::nullableFilterId($options['subCategoryId'] ?? null),
                        );
                    })
                    ->options([
                        'startDate' => $startDate,
                        'endDate' => $endDate,
                        'shiftIds' => $shiftIds,
                        'mainCategoryId' => $mainCategoryId,
                        'subCategoryId' => $subCategoryId,
                        'terminal' => $terminal->id(),
                    ])
                    ->fileName(fn () => 'products-sales-performance-'.now()->format('Y-m-d-H-i-s').'.xlsx'),
            ])
            ->columns([
                TextColumn::make('name')
                    ->label('اسم المنتج')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->where('products.name', 'like', "%{$search}%");
                    })
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return $query->orderBy('products.name', $direction);
                    }),

                ProductBarcodeColumn::make('barcode')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return tap($query, fn (Builder $query) => ProductBarcodeSearch::whereMatches($query, $search, includeName: false, alternates: ProductBarcodeSearch::enabled()));
                    }),

                TextColumn::make('main_category_name')
                    ->label('التصنيف الرئيسي')
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->where('main_categories.name', 'like', "%{$search}%");
                    })
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return $query->orderBy('main_categories.name', $direction);
                    })
                    ->default('غير مصنف'),

                TextColumn::make('sub_category_name')
                    ->label('التصنيف الفرعي')
                    ->placeholder('أصناف التصنيف الرئيسي')
                    ->sortable(query: function (Builder $query, string $direction): Builder {
                        return $query->orderBy('sub_category_name', $direction);
                    }),

                TextColumn::make('total_quantity')
                    ->label('إجمالي الكمية')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('total_sales')
                    ->label('إجمالي المبيعات')
                    ->money('EGP')
                    ->sortable(),

                TextColumn::make('total_tax')
                    ->label('الضريبة')
                    ->money('EGP')
                    ->sortable()
                    ->visible(fn (): bool => app(FeatureService::class)->taxRulesEnabled()),

                TextColumn::make('total_profit')
                    ->label('إجمالي الربح')
                    ->money('EGP')
                    ->sortable()
                    ->visible(fn (): bool => ReportVisibility::canViewProfit()),

                TextColumn::make('returned_quantity')
                    ->label('الكمية المرتجعة')
                    ->numeric()
                    ->description(fn ($record) => (float) $record->damaged_quantity > 0
                        ? 'للمخزن '.(float) $record->restocked_quantity.' · تالف '.(float) $record->damaged_quantity
                        : null)
                    ->color(fn ($state) => (float) $state > 0 ? 'danger' : null)
                    ->sortable()
                    ->visible(fn (): bool => app(FeatureService::class)->returnsEnabled()),

                TextColumn::make('net_quantity')
                    ->label('صافي الكمية')
                    ->numeric()
                    ->sortable(),

                TextColumn::make('total_refunds')
                    ->label('المرتجعات')
                    ->money('EGP')
                    ->sortable()
                    ->visible(fn (): bool => app(FeatureService::class)->returnsEnabled()),

                TextColumn::make('net_sales')
                    ->label('صافي المبيعات')
                    ->money('EGP')
                    ->sortable(),

                TextColumn::make('profit_margin')
                    ->label('هامش الربح %')
                    ->state(
                        fn ($record) => $record->total_sales > 0
                            ? number_format(($record->total_profit / $record->total_sales) * 100, 1).'%'
                            : '0%'
                    )
                    ->visible(fn (): bool => ReportVisibility::canViewProfit()),

                ...array_map(fn (array $type) => TextColumn::make('type_'.$type['code'].'_sales')
                    ->label($type['label'])->money('EGP')->sortable(),
                    $this->productsReportService->getReportOrderTypes($startDate, $endDate, $shiftIds)),
            ])
            ->defaultSort('total_sales', 'desc')
            ->paginated([10, 25, 50, 100])
            ->striped()
            ->recordActions([
                ViewAction::make()
                    ->label('عرض المنتج')
                    ->icon('heroicon-o-eye')
                    ->url(function ($record): string {
                        // Determine the appropriate resource based on product type
                        $resourceRoute = match ($record->type) {
                            ProductType::RawMaterial => 'raw-material-products',
                            ProductType::Manufactured => 'manufactured-products',
                            ProductType::Consumable => 'consumable-products',
                            default => 'consumable-products', // fallback
                        };

                        return route("filament.admin.resources.{$resourceRoute}.view", $record->id);
                    })
                    ->openUrlInNewTab(),
            ])
            ->recordUrl(function ($record) use ($filterType, $startDate, $endDate, $shiftIds, $terminal): string {
                $params = ['record' => $record->id, 'filterType' => $filterType];

                if (($terminalId = $terminal->id()) !== null) {
                    $params['terminal'] = (string) $terminalId;
                }

                if ($shiftIds !== null) {
                    $params['shifts'] = $shiftIds;
                } else {
                    $params['startDate'] = $startDate;
                    $params['endDate'] = $endDate;
                }

                return ProductSalesDetails::getUrl($params);
            });
    }
}
