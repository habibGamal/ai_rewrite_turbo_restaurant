<?php

namespace App\Filament\Widgets\Concerns;

use App\Models\PaymentMethod;
use Filament\Widgets\StatsOverviewWidget\Stat;

/**
 * Dynamic payment-method stat cards for shift and period money summaries.
 */
trait PaymentMethodStats
{
    /**
     * @param  array<string, mixed>  $stats  output of ShiftsReportService::calculateShiftStats / calculatePeriodStats
     * @return list<Stat>
     */
    protected function paymentMethodStats(array $stats): array
    {
        $methods = $stats['paymentMethods'] ?? [];
        $palette = ['info', 'warning', 'success', 'primary'];
        $cards = [];

        foreach (array_values($methods) as $index => $method) {
            $code = (string) $method['code'];
            $label = (string) $method['label'];
            $amount = (float) ($method['amount'] ?? 0);
            $safeCode = str_replace(['\\', "'"], ['\\\\', "\\'"], $code);

            $description = match ($code) {
                PaymentMethod::CODE_CASH => 'المدفوعات النقدية',
                PaymentMethod::CODE_CARD => 'المدفوعات بالكارت',
                PaymentMethod::CODE_TALABAT_CARD => 'المدفوعات بكارت طلبات',
                default => 'المدفوعات عبر '.$label,
            };

            $icon = match ($code) {
                PaymentMethod::CODE_CASH => 'heroicon-m-banknotes',
                PaymentMethod::CODE_TALABAT_CARD => 'heroicon-m-device-phone-mobile',
                default => 'heroicon-m-credit-card',
            };

            $color = match ($code) {
                PaymentMethod::CODE_CASH => 'primary',
                PaymentMethod::CODE_CARD => 'info',
                PaymentMethod::CODE_TALABAT_CARD => 'warning',
                default => $palette[$index % count($palette)],
            };

            $cards[] = Stat::make('النقود المدفوعة '.$label, number_format($amount, 2).' جنيه')
                ->description($description)
                ->descriptionIcon($icon)
                ->extraAttributes([
                    'class' => 'transition hover:scale-105 cursor-pointer',
                    'wire:click' => <<<JS
                        \$dispatch('filterUpdate', {filter: {payment_method: '{$safeCode}'}});
                        document.getElementById('orders_table')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
                    JS,
                ])
                ->color($color);
        }

        return $cards;
    }
}
