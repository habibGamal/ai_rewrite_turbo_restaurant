<?php

use App\Enums\OptionalFeature;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderHistory;
use App\Models\OrderItem;
use App\Models\OrderTypeRow;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\Shift;
use App\Models\User;
use App\Services\FeatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user = User::factory()->admin()->create();
    $this->shift = Shift::factory()->active()->create(['user_id' => $this->user->id]);
    $this->product = Product::factory()->create([
        'price' => 50,
        'cost' => 20,
        'type' => 'manufactured',
        'legacy' => false,
    ]);
    $this->actingAs($this->user);
});

function createOrderWithTotal(Shift $shift, User $user, Product $product, string $type = 'takeaway', float $total = 100, ?Customer $customer = null): Order
{
    $order = Order::factory()->create([
        'shift_id' => $shift->id,
        'user_id' => $user->id,
        'customer_id' => $customer?->id,
        'type' => $type,
        'status' => OrderStatus::PROCESSING,
        'payment_status' => PaymentStatus::PENDING,
        'sub_total' => $total,
        'tax' => 0,
        'service' => 0,
        'discount' => 0,
        'temp_discount_percent' => 0,
        'total' => $total,
    ]);

    OrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'quantity' => $total / 50,
        'price' => 50,
        'cost' => 20,
        'total' => $total,
    ]);

    return $order;
}

