<?php

use App\Enums\SettingKey;
use App\Models\OrderTypeRow;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\SettingsService;
use Inertia\Testing\AssertableInertia;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;

it('serves the customer display with the shop name and active payment methods in sort_order', function () {
    app(SettingsService::class)->set(SettingKey::RESTAURANT_NAME->value, 'بوتيك النور');
    $instantSale = OrderTypeRow::query()->where('code', 'instant_sale')->firstOrFail();

    $wallet = PaymentMethod::query()->create([
        'code' => 'wallet_qr',
        'label' => 'محفظة ذكية',
        'sort_order' => 0,
        'is_active' => true,
    ]);
    $wallet->orderTypes()->sync([$instantSale->id]);

    PaymentMethod::query()->create([
        'code' => 'inactive_qr',
        'label' => 'معطلة',
        'sort_order' => 10,
        'is_active' => false,
    ]);

    actingAs(User::factory()->admin()->create());

    get(route('pos.customer-display'))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) {
            $page->component('Pos/CustomerDisplay')
                ->where('shopName', 'بوتيك النور');

            $methods = $page->toArray()['props']['paymentMethods'] ?? null;
            expect($methods)->toBeArray()
                ->and(array_column($methods, 'code'))->not->toContain('inactive_qr')
                ->and($methods[0]['code'])->toBe('wallet_qr')
                ->and($methods[0]['order_type_codes'])->toBe(['instant_sale']);
        });
});

it('needs a signed-in user', function () {
    auth()->logout();

    get(route('pos.customer-display'))->assertRedirect();
});
