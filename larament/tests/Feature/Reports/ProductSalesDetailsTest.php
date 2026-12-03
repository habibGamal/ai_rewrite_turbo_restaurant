<?php

use App\Enums\OrderStatus;
use App\Filament\Pages\Reports\ProductSalesDetails;
use App\Filament\Widgets\ProductDetailStatsWidget;
use App\Filament\Widgets\ProductOrdersTableWidget;
use App\Filament\Widgets\ProductsSalesTableWidget;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Shift;
use App\Models\User;
use App\Services\Reports\ProductDetailReportService;
use App\Support\ReportVisibility;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

function productDetailViewer(bool $withProfit): User
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $names = ['access_admin_panel', 'view_products_sales_performance_report'];
    if ($withProfit) {
        $names[] = ReportVisibility::PROFIT_PERMISSION;
    }
    foreach ($names as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }
    $role = Role::firstOrCreate(['name' => 'pd_'.($withProfit ? 'profit' : 'plain'), 'guard_name' => 'web']);
    $role->syncPermissions($names);

    $user = User::factory()->create();
    $user->syncRoles([$role]);

    return $user;
}

function productDetailFixture(): Product
{
    Carbon::setTestNow('2026-11-19 15:00:00');

    $shift = Shift::factory()->create(['start_at' => now()->subHours(5), 'closed' => false]);
    $product = Product::factory()->create(['name' => 'كفتة', 'price' => 100, 'cost' => 40]);

    foreach ([[now()->subHours(3), 2, 'dine_in'], [now()->subDay(), 3, 'takeaway']] as [$at, $qty, $type]) {
        $order = Order::factory()->create([
            'shift_id' => $shift->id,
            'type' => $type,
            'status' => OrderStatus::COMPLETED,
            'created_at' => $at,
        ]);
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $product->id,
            'quantity' => $qty,
            'price' => 100,
            'cost' => 40,
            'total' => 100 * $qty,
        ]);
    }

    // A cancelled order and another product must not count.
    $other = Order::factory()->create(['shift_id' => $shift->id, 'status' => OrderStatus::CANCELLED, 'created_at' => now()]);
    OrderItem::factory()->create(['order_id' => $other->id, 'product_id' => $product->id, 'quantity' => 9, 'price' => 100, 'cost' => 40, 'total' => 900]);

    return $product;
}

afterEach(fn () => Carbon::setTestNow());

it('summarises one product over the period', function () {
    $product = productDetailFixture();
    $service = app(ProductDetailReportService::class);

    $summary = $service->summary($product->id, '2026-11-01', '2026-11-19', null);

    expect($summary['quantity'])->toBe(5.0)
        ->and($summary['sales'])->toBe(500.0)
        ->and($summary['profit'])->toBe(300.0)
        ->and($summary['orders'])->toBe(2)
        ->and($summary['margin'])->toBe(60.0);

    expect($service->dailyTrend($product->id, '2026-11-01', '2026-11-19', null))->toHaveCount(2)
        ->and($service->byOrderType($product->id, '2026-11-01', '2026-11-19', null))->toHaveCount(2)
        ->and($service->byHour($product->id, '2026-11-01', '2026-11-19', null))->not->toBeEmpty();

    // Previous period of the same length has no sales; a shifts scope has no comparison.
    expect($service->previousPeriod($product->id, '2026-11-18', '2026-11-19', null)['sales'])->toBe(0.0)
        ->and($service->previousPeriod($product->id, null, null, [1]))->toBeNull();
});

it('returns nothing for an empty shifts scope', function () {
    $product = productDetailFixture();

    expect(app(ProductDetailReportService::class)->summary($product->id, null, null, [])['sales'])->toBe(0.0);
});

it('opens the product report page with its widgets', function () {
    $product = productDetailFixture();
    actingAs(productDetailViewer(withProfit: true));

    get(ProductSalesDetails::getUrl(['record' => $product->id, 'filterType' => 'period', 'startDate' => '2026-11-01', 'endDate' => '2026-11-19']))
        ->assertOk()
        ->assertSee('تفاصيل أداء المنتج')
        ->assertSee('كفتة');
});

it('hides profit from the product report without view_profit', function () {
    $product = productDetailFixture();
    $props = ['productId' => $product->id, 'startDate' => '2026-11-01', 'endDate' => '2026-11-19', 'filterType' => 'period'];

    actingAs(productDetailViewer(withProfit: false));
    livewire(ProductDetailStatsWidget::class, $props)
        ->assertSee('إجمالي المبيعات')
        ->assertDontSee('إجمالي الربح')
        ->assertDontSee('هامش الربح');
    livewire(ProductOrdersTableWidget::class, $props)->assertDontSee('الربح');

    actingAs(productDetailViewer(withProfit: true));
    livewire(ProductDetailStatsWidget::class, $props)->assertSee('إجمالي الربح');
});

it('forbids the page without the report permission', function () {
    $product = productDetailFixture();
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::firstOrCreate(['name' => 'access_admin_panel', 'guard_name' => 'web']);
    $role = Role::firstOrCreate(['name' => 'pd_none', 'guard_name' => 'web']);
    $role->syncPermissions(['access_admin_panel']);
    $user = User::factory()->create();
    $user->syncRoles([$role]);
    actingAs($user);

    get(ProductSalesDetails::getUrl(['record' => $product->id]))->assertForbidden();
});

it('links a row of the products table to the product report', function () {
    $product = productDetailFixture();
    actingAs(productDetailViewer(withProfit: true));

    livewire(ProductsSalesTableWidget::class, ['pageFilters' => ['startDate' => '2026-11-01', 'endDate' => '2026-11-19']])
        ->assertSee(ProductSalesDetails::getUrl(['record' => $product->id]), escape: false);
});