describe('POS checkout dynamic payment methods', function () {
    it('completes an order with a custom active payment method and split payment and ignores zero disallowed keys', function () {
        $instapay = PaymentMethod::query()->create([
            'code' => 'instapay',
            'label' => 'إنستاباي',
            'sort_order' => 4,
            'is_active' => true,
        ]);

        $dineInOnly = PaymentMethod::query()->create([
            'code' => 'dine_voucher',
            'label' => 'قسيمة صالة',
            'sort_order' => 5,
            'is_active' => true,
        ]);
        $dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();
        $dineInOnly->orderTypes()->sync([$dineIn->id]);

        $order = createOrderWithTotal($this->shift, $this->user, $this->product, 'takeaway', 100);

        $this->post(route('orders.complete', $order), [
            'cash' => 40,
            'instapay' => 60,
            'dine_voucher' => 0,
            'print' => false,
        ])
            ->assertRedirect(route('orders.index', ['tab' => 'takeaway']))
            ->assertSessionHas('success', 'تم إنهاء الطلب بنجاح');

        $order->refresh();
        expect($order->status)->toBe(OrderStatus::COMPLETED)
            ->and($order->payment_status)->toBe(PaymentStatus::FULL_PAID)
            ->and(Payment::query()->where('order_id', $order->id)->where('method', 'cash')->value('amount'))->toEqual(40.0)
            ->and(Payment::query()->where('order_id', $order->id)->where('method', 'instapay')->value('amount'))->toEqual(60.0)
            ->and(OrderHistory::query()->where('order_id', $order->id)->where('action', 'payment_added')->pluck('details')->pluck('method')->sort()->values()->all())
            ->toBe(['cash', 'instapay']);
    });

    it('rejects unknown, inactive, and order-type-disallowed payment methods on checkout with Arabic validation messages', function () {
        PaymentMethod::query()->create([
            'code' => 'archived_pay',
            'label' => 'وسيلة مؤرشفة',
            'sort_order' => 4,
            'is_active' => false,
        ]);

        $dineInOnly = PaymentMethod::query()->create([
            'code' => 'dine_voucher',
            'label' => 'قسيمة صالة',
            'sort_order' => 5,
            'is_active' => true,
        ]);
        $dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();
        $dineInOnly->orderTypes()->sync([$dineIn->id]);

        $order = createOrderWithTotal($this->shift, $this->user, $this->product, 'takeaway', 100);

        $this->post(route('orders.complete', $order), ['unknown_wallet' => 100])
            ->assertSessionHasErrors('unknown_wallet');
        expect(session('errors')->first('unknown_wallet'))->toContain('غير معروفة');

        $this->post(route('orders.complete', $order), ['archived_pay' => 100])
            ->assertSessionHasErrors('archived_pay');
        expect(session('errors')->first('archived_pay'))->toContain('غير مفعلة');

        $this->post(route('orders.complete', $order), ['dine_voucher' => 100])
            ->assertSessionHasErrors('dine_voucher');
        expect(session('errors')->first('dine_voucher'))->toContain('غير متاحة لهذا النوع من الطلبات');

        expect($order->fresh()->status)->toBe(OrderStatus::PROCESSING)
            ->and(Payment::query()->where('order_id', $order->id)->count())->toBe(0);
    });

    it('collects remaining credit balance with a custom active payment method and rejects disallowed methods', function () {
        app(FeatureService::class)->enable(OptionalFeature::DEFERRED_PAYMENT);
        $customer = Customer::factory()->create();
        $companies = OrderTypeRow::query()->where('code', 'companies')->firstOrFail();
        $takeaway = OrderTypeRow::query()->where('code', 'takeaway')->firstOrFail();

        $instapay = PaymentMethod::query()->create([
            'code' => 'instapay',
            'label' => 'إنستاباي',
            'sort_order' => 4,
            'is_active' => true,
        ]);
        $instapay->orderTypes()->sync([$companies->id]);

        $takeawayOnly = PaymentMethod::query()->create([
            'code' => 'takeaway_only',
            'label' => 'محفظة تيك أواي',
            'sort_order' => 5,
            'is_active' => true,
        ]);
        $takeawayOnly->orderTypes()->sync([$takeaway->id]);

        $order = createOrderWithTotal($this->shift, $this->user, $this->product, 'companies', 100, $customer);

        $this->post(route('orders.complete', $order), [
            'cash' => 0,
            'card' => 0,
            'talabat_card' => 0,
            'print' => false,
        ])->assertRedirect();

        $this->post(route('orders.collectRemaining', $order), [
            'takeaway_only' => 50,
            'print' => false,
        ])->assertSessionHasErrors('takeaway_only');

        $this->post(route('orders.collectRemaining', $order), [
            'instapay' => 100,
            'print' => false,
        ])->assertRedirect()
            ->assertSessionHas('success', 'تم تحصيل المتبقي بنجاح');

        expect($order->fresh()->payment_status)->toBe(PaymentStatus::FULL_PAID)
            ->and(Payment::query()->where('order_id', $order->id)->sole()->method)->toBe('instapay');
    });

    it('accepts custom active payment methods on instant sale and rejects unknown, inactive, and disallowed methods', function () {
        OrderTypeRow::query()->where('code', 'instant_sale')->update(['is_active' => true]);
        $instantRow = OrderTypeRow::query()->where('code', 'instant_sale')->firstOrFail();
        $dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();

        $wallet = PaymentMethod::query()->create([
            'code' => 'vodafone_cash',
            'label' => 'فودافون كاش',
            'sort_order' => 4,
            'is_active' => true,
        ]);
        $wallet->orderTypes()->sync([$instantRow->id]);

        PaymentMethod::query()->create([
            'code' => 'archived_instant',
            'label' => 'أرشيف',
            'sort_order' => 5,
            'is_active' => false,
        ]);

        $dineInOnly = PaymentMethod::query()->create([
            'code' => 'dine_only',
            'label' => 'صالة فقط',
            'sort_order' => 6,
            'is_active' => true,
        ]);
        $dineInOnly->orderTypes()->sync([$dineIn->id]);

        $basePayload = [
            'client_uuid' => (string) Str::uuid(),
            'type' => 'instant_sale',
            'items' => [['product_id' => $this->product->id, 'quantity' => 2]],
        ];

        $this->postJson(route('pos.instant-sales.store'), [
            ...$basePayload,
            'tenders' => ['unknown_code' => 100],
        ])->assertStatus(422)->assertJsonValidationErrors('tenders.unknown_code');

        $this->postJson(route('pos.instant-sales.store'), [
            ...$basePayload,
            'tenders' => ['archived_instant' => 100],
        ])->assertStatus(422)->assertJsonValidationErrors('tenders.archived_instant');

        $this->postJson(route('pos.instant-sales.store'), [
            ...$basePayload,
            'tenders' => ['dine_only' => 100],
        ])->assertStatus(422)->assertJsonValidationErrors('tenders.dine_only');

        $this->postJson(route('pos.instant-sales.store'), [
            ...$basePayload,
            'tenders' => ['cash' => 40, 'vodafone_cash' => 60, 'dine_only' => 0],
        ])->assertOk();

        expect(Payment::query()->where('method', 'vodafone_cash')->sum('amount'))->toEqual(60.0)
            ->and(Payment::query()->where('method', 'cash')->sum('amount'))->toEqual(40.0);
    });

    it('passes active payment methods with order type restrictions to POS index and manage pages in sort_order', function () {
        $dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();

        $instapay = PaymentMethod::query()->create([
            'code' => 'instapay',
            'label' => 'إنستاباي',
            'sort_order' => 0,
            'is_active' => true,
        ]);
        $instapay->orderTypes()->sync([$dineIn->id]);

        PaymentMethod::query()->create([
            'code' => 'archived_pos',
            'label' => 'مؤرشف',
            'sort_order' => 10,
            'is_active' => false,
        ]);

        $this->get(route('orders.index'))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) {
                $methods = $page->toArray()['props']['paymentMethods'] ?? null;
                expect($methods)->toBeArray()
                    ->and(array_column($methods, 'code'))->not->toContain('archived_pos')
                    ->and($methods[0]['code'])->toBe('instapay')
                    ->and($methods[0]['order_type_codes'])->toBe(['dine_in']);
            });

        $order = createOrderWithTotal($this->shift, $this->user, $this->product, 'takeaway', 100);

        $this->get(route('orders.manage', $order))
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) {
                $methods = $page->toArray()['props']['paymentMethods'] ?? null;
                expect($methods)->toBeArray()
                    ->and($page->toArray()['props']['order']['type'])->toBe('takeaway')
                    ->and($methods[0]['code'])->toBe('instapay');
            });

        $this->post(route('orders.updateType', $order), [
            'type' => 'dine_in',
            'table_number' => 'T1',
        ])->assertRedirect();

        $this->get(route('orders.manage', $order->fresh()))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('order.type', 'dine_in')
                ->where('paymentMethods.0.code', 'instapay')
                ->where('paymentMethods.0.order_type_codes', ['dine_in']));
    });
});
