<?php

use App\Enums\SettingKey;
use App\Models\ExternalOrder;
use App\Models\ExternalSeller;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\PaymentMethod;
use App\Models\Setting;
use App\Models\Shift;
use App\Models\User;
use App\Modules\BusinessType;
use App\Services\Setup\BusinessProfileService;
use Database\Seeders\PaymentMethodSeeder;
use Illuminate\Support\Facades\DB;

it('seeds cash and card for non-restaurant business types without talabat_card', function (BusinessType $type) {
    app(BusinessProfileService::class)->setUp($type);

    $methods = PaymentMethod::query()->ordered()->get()->keyBy('code');

    expect($methods->keys()->all())->toBe(['cash', 'card'])
        ->and($methods['cash']->label)->toBe('كاش')
        ->and($methods['cash']->is_protected)->toBeTrue()
        ->and($methods['cash']->is_active)->toBeTrue()
        ->and($methods['card']->label)->toBe('فيزا')
        ->and($methods['card']->is_protected)->toBeTrue()
        ->and($methods['card']->is_active)->toBeTrue();
})->with([
    BusinessType::FASHION,
    BusinessType::GROCERY,
    BusinessType::GENERAL_RETAIL,
    BusinessType::CAFE,
    BusinessType::BAKERY,
]);

it('seeds cash, card, and unprotected talabat_card for restaurant business type', function () {
    app(BusinessProfileService::class)->setUp(BusinessType::RESTAURANT);

    $methods = PaymentMethod::query()->ordered()->get()->keyBy('code');

    expect($methods->keys()->all())->toBe(['cash', 'card', 'talabat_card'])
        ->and($methods['talabat_card']->label)->toBe('فيزا طلبات')
        ->and($methods['talabat_card']->is_protected)->toBeFalse()
        ->and($methods['talabat_card']->is_active)->toBeTrue();
});

it('seeds talabat_card on migration and seeder for a non-restaurant business when historical transactions reference talabat_card', function (string $table) {
    Setting::query()->updateOrCreate(
        ['key' => SettingKey::BUSINESS_TYPE->value],
        ['value' => BusinessType::FASHION->value],
    );
    Setting::invalidateCache();

    $user = User::factory()->create();
    $shift = Shift::factory()->create(['user_id' => $user->id]);
    $order = Order::factory()->create(['shift_id' => $shift->id, 'user_id' => $user->id]);

    if ($table === 'payments') {
        DB::table('payments')->insert([
            'order_id' => $order->id,
            'shift_id' => $shift->id,
            'amount' => 100,
            'method' => 'talabat_card',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    } elseif ($table === 'refunds') {
        $return = OrderReturn::query()->create([
            'order_id' => $order->id,
            'shift_id' => $shift->id,
            'user_id' => $user->id,
            'total_refund' => 30,
            'reason' => 'مرتجع',
        ]);
        DB::table('refunds')->insert([
            'order_return_id' => $return->id,
            'amount' => 30,
            'method' => 'talabat_card',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    } else {
        $seller = ExternalSeller::query()->create(['name' => 'شريك', 'is_active' => true]);
        $extOrder = ExternalOrder::query()->create([
            'host_order_id' => $order->id,
            'external_seller_id' => $seller->id,
            'seller_name' => $seller->name,
            'total' => 50,
        ]);
        DB::table('external_order_collections')->insert([
            'external_order_id' => $extOrder->id,
            'shift_id' => $shift->id,
            'method' => 'talabat_card',
            'amount' => 50,
            'user_id' => $user->id,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    $migration = require database_path('migrations/2026_12_07_000001_create_payment_methods_table.php');
    $migration->down();
    $migration->up();

    expect(PaymentMethod::query()->where('code', 'talabat_card')->exists())->toBeTrue();

    PaymentMethod::query()->where('code', 'talabat_card')->delete();
    $this->seed(PaymentMethodSeeder::class);

    expect(PaymentMethod::query()->where('code', 'talabat_card')->exists())->toBeTrue();
})->with(['payments', 'refunds', 'external_order_collections']);

it('does not seed talabat_card on migration or seeder for a non-restaurant business without historical talabat_card usage', function () {
    Setting::query()->updateOrCreate(
        ['key' => SettingKey::BUSINESS_TYPE->value],
        ['value' => BusinessType::FASHION->value],
    );
    Setting::invalidateCache();

    $migration = require database_path('migrations/2026_12_07_000001_create_payment_methods_table.php');
    $migration->down();
    $migration->up();

    expect(PaymentMethod::query()->ordered()->pluck('code')->all())->toBe(['cash', 'card']);

    $this->seed(PaymentMethodSeeder::class);

    expect(PaymentMethod::query()->ordered()->pluck('code')->all())->toBe(['cash', 'card']);
});
