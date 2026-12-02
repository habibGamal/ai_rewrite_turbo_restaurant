<?php

use App\Exceptions\OrderException;
use App\Filament\Resources\OrderReturns\Pages\ViewOrderReturn;
use App\Filament\Widgets\Returns\CurrentShiftReturnsTable;
use App\Filament\Widgets\Returns\ReturnLinesTable;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\OrderTypeRow;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\Refund;
use App\Services\Orders\Instant\InstantReturnService;
use App\Services\Orders\OrderReturnService;
use App\Services\Orders\OrderService;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;
use Tests\Support\SafetyNet;

use function Pest\Livewire\livewire;

beforeEach(function () {
    ['user' => $this->user, 'shift' => $this->shift] = SafetyNet::till();
    OrderTypeRow::query()->where('code', 'instant_sale')->update(['is_active' => true]);
    $this->product = SafetyNet::product(price: 100, cost: 40, stock: 20);
    $this->exchangeProduct = SafetyNet::product(price: 150, cost: 60, stock: 20);
});

it('processes a return with any active configured payment method regardless of order type restrictions', function () {
    $dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();

    $dineInOnly = PaymentMethod::query()->create([
        'code' => 'dine_wallet',
        'label' => 'محفظة صالة',
        'sort_order' => 4,
        'is_active' => true,
    ]);
    $dineInOnly->orderTypes()->sync([$dineIn->id]);

    $order = SafetyNet::open($this->shift, $this->user, 'takeaway');
    SafetyNet::save($order, [[$this->product, 2]]);
    $completed = app(OrderService::class)->completeOrder($order->id, ['cash' => 200]);

    $orderReturn = app(OrderReturnService::class)->processReturn(
        order: $completed->fresh(),
        returnItems: [['order_item_id' => $completed->items()->value('id'), 'quantity' => 1]],
        reason: 'استرجاع لمحفظة',
        refundDistribution: [['method' => 'dine_wallet', 'amount' => 100]],
        shiftId: $this->shift->id,
    );

    $refund = Refund::query()->where('order_return_id', $orderReturn->id)->sole();

    expect($refund->method)->toBe('dine_wallet')
        ->and((float) $refund->amount)->toBe(100.0);
});

it('rejects archived and unknown refund payment methods in OrderReturnService and saves nothing', function () {
    PaymentMethod::query()->create([
        'code' => 'archived_wallet',
        'label' => 'محفظة مؤرشفة',
        'sort_order' => 4,
        'is_active' => false,
    ]);

    $order = SafetyNet::open($this->shift, $this->user, 'takeaway');
    SafetyNet::save($order, [[$this->product, 1]]);
    $completed = app(OrderService::class)->completeOrder($order->id, ['cash' => 100]);
    $itemId = $completed->items()->value('id');

    expect(fn () => app(OrderReturnService::class)->processReturn(
        order: $completed->fresh(),
        returnItems: [['order_item_id' => $itemId, 'quantity' => 1]],
        reason: 'مؤرشف',
        refundDistribution: [['method' => 'archived_wallet', 'amount' => 100]],
        shiftId: $this->shift->id,
    ))->toThrow(Exception::class, 'غير مفعلة');

    expect(fn () => app(OrderReturnService::class)->processReturn(
        order: $completed->fresh(),
        returnItems: [['order_item_id' => $itemId, 'quantity' => 1]],
        reason: 'مجهول',
        refundDistribution: [['method' => 'non_existent_method', 'amount' => 100]],
        shiftId: $this->shift->id,
    ))->toThrow(Exception::class, 'غير معروفة');

    expect(OrderReturn::query()->count())->toBe(0)
        ->and(Refund::query()->count())->toBe(0);
});

