<?php

/*
 * ADR 0002: updates the POS owes the website go through a queue. The cashier's
 * change always commits; each send reads the current URL and token; a wrong
 * URL or token pauses the queue; saving the settings resumes it.
 */

use App\Core\Contracts\WebsiteLink;
use App\Enums\OrderStatus;
use App\Enums\SettingKey;
use App\Models\Order;
use App\Modules\WebOrders\Models\WebsiteSyncItem;
use App\Modules\WebOrders\Services\WebApiService;
use App\Modules\WebOrders\Services\WebsiteSyncQueue;
use App\Services\Orders\OrderService;
use App\Services\SettingsService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\Support\SafetyNet;

function syncQueue(): WebsiteSyncQueue
{
    return app(WebsiteSyncQueue::class);
}

function placeSyncTestOrder(object $test, string $number = 'ORD-SYNC', string $paymentMethod = 'cash'): Order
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

beforeEach(function () {
    ['user' => $this->user, 'shift' => $this->shift] = SafetyNet::till();
    app(SettingsService::class)->set(SettingKey::WEBSITE_URL->value, 'https://site.test');
    app(SettingsService::class)->set(SettingKey::WEBSITE_INTEGRATION_TOKEN->value, 'site-integration-token-123456');
    SafetyNet::product(price: 80, cost: 30, stock: 20, attributes: ['product_ref' => 'BURGER']);
    Cache::forget(WebsiteSyncQueue::PAUSE_CACHE_KEY);
});

it('commits the status on the POS even when the website is down, then catches up', function () {
    $siteUp = false;
    Http::fake(function () use (&$siteUp) {
        return $siteUp ? Http::response(['message' => 'ok']) : Http::response('down', 503);
    });
    $order = placeSyncTestOrder($this);

    app(WebApiService::class)->acceptOrder($order->id);
    syncQueue()->sendDue();

    $item = WebsiteSyncItem::sole();
    expect($order->fresh()->status)->toBe(OrderStatus::PROCESSING)
        ->and($item->state)->toBe(WebsiteSyncItem::STATE_PENDING)
        ->and($item->attempts)->toBe(1)
        ->and($item->next_attempt_at->diffInSeconds(now(), true))->toBeGreaterThan(50);

    $siteUp = true;
    $this->travel(2)->minutes();
    syncQueue()->sendDue();

    expect($item->fresh()->state)->toBe(WebsiteSyncItem::STATE_SENT);
});

it('retries after 1, 5 and 15 minutes then hourly, and gives up after 24 hours', function () {
    $this->freezeTime();
    Http::fake(['*' => Http::response('down', 500)]);
    $order = placeSyncTestOrder($this);
    app(WebApiService::class)->acceptOrder($order->id);
    $item = WebsiteSyncItem::sole();

    $expected = [60, 300, 900, 3600];
    foreach ($expected as $seconds) {
        syncQueue()->sendDue();
        $item->refresh();
        expect(now()->diffInSeconds($item->next_attempt_at))->toBeGreaterThan($seconds - 1.5)->toBeLessThan($seconds + 1.5);
        $this->travelTo($item->next_attempt_at);
    }

    $this->travelTo($item->created_at->copy()->addHours(23)->addMinutes(30));
    syncQueue()->sendDue();

    expect($item->fresh()->state)->toBe(WebsiteSyncItem::STATE_FAILED)
        ->and($item->fresh()->last_error)->toBe(WebsiteSyncQueue::GAVE_UP_MESSAGE);
});

it('sends the updates of one order in order', function () {
    Http::fake(['*' => Http::response(['message' => 'ok'])]);
    $order = placeSyncTestOrder($this);

    app(WebApiService::class)->acceptOrder($order->id);
    app(WebApiService::class)->outForDelivery($order->id);
    syncQueue()->sendDue();

    $statuses = collect(Http::recorded())->map(fn (array $pair) => $pair[0]['status'])->all();
    expect($statuses)->toBe(['processing', 'out_for_delivery']);
});

it('pauses the whole queue on a wrong token without using up retries, and resumes after settings are saved', function () {
    $tokenOk = false;
    Http::fake(function () use (&$tokenOk) {
        return $tokenOk ? Http::response(['message' => 'ok']) : Http::response(['message' => 'Unauthorized'], 401);
    });
    $order = placeSyncTestOrder($this);
    app(WebApiService::class)->acceptOrder($order->id);

    syncQueue()->sendDue();

    $item = WebsiteSyncItem::sole();
    expect(syncQueue()->isPaused())->toBeTrue()
        ->and(syncQueue()->pausedReason())->toBe('رمز الربط غير صحيح.')
        ->and($item->attempts)->toBe(0)
        ->and($item->state)->toBe(WebsiteSyncItem::STATE_PENDING);

    // Paused: nothing is sent until the settings are saved.
    $tokenOk = true;
    expect(syncQueue()->sendDue())->toBe(0);

    app(WebsiteLink::class)->settingsSaved();
    syncQueue()->sendDue();

    expect(syncQueue()->isPaused())->toBeFalse()
        ->and($item->fresh()->state)->toBe(WebsiteSyncItem::STATE_SENT);
});

