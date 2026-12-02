<?php

namespace App\Filament\Pages\Reports;

use App\Filament\Components\PeriodWithShiftFilterFormComponent;
use App\Filament\Components\ReportTerminalTabs;
use App\Filament\Pages\ShiftMoney\ShiftMoneyPage;
use App\Filament\Traits\ViewerAccess;
use App\Filament\Widgets\NoShiftsInPeriodWidget;
use App\Filament\Widgets\PeriodShiftCreditCollectionsTable;
use App\Filament\Widgets\PeriodShiftDoneOrdersStats;
use App\Filament\Widgets\PeriodShiftExpensesDetailsTable;
use App\Filament\Widgets\PeriodShiftExpensesTable;
use App\Filament\Widgets\PeriodShiftInfoStats;
use App\Filament\Widgets\PeriodShiftMoneyInfoStats;
use App\Filament\Widgets\PeriodShiftOrdersStats;
use App\Filament\Widgets\PeriodShiftOrdersTable;
use App\Filament\Widgets\Returns\ShiftReturnsTable;
use App\Filament\Widgets\Terminals\PeriodShiftDrawersTable;
use App\Models\TerminalSession;
use App\Services\ShiftsReportService;
use App\Terminals\UserTerminalLock;
use Filament\Actions\Action;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Schema;

class PeriodShiftReport extends BaseDashboard
{
    use HasFiltersForm,ViewerAccess;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-calendar-days';

    protected static string $routePath = 'period-shift-report';

    protected static string|\UnitEnum|null $navigationGroup = 'التقارير';

    protected static ?string $navigationLabel = 'تقرير فترة الشفتات';

    protected static ?string $title = 'تقرير فترة الشفتات';

    protected static ?int $navigationSort = 2;

    protected ShiftsReportService $shiftsReportService;

    public function boot(): void
    {
        $this->shiftsReportService = app(ShiftsReportService::class);
    }

    /**
     * With exactly one shift picked, jump to its expenses and revenues.
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('editShiftMoney')
                ->label('تعديل المصروفات والإيرادات')
                ->icon('heroicon-o-pencil-square')
                ->visible(fn (): bool => ShiftMoneyPage::canAccess() && $this->singleSelectedShiftId() !== null)
                ->url(fn (): string => ShiftMoneyPage::urlForShift((int) $this->singleSelectedShiftId())),
        ];
    }

    private function singleSelectedShiftId(): ?int
    {
        $shifts = array_values(array_filter((array) ($this->filters['shifts'] ?? [])));

        if (($this->filters['filterType'] ?? 'period') !== 'shifts' || count($shifts) !== 1) {
            return null;
        }

        $shiftId = (int) $shifts[0];
        if (($lockedId = UserTerminalLock::forUser()) !== null
            && ! TerminalSession::query()->where('shift_id', $shiftId)->where('terminal_id', $lockedId)->exists()) {
            return null;
        }

        return $shiftId;
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema
            ->components([
                ReportTerminalTabs::make(fn () => $this->shiftsReportService->shiftIdsQueryFromFilters($this->filters)),
                ...PeriodWithShiftFilterFormComponent::make(
                    'اختر الفترة الزمنية لعرض تقارير الشفتات',
                    'اختر الشفتات المحددة',
                    'last_7_days',
                    6
                ),
            ]);
    }

    public function getWidgets(): array
    {
        $shiftsCount = $this->shiftsReportService->getShiftsCountInPeriod(
            ...$this->shiftsReportService->scopeFromFilters($this->filters)
        );

        if ($shiftsCount === 0) {
            return [
                NoShiftsInPeriodWidget::class,
            ];
        }

        return [
            PeriodShiftInfoStats::class,
            PeriodShiftMoneyInfoStats::class,
            PeriodShiftOrdersStats::class,
            PeriodShiftDoneOrdersStats::class,
            // Drawers table only while multiple terminals are on.
            ...(PeriodShiftDrawersTable::canView() ? [PeriodShiftDrawersTable::class] : []),
            PeriodShiftOrdersTable::class,
            ...(ShiftReturnsTable::canView() ? [ShiftReturnsTable::class] : []),
            ...(PeriodShiftCreditCollectionsTable::canView() ? [PeriodShiftCreditCollectionsTable::class] : []),
            PeriodShiftExpensesDetailsTable::class,
            PeriodShiftExpensesTable::class,
        ];
    }
}