it('accepts any active configured refund_method on instant return and rejects archived or unknown ones', function () {
    $dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();

    $dineInOnly = PaymentMethod::query()->create([
        'code' => 'dine_wallet',
        'label' => 'محفظة صالة',
        'sort_order' => 4,
        'is_active' => true,
    ]);
    $dineInOnly->orderTypes()->sync([$dineIn->id]);

    PaymentMethod::query()->create([
        'code' => 'archived_wallet',
        'label' => 'محفظة مؤرشفة',
        'sort_order' => 5,
        'is_active' => false,
    ]);

    $saleId = $this->postJson(route('pos.instant-sales.store'), [
        'client_uuid' => (string) Str::uuid(),
        'type' => 'instant_sale',
        'items' => [['product_id' => $this->product->id, 'quantity' => 2]],
        'tenders' => ['cash' => 200],
    ])->assertOk()->json('order.id');

    $order = Order::query()->with('items')->findOrFail($saleId);
    $itemId = $order->items->first()->id;

    $this->postJson(route('pos.instant-returns.store'), [
        'order_id' => $order->id,
        'items' => [['order_item_id' => $itemId, 'quantity' => 1]],
        'tenders' => [],
        'refund_method' => 'archived_wallet',
    ])->assertStatus(422)->assertJsonValidationErrors('refund_method');

    $this->postJson(route('pos.instant-returns.store'), [
        'order_id' => $order->id,
        'items' => [['order_item_id' => $itemId, 'quantity' => 1]],
        'tenders' => [],
        'refund_method' => 'unknown_method',
    ])->assertStatus(422)->assertJsonValidationErrors('refund_method');

    $this->postJson(route('pos.instant-returns.store'), [
        'order_id' => $order->id,
        'items' => [['order_item_id' => $itemId, 'quantity' => 1]],
        'tenders' => [],
        'refund_method' => 'dine_wallet',
    ])->assertOk();

    $refund = Refund::query()->sole();
    expect($refund->method)->toBe('dine_wallet')
        ->and((float) $refund->amount)->toBe(100.0);
});

