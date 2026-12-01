<?php

use App\Models\ExternalOrder;
use App\Models\ExternalOrderCollection;
use App\Models\ExternalSeller;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\OrderTypeRow;
use App\Models\PaymentMethod;
use App\Models\Shift;
use App\Models\User;
use App\Orders\PaymentMethodCatalog;
use Illuminate\Support\Facades\DB;

it('auto-generates a unique lowercase slug code when omitted and enforces immutable code', function () {
    $first = PaymentMethod::query()->create([
        'label' => 'فودافون كاش',
        'sort_order' => 10,
        'is_active' => true,
    ]);

    expect($first->code)->toMatch('/^[a-z][a-z0-9_]*$/')
        ->and($first->is_protected)->toBeFalse();

    $second = PaymentMethod::query()->create([
        'label' => 'Apple Pay',
        'sort_order' => 11,
    ]);

    expect($second->code)->toBe('apple_pay');

    $third = PaymentMethod::query()->create([
        'label' => 'Apple Pay',
        'sort_order' => 12,
    ]);

    expect($third->code)->not->toBe($second->code)
        ->and($third->code)->toMatch('/^apple_pay(_\d+)?$/');

    expect(fn () => $first->update(['code' => 'changed_code']))
        ->toThrow(LogicException::class);

    expect($first->fresh()->code)->not->toBe('changed_code');
});

it('resolves active payment methods filtered by order type restrictions in sort_order', function () {
    $catalog = app(PaymentMethodCatalog::class);

    $dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();
    $takeaway = OrderTypeRow::query()->where('code', 'takeaway')->firstOrFail();

    $instapay = PaymentMethod::query()->create([
        'code' => 'instapay',
        'label' => 'إنستاباي',
        'sort_order' => 5,
        'is_active' => true,
    ]);
    $instapay->orderTypes()->sync([$dineIn->id]);

    $archived = PaymentMethod::query()->create([
        'code' => 'old_voucher',
        'label' => 'قسيمة قديمة',
        'sort_order' => 6,
        'is_active' => false,
    ]);

    $dineInCodes = $catalog->forOrderType('dine_in')->pluck('code')->all();
    $takeawayCodes = $catalog->forOrderType('takeaway')->pluck('code')->all();

    expect($dineInCodes)->toContain('cash', 'card', 'instapay')
        ->not->toContain('old_voucher')
        ->and($takeawayCodes)->toContain('cash', 'card')
        ->not->toContain('instapay', 'old_voucher')
        ->and($catalog->labelFor('old_voucher'))->toBe('قسيمة قديمة')
        ->and($dineIn->paymentMethods()->pluck('code')->all())->toContain('instapay');
});

it('protects cash and card from deactivation and deletion and checks historical usage across payments, refunds, and external collections', function () {
    $cash = PaymentMethod::query()->where('code', 'cash')->firstOrFail();
    $card = PaymentMethod::query()->where('code', 'card')->firstOrFail();

    expect($cash->is_protected)->toBeTrue()
        ->and($card->is_protected)->toBeTrue()
        ->and($cash->canBeDeleted())->toBeFalse()
        ->and($cash->canBeDeactivated())->toBeFalse()
        ->and($card->canBeDeleted())->toBeFalse()
        ->and($card->canBeDeactivated())->toBeFalse();

    expect(fn () => $cash->update(['is_active' => false]))->toThrow(LogicException::class);
    expect($cash->delete())->toBeFalse()
        ->and($cash->fresh())->not->toBeNull();

    $unused = PaymentMethod::query()->create([
        'code' => 'unused_method',
        'label' => 'غير مستخدم',
        'sort_order' => 10,
        'is_active' => true,
    ]);
    expect($unused->hasHistoricalUsage())->toBeFalse()
        ->and($unused->canBeDeleted())->toBeTrue()
        ->and($unused->delete())->toBeTrue();

    $user = User::factory()->create();
    $shift = Shift::factory()->create(['user_id' => $user->id]);
    $order = Order::factory()->create(['shift_id' => $shift->id, 'user_id' => $user->id]);

    $usedInPayment = PaymentMethod::query()->create([
        'code' => 'pay_used',
        'label' => 'دفع مستخدم',
        'sort_order' => 11,
    ]);
    DB::table('payments')->insert([
        'order_id' => $order->id,
        'shift_id' => $shift->id,
        'amount' => 50,
        'method' => 'pay_used',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    expect($usedInPayment->hasHistoricalUsage())->toBeTrue()
        ->and($usedInPayment->canBeDeleted())->toBeFalse()
        ->and($usedInPayment->delete())->toBeFalse()
        ->and($usedInPayment->fresh())->not->toBeNull();

    $usedInRefund = PaymentMethod::query()->create([
        'code' => 'refund_used',
        'label' => 'استرداد مستخدم',
        'sort_order' => 12,
    ]);
    $return = OrderReturn::query()->create([
        'order_id' => $order->id,
        'shift_id' => $shift->id,
        'user_id' => $user->id,
        'total_refund' => 25,
        'reason' => 'تالف',
    ]);
    DB::table('refunds')->insert([
        'order_return_id' => $return->id,
        'amount' => 25,
        'method' => 'refund_used',
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    expect($usedInRefund->hasHistoricalUsage())->toBeTrue()
        ->and($usedInRefund->canBeDeleted())->toBeFalse()
        ->and($usedInRefund->delete())->toBeFalse();

    $usedInExternal = PaymentMethod::query()->create([
        'code' => 'ext_used',
        'label' => 'تحصيل خارجي مستخدم',
        'sort_order' => 13,
    ]);
    $seller = ExternalSeller::query()->create(['name' => 'متجر شريك', 'is_active' => true]);
    $externalOrder = ExternalOrder::query()->create([
        'host_order_id' => $order->id,
        'external_seller_id' => $seller->id,
        'seller_name' => $seller->name,
        'total' => 40,
    ]);
    ExternalOrderCollection::query()->create([
        'external_order_id' => $externalOrder->id,
        'shift_id' => $shift->id,
        'method' => 'ext_used',
        'amount' => 40,
        'user_id' => $user->id,
    ]);
    expect($usedInExternal->hasHistoricalUsage())->toBeTrue()
        ->and($usedInExternal->canBeDeleted())->toBeFalse()
        ->and($usedInExternal->delete())->toBeFalse();
});
