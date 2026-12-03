<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\ProductDetailWidget;
use App\Support\ReportVisibility;
use Carbon\Carbon;
use Filament\Widgets\ChartWidget;

class ProductSalesTrendWidget extends ChartWidget
{
    use ProductDetailWidget;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected ?string $heading = 'اتجاه المبيعات عبر الزمن';

    protected int|string|array $columnSpan = 'full';

    protected ?string $maxHeight = '320px';

    protected function getData(): array
    {
        $rows = $this->details()->dailyTrend(...$this->scope())->keyBy('day');

        // Fill the days without sales so the line shows gaps as zero.
        $labels = [];
        $sales = [];
        $profit = [];
        $quantity = [];

        if ($rows->isNotEmpty()) {
            $from = Carbon::parse($rows->keys()->first())->startOfDay();
            $to = Carbon::parse($rows->keys()->last())->startOfDay();
            if ($this->filterType !== 'shifts' && $this->startDate && $this->endDate) {
                $from = Carbon::parse($this->startDate)->startOfDay();
                $to = Carbon::parse($this->endDate)->startOfDay();
            }

            for ($day = $from->copy(); $day->lte($to); $day->addDay()) {
                $key = $day->toDateString();
                $row = $rows->get($key);
                $labels[] = $key;
                $sales[] = round((float) ($row->sales ?? 0), 2);
                $profit[] = round((float) ($row->profit ?? 0), 2);
                $quantity[] = round((float) ($row->quantity ?? 0), 2);
            }
        }

        $datasets = [
            [
                'label' => 'المبيعات (ج.م)',
                'data' => $sales,
                'borderColor' => 'rgb(16, 185, 129)',
                'backgroundColor' => 'rgba(16, 185, 129, 0.15)',
                'fill' => true,
                'tension' => 0.3,
                'yAxisID' => 'y',
            ],
        ];

        if (ReportVisibility::canViewProfit()) {
            $datasets[] = [
                'label' => 'الربح (ج.م)',
                'data' => $profit,
                'borderColor' => 'rgb(59, 130, 246)',
                'backgroundColor' => 'rgba(59, 130, 246, 0.1)',
                'tension' => 0.3,
                'yAxisID' => 'y',
            ];
        }

        $datasets[] = [
            'label' => 'الكمية',
            'data' => $quantity,
            'borderColor' => 'rgb(245, 158, 11)',
            'backgroundColor' => 'rgba(245, 158, 11, 0.1)',
            'borderDash' => [5, 5],
            'tension' => 0.3,
            'yAxisID' => 'y1',
        ];

        return ['datasets' => $datasets, 'labels' => $labels];
    }

    protected function getType(): string
    {
        return 'line';
    }

    protected function getOptions(): array
    {
        return [
            'responsive' => true,
            'maintainAspectRatio' => false,
            'interaction' => ['mode' => 'index', 'intersect' => false],
            'scales' => [
                'y' => ['position' => 'left', 'beginAtZero' => true],
                'y1' => ['position' => 'right', 'beginAtZero' => true, 'grid' => ['drawOnChartArea' => false]],
            ],
        ];
    }
}