it('handles exchange payment method restrictions separately from refund credit method', function () {
    $dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();
    $instantSale = OrderTypeRow::query()->where('code', 'instant_sale')->firstOrFail();

    $dineInOnly = PaymentMethod::query()->create([
        'code' => 'dine_wallet',
        'label' => 'محفظة صالة',
        'sort_order' => 4,
        'is_active' => true,
    ]);
    $dineInOnly->orderTypes()->sync([$dineIn->id]);

    $instapay = PaymentMethod::query()->create([
        'code' => 'instapay',
        'label' => 'إنستاباي',
        'sort_order' => 5,
        'is_active' => true,
    ]);
    $instapay->orderTypes()->sync([$instantSale->id]);

    PaymentMethod::query()->create([
        'code' => 'archived_pay',
        'label' => 'وسيلة مؤرشفة',
        'sort_order' => 6,
        'is_active' => false,
    ]);

    $saleId = $this->postJson(route('pos.instant-sales.store'), [
        'client_uuid' => (string) Str::uuid(),
        'type' => 'instant_sale',
        'items' => [
            ['product_id' => $this->exchangeProduct->id, 'quantity' => 1], // 150
            ['product_id' => $this->product->id, 'quantity' => 2],         // 200
        ],
        'tenders' => ['cash' => 350],
    ])->assertOk()->json('order.id');

    $order = Order::query()->with('items')->findOrFail($saleId);
    $expensiveItemId = $order->items->firstWhere('product_id', $this->exchangeProduct->id)->id;
    $cheapItemId = $order->items->firstWhere('product_id', $this->product->id)->id;

    // 1) net < 0 exchange: refund_method = 'dine_wallet' (not allowed on instant_sale) must succeed!
    // Return 150, take 100 -> net = -50 refunded in dine_wallet.
    $res1 = $this->postJson(route('pos.instant-returns.store'), [
        'order_id' => $order->id,
        'items' => [['order_item_id' => $expensiveItemId, 'quantity' => 1]],
        'exchange' => [
            'client_uuid' => (string) Str::uuid(),
            'type' => 'instant_sale',
            'items' => [['product_id' => $this->product->id, 'quantity' => 1]],
        ],
        'tenders' => [],
        'refund_method' => 'dine_wallet',
    ])->assertOk();

    $exchangeOrder1Id = $res1->json('exchange_order.id');
    expect((float) $res1->json('net'))->toBe(-50.0)
        ->and(Refund::query()->where('order_return_id', $res1->json('return.id'))->sole()->method)->toBe('dine_wallet')
        ->and(Payment::query()->where('order_id', $exchangeOrder1Id)->sole()->method)->toBe('dine_wallet');

    // 2) net > 0 exchange: disallowed/archived/unknown extra tenders must be rejected with 422
    $this->postJson(route('pos.instant-returns.store'), [
        'order_id' => $order->id,
        'items' => [['order_item_id' => $cheapItemId, 'quantity' => 1]],
        'exchange' => [
            'client_uuid' => (string) Str::uuid(),
            'type' => 'instant_sale',
            'items' => [['product_id' => $this->exchangeProduct->id, 'quantity' => 1]],
        ],
        'tenders' => ['dine_wallet' => 50],
    ])->assertStatus(422)->assertJsonValidationErrors('tenders.dine_wallet');

    $this->postJson(route('pos.instant-returns.store'), [
        'order_id' => $order->id,
        'items' => [['order_item_id' => $cheapItemId, 'quantity' => 1]],
        'exchange' => [
            'client_uuid' => (string) Str::uuid(),
            'type' => 'instant_sale',
            'items' => [['product_id' => $this->exchangeProduct->id, 'quantity' => 1]],
        ],
        'tenders' => ['archived_pay' => 50],
    ])->assertStatus(422)->assertJsonValidationErrors('tenders.archived_pay');

    $this->postJson(route('pos.instant-returns.store'), [
        'order_id' => $order->id,
        'items' => [['order_item_id' => $cheapItemId, 'quantity' => 1]],
        'exchange' => [
            'client_uuid' => (string) Str::uuid(),
            'type' => 'instant_sale',
            'items' => [['product_id' => $this->exchangeProduct->id, 'quantity' => 1]],
        ],
        'tenders' => ['unknown_pay' => 50],
    ])->assertStatus(422)->assertJsonValidationErrors('tenders.unknown_pay');

    // 3) net > 0 exchange with allowed custom tender ('instapay') succeeds
    $res2 = $this->postJson(route('pos.instant-returns.store'), [
        'order_id' => $order->id,
        'items' => [['order_item_id' => $cheapItemId, 'quantity' => 1]], // 100
        'exchange' => [
            'client_uuid' => (string) Str::uuid(),
            'type' => 'instant_sale',
            'items' => [['product_id' => $this->exchangeProduct->id, 'quantity' => 1]], // 150
        ],
        'tenders' => ['instapay' => 50],
    ])->assertOk();

    $exchangeOrder2Id = $res2->json('exchange_order.id');
    expect((float) $res2->json('net'))->toBe(50.0)
        ->and((float) Payment::query()->where('order_id', $exchangeOrder2Id)->where('method', 'instapay')->value('amount'))->toBe(50.0)
        ->and((float) Payment::query()->where('order_id', $exchangeOrder2Id)->where('method', 'cash')->value('amount'))->toBe(100.0);

    // 4) Direct service call: net > 0 with refundMethod = 'dine_wallet' (disallowed on instant_sale) and allowed tender 'instapay' succeeds,
    // while disallowed tender 'dine_wallet' still fails.
    expect(fn () => app(InstantReturnService::class)->process(
        order: $order->fresh(),
        lines: [['order_item_id' => $cheapItemId, 'quantity' => 1]],
        reason: 'استبدال غير متاح',
        shiftId: $this->shift->id,
        userId: $this->user->id,
        tenders: ['dine_wallet' => 50],
        exchange: [
            'client_uuid' => (string) Str::uuid(),
            'type' => 'instant_sale',
            'items' => [['product_id' => $this->exchangeProduct->id, 'quantity' => 1]],
        ],
        refundMethod: 'dine_wallet',
    ))->toThrow(OrderException::class);

    $serviceResult = app(InstantReturnService::class)->process(
        order: $order->fresh(),
        lines: [['order_item_id' => $cheapItemId, 'quantity' => 1]],
        reason: 'استبدال',
        shiftId: $this->shift->id,
        userId: $this->user->id,
        tenders: ['instapay' => 50],
        exchange: [
            'client_uuid' => (string) Str::uuid(),
            'type' => 'instant_sale',
            'items' => [['product_id' => $this->exchangeProduct->id, 'quantity' => 1]],
        ],
        refundMethod: 'dine_wallet',
    );

    expect((float) $serviceResult['net'])->toBe(50.0)
        ->and((float) Payment::query()->where('order_id', $serviceResult['exchange']->order->id)->where('method', 'dine_wallet')->value('amount'))->toBe(100.0)
        ->and((float) Payment::query()->where('order_id', $serviceResult['exchange']->order->id)->where('method', 'instapay')->value('amount'))->toBe(50.0);
});

