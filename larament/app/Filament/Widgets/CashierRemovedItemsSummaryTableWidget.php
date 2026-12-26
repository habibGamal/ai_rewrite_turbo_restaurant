<?php

namespace App\Filament\Widgets;

use App\Filament\Exports\CashierRemovedItemsSummaryExporter;
use App\Filament\Widgets\Concerns\ScopesReportToTerminal;
use App\Models\User;
use App\Services\CashierCommissionReportService;
use App\Services\Reports\RemovedItemsSummaryPdf;
use App\Services\ShiftsReportService;
use Carbon\Carbon;
use Filament\Actions\Action;
use Filament\Actions\ExportAction;
use Filament\Actions\Exports\Enums\ExportFormat;
use Filament\Tables\Columns\Summarizers\Sum;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\TableWidget as BaseWidget;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CashierRemovedItemsSummaryTableWidget extends BaseWidget
{
    use InteractsWithPageFilters;
    use ScopesReportToTerminal;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected int|string|array $columnSpan = 'full';

    protected static ?string $heading = 'ملخص الأصناف المحذوفة حسب المستخدم والصنف';

    protected ShiftsReportService $shiftsReportService;

    protected CashierCommissionReportService $commissionService;

    public function boot(): void
    {
        $this->shiftsReportService = app(ShiftsReportService::class);
        $this->commissionService = app(CashierCommissionReportService::class);
    }

    public function getHeading(): string
    {
        return 'ملخص الأصناف المحذوفة حسب المستخدم والصنف';
    }

    public function table(Table $table): Table
    {
        $this->reportTerminal();

        $filterType = $this->pageFilters['filterType'] ?? 'period';
        $shiftIds = [];
        $startDate = null;
        $endDate = null;

        if ($filterType === 'shifts') {
            $shiftIds = $this->pageFilters['shifts'] ?? [];
            $query = ! empty($shiftIds)
                ? $this->commissionService->getRemovedItemsSummaryQuery($shiftIds, null, null)
                : $this->commissionService->getRemovedItemsSummaryQuery([], null, null, empty: true);
        } else {
            $startDate = Carbon::parse($this->pageFilters['startDate'] ?? now()->subDays(6)->startOfDay()->toDateString())->startOfDay();
            $endDate = Carbon::parse($this->pageFilters['endDate'] ?? now()->endOfDay()->toDateString())->endOfDay();

            $shiftIds = $this->shiftsReportService->getShiftsInPeriodQuery($startDate->toDateString(), $endDate->toDateString(), null)
                ->pluck('id')
                ->toArray();

            $query = ! empty($shiftIds)
                ? $this->commissionService->getRemovedItemsSummaryQuery($shiftIds, $startDate, $endDate)
                : $this->commissionService->getRemovedItemsSummaryQuery([], null, null, empty: true);
        }

        return $table
            ->query($query)
            ->headerActions([
                ExportAction::make()
                    ->label('تصدير ملخص المحذوفات')
                    ->icon('heroicon-o-arrow-down-tray')
                    ->color('success')
                    ->exporter(CashierRemovedItemsSummaryExporter::class)
                    ->formats([ExportFormat::Xlsx, ExportFormat::Csv])
                    ->fileName(fn () => 'cashier-removed-items-summary-'.now()->format('Y-m-d-H-i-s')),
                Action::make('exportPdf')
                    ->label('تصدير PDF')
                    ->icon('heroicon-o-document-arrow-down')
                    ->color('danger')
                    ->visible(fn (HasTable $livewire): bool => $livewire->getAllTableRecordsCount() > 0)
                    ->action(function (HasTable $livewire): StreamedResponse {
                        $rows = $livewire->getTableQueryForExport()->get();
                        $pdf = app(RemovedItemsSummaryPdf::class)->render($rows);
                        $filename = 'cashier-removed-items-summary-'.now()->format('Y-m-d-H-i-s').'.pdf';

                        return response()->streamDownload(function () use ($pdf): void {
                            echo $pdf;
                        }, $filename, [
                            'Content-Type' => 'application/pdf',
                        ]);
                    }),
            ])
            ->columns([
                TextColumn::make('user_name')
                    ->label('المستخدم')
                    ->placeholder('غير محدد')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('users.name', 'like', "%{$search}%"))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('users.name', $direction))
                    ->weight('medium'),

                TextColumn::make('item_name')
                    ->label('اسم الصنف')
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('removed_summary.item_name', 'like', "%{$search}%"))
                    ->sortable(query: fn (Builder $query, string $direction): Builder => $query->orderBy('removed_summary.item_name', $direction)),

                TextColumn::make('removed_quantity')
                    ->label('الكمية المحذوفة')
                    ->numeric()
                    ->sortable()
                    ->badge()
                    ->color('danger')
                    ->summarize(Sum::make()->label('الإجمالي')),

                TextColumn::make('removed_value')
                    ->label('قيمة المحذوف')
                    ->formatStateUsing(fn ($state) => '-'.number_format((float) $state, 2).' ج.م')
                    ->color('danger')
                    ->weight('bold')
                    ->sortable()
                    ->summarize(
                        Sum::make()
                            ->label('الإجمالي')
                            ->formatStateUsing(fn ($state) => '-'.number_format((float) $state, 2).' ج.م')
                    ),
            ])
            ->filters([
                SelectFilter::make('user_id')
                    ->label('المستخدم')
                    ->options(fn (): array => User::query()->where('is_vendor', false)->orderBy('name')->pluck('name', 'id')->all())
                    ->searchable()
                    ->query(fn (Builder $query, array $data): Builder => $query->when(
                        $data['value'] ?? null,
                        fn (Builder $query, $userId): Builder => $query->where('removed_summary.user_id', $userId),
                    )),
            ])
            ->defaultSort('removed_value', 'desc')
            ->paginated([10, 25, 50, 100])
            ->striped()
            ->emptyStateHeading('لا توجد أصناف محذوفة')
            ->emptyStateDescription('لم يتم حذف أي أصناف في الفترة المحددة.')
            ->emptyStateIcon('heroicon-o-check-circle');
    }
}
