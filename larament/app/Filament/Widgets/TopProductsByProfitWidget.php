<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\ScopesReportToTerminal;
use App\Services\ProductsSalesReportService;
use App\Support\ReportVisibility;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageFilters;

class TopProductsByProfitWidget extends ChartWidget
{
    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    use InteractsWithPageFilters;
    use ScopesReportToTerminal;

    protected ?string $heading = 'أفضل 10 منتجات بالربحية';

    protected int|string|array $columnSpan = 2;

    protected ProductsSalesReportService $productsReportService;

    public static function canView(): bool
    {
        return parent::canView() && ReportVisibility::canViewProfit();
    }

    public function boot(): void
    {
        $this->productsReportService = app(ProductsSalesReportService::class);
    }

    protected function getData(): array
    {
        $this->reportTerminal();

        $topProducts = $this->getProducts();

        $labels = [];
        $salesData = [];
        $profitData = [];

        foreach ($topProducts as $product) {
            $labels[] = mb_strlen($product->name) > 15 ?
                mb_substr($product->name, 0, 15).'...' :
                $product->name;
            $salesData[] = $product->total_sales;
            $profitData[] = $product->total_profit;
        }

        return [
            'datasets' => [
                [
                    'label' => 'المبيعات (ج.م)',
                    'data' => $salesData,
                    'backgroundColor' => 'rgba(59, 130, 246, 0.1)',
                    'borderColor' => 'rgb(59, 130, 246)',
                    'borderWidth' => 2,
                    'yAxisID' => 'y',
                ],
                [
                    'label' => 'الأرباح (ج.م)',
                    'data' => $profitData,
                    'backgroundColor' => 'rgba(16, 185, 129, 0.1)',
                    'borderColor' => 'rgb(16, 185, 129)',
                    'borderWidth' => 2,
                    'yAxisID' => 'y',
                ],
            ],
            'labels' => $labels,
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }

    protected function getOptions(): array
    {
        return [
            'responsive' => true,
            'maintainAspectRatio' => false,
            'interaction' => [
                'mode' => 'index',
                'intersect' => false,
            ],
            'plugins' => [
                'legend' => [
                    'display' => true,
                    'position' => 'top',
                ],
            ],
            'scales' => [
                'x' => [
                    'beginAtZero' => true,
                    'grid' => [
                        'display' => false,
                    ],
                    'ticks' => [
                        'maxRotation' => 45,
                        'minRotation' => 0,
                    ],
                ],
                'y' => [
                    'type' => 'linear',
                    'display' => true,
                    'position' => 'left',
                    'beginAtZero' => true,
                    'grid' => [
                        'display' => true,
                        'color' => 'rgba(0, 0, 0, 0.1)',
                    ],
                ],
            ],
        ];
    }

    private function getProducts()
    {
        $filterType = $this->pageFilters['filterType'] ?? 'period';
        $startDate = $this->pageFilters['startDate'] ?? now()->subDays(30)->startOfDay()->toDateString();
        $endDate = $this->pageFilters['endDate'] ?? now()->endOfDay()->toDateString();
        $shiftIds = $filterType === 'shifts' ? ($this->pageFilters['shifts'] ?? []) : null;

        return $this->productsReportService
            ->getProductsSalesPerformanceQuery(
                $startDate,
                $endDate,
                $shiftIds,
                ProductsSalesReportService::nullableFilterId($this->pageFilters['mainCategoryId'] ?? null),
                ProductsSalesReportService::nullableFilterId($this->pageFilters['subCategoryId'] ?? null),
            )
            ->orderBy('total_profit', 'desc')
            ->limit(10)
            ->get();
    }
}
