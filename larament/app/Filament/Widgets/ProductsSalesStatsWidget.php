<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\ScopesReportToTerminal;
use App\Services\ProductsSalesReportService;
use App\Support\ReportVisibility;
use Filament\Support\Enums\IconPosition;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ProductsSalesStatsWidget extends BaseWidget
{
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    use InteractsWithPageFilters;
    use ScopesReportToTerminal;

    protected ProductsSalesReportService $productsReportService;

    public function boot(): void
    {
        $this->productsReportService = app(ProductsSalesReportService::class);
    }

    protected function getStats(): array
    {
        $this->reportTerminal();

        $summary = $this->getPeriodSummary();
        $showProfit = ReportVisibility::canViewProfit();

        return [
            Stat::make('إجمالي المنتجات المباعة', $summary['total_products'])
                ->description('عدد المنتجات التي حققت مبيعات')
                ->descriptionIcon('heroicon-m-cube', IconPosition::Before)
                ->color('primary'),

            Stat::make('إجمالي قيمة المبيعات', number_format($summary['total_sales'], 2).' ج.م')
                ->description('بعد الخصم، دون الخدمة والضريبة والرسوم')
                ->descriptionIcon('heroicon-m-banknotes', IconPosition::Before)
                ->color('success'),

            ...($showProfit ? [
                Stat::make('إجمالي الأرباح', number_format($summary['total_profit'], 2).' ج.م')
                    ->description('إجمالي الأرباح المحققة من المبيعات')
                    ->descriptionIcon('heroicon-m-chart-bar', IconPosition::Before)
                    ->color('warning'),

                Stat::make('هامش الربح', number_format($summary['avg_profit_margin'], 1).'%')
                    ->description('إجمالي الأرباح ÷ إجمالي المبيعات')
                    ->descriptionIcon('heroicon-m-calculator', IconPosition::Before)
                    ->color('info'),
            ] : []),

            Stat::make('إجمالي الكميات المباعة', number_format($summary['total_quantity']))
                ->description('إجمالي الكميات المباعة لجميع المنتجات')
                ->descriptionIcon('heroicon-m-shopping-cart', IconPosition::Before)
                ->color('gray'),

            Stat::make('أفضل منتج بالمبيعات', $summary['best_selling_product']?->name ?? 'لا يوجد')
                ->description($summary['best_selling_product'] ?
                    number_format($summary['best_selling_product']->total_sales, 2).' ج.م' :
                    'لا توجد مبيعات')
                ->descriptionIcon('heroicon-m-trophy', IconPosition::Before)
                ->color('success'),

            ...($showProfit ? [
                Stat::make('أفضل منتج بالربح', $summary['most_profitable_product']?->name ?? 'لا يوجد')
                    ->description($summary['most_profitable_product'] ?
                        number_format($summary['most_profitable_product']->total_profit, 2).'
                    ج.م' :
                        'لا توجد مبيعات')
                    ->descriptionIcon('heroicon-m-trophy', IconPosition::Before)
                    ->color('success'),
            ] : []),

            ...$this->reconciliationStats($summary['total_sales'], $summary['total_profit'], $showProfit),
        ];
    }

    /**
     * The shift report's sales for the same shifts, and what it adds on top
     * of item sales. Hidden when a category filter narrows the products.
     *
     * @return list<Stat>
     */
    private function reconciliationStats(float $itemsSales, float $itemsProfit, bool $showProfit): array
    {
        if (ProductsSalesReportService::nullableFilterId($this->pageFilters['mainCategoryId'] ?? null) !== null
            || ProductsSalesReportService::nullableFilterId($this->pageFilters['subCategoryId'] ?? null) !== null) {
            return [];
        }

        [$startDate, $endDate, $shiftIds] = $this->scope();
        $parts = $this->productsReportService->shiftReportReconciliation($startDate, $endDate, $shiftIds, $itemsSales, $itemsProfit);

        $lines = ['مبيعات الأصناف '.number_format($parts['items_sales'], 2)];
        foreach (['service' => 'الخدمة', 'tax' => 'الضريبة', 'fees' => 'الرسوم', 'equipment' => 'المعدات', 'other' => 'التقريب وغيره'] as $key => $label) {
            if (abs($parts[$key]) > 0.004) {
                $lines[] = $label.' '.number_format($parts[$key], 2);
            }
        }

        $stats = [
            Stat::make('المبيعات في تقرير فترة الشفتات', number_format($parts['orders_total'], 2).' ج.م')
                ->description(implode(' + ', $lines))
                ->descriptionIcon('heroicon-m-scale', IconPosition::Before)
                ->color('gray'),
        ];

        if ($showProfit) {
            $profitLines = ['أرباح الأصناف '.number_format($parts['items_profit'], 2)];
            foreach (['service' => 'الخدمة', 'fees' => 'الرسوم', 'equipment_profit' => 'المعدات بعد تكلفتها', 'profit_other' => 'التقريب وغيره'] as $key => $label) {
                if (abs($parts[$key]) > 0.004) {
                    $profitLines[] = $label.' '.number_format($parts[$key], 2);
                }
            }

            $stats[] = Stat::make('الأرباح في تقرير فترة الشفتات', number_format($parts['orders_profit'], 2).' ج.م')
                ->description(implode(' + ', $profitLines))
                ->descriptionIcon('heroicon-m-scale', IconPosition::Before)
                ->color('gray');
        }

        return $stats;
    }

    /**
     * @return array{0: string, 1: string, 2: array<int|string>|null}
     */
    private function scope(): array
    {
        $filterType = $this->pageFilters['filterType'] ?? 'period';

        return [
            $this->pageFilters['startDate'] ?? now()->subDays(30)->startOfDay()->toDateString(),
            $this->pageFilters['endDate'] ?? now()->endOfDay()->toDateString(),
            $filterType === 'shifts' ? ($this->pageFilters['shifts'] ?? []) : null,
        ];
    }

    protected function getColumns(): int
    {
        return 3;
    }

    private function getPeriodSummary(): array
    {
        [$startDate, $endDate, $shiftIds] = $this->scope();
        $mainCategoryId = ProductsSalesReportService::nullableFilterId($this->pageFilters['mainCategoryId'] ?? null);
        $subCategoryId = ProductsSalesReportService::nullableFilterId($this->pageFilters['subCategoryId'] ?? null);

        return $this->productsReportService->getPeriodSummary($startDate, $endDate, $shiftIds, $mainCategoryId, $subCategoryId);
    }
}
