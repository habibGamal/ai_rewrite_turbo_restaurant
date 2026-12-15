<?php

/*
 * Failed web order actions must surface as validation-style errors (session
 * "errors" bag, key "error") so Inertia fires onError. A flash "error" key is
 * never shared with Inertia and made the cashier UI show a false success.
 */

use App\Enums\OrderStatus;
use App\Enums\SettingKey;
use App\Exceptions\OrderException;
use App\Models\Order;
use App\Services\Orders\OrderService;
use App\Services\SettingsService;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Tests\Support\SafetyNet;

beforeEach(function () {
    ['user' => $this->user, 'shift' => $this->shift] = SafetyNet::till();
    config(['app.web_api_key' => 'errors-key']);
    app(SettingsService::class)->set(SettingKey::WEBSITE_URL->value, 'https://site.test');
    Http::fake(fn () => Http::response(['ok' => true]));

    SafetyNet::product(price: 80, cost: 30, stock: 20, attributes: ['product_ref' => 'BURGER']);

    $this->withHeaders(['X-Api-Key' => 'errors-key'])->postJson('/api/web-orders/place-order', [
        'user' => ['name' => 'Web Guest', 'phone' => '01011112222', 'area' => 'Nasr City', 'address' => '12 Street'],
        'order' => [
            'type' => 'web_delivery',
            'shiftId' => $this->shift->id,
            'orderNumber' => 'W-2001',
            'subTotal' => 80,
            'tax' => 0,
            'service' => 0,
            'discount' => 0,
            'total' => 80,
            'items' => [['quantity' => 1, 'posRefObj' => [['productRef' => 'BURGER', 'quantity' => 1]]]],
        ],
    ])->assertOk();

    $this->order = Order::sole();
    $this->actingAs($this->user);
});

it('reports a failed completion as an error, not a success', function () {
    $this->post(route('web-orders.accept', $this->order))->assertRedirect();
    $this->post(route('web-orders.reject', $this->order))->assertRedirect();
    expect($this->order->fresh()->status)->toBe(OrderStatus::CANCELLED);

    Exceptions::fake();

    $response = $this->post(route('web-orders.complete', $this->order), ['cash' => 80]);

    // The full exception (with stack trace) reaches laravel.log.
    Exceptions::assertReported(OrderException::class);

    $response->assertRedirect()
        ->assertSessionHasErrors('error')
        ->assertSessionMissing('success')
        ->assertSessionMissing('error');
    expect(session('errors')->get('error')[0])->toContain('فشل في إكمال الطلب')
        ->and($this->order->fresh()->status)->toBe(OrderStatus::CANCELLED);
});

it('reports a failed rejection as an error, not a success', function () {
    $this->post(route('web-orders.accept', $this->order))->assertRedirect();
    $this->mock(OrderService::class, function ($mock) {
        $mock->shouldReceive('cancelOrder')->andThrow(new OrderException('لا يمكن إلغاء طلب عليه مرتجعات'));
    });

    Exceptions::fake();

    $response = $this->post(route('web-orders.reject', $this->order));

    Exceptions::assertReported(fn (OrderException $e): bool => $e->getMessage() === 'لا يمكن إلغاء طلب عليه مرتجعات');

    $response->assertRedirect()
        ->assertSessionHasErrors('error')
        ->assertSessionMissing('success');
    expect(session('errors')->get('error')[0])->toContain('لا يمكن إلغاء طلب عليه مرتجعات')
        ->and($this->order->fresh()->status)->toBe(OrderStatus::PROCESSING);
});
