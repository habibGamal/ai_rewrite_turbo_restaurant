<?php

namespace App\Filament\Widgets;

use App\Filament\Widgets\Concerns\ScopesReportToTerminal;
use App\Models\Shift;
use App\Services\ShiftsReportService;
use App\Support\ReportVisibility;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class CurrentShiftOrdersStats extends BaseWidget
{
    use InteractsWithPageFilters;
    use ScopesReportToTerminal;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected ShiftsReportService $shiftsReportService;

    public function boot(): void
    {
        $this->shiftsReportService = app(ShiftsReportService::class);
    }

    public function getHeading(): string
    {
        return 'حالة الاوردرات';
    }

    protected function getStats(): array
    {
        $this->reportTerminal();

        $currentShift = $this->getCurrentShift();

        if (! $currentShift) {
            return [];
        }

        $orderStats = $this->shiftsReportService->calculateOrderStats($currentShift);
        $showProfit = ReportVisibility::canViewProfit();

        return [
            Stat::make('الاوردرات المكتملة', $orderStats['completed']['count'].' اوردر')
                ->description('بقيمة '.number_format($orderStats['completed']['value'], 2).' جنيه'.($showProfit ? ' - ربح '.number_format($orderStats['completed']['profit'], 2).' جنيه' : ''))
                ->descriptionIcon('heroicon-m-check-circle')
                ->extraAttributes([
                    'class' => 'transition hover:scale-105 cursor-pointer',
                    'wire:click' => <<<'JS'
                        $dispatch('filterUpdate',{filter:{status:'completed'}} )
                        document.getElementById('orders_table')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    JS
                ])
                ->color('success'),

            Stat::make('الاوردرات تحت التشغيل', $orderStats['processing']['count'].' اوردر')
                ->description('بقيمة '.number_format($orderStats['processing']['value'], 2).' جنيه'.($showProfit ? ' - ربح '.number_format($orderStats['processing']['profit'], 2).' جنيه' : ''))
                ->descriptionIcon('heroicon-m-clock')
                ->extraAttributes([
                    'class' => 'transition hover:scale-105 cursor-pointer',
                    'wire:click' => <<<'JS'
                        $dispatch('filterUpdate',{filter:{status:'processing'}} )
                        document.getElementById('orders_table')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    JS
                ])
                ->color('warning'),

            Stat::make('الاوردرات الملغية', $orderStats['cancelled']['count'].' اوردر')
                ->description('بقيمة '.number_format($orderStats['cancelled']['value'], 2).' جنيه'.($showProfit ? ' - ربح '.number_format($orderStats['cancelled']['profit'], 2).' جنيه' : ''))
                ->descriptionIcon('heroicon-m-x-circle')
                ->extraAttributes([
                    'class' => 'transition hover:scale-105 cursor-pointer',
                    'wire:click' => <<<'JS'
                        $dispatch('filterUpdate',{filter:{status:'cancelled'}} )
                        document.getElementById('orders_table')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    JS
                ])
                ->color('danger'),
        ];
    }

    private function getCurrentShift(): ?Shift
    {
        return $this->shiftsReportService->getCurrentShift();
    }
}
