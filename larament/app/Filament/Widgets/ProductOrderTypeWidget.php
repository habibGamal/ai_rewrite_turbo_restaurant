<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\ProductDetailWidget;
use App\Services\Reports\ReportOrderTypesService;
use Filament\Widgets\ChartWidget;

class ProductOrderTypeWidget extends ChartWidget
{
    use ProductDetailWidget;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected ?string $heading = 'المبيعات حسب نوع الطلب';

    protected int|string|array $columnSpan = 1;

    protected function getData(): array
    {
        $rows = $this->details()->byOrderType(...$this->scope());
        $types = app(ReportOrderTypesService::class);

        return [
            'datasets' => [[
                'label' => 'المبيعات (ج.م)',
                'data' => $rows->map(fn ($row) => round((float) $row->sales, 2))->all(),
                'backgroundColor' => [
                    'rgba(59, 130, 246, 0.8)', 'rgba(16, 185, 129, 0.8)', 'rgba(245, 101, 101, 0.8)',
                    'rgba(251, 191, 36, 0.8)', 'rgba(139, 92, 246, 0.8)', 'rgba(236, 72, 153, 0.8)',
                ],
            ]],
            'labels' => $rows->map(fn ($row) => $types->label((string) $row->type))->all(),
        ];
    }

    protected function getType(): string
    {
        return 'doughnut';
    }

    protected function getOptions(): array
    {
        return [
            'responsive' => true,
            'maintainAspectRatio' => false,
            'plugins' => ['legend' => ['display' => true, 'position' => 'bottom']],
        ];
    }
}
