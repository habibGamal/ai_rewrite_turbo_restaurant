<?php

namespace App\Filament\Widgets;

use App\Filament\Exports\CashierItemsSummaryTableExporter;
use App\Models\Category;
use App\Models\Product;
use App\Models\User;
use App\Services\CashierCommissionReportService;
use App\Services\Reports\ReportTerminalScope;
use Carbon\Carbon;
use Filament\Actions\ExportAction;
use Filament\Actions\Exports\Enums\ExportFormat;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;

class CashierItemsSummaryTableWidget extends BaseWidget
{
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'ملخص الأصناف المباعة والمحذوفة';

    public ?int $userId = null;

    public ?User $record = null;

    public array $shiftIds = [];

    public ?string $startDate = null;

    public ?string $endDate = null;

    public string $filterType = 'period';

    public ?string $terminal = null;

    public bool $hasFilter = false;

    public function mount(
        ?int $userId = null,
        ?User $record = null,
        array $shiftIds = [],
        ?string $startDate = null,
        ?string $endDate = null,
        string $filterType = 'period',
        ?string $terminal = null,
        bool $hasFilter = false
    ): void {
        $this->userId = $userId ?? $record?->id;
        $this->shiftIds = $shiftIds;
        $this->startDate = $startDate;
        $this->endDate = $endDate;
        $this->filterType = $filterType;
        $this->terminal = $terminal;
        $this->hasFilter = $hasFilter;
    }

    public function table(Table $table): Table
    {
        return $table
            // Lazy: the «without discount» filter changes the subqueries before aggregation,
            // and its state is not final yet while the table is being configured.
            ->query(fn (): Builder => $this->getItemsSummaryQuery())
            ->columns([
                TextColumn::make('item_name')
                    ->label('اسم الصنف')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('items_summary.item_name', 'like', "%{$search}%"))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('items_summary.item_name', $direction))
                    ->weight('medium'),

                TextColumn::make('category_name')
                    ->label('التصنيف')
                    ->placeholder('غير مصنف')
                    ->badge()
                    ->color('gray')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('categories.name', 'like', "%{$search}%"))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('categories.name', $direction)),

                TextColumn::make('items_sold_count')
                    ->label('الكمية المباعة')
                    ->numeric()
                    ->sortable()
                    ->badge()
                    ->color('success')
                    ->summarize(Sum::make()->label('الإجمالي')),

                TextColumn::make('items_sold_value')
                    ->label('قيمة المباع')
                    ->formatStateUsing(fn ($state) => '+'.number_format((float) $state, 2).' ج.م')
                    ->color('success')
                    ->sortable()
                    ->summarize(
                        Sum::make()
                            ->label('الإجمالي')
                            ->formatStateUsing(fn ($state) => '+'.number_format((float) $state, 2).' ج.م')
                    ),

                TextColumn::make('items_removed_count')
                    ->label('الكمية المحذوفة')
                    ->numeric()
                    ->sortable()
                    ->badge()
                    ->color('danger')
                    ->summarize(Sum::make()->label('الإجمالي')),

                TextColumn::make('items_removed_value')
                    ->label('قيمة المحذوف')
                    ->formatStateUsing(fn ($state) => '-'.number_format((float) $state, 2).' ج.م')
                    ->color('danger')
                    ->sortable()
                    ->summarize(
                        Sum::make()
                            ->label('الإجمالي')
                            ->formatStateUsing(fn ($state) => '-'.number_format((float) $state, 2).' ج.م')
                    ),

                TextColumn::make('net_quantity')
                    ->label('صافي الكمية')
                    ->numeric()
                    ->sortable()
                    ->badge()
                    ->color(fn ($state) => (float) $state >= 0 ? 'primary' : 'danger')
                    ->summarize(Sum::make()->label('الإجمالي')),

                TextColumn::make('net_value')
                    ->label('صافي القيمة')
                    ->formatStateUsing(fn ($state) => number_format((float) $state, 2).' ج.م')
                    ->weight('bold')
                    ->color(fn ($state) => (float) $state >= 0 ? 'success' : 'danger')
                    ->sortable()
                    ->summarize(
                        Sum::make()
                            ->label('الإجمالي')
                            ->formatStateUsing(fn ($state) => number_format((float) $state, 2).' ج.م')
                    ),
            ])
            ->filters([
                SelectFilter::make('category_id')
                    ->label('التصنيف')
                    ->options(fn (): array => Category::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $query, $categoryId): Builder => $query->where('products.category_id', $categoryId),
                    )),

                Filter::make('has_sold')
                    ->label('الأصناف المباعة فقط')
                    ->query(fn (Builder $query): Builder => $query->where('items_summary.items_sold_count', '>', 0)),

                Filter::make('has_removed')
                    ->label('الأصناف المحذوفة فقط')
                    ->query(fn (Builder $query): Builder => $query->where('items_summary.items_removed_count', '>', 0)),

                // No query callback: applied inside the subqueries by getItemsSummaryQuery().
                Filter::make('without_discount')
                    ->label('الأصناف بدون خصم فقط')
                    ->toggle(),
            ])
            ->headerActions([
                ExportAction::make()
                    ->label('تصدير ملخص الأصناف')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('success')
                    ->exporter(CashierItemsSummaryTableExporter::class)
                    ->formats([ExportFormat::Xlsx, ExportFormat::Csv])
                    ->fileName(fn () => 'cashier-items-summary-'.now()->format('Y-m-d-H-i-s')),
            ])
            ->toolbarActions([])
            ->defaultSort('net_value', 'desc')
            ->paginated([10, 25, 50, 100])
            ->striped()
            ->emptyStateHeading('لا توجد حركات أصناف')
            ->emptyStateDescription('لم يقم هذا الكاشير ببيع أو حذف أي أصناف في الفترة المحددة.')
            ->emptyStateIcon('heroicon-o-cube');
    }

    /**
     * @return Builder<Product>
     */
    private function getItemsSummaryQuery(): Builder
    {
        app(ReportTerminalScope::class)->setFromFilters([ReportTerminalScope::FILTER => $this->terminal]);

        $service = app(CashierCommissionReportService::class);
        $userId = $this->userId ?? 0;
        $withoutDiscount = (bool) ($this->getTableFilterState('without_discount')['isActive'] ?? false);

        if (! $this->hasFilter) {
            return $service->getCashierItemsSummaryQuery($userId, withoutDiscount: $withoutDiscount);
        }

        return $service->getCashierItemsSummaryQuery(
            $userId,
            $this->shiftIds,
            $this->startDate ? Carbon::parse($this->startDate) : null,
            $this->endDate ? Carbon::parse($this->endDate) : null,
            empty($this->shiftIds),
            $withoutDiscount,
        );
    }
}
