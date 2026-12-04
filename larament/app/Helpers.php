<?php

use App\Enums\SettingKey;
use App\Services\InventoryDailyAggregationService;
use App\Services\SettingsService;

/*
 * Here you can define your own helper functions.
 * Make sure to use the `function_exists` check to not declare the function twice.
 */

if (! function_exists('setting')) {
    /**
     * Get a setting value by key enum
     */
    function setting(SettingKey $key): string
    {
        return app(abstract: SettingsService::class)->get($key->value, $key->defaultValue());
    }
}

if (! function_exists('example')) {
    function example(): string
    {
        return 'This is an example function you can use in your project.';
    }
}

if (! function_exists('shouldDayBeOpen')) {
    /**
     * Check if the current day is marked as closed
     */
    function shouldDayBeOpen(): bool
    {
        if (app(InventoryDailyAggregationService::class)->dayStatus() === null) {
            throw new Exception('يجب فتح اليوم قبل إجراء أي عمليات على المخزون');
        }

        return true;
    }
}

if (! function_exists('receipt_number')) {
    /**
     * Format an amount for printed receipts: two decimals, minus a ".00" tail (20 not 20.00, 12.50 stays).
     */
    function receipt_number(float|int|string|null $value, int $decimals = 2): string
    {
        $formatted = number_format((float) $value, $decimals);

        $formatted = $decimals > 0 ? (string) preg_replace('/\.0+$/', '', $formatted) : $formatted;

        return $formatted === '-0' ? '0' : $formatted;
    }
}
