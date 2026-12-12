<?php

/*
 * «محاسبة وإنهاء الطلب» (order.complete) gates every way of finishing an order:
 * normal orders, web orders (and the instant sale). A refused attempt must come
 * back as the validation-style `error` bag so Inertia shows it in the payment window.
 */

use App\Enums\OrderStatus;
use App\Enums\SettingKey;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\User;
use App\Orders\TabPermissions;
use App\Services\SettingsService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Http;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\SafetyNet;

const COMPLETE_REFUSED = 'غير مسموح لك بإنهاء الطلبات';

function completePermissionCashier(array $permissions): User
{
    // No role: the seeded cashier role already holds order.complete.
    $user = User::factory()->create();
    $user->syncRoles([]);
    $tabs = array_keys(app(TabPermissions::class)->catalog());
    foreach ($tabs as $tab) {
        Permission::findOrCreate($tab, 'web');
    }
    $user->givePermissionTo([...$tabs, 'pos.access', 'web_order.manage', ...$permissions]);
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    return $user->fresh();
}

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    ['user' => $this->admin, 'shift' => $this->shift] = SafetyNet::till();
    $this->product = SafetyNet::product(price: 80, cost: 30, stock: 20, attributes: ['product_ref' => 'BURGER']);
});

describe('normal orders', function () {
    beforeEach(function () {
        $this->order = Order::factory()->create([
            'shift_id' => $this->shift->id,
            'user_id' => $this->admin->id,
            'status' => OrderStatus::PROCESSING,
        ]);
        OrderItem::factory()->create([
            'order_id' => $this->order->id,
            'product_id' => $this->product->id,
            'quantity' => 1,
            'price' => 80,
            'cost' => 30,
        ]);
        $this->order->refresh();
    });

    it('refuses a user without order.complete and leaves the order open', function () {
        $this->actingAs(completePermissionCashier([]));

        $this->post(route('orders.complete', $this->order), ['cash' => 80])
            ->assertRedirect()
            ->assertSessionHasErrors(['error' => COMPLETE_REFUSED])
            ->assertSessionMissing('success');

        expect($this->order->fresh()->status)->toBe(OrderStatus::PROCESSING)
            ->and($this->order->payments()->count())->toBe(0);
    });

    it('lets a user with order.complete finish the order', function () {
        $this->actingAs(completePermissionCashier(['order.complete']));

        $this->post(route('orders.complete', $this->order), ['cash' => (float) $this->order->total])
            ->assertSessionHas('success')
            ->assertSessionHasNoErrors();

        expect($this->order->fresh()->status)->toBe(OrderStatus::COMPLETED);
    });
});

describe('web orders', function () {
    beforeEach(function () {
        config(['app.web_api_key' => 'perm-key']);
        app(SettingsService::class)->set(SettingKey::WEBSITE_URL->value, 'https://site.test');
        Http::fake(fn () => Http::response(['ok' => true]));

        $this->withHeaders(['X-Api-Key' => 'perm-key'])->postJson('/api/web-orders/place-order', [
            'user' => ['name' => 'Web Guest', 'phone' => '01011112222', 'area' => 'Nasr City', 'address' => '12 Street'],
            'order' => [
                'type' => 'web_takeaway',
                'shiftId' => $this->shift->id,
                'orderNumber' => 'W-3001',
                'subTotal' => 80,
                'tax' => 0,
                'service' => 0,
                'discount' => 0,
                'total' => 80,
                'items' => [['quantity' => 1, 'posRefObj' => [['productRef' => 'BURGER', 'quantity' => 1]]]],
            ],
        ])->assertOk();

        $this->order = Order::query()->where('web_order_number', 'W-3001')->first() ?? Order::sole();
        $this->actingAs($this->admin);
        $this->post(route('web-orders.accept', $this->order))->assertRedirect();
        $this->order->refresh();
    });

    it('refuses a user without order.complete and leaves the order open', function () {
        $this->actingAs(completePermissionCashier([]));
        $statusBefore = $this->order->status;

        $this->post(route('web-orders.complete', $this->order), ['cash' => 80])
            ->assertRedirect()
            ->assertSessionHasErrors(['error' => COMPLETE_REFUSED])
            ->assertSessionMissing('success');

        expect($this->order->fresh()->status)->toBe($statusBefore)
            ->and($this->order->payments()->count())->toBe(0);
    });

    it('lets a user with order.complete finish the order', function () {
        $this->actingAs(completePermissionCashier(['order.complete']));

        $this->post(route('web-orders.complete', $this->order), ['cash' => 80])
            ->assertSessionHasNoErrors();

        expect($this->order->fresh()->status)->toBe(OrderStatus::COMPLETED);
    });
});
