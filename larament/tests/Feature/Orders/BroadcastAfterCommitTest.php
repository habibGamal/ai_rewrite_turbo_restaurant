<?php

use App\Core\Events\OrderCancelled;
use App\Core\Events\OrderCompleted;
use App\Enums\OrderStatus;
use App\Events\Orders\OrderCancelledBroadcast;
use App\Events\Orders\OrderCompletedBroadcast;
use App\Events\Orders\OrderCreatedBroadcast;
use App\Events\Orders\OrderTypeChangedBroadcast;
use App\Events\Orders\PaymentProcessedBroadcast;
use App\Models\Order;
use App\Modules\Restaurant\Events\KitchenTicketUpdated;
use App\Modules\WebOrders\Events\WebOrderReceived;
use App\Modules\WebOrders\Models\WebsiteSyncItem;
use App\Modules\WebOrders\Services\WebApiService;
use App\Modules\WebOrders\Services\WebsiteSyncQueue;
use App\Services\Orders\OrderService;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;

beforeEach(function () {
    config(['broadcasting.default' => 'null']);
});

it('defers every order broadcast event until the transaction commits', function (string $event) {
    expect(is_subclass_of($event, ShouldDispatchAfterCommit::class))->toBeTrue();
})->with([
    OrderCreatedBroadcast::class,
    OrderCompletedBroadcast::class,
    OrderCancelledBroadcast::class,
    PaymentProcessedBroadcast::class,
    WebOrderReceived::class,
    OrderTypeChangedBroadcast::class,
    KitchenTicketUpdated::class,
]);

it('delivers OrderCreatedBroadcast only after commit and never after a rollback', function () {
    $delivered = [];
    Event::listen(OrderCreatedBroadcast::class, function (OrderCreatedBroadcast $event) use (&$delivered): void {
        $delivered[] = $event->order->id;
    });

    $order = Order::factory()->create();

    DB::transaction(function () use ($order, &$delivered): void {
        OrderCreatedBroadcast::dispatch($order);
        expect($delivered)->toBe([]);
    });
    expect($delivered)->toBe([$order->id]);

    $delivered = [];
    try {
        DB::transaction(function () use ($order): void {
            OrderCreatedBroadcast::dispatch($order);
            throw new RuntimeException('boom');
        });
    } catch (RuntimeException) {
        // rolled back on purpose
    }
    expect($delivered)->toBe([]);
});

it('does not announce a cancellation that is rolled back by the caller', function () {
    Http::fake();
    $delivered = 0;
    Event::listen(OrderCancelledBroadcast::class, function () use (&$delivered): void {
        $delivered++;
    });

    $order = Order::factory()->create([
        'status' => OrderStatus::PROCESSING,
        'type' => 'takeaway',
        'dine_table_number' => null,
    ]);

    try {
        DB::transaction(function () use ($order): void {
            app(OrderService::class)->cancelOrder($order->id);
            throw new RuntimeException('caller failed after cancelling');
        });
    } catch (RuntimeException) {
        // rolled back on purpose
    }

    expect($delivered)->toBe(0)
        ->and($order->fresh()->status)->toBe(OrderStatus::PROCESSING);

    app(OrderService::class)->cancelOrder($order->id);

    expect($delivered)->toBe(1)
        ->and($order->fresh()->status)->toBe(OrderStatus::CANCELLED);
});

// ADR 0002: the cashier's change always commits on the POS; the website update is
// queued (website_sync_items) and sent by WebsiteSyncQueue::sendDue().
it('accepts a web order and queues the website update', function () {
    Http::fake();
    $order = Order::factory()->create([
        'status' => OrderStatus::PENDING,
        'type' => 'web_delivery',
    ]);

    app(WebApiService::class)->acceptOrder($order->id);

    expect($order->fresh()->status)->toBe(OrderStatus::PROCESSING)
        ->and(WebsiteSyncItem::where('order_id', $order->id)->value('state'))->toBe(WebsiteSyncItem::STATE_PENDING);

    app(WebsiteSyncQueue::class)->sendDue();

    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/api/order-status')
        && $request['status'] === OrderStatus::PROCESSING->value);
    expect(WebsiteSyncItem::where('order_id', $order->id)->value('state'))->toBe(WebsiteSyncItem::STATE_SENT);
});

it('keeps a web order status change when the website is down and leaves the update waiting', function (string $method, OrderStatus $from, OrderStatus $to) {
    Http::fake(['*' => Http::response('down', 500)]);
    $order = Order::factory()->create([
        'status' => $from,
        'type' => 'web_delivery',
    ]);

    app(WebApiService::class)->{$method}($order->id);
    app(WebsiteSyncQueue::class)->sendDue();

    expect($order->fresh()->status)->toBe($to)
        ->and(WebsiteSyncItem::where('order_id', $order->id)->value('state'))->toBe(WebsiteSyncItem::STATE_PENDING);
})->with([
    'accept' => ['acceptOrder', OrderStatus::PENDING, OrderStatus::PROCESSING],
    'reject' => ['rejectOrder', OrderStatus::PENDING, OrderStatus::CANCELLED],
    'out for delivery' => ['outForDelivery', OrderStatus::PROCESSING, OrderStatus::OUT_FOR_DELIVERY],
    'complete' => ['completeOrder', OrderStatus::OUT_FOR_DELIVERY, OrderStatus::COMPLETED],
]);

it('tells the website without firing the cancel or complete event twice', function (string $method, OrderStatus $already, string $event) {
    Http::fake();
    Event::fake([$event]);
    $order = Order::factory()->create(['status' => $already, 'type' => 'web_delivery']);

    app(WebApiService::class)->{$method}($order->id);
    app(WebsiteSyncQueue::class)->sendDue();

    Event::assertNotDispatched($event);
    Http::assertSent(fn ($request): bool => str_ends_with($request->url(), '/api/order-status')
        && $request['status'] === $already->value);
})->with([
    'reject after POS cancel' => ['rejectOrder', OrderStatus::CANCELLED, OrderCancelled::class],
    'complete after POS complete' => ['completeOrder', OrderStatus::COMPLETED, OrderCompleted::class],
]);
