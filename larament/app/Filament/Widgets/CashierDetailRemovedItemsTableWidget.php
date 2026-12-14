<?php

namespace App\Filament\Widgets;

use App\Filament\Exports\CashierDetailRemovedItemsTableExporter;
use App\Models\User;
use App\Services\CashierCommissionReportService;
use App\Services\Reports\ReportTerminalScope;
use Carbon\Carbon;
use Filament\Actions\ExportAction;
use Filament\Actions\Exports\Enums\ExportFormat;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;

class CashierDetailRemovedItemsTableWidget extends BaseWidget
{
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'ملخص الأصناف المحذوفة';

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
        $scope = app(ReportTerminalScope::class);
        $scope->setFromFilters([ReportTerminalScope::FILTER => $this->terminal]);

        $service = app(CashierCommissionReportService::class);
        $userId = $this->userId ?? 0;

        if ($this->hasFilter) {
            $empty = empty($this->shiftIds);
            $startDate = $this->startDate ? Carbon::parse($this->startDate) : null;
            $endDate = $this->endDate ? Carbon::parse($this->endDate) : null;

            $query = $service->getRemovedItemsSummaryQuery(
                $this->shiftIds,
                $startDate,
                $endDate,
                $empty,
                $userId,
            );
        } else {
            $query = $service->getRemovedItemsSummaryQuery(userId: $userId);
        }

        return $table
            ->query($query)
            ->columns([
                TextColumn::make('item_name')
                    ->label('اسم الصنف')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('removed_summary.item_name', 'like', "%{$search}%"))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('removed_summary.item_name', $direction))
                    ->weight('medium'),

                TextColumn::make('removals_count')
                    ->label('عدد مرات الحذف')
                    ->numeric()
                    ->sortable()
                    ->badge()
                    ->color('warning')
                    ->summarize(Sum::make()->label('الإجمالي')),

                TextColumn::make('removed_quantity')
                    ->label('إجمالي الكمية المحذوفة')
                    ->numeric()
                    ->sortable()
                    ->badge()
                    ->color('danger')
                    ->summarize(Sum::make()->label('الإجمالي')),

                TextColumn::make('removed_value')
                    ->label('إجمالي قيمة المحذوف')
                    ->formatStateUsing(fn ($state) => '-'.number_format((float) $state, 2).' ج.م')
                    ->color('danger')
                    ->weight('bold')
                    ->sortable()
                    ->summarize(Sum::make()->label('الإجمالي')->money('EGP')),
            ])
            ->headerActions([
                ExportAction::make()
                    ->label('تصدير ملخص المحذوفات')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('success')
                    ->exporter(CashierDetailRemovedItemsTableExporter::class)
                    ->formats([ExportFormat::Xlsx, ExportFormat::Csv])
                    ->fileName(fn () => 'cashier-removed-items-'.now()->format('Y-m-d-H-i-s').'.xlsx'),
            ])
            ->toolbarActions([])
            ->defaultSort('removed_value', 'desc')
            ->paginated([10, 25, 50, 100])
            ->striped()
            ->emptyStateHeading('لا توجد أصناف محذوفة')
            ->emptyStateDescription('لم يقم هذا الكاشير بحذف أي أصناف في الفترة المحددة.')
            ->emptyStateIcon('heroicon-o-check-circle');
    }
}
