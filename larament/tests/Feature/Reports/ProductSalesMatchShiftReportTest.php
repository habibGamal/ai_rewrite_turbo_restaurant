<?php

use App\Enums\OrderStatus;
use App\Filament\Widgets\ProductsSalesStatsWidget;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Shift;
use App\Models\User;
use App\Services\ProductsSalesReportService;
use App\Services\Reports\ProductDetailReportService;
use App\Services\ShiftsReportService;
use App\Support\ReportVisibility;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

use function Pest\Laravel\actingAs;
use function Pest\Livewire\livewire;

afterEach(fn () => Carbon::setTestNow());

/**
 * @param  list<array{product: Product, total: float, item_discount?: float}>  $lines
 * @param  array<string, mixed>  $attributes
 */
function reconciledOrder(Shift $shift, array $lines, array $attributes = []): Order
{
    $order = Order::factory()->create([
        'shift_id' => $shift->id,
        'status' => OrderStatus::COMPLETED,
        'sub_total' => array_sum(array_column($lines, 'total')),
        'service' => 0,
        'tax' => 0,
        'discount' => 0,
        'temp_discount_percent' => 0,
        'fees_total' => 0,
        'equipment_total' => 0,
        'created_at' => now(),
        ...$attributes,
    ]);

    foreach ($lines as $line) {
        OrderItem::factory()->create([
            'order_id' => $order->id,
            'product_id' => $line['product']->id,
            'quantity' => 1,
            'price' => $line['total'],
            'cost' => 10,
            'total' => $line['total'],
            'item_discount' => $line['item_discount'] ?? 0,
        ]);
    }

    return $order;
}

it('shows product sales after discount and reconciles them with the shift report', function () {
    Carbon::setTestNow('2026-11-20 15:00:00');
    $shift = Shift::factory()->create(['start_at' => now()->subHours(4), 'end_at' => null, 'closed' => false]);
    $burger = Product::factory()->create(['name' => 'برجر']);
    $fries = Product::factory()->create(['name' => 'بطاطس']);

    // Order-level discount of 20 on 200, plus service, tax and a fee.
    reconciledOrder($shift, [['product' => $burger, 'total' => 150], ['product' => $fries, 'total' => 50]], [
        'discount' => 20, 'service' => 10, 'tax' => 14, 'fees_total' => 5, 'total' => 209, 'profit' => 175,
    ]);
    // Item discount on the burger line only.
    reconciledOrder($shift, [['product' => $burger, 'total' => 100, 'item_discount' => 10], ['product' => $fries, 'total' => 50]], [
        'discount' => 10, 'total' => 140, 'profit' => 120,
    ]);

    $service = app(ProductsSalesReportService::class);
    $rows = $service->getProductsSalesPerformanceQuery('2026-11-20', '2026-11-20')->get()->keyBy('id');

    expect(round((float) $rows[$burger->id]->total_sales, 2))->toBe(225.0)  // 135 + 90
        ->and(round((float) $rows[$fries->id]->total_sales, 2))->toBe(95.0)   // 45 + 50
        ->and(round((float) $rows[$burger->id]->total_profit, 2))->toBe(205.0);

    $summary = $service->getPeriodSummary('2026-11-20', '2026-11-20');
    expect(round($summary['total_sales'], 2))->toBe(320.0)
        ->and(round($summary['total_profit'], 2))->toBe(280.0)
        // Weighted: total profit / total sales, not an average of line margins.
        ->and(round($summary['avg_profit_margin'], 2))->toBe(87.5);

    $shiftSales = (float) app(ShiftsReportService::class)->calculatePeriodStats('2026-11-20', '2026-11-20')['sales'];
    $parts = $service->shiftReportReconciliation('2026-11-20', '2026-11-20', null, $summary['total_sales'], $summary['total_profit']);

    expect($shiftSales)->toBe(349.0)
        ->and($parts['orders_total'])->toBe(349.0)
        ->and($parts['service'])->toBe(10.0)
        ->and($parts['tax'])->toBe(14.0)
        ->and($parts['fees'])->toBe(5.0)
        ->and($parts['other'])->toBe(0.0)
        ->and($parts['orders_profit'])->toBe(295.0)
        ->and($parts['items_profit'])->toBe(280.0)
        ->and($parts['profit_other'])->toBe(0.0);

    $detail = app(ProductDetailReportService::class)->summary($burger->id, '2026-11-20', '2026-11-20', null);
    expect(round($detail['sales'], 2))->toBe(225.0);
});

it('counts an overnight shift on the day it started, like the shift report', function () {
    Carbon::setTestNow('2026-11-10 20:00:00');
    $shift = Shift::factory()->create(['start_at' => now(), 'end_at' => null, 'closed' => false]);
    $product = Product::factory()->create();

    Carbon::setTestNow('2026-11-11 01:00:00');
    reconciledOrder($shift, [['product' => $product, 'total' => 80]], ['total' => 80]);

    $service = app(ProductsSalesReportService::class);

    expect($service->getPeriodSummary('2026-11-10', '2026-11-10')['total_sales'])->toBe(80.0)
        ->and($service->getPeriodSummary('2026-11-11', '2026-11-11')['total_sales'])->toBe(0)
        ->and((float) app(ShiftsReportService::class)->calculatePeriodStats('2026-11-10', '2026-11-10')['sales'])->toBe(80.0);
});

it('shows the shift report total and its parts on the stats widget', function () {
    Carbon::setTestNow('2026-11-20 15:00:00');
    $shift = Shift::factory()->create(['start_at' => now()->subHours(4), 'end_at' => null, 'closed' => false]);
    $product = Product::factory()->create();
    reconciledOrder($shift, [['product' => $product, 'total' => 100]], ['discount' => 10, 'tax' => 13, 'total' => 103]);

    // A report viewer without the profit permission (factory users are admins).
    Permission::firstOrCreate(['name' => ReportVisibility::PROFIT_PERMISSION, 'guard_name' => 'web']);
    Permission::firstOrCreate(['name' => 'view_products_sales_performance_report', 'guard_name' => 'web']);
    $role = Role::firstOrCreate(['name' => 'products_viewer', 'guard_name' => 'web']);
    $role->syncPermissions(['view_products_sales_performance_report']);
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $viewer = User::factory()->create();
    $viewer->syncRoles([$role]);
    actingAs($viewer);

    livewire(ProductsSalesStatsWidget::class, ['pageFilters' => ['filterType' => 'period', 'startDate' => '2026-11-20', 'endDate' => '2026-11-20']])
        ->assertSee('المبيعات في تقرير فترة الشفتات')
        ->assertSee('103.00')
        ->assertSee('مبيعات الأصناف 90.00 + الضريبة 13.00')
        ->assertDontSee('الأرباح في تقرير فترة الشفتات');

    actingAs(User::factory()->create());

    livewire(ProductsSalesStatsWidget::class, ['pageFilters' => ['filterType' => 'period', 'startDate' => '2026-11-20', 'endDate' => '2026-11-20']])
        ->assertSee('الأرباح في تقرير فترة الشفتات');
});