it('reads the current website URL at every send, so fixing a typo redirects what is waiting', function () {
    app(SettingsService::class)->set(SettingKey::WEBSITE_URL->value, 'https://turbo-tenat.test');
    Http::fake([
        'turbo-tenat.test/*' => fn () => throw new ConnectionException('cURL error 6: Could not resolve host: turbo-tenat.test'),
        'site.test/*' => Http::response(['message' => 'ok']),
    ]);
    $order = placeSyncTestOrder($this);
    app(WebApiService::class)->acceptOrder($order->id);

    syncQueue()->sendDue();
    expect(syncQueue()->isPaused())->toBeTrue();

    app(SettingsService::class)->set(SettingKey::WEBSITE_URL->value, 'https://site.test');
    app(WebsiteLink::class)->settingsSaved();
    syncQueue()->sendDue();

    expect(WebsiteSyncItem::sole()->state)->toBe(WebsiteSyncItem::STATE_SENT);
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://site.test/api/order-status');
});

it('marks an update failed, without pausing, when the website rejects it', function () {
    Http::fake(['*' => Http::response(['message' => 'الطلب غير موجود'], 404)]);
    $order = placeSyncTestOrder($this);
    app(WebApiService::class)->acceptOrder($order->id);

    syncQueue()->sendDue();

    expect(syncQueue()->isPaused())->toBeFalse()
        ->and(WebsiteSyncItem::sole()->state)->toBe(WebsiteSyncItem::STATE_FAILED)
        ->and(WebsiteSyncItem::sole()->last_error)->toContain('الطلب غير موجود');
});

it('treats a non-JSON 404 as a wrong website URL and pauses', function () {
    Http::fake(['*' => Http::response('<html>Not Found</html>', 404)]);
    $order = placeSyncTestOrder($this);
    app(WebApiService::class)->acceptOrder($order->id);

    syncQueue()->sendDue();

    expect(syncQueue()->isPaused())->toBeTrue();
});

describe('connection test («اختبار الاتصال»)', function () {
    it('accepts a reachable website with a valid token', function () {
        Http::fake(['*' => Http::response(['message' => 'الطلب غير موجود'], 404)]);

        expect(app(WebsiteLink::class)->verify('https://site.test', 'good-token-1234567890'))->toBeNull();
    });

    it('reports a wrong token', function () {
        Http::fake(['*' => Http::response(['message' => 'Unauthorized'], 401)]);

        expect(app(WebsiteLink::class)->verify('https://site.test', 'bad'))->toBe(WebsiteLink::BAD_TOKEN);
    });

    it('reports an unreachable website', function () {
        Http::fake(['*' => fn () => throw new ConnectionException('cURL error 6: Could not resolve host')]);

        expect(app(WebsiteLink::class)->verify('https://turbo-tenat.test', 'x'))->toBe(WebsiteLink::UNREACHABLE);
    });
});

describe('card-paid web orders (ADR 0001)', function () {
    it('refuses a discount on a web order paid by card', function () {
        Http::fake(['*' => Http::response(['message' => 'ok'])]);
        $order = placeSyncTestOrder($this, 'ORD-CARD', 'card');
        app(WebApiService::class)->acceptOrder($order->id);

        expect(fn () => app(WebApiService::class)->applyDiscount($order->id, 10, 'value'))
            ->toThrow(Exception::class, OrderService::PAID_ONLINE_LOCKED);
        expect(fn () => app(OrderService::class)->applyDiscount($order->id, 10, 'value'))
            ->toThrow(Exception::class, OrderService::PAID_ONLINE_LOCKED);
    });

    it('still allows a discount on a cash web order', function () {
        Http::fake(['*' => Http::response(['message' => 'ok'])]);
        $order = placeSyncTestOrder($this, 'ORD-CASH', 'cash');
        app(WebApiService::class)->acceptOrder($order->id);

        $updated = app(WebApiService::class)->applyDiscount($order->id, 10, 'value');

        expect((float) $updated->discount)->toBe(10.0);
    });
});

it('re-tests a paused queue every 15 minutes and resumes by itself when the website answers again', function () {
    $reachable = false;
    Http::fake(function () use (&$reachable) {
        if (! $reachable) {
            throw new ConnectionException('cURL error 6: Could not resolve host: site.test');
        }

        return Http::response(['message' => 'الطلب غير موجود'], 404);
    });
    $order = placeSyncTestOrder($this);
    app(WebApiService::class)->acceptOrder($order->id);

    syncQueue()->sendDue();
    expect(syncQueue()->isPaused())->toBeTrue();

    $reachable = true;
    $this->travel(5)->minutes();
    syncQueue()->sendDue();
    expect(syncQueue()->isPaused())->toBeTrue(); // not re-tested before 15 minutes

    $this->travel(11)->minutes();
    syncQueue()->sendDue();
    expect(syncQueue()->isPaused())->toBeFalse()
        ->and(WebsiteSyncItem::sole()->state)->toBe(WebsiteSyncItem::STATE_FAILED); // the fake answers 404 JSON for the order itself
});

it('counts the website validation answer for the made-up probe order (JSON 422) as connected', function () {
    Http::fake(['*' => Http::response(['message' => 'رقم الطلب غير موجود', 'errors' => ['orderNumber' => ['رقم الطلب غير موجود']]], 422)]);

    expect(app(WebsiteLink::class)->verify('https://site.test', 'site-integration-token-123456'))->toBeNull();
});
