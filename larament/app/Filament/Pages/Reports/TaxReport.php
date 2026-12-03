<?php

namespace App\Filament\Pages\Reports;

use App\Exports\TaxReportExport;
use App\Filament\Components\PeriodWithShiftFilterFormComponent;
use App\Filament\Components\ReportTerminalTabs;
use App\Filament\Traits\ViewerAccess;
use App\Filament\Widgets\Tax\TaxByCategoryTable;
use App\Filament\Widgets\Tax\TaxByOrderTypeTable;
use App\Filament\Widgets\Tax\TaxByRateTable;
use App\Filament\Widgets\Tax\TaxByRuleTable;
use App\Filament\Widgets\Tax\TaxReportStatsWidget;
use App\Modules\ModuleScreens;
use App\Services\Reports\ReportTerminalScope;
use App\Services\Reports\TaxReportService;
use App\Services\ShiftsReportService;
use Filament\Actions\Action;
use Filament\Pages\Dashboard as BaseDashboard;
use Filament\Pages\Dashboard\Concerns\HasFiltersForm;
use Filament\Schemas\Schema;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * «تقرير الضرائب»: taxable net sales, collected tax, refunded tax, and net tax
 * by rate, rule, category, and order type. Hidden while the tax rules feature is off.
 */
class TaxReport extends BaseDashboard
{
    use HasFiltersForm, ViewerAccess;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-receipt-percent';

    protected static string $routePath = 'tax-report';

    protected static string|\UnitEnum|null $navigationGroup = 'التقارير';

    protected static ?string $navigationLabel = 'تقرير الضرائب';

    protected static ?string $title = 'تقرير الضرائب';

    protected static ?int $navigationSort = 22;

    public static function canAccess(): bool
    {
        $user = auth()->user();

        if (! $user || ! ModuleScreens::allows(static::class)) {
            return false;
        }

        return $user->can('view_tax_report');
    }

    public function filtersForm(Schema $schema): Schema
    {
        return $schema->components([
            ReportTerminalTabs::make(fn () => app(ShiftsReportService::class)->shiftIdsQueryFromFilters($this->filters)),
            ...PeriodWithShiftFilterFormComponent::make(
                'اختر الفترة الزمنية لعرض تقرير الضرائب',
                'اختر الشفتات المحددة',
                'last_7_days',
                6
            ),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('exportTaxReport')
                ->label('تصدير Excel')
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(function (): BinaryFileResponse {
                    app(ReportTerminalScope::class)->setFromFilters($this->filters);
                    [$startDate, $endDate, $shiftIds] = TaxReportService::scopeFromFilters($this->filters);
                    $report = app(TaxReportService::class)->report($startDate, $endDate, $shiftIds);
                    $suffix = $shiftIds !== null
                        ? 'shifts'
                        : ($startDate ?? now()->toDateString()).'-'.($endDate ?? now()->toDateString());

                    return Excel::download(
                        new TaxReportExport($report),
                        'tax-report-'.$suffix.'.xlsx',
                    );
                }),
        ];
    }

    public function getWidgets(): array
    {
        return [
            TaxReportStatsWidget::class,
            TaxByRateTable::class,
            TaxByRuleTable::class,
            TaxByCategoryTable::class,
            TaxByOrderTypeTable::class,
        ];
    }
}
