<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\ScopesReportToTerminal;
use App\Services\PeakHoursPerformanceReportService;
use Filament\Support\Enums\IconPosition;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class PeakHoursStatsWidget extends BaseWidget
{
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    use InteractsWithPageFilters;
    use ScopesReportToTerminal;

    protected PeakHoursPerformanceReportService $peakHoursReportService;

    public function boot(): void
    {
        $this->peakHoursReportService = app(PeakHoursPerformanceReportService::class);
    }

    protected function getStats(): array
    {
        $this->reportTerminal();

        $analysis = $this->getPeakAnalysis();

        $bestPeriod = $analysis['best_period'];
        $bestPeriodSales = $bestPeriod ? (float) ($analysis['period_performance'][$bestPeriod] ?? 0) : 0.0;

        return [
            Stat::make('إجمالي المبيعات', number_format($analysis['total_sales'], 2).' ج.م')
                ->description('إجمالي المبيعات في الفترة المحددة')
                ->descriptionIcon('heroicon-m-banknotes', IconPosition::Before)
                ->color('success'),

            Stat::make('إجمالي الطلبات', number_format($analysis['total_orders']))
                ->description('إجمالي عدد الطلبات المكتملة')
                ->descriptionIcon('heroicon-m-shopping-bag', IconPosition::Before)
                ->color('primary'),

            Stat::make(
                'ساعة الذروة (مبيعات)',
                $analysis['peak_sales_hour'] ? $analysis['peak_sales_hour']->hour_label : 'لا توجد'
            )
                ->description($analysis['peak_sales_hour'] ?
                    number_format($analysis['peak_sales_hour']->total_sales, 2).' ج.م' : 'لا توجد مبيعات')
                ->descriptionIcon('heroicon-m-chart-bar', IconPosition::Before)
                ->color('warning'),

            Stat::make(
                'ساعة الذروة (طلبات)',
                $analysis['peak_orders_hour'] ? $analysis['peak_orders_hour']->hour_label : 'لا توجد'
            )
                ->description($analysis['peak_orders_hour'] ?
                    $analysis['peak_orders_hour']->total_orders.' طلب' : 'لا توجد طلبات')
                ->descriptionIcon('heroicon-m-clock', IconPosition::Before)
                ->color('info'),

            Stat::make(
                'أفضل يوم (مبيعات)',
                $analysis['peak_sales_day'] ? $analysis['peak_sales_day']->day_label : 'لا يوجد'
            )
                ->description($analysis['peak_sales_day'] ?
                    number_format($analysis['peak_sales_day']->total_sales, 2).' ج.م' : 'لا توجد مبيعات')
                ->descriptionIcon('heroicon-m-calendar-days', IconPosition::Before)
                ->color('success'),

            Stat::make(
                'أفضل يوم (طلبات)',
                $analysis['peak_orders_day'] ? $analysis['peak_orders_day']->day_label : 'لا يوجد'
            )
                ->description($analysis['peak_orders_day'] ?
                    $analysis['peak_orders_day']->total_orders.' طلب' : 'لا توجد طلبات')
                ->descriptionIcon('heroicon-m-calendar', IconPosition::Before)
                ->color('primary'),

            Stat::make('أفضل فترة', $bestPeriod ?? 'لا توجد مبيعات')
                ->description($bestPeriod ?
                    number_format($bestPeriodSales, 2).' ج.م' : 'لا توجد مبيعات في الفترة')
                ->descriptionIcon('heroicon-m-sun', IconPosition::Before)
                ->color('warning'),

            Stat::make('متوسط المبيعات/ساعة', number_format($analysis['average_hourly_sales'], 2).' ج.م')
                ->description('متوسط المبيعات في الساعة الواحدة')
                ->descriptionIcon('heroicon-m-chart-bar-square', IconPosition::Before)
                ->color('info'),

            Stat::make('متوسط الطلبات/ساعة', number_format($analysis['average_hourly_orders'], 1))
                ->description('متوسط عدد الطلبات في الساعة الواحدة')
                ->descriptionIcon('heroicon-m-calculator', IconPosition::Before)
                ->color('gray'),
        ];
    }

    protected function getColumns(): int
    {
        return 3;
    }

    /**
     * @return array<string, mixed>
     */
    private function getPeakAnalysis(): array
    {
        $startDate = $this->pageFilters['startDate'] ?? now()->subDays(29)->startOfDay()->toDateString();
        $endDate = $this->pageFilters['endDate'] ?? now()->endOfDay()->toDateString();

        return $this->peakHoursReportService->getPeakAnalysis($startDate, $endDate);
    }
}
