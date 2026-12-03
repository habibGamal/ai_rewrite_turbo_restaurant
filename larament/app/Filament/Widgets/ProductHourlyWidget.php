<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\ProductDetailWidget;
use Filament\Widgets\ChartWidget;

class ProductHourlyWidget extends ChartWidget
{
    use ProductDetailWidget;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected ?string $heading = 'الكمية المباعة حسب ساعات اليوم';

    protected int|string|array $columnSpan = 1;

    protected function getData(): array
    {
        $rows = $this->details()->byHour(...$this->scope())->keyBy('hour');

        $labels = [];
        $data = [];
        for ($hour = 0; $hour < 24; $hour++) {
            $labels[] = sprintf('%02d:00', $hour);
            $data[] = round((float) ($rows->get($hour)->quantity ?? 0), 2);
        }

        return [
            'datasets' => [[
                'label' => 'الكمية',
                'data' => $data,
                'backgroundColor' => 'rgba(139, 92, 246, 0.7)',
                'borderColor' => 'rgb(139, 92, 246)',
                'borderWidth' => 1,
            ]],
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
            'plugins' => ['legend' => ['display' => false]],
            'scales' => ['y' => ['beginAtZero' => true]],
        ];
    }
}
