<?php

use App\Enums\OrderBehavior;
use App\Models\OrderTypeRow;
use App\Models\User;
use App\Orders\DiscountTypePermissions;
use App\Orders\TabPermissions;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\SafetyNet;

const NOT_ALLOWED_MESSAGE = 'غير مسموح لك بتطبيق خصم على هذا النوع من الطلبات';

function discountPermission(string $code): string
{
    return DiscountTypePermissions::forTypeCode($code);
}

beforeEach(function () {
    ['user' => $this->admin, 'shift' => $this->shift] = SafetyNet::till();
    OrderTypeRow::query()->where('code', 'instant_sale')->update(['is_active' => true]);
    app(DiscountTypePermissions::class)->sync();
    $this->burger = SafetyNet::product(price: 100);

    $this->cashier = User::factory()->cashier()->create();
    foreach (['takeaway', 'dine_in', 'instant_sale'] as $code) {
        $this->cashier->givePermissionTo(Permission::findOrCreate(TabPermissions::forTypeCode($code), 'web'));
    }
    $this->cashier->givePermissionTo(['order.apply_discount', 'order.change_items', 'order.complete']);
    $this->cashier->revokePermissionTo(
        Permission::query()->where('name', 'like', DiscountTypePermissions::TYPE_PREFIX.'%')->pluck('name')->all()
    );
});

it('maps order type codes to permission names and catalogs every type', function () {
    expect(discountPermission('takeaway'))->toBe('order.discount.type.takeaway');

    $catalog = app(DiscountTypePermissions::class)->catalog();

    foreach (OrderTypeRow::all() as $row) {
        expect($catalog)->toHaveKey(discountPermission($row->code));
        expect($catalog[discountPermission($row->code)])->toBe('خصم: '.$row->label);
    }
});

it('needs both the general switch and the type permission', function () {
    expect($this->cashier->canApplyDiscountOn('takeaway'))->toBeFalse();

    $this->cashier->givePermissionTo(discountPermission('takeaway'));
    expect($this->cashier->fresh()->canApplyDiscountOn('takeaway'))->toBeTrue()
        ->and($this->cashier->fresh()->canApplyDiscountOn('dine_in'))->toBeFalse();

    $this->cashier->revokePermissionTo('order.apply_discount');
    expect($this->cashier->fresh()->canApplyDiscountOn('takeaway'))->toBeFalse();
});

it('lets admin and vendor discount on every type', function () {
    expect($this->admin->canApplyDiscountOn('takeaway'))->toBeTrue();

    $vendor = User::factory()->create(['is_vendor' => true]);
    expect($vendor->canApplyDiscountOn('dine_in'))->toBeTrue();
});

it('applies an order-level discount only on an allowed type', function () {
    $order = SafetyNet::open($this->shift, $this->admin);
    SafetyNet::save($order, [[$this->burger, 2]]);

    $this->actingAs($this->cashier)
        ->post(route('orders.applyDiscount', $order), ['discount' => 10, 'discount_type' => 'percent'])
        ->assertForbidden()->assertSee(NOT_ALLOWED_MESSAGE);

    $this->cashier->givePermissionTo(discountPermission('takeaway'));

    $this->actingAs($this->cashier->fresh())
        ->post(route('orders.applyDiscount', $order), ['discount' => 10, 'discount_type' => 'percent'])
        ->assertSessionHasNoErrors();

    expect((float) $order->fresh()->discount)->toBeGreaterThan(0);
});

it('applies a line discount only on an allowed type', function () {
    $order = SafetyNet::open($this->shift, $this->admin);
    $line = [['product_id' => $this->burger->id, 'quantity' => 1, 'price' => 100, 'item_discount' => 20, 'item_discount_type' => 'value']];

    $this->actingAs($this->cashier)
        ->post(route('orders.save', $order), ['items' => $line])
        ->assertForbidden()->assertSee(NOT_ALLOWED_MESSAGE);

    $this->cashier->givePermissionTo(discountPermission('takeaway'));

    $this->actingAs($this->cashier->fresh())
        ->post(route('orders.save', $order), ['items' => $line])
        ->assertSessionHasNoErrors();

    expect((float) $order->items()->first()->item_discount)->toBe(20.0);
});

it('refuses an instant sale with a discount unless the type is allowed', function () {
    $payload = fn () => [
        'client_uuid' => (string) Str::uuid(),
        'type' => 'instant_sale',
        'items' => [['product_id' => $this->burger->id, 'quantity' => 1, 'item_discount' => 50, 'item_discount_type' => 'value']],
        'tenders' => ['cash' => 50],
    ];

    $this->actingAs($this->cashier)
        ->postJson(route('pos.instant-sales.store'), $payload())
        ->assertForbidden()->assertJsonPath('message', NOT_ALLOWED_MESSAGE);

    $this->cashier->givePermissionTo(discountPermission('instant_sale'));

    $this->actingAs($this->cashier->fresh())
        ->postJson(route('pos.instant-sales.store'), $payload())
        ->assertOk();
});

