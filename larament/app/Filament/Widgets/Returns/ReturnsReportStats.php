<?php

namespace App\Filament\Widgets\Returns;

use App\Services\Reports\ReturnsAggregates;
use App\Support\ReportVisibility;
use Filament\Widgets\Concerns\InteractsWithPageFilters;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class ReturnsReportStats extends BaseWidget
{
    use InteractsWithPageFilters;
    use InteractsWithReturnsScope;

    protected static bool $isLazy = false;

    protected ?string $pollingInterval = null;

    protected function getStats(): array
    {
        $scope = $this->returnsScope();
        $stats = app(ReturnsAggregates::class)->forShifts($this->shiftScope());
        $exchanges = (clone $scope)->whereNotNull('order_returns.exchange_order_id')->count();

        return [
            Stat::make('عدد المرتجعات', number_format($stats['returnsCount']))
                ->description($exchanges.' منها استبدال')
                ->descriptionIcon('heroicon-m-arrow-path')
                ->color('primary'),

            Stat::make('قيمة المرتجعات', number_format($stats['returnsAmount'], 2).' جنيه')
                ->description($stats['feesRefunds'] > 0 || $stats['equipmentRefunds'] > 0
                    ? 'أصناف '.number_format($stats['itemsRefunds'], 2).' · رسوم '.number_format($stats['feesRefunds'], 2).' · معدات '.number_format($stats['equipmentRefunds'], 2)
                    : (ReportVisibility::canViewProfit() ? 'أثر على الربح '.number_format($stats['returnsProfitImpact'], 2).' جنيه' : null))
                ->descriptionIcon('heroicon-m-arrow-uturn-left')
                ->color('danger'),

            ...$this->refundMethodStats($stats['refundMethods']),

            Stat::make('رجع للمخزن', $this->qty($stats['restockedQuantity']))
                ->description('كمية')
                ->descriptionIcon('heroicon-m-archive-box-arrow-down')
                ->color('success'),

            Stat::make('تالف', $this->qty($stats['damagedQuantity']))
                ->description('بقيمة '.number_format($stats['damagedAmount'], 2).' جنيه (لم يرجع للمخزن)')
                ->descriptionIcon('heroicon-m-exclamation-triangle')
                ->color('danger'),
        ];
    }

    /**
     * @param  list<array{code: string, label: string, amount: float, is_cash: bool, is_active: bool}>  $refundMethods
     * @return list<Stat>
     */
    private function refundMethodStats(array $refundMethods): array
    {
        $palette = ['info', 'warning', 'primary', 'gray'];
        $stats = [];

        foreach ($refundMethods as $index => $method) {
            $isCash = (bool) $method['is_cash'];
            $stat = Stat::make('رد '.$method['label'], number_format((float) $method['amount'], 2).' جنيه')
                ->descriptionIcon($isCash ? 'heroicon-m-banknotes' : 'heroicon-m-credit-card')
                ->color($isCash ? 'warning' : $palette[$index % count($palette)]);

            if ($isCash) {
                $stat->description('يُخصم من النقدية المتاحة في الدرج');
            }

            $stats[] = $stat;
        }

        return $stats;
    }

    private function qty(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2), '0'), '.');
    }
}
