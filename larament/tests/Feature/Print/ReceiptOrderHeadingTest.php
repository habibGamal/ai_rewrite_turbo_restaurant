<?php

use App\Enums\SettingKey;
use App\Models\Order;
use App\Models\Setting;
use App\Modules\BusinessType;
use App\Orders\ReceiptView;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function headingFor(BusinessType $type, ?bool $showWord): string
{
    Setting::query()->updateOrCreate(
        ['key' => SettingKey::BUSINESS_TYPE->value],
        ['value' => $type->value],
    );
    Setting::invalidateCache();

    if ($showWord !== null) {
        app(SettingsService::class)->set(SettingKey::RECEIPT_SHOW_ORDER_WORD->value, $showWord);
    }

    return ReceiptView::orderHeading(Order::factory()->create(['order_number' => 12]));
}

it('prints the word before the number by default', function () {
    expect(headingFor(BusinessType::RESTAURANT, null))->toBe('Order #12');
});

it('prints the invoice word for non-restaurant businesses by default', function () {
    expect(headingFor(BusinessType::FASHION, null))->toBe('فاتورة #12');
});

it('prints only the number when the order word is off', function (BusinessType $type) {
    expect(headingFor($type, false))->toBe('#12');
})->with([BusinessType::RESTAURANT, BusinessType::FASHION]);

it('shares the order word flag with the pos pages', function () {
    expect(SettingKey::RECEIPT_SHOW_ORDER_WORD->defaultValue())->toBe('true')
        ->and(app(SettingsService::class)->receiptShowOrderWord())->toBeTrue();

    app(SettingsService::class)->set(SettingKey::RECEIPT_SHOW_ORDER_WORD->value, false);

    expect(app(SettingsService::class)->receiptShowOrderWord())->toBeFalse();
});