it('refuses changing a discounted order to a type the user cannot discount on', function () {
    $order = SafetyNet::open($this->shift, $this->admin);
    SafetyNet::save($order, [[$this->burger, 2]]);
    $this->cashier->givePermissionTo(discountPermission('takeaway'));
    $this->actingAs($this->cashier->fresh())
        ->post(route('orders.applyDiscount', $order), ['discount' => 10, 'discount_type' => 'percent'])
        ->assertSessionHasNoErrors();

    $this->actingAs($this->cashier->fresh())
        ->post(route('orders.updateType', $order), ['type' => 'dine_in'])
        ->assertSessionHasErrors(['error' => 'لا يمكنك تغيير نوع طلب عليه خصم إلى نوع غير مسموح لك بالخصم عليه']);

    expect($order->fresh()->type)->toBe('takeaway');
});

it('lets an order without a discount change type freely', function () {
    $order = SafetyNet::open($this->shift, $this->admin);
    SafetyNet::save($order, [[$this->burger, 1]]);

    $this->actingAs($this->cashier)
        ->post(route('orders.updateType', $order), ['type' => 'dine_in'])
        ->assertSessionDoesntHaveErrors(['error' => 'لا يمكنك تغيير نوع طلب عليه خصم إلى نوع غير مسموح لك بالخصم عليه']);
});

it('creates the permission for a new order type and grants it to admin and roles with apply_discount', function () {
    $custom = Role::create(['name' => 'discounter', 'guard_name' => 'web']);
    $custom->givePermissionTo('order.apply_discount');
    $other = Role::create(['name' => 'no_discount', 'guard_name' => 'web']);

    OrderTypeRow::query()->create([
        'code' => 'disc_new', 'label' => 'نوع جديد', 'color' => 'info', 'icon' => 'heroicon-o-sparkles',
        'is_active' => true, 'is_system' => false, 'behavior' => OrderBehavior::COUNTER,
    ]);

    $name = discountPermission('disc_new');
    expect(Permission::where('name', $name)->exists())->toBeTrue()
        ->and(Role::findByName('admin', 'web')->hasPermissionTo($name))->toBeTrue()
        ->and($custom->fresh()->hasPermissionTo($name))->toBeTrue()
        ->and($other->fresh()->hasPermissionTo($name))->toBeFalse();
});

it('renames and removes the permission with the order type', function () {
    $row = OrderTypeRow::query()->create([
        'code' => 'disc_tmp', 'label' => 'مؤقت', 'color' => 'info', 'icon' => 'heroicon-o-sparkles',
        'is_active' => true, 'is_system' => false, 'behavior' => OrderBehavior::COUNTER,
    ]);

    $row->update(['code' => 'disc_tmp2']);
    expect(Permission::where('name', discountPermission('disc_tmp2'))->exists())->toBeTrue()
        ->and(Permission::where('name', discountPermission('disc_tmp'))->exists())->toBeFalse();

    $row->delete();
    expect(Permission::where('name', discountPermission('disc_tmp2'))->exists())->toBeFalse();
});

it('seeder grants the type permissions to roles that hold apply_discount and is re-runnable', function () {
    $custom = Role::create(['name' => 'discounter', 'guard_name' => 'web']);
    $custom->givePermissionTo('order.apply_discount');
    Permission::query()->where('name', 'like', DiscountTypePermissions::TYPE_PREFIX.'%')->delete();

    (new RolesAndPermissionsSeeder)->run();

    $names = array_keys(app(DiscountTypePermissions::class)->catalog());
    expect($names)->not->toBeEmpty();
    foreach ($names as $name) {
        expect($custom->fresh()->hasPermissionTo($name))->toBeTrue();
    }

    // A role unticked on the roles screen stays unticked after another run.
    $custom->revokePermissionTo($names[0]);
    (new RolesAndPermissionsSeeder)->run();
    expect($custom->fresh()->hasPermissionTo($names[0]))->toBeFalse();
});

it('the migration grants every type to admin and roles with apply_discount', function () {
    $custom = Role::create(['name' => 'discounter', 'guard_name' => 'web']);
    $custom->givePermissionTo('order.apply_discount');
    $plain = Role::create(['name' => 'no_discount', 'guard_name' => 'web']);
    Permission::query()->where('name', 'like', DiscountTypePermissions::TYPE_PREFIX.'%')->delete();

    $migration = require database_path('migrations/2026_12_15_000001_add_discount_type_permissions.php');
    $migration->up();

    foreach (array_keys(app(DiscountTypePermissions::class)->catalog()) as $name) {
        expect(Role::findByName('admin', 'web')->hasPermissionTo($name))->toBeTrue()
            ->and($custom->fresh()->hasPermissionTo($name))->toBeTrue()
            ->and($plain->fresh()->hasPermissionTo($name))->toBeFalse();
    }
});
