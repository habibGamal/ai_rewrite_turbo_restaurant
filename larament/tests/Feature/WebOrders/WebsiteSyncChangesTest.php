<?php

/*
 * Batch 5 of the web ↔ POS fixes: returns (spec bug 4), cash-order edits after
 * accept (ADR 0001) and the catalog push (ADR 0003) go to the website through
 * the sync queue (ADR 0002).
 */

use App\Core\Events\OrderReturned;
use App\Enums\ReturnStatus;
use App\Enums\SettingKey;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Modules\Module;
use App\Modules\WebOrders\Models\WebsiteSyncItem;
use App\Modules\WebOrders\Services\WebApiService;
use App\Modules\WebOrders\Services\WebsiteSyncQueue;
use App\Services\FeatureService;
use App\Services\Orders\OrderService;
use App\Services\SettingsService;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\SafetyNet;

function placeChangesTestOrder(object $test, string $number, string $paymentMethod = 'cash'): Order
{
    app(WebApiService::class)->placeOrder([
        'user' => ['name' => 'Web Guest', 'phone' => '01011112222', 'area' => 'Nasr City', 'address' => '12 Street'],
        'order' => [
            'type' => 'web_delivery', 'shiftId' => $test->shift->id, 'orderNumber' => $number,
            'subTotal' => 80, 'tax' => 0, 'service' => 0, 'discount' => 0, 'total' => 80,
            'webPreferences' => ['payment_method' => $paymentMethod],
            'items' => [['quantity' => 1, 'notes' => '', 'posRefObj' => [['productRef' => 'BURGER', 'quantity' => 1]]]],
        ],
    ]);

    return Order::query()->where('order_number', $number)->firstOrFail();
}

function makeTestReturn(object $test, Order $order, float $amount, bool $withLine): OrderReturn
{
    $return = OrderReturn::query()->create([
        'order_id' => $order->id, 'user_id' => $test->user->id, 'shift_id' => $test->shift->id,
        'total_refund' => $amount, 'reason' => 'test', 'reverse_stock' => $withLine,
    ]);

    if ($withLine) {
        OrderReturnItem::query()->create([
            'order_return_id' => $return->id, 'order_item_id' => $order->items()->first()->id,
            'quantity' => 1, 'refund_amount' => $amount, 'restocked' => true,
        ]);
    }

    return $return;
}

beforeEach(function () {
    ['user' => $this->user, 'shift' => $this->shift] = SafetyNet::till();
    app(SettingsService::class)->set(SettingKey::WEBSITE_URL->value, 'https://site.test');
    app(SettingsService::class)->set(SettingKey::WEBSITE_INTEGRATION_TOKEN->value, 'site-integration-token-123456');
    $this->burger = SafetyNet::product(price: 80, cost: 30, stock: 20, attributes: ['product_ref' => 'BURGER']);
    app(FeatureService::class)->enableModule(Module::WEB_ORDERS);
    Cache::forget(WebsiteSyncQueue::PAUSE_CACHE_KEY);
    Http::fake(['*' => Http::response(['message' => 'ok'])]);
});

it('sends a full return of a web order to /api/order-return as full', function () {
    $order = placeChangesTestOrder($this, 'ORD-RET-1');
    $order->update(['return_status' => ReturnStatus::FULL_RETURN]);
    $return = makeTestReturn($this, $order, 80, withLine: true);

    OrderReturned::dispatch($return, $order->fresh());
    app(WebsiteSyncQueue::class)->sendDue();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/order-return')
        && $request['orderNumber'] === 'ORD-RET-1'
        && $request['type'] === 'full'
        && (float) $request['refundAmount'] === 80.0
        && $request['lines'][0]['productRef'] === 'BURGER'
        && $request['returnId'] !== '');
    expect(WebsiteSyncItem::query()->where('kind', WebsiteSyncItem::KIND_RETURN)->value('state'))->toBe(WebsiteSyncItem::STATE_SENT);
});

it('sends a partial return as partial', function () {
    $order = placeChangesTestOrder($this, 'ORD-RET-2');
    $order->update(['return_status' => ReturnStatus::PARTIAL_RETURN]);
    $return = makeTestReturn($this, $order, 30, withLine: false);

    OrderReturned::dispatch($return, $order->fresh());
    app(WebsiteSyncQueue::class)->sendDue();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/order-return')
        && $request['type'] === 'partial' && (float) $request['refundAmount'] === 30.0);
});

it('sends the new totals once when the cashier gives a discount on an accepted cash web order', function () {
    $order = placeChangesTestOrder($this, 'ORD-EDIT-1');
    app(WebApiService::class)->acceptOrder($order->id);

    app(OrderService::class)->applyDiscount($order->id, 10, 'value');
    app(WebsiteSyncQueue::class)->sendDue();

    $updates = WebsiteSyncItem::query()->where('kind', WebsiteSyncItem::KIND_UPDATE)->get();
    expect($updates)->toHaveCount(1)
        ->and((float) $updates->first()->payload['total'])->toBe(70.0)
        ->and((float) $updates->first()->payload['discount'])->toBe(10.0)
        ->and($updates->first()->payload['lines'][0]['productRef'])->toBe('BURGER');
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/order-update')
        && (float) $request['total'] === 70.0);
});

it('sends nothing for a web order that is not accepted yet', function () {
    $order = placeChangesTestOrder($this, 'ORD-EDIT-2');
    $order->update(['total' => 75]);

    expect(WebsiteSyncItem::query()->where('kind', WebsiteSyncItem::KIND_UPDATE)->count())->toBe(0);
});

it('pushes a price or on/off change of a product to /api/pos-catalog from the products-source POS', function () {
    app(SettingsService::class)->set(SettingKey::NODE_TYPE->value, 'master');

    $this->burger->update(['price' => 95]);
    $this->burger->update(['is_active' => false]);
    app(WebsiteSyncQueue::class)->sendDue();

    $items = WebsiteSyncItem::query()->where('kind', WebsiteSyncItem::KIND_CATALOG)->orderBy('id')->get();
    expect($items)->toHaveCount(2)
        ->and($items[0]->payload['items'][0])->toBe(['productRef' => 'BURGER', 'price' => 95])
        ->and($items[1]->payload['items'][0])->toBe(['productRef' => 'BURGER', 'isActive' => false]);
    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/pos-catalog'));
});

it('never pushes the catalog from a branch POS or without a website token', function () {
    app(SettingsService::class)->set(SettingKey::NODE_TYPE->value, 'slave');
    $this->burger->update(['price' => 95]);

    app(SettingsService::class)->set(SettingKey::NODE_TYPE->value, 'independent');
    app(SettingsService::class)->set(SettingKey::WEBSITE_INTEGRATION_TOKEN->value, '');
    $this->burger->update(['price' => 96]);

    $this->burger->update(['name' => 'Big burger']);

    expect(WebsiteSyncItem::query()->where('kind', WebsiteSyncItem::KIND_CATALOG)->count())->toBe(0);
});
