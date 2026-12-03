<?php

namespace App\Filament\Widgets\Tax;

use App\Services\Reports\TaxReportService;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class TaxReportStatsWidget extends BaseWidget
{
    use InteractsWithTaxReport;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected function getStats(): array
    {
        $report = app(TaxReportService::class)->report(...$this->taxReportScope());
        $totals = $report['totals'];

        return [
            Stat::make('صافي المبيعات', number_format($totals['taxable_net_sales'], 2).' ج.م')
                ->description('صافي مبيعات الأصناف بعد الخصم')
                ->descriptionIcon('heroicon-m-banknotes')
                ->color('info'),

            Stat::make('الضريبة المحصلة', number_format($totals['tax_collected'], 2).' ج.م')
                ->description('إجمالي الضرائب على الطلبات المكتملة')
                ->descriptionIcon('heroicon-m-receipt-percent')
                ->color('success'),

            Stat::make('الضريبة المستردة', number_format($totals['tax_refunded'], 2).' ج.م')
                ->description('ضرائب المرتجعات في الفترة')
                ->descriptionIcon('heroicon-m-arrow-uturn-left')
                ->color('danger'),

            Stat::make('صافي الضريبة', number_format($totals['net_tax'], 2).' ج.م')
                ->description('الضريبة المحصلة − الضريبة المستردة')
                ->descriptionIcon('heroicon-m-scale')
                ->color('primary'),
        ];
    }
}
