<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\ProductDetailWidget;
use App\Services\FeatureService;
use App\Support\ReportVisibility;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ProductDetailStatsWidget extends BaseWidget
{
    use ProductDetailWidget;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected function getStats(): array
    {
        [$id, $start, $end, $shifts] = $this->scope();

        $s = $this->details()->summary($id, $start, $end, $shifts);
        $previous = $this->details()->previousPeriod($id, $start, $end, $shifts);
        $canViewProfit = ReportVisibility::canViewProfit();

        $stats = [
            Stat::make('الكمية المباعة', number_format($s['quantity'], 2))
                ->description($this->growth($s['quantity'], $previous['quantity'] ?? null) ?? number_format($s['orders']).' طلب')
                ->color('primary'),
            Stat::make('إجمالي المبيعات', number_format($s['sales'], 2).' ج.م')
                ->description($this->growth($s['sales'], $previous['sales'] ?? null) ?? 'متوسط السعر: '.number_format($s['avg_price'], 2).' ج.م')
                ->color('success'),
        ];

        if ($canViewProfit) {
            $stats[] = Stat::make('إجمالي الربح', number_format($s['profit'], 2).' ج.م')
                ->description($this->growth($s['profit'], $previous['profit'] ?? null) ?? 'هامش الربح: '.number_format($s['margin'], 1).'%')
                ->color('info');
            $stats[] = Stat::make('هامش الربح', number_format($s['margin'], 1).'%')
                ->description('من إجمالي المبيعات')
                ->color('warning');
        }

        $stats[] = Stat::make('عدد الطلبات', number_format($s['orders']))
            ->description('متوسط الكمية في الطلب: '.number_format($s['orders'] > 0 ? $s['quantity'] / $s['orders'] : 0, 2))
            ->color('gray');

        if (app(FeatureService::class)->returnsEnabled()) {
            $stats[] = Stat::make('صافي المبيعات', number_format($s['net_sales'], 2).' ج.م')
                ->description('بعد مرتجعات '.number_format($s['returned_quantity'], 2).' وحدة بقيمة '.number_format($s['refunds'], 2).' ج.م')
                ->color('danger');
            if ($canViewProfit) {
                $stats[] = Stat::make('صافي الربح', number_format($s['net_profit'], 2).' ج.م')
                    ->description('بعد أثر المرتجعات')
                    ->color('danger');
            }
        }

        return $stats;
    }

    private function growth(float $current, ?float $previous): ?string
    {
        if ($previous === null) {
            return null;
        }

        if ($previous <= 0) {
            return $current > 0 ? 'جديد مقارنة بالفترة السابقة' : 'لا مبيعات في الفترة السابقة';
        }

        $percent = ($current - $previous) / $previous * 100;

        return ($percent >= 0 ? '▲ ' : '▼ ').number_format(abs($percent), 1).'% عن الفترة السابقة';
    }
}