it('displays configured Arabic labels on admin return detail and table views even after archiving or renaming', function () {
    $method = PaymentMethod::query()->create([
        'code' => 'orange_cash',
        'label' => 'أورانج كاش',
        'sort_order' => 4,
        'is_active' => true,
    ]);

    $order = SafetyNet::open($this->shift, $this->user, 'takeaway');
    SafetyNet::save($order, [[$this->product, 2]]);
    $completed = app(OrderService::class)->completeOrder($order->id, ['cash' => 200]);

    $orderReturn = app(OrderReturnService::class)->processReturn(
        order: $completed->fresh(),
        returnItems: [['order_item_id' => $completed->items()->value('id'), 'quantity' => 1]],
        reason: 'استرجاع برقم مخصص',
        refundDistribution: [['method' => 'orange_cash', 'amount' => 100]],
        shiftId: $this->shift->id,
    );

    livewire(ViewOrderReturn::class, ['record' => $orderReturn->getRouteKey()])
        ->assertSuccessful()
        ->assertSee('أورانج كاش');

    livewire(CurrentShiftReturnsTable::class)
        ->assertOk()
        ->assertSee('أورانج كاش');

    livewire(ReturnLinesTable::class, ['pageFilters' => ['filterType' => 'shifts', 'shifts' => [$this->shift->id]]])
        ->assertOk()
        ->assertSee('أورانج كاش');

    // Archive the method: historical return still displays its Arabic label
    $method->update(['is_active' => false]);

    livewire(ViewOrderReturn::class, ['record' => $orderReturn->getRouteKey()])
        ->assertSuccessful()
        ->assertSee('أورانج كاش');

    livewire(CurrentShiftReturnsTable::class)
        ->assertOk()
        ->assertSee('أورانج كاش');

    livewire(ReturnLinesTable::class, ['pageFilters' => ['filterType' => 'shifts', 'shifts' => [$this->shift->id]]])
        ->assertOk()
        ->assertSee('أورانج كاش');

    // Rename the method: historical return renders cleanly with the configured label
    $method->update(['label' => 'أورانج ماني']);

    livewire(ViewOrderReturn::class, ['record' => $orderReturn->getRouteKey()])
        ->assertSuccessful()
        ->assertSee('أورانج ماني');

    livewire(CurrentShiftReturnsTable::class)
        ->assertOk()
        ->assertSee('أورانج ماني');
});

it('provides active payment methods ignoring order types and excluding archived methods to POS for returns', function () {
    $dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();

    $dineInOnly = PaymentMethod::query()->create([
        'code' => 'dine_wallet',
        'label' => 'محفظة صالة',
        'sort_order' => 4,
        'is_active' => true,
    ]);
    $dineInOnly->orderTypes()->sync([$dineIn->id]);

    PaymentMethod::query()->create([
        'code' => 'archived_wallet',
        'label' => 'محفظة مؤرشفة',
        'sort_order' => 5,
        'is_active' => false,
    ]);

    $this->get(route('orders.index'))
        ->assertOk()
        ->assertInertia(function (AssertableInertia $page) {
            $methods = $page->toArray()['props']['paymentMethods'] ?? [];
            $codes = array_column($methods, 'code');

            expect($codes)->toContain('cash', 'card', 'dine_wallet')
                ->not->toContain('archived_wallet');
        });
});
