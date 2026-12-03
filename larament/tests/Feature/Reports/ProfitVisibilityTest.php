<?php

use App\Enums\OptionalFeature;
use App\Enums\OrderStatus;
use App\Exports\ChannelComparisonExport;
use App\Filament\Exports\ProductsSalesTableExporter;
use App\Filament\Widgets\DailyComparisonChartWidget;
use App\Filament\Widgets\EquipmentReportTable;
use App\Filament\Widgets\ExpensesRevenuesSummaryWidget;
use App\Filament\Widgets\ProductsSalesStatsWidget;
use App\Filament\Widgets\ProductsSalesTableWidget;
use App\Filament\Widgets\TopCustomersByProfitWidget;
use App\Filament\Widgets\TopProductsByProfitWidget;
use App\Mcp\Servers\BusinessServer;
use App\Mcp\Tools\DescribeDataModelTool;
use App\Mcp\Tools\EquipmentAndFeesTool;
use App\Mcp\Tools\ExpensesRevenuesTool;
use App\Mcp\Tools\ProductPerformanceTool;
use App\Mcp\Tools\RunReadonlyQueryTool;
use App\Mcp\Tools\SalesSummaryTool;
use App\Models\Category;
use App\Models\Equipment;
use App\Models\Order;
use App\Models\OrderEquipment;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Shift;
use App\Models\User;
use App\Services\ChannelPerformanceReportService;
use App\Services\FeatureService;
use App\Services\Reports\Channels\ChannelReportFilters;
use App\Services\Reports\ExpensesRevenuesReportService;
use App\Services\ShiftsReportService;
use App\Support\ReportVisibility;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Carbon;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

use function Pest\Laravel\actingAs;
use function Pest\Livewire\livewire;

require_once __DIR__.'/../Mcp/helpers.php';

function reportViewerUser(bool $withProfit): User
{
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $permissions = [
        'access_admin_panel',
        'view_reports',
        'view_current_shift_report',
        'view_period_shift_report',
        'view_daily_comparison_report',
        'view_channel_performance_report',
        'view_customers_performance_report',
        'view_products_sales_performance_report',
        'view_equipment_report',
        'view_expenses_report',
        'use_ai_assistant',
    ];

    if ($withProfit) {
        $permissions[] = ReportVisibility::PROFIT_PERMISSION;
    }

    foreach ($permissions as $name) {
        Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }

    $role = Role::firstOrCreate([
        'name' => $withProfit ? 'reports_with_profit' : 'reports_without_profit',
        'guard_name' => 'web',
    ]);
    $role->syncPermissions($permissions);

    $user = User::factory()->create();
    $user->syncRoles([$role]);

    return $user;
}

function seedSalesFixture(): void
{
    CarbonImmutable::setTestNow('2026-11-19 15:00:00');
    Carbon::setTestNow('2026-11-19 15:00:00');

    $shift = Shift::factory()->create([
        'start_at' => now()->subHours(2),
        'closed' => false,
    ]);

    $category = Category::factory()->create(['name' => 'مشويات']);
    $product = Product::factory()->create([
        'name' => 'كفتة',
        'category_id' => $category->id,
        'price' => 100,
        'cost' => 40,
    ]);

    $order = Order::factory()->create([
        'shift_id' => $shift->id,
        'type' => 'dine_in',
        'status' => OrderStatus::COMPLETED,
        'sub_total' => 200,
        'service' => 0,
        'tax' => 0,
        'discount' => 0,
        'fees_total' => 0,
        'equipment_total' => 50,
        'total' => 250,
        'profit' => 140,
        'created_at' => now()->subHour(),
    ]);

    OrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'quantity' => 2,
        'price' => 100,
        'cost' => 40,
        'total' => 200,
    ]);

    $equipment = Equipment::create([
        'name' => 'شيشة',
        'usage_price' => 50,
        'usage_cost' => 15,
        'is_active' => true,
        'sort_order' => 1,
    ]);

    OrderEquipment::create([
        'order_id' => $order->id,
        'equipment_id' => $equipment->id,
        'name' => $equipment->name,
        'quantity' => 1,
        'unit_price' => 50,
        'unit_cost' => 15,
        'total' => 50,
        'cost_total' => 15,
    ]);
}

afterEach(function () {
    CarbonImmutable::setTestNow();
    Carbon::setTestNow();
});

it('hides profit, margin, cost and net revenue from a report user without view_profit', function () {
    seedSalesFixture();
    app(FeatureService::class)->enable(OptionalFeature::REVENUES);
    app(FeatureService::class)->enable(OptionalFeature::EQUIPMENT);
    app(FeatureService::class)->enable(OptionalFeature::AI_ASSISTANT);
    app(FeatureService::class)->enable(OptionalFeature::AI_QUERIES);

    $user = reportViewerUser(withProfit: false);
    actingAs($user);

    expect(ReportVisibility::canViewProfit($user))->toBeFalse()
        ->and(TopProductsByProfitWidget::canView())->toBeFalse()
        ->and(TopCustomersByProfitWidget::canView())->toBeFalse();

    livewire(ProductsSalesStatsWidget::class, ['pageFilters' => []])
        ->assertSee('إجمالي قيمة المبيعات')
        ->assertDontSee('إجمالي الأرباح')
        ->assertDontSee('متوسط هامش الربح')
        ->assertDontSee('أفضل منتج بالربح');

    livewire(ProductsSalesTableWidget::class, ['pageFilters' => []])
        ->assertTableColumnVisible('total_sales')
        ->assertTableColumnHidden('total_profit')
        ->assertTableColumnHidden('profit_margin');

    livewire(EquipmentReportTable::class, ['pageFilters' => []])
        ->assertTableColumnVisible('revenue')
        ->assertTableColumnHidden('net_revenue')
        ->assertTableColumnHidden('cost')
        ->assertTableColumnHidden('profit');

    livewire(ExpensesRevenuesSummaryWidget::class, ['pageFilters' => []])
        ->assertSee('إيرادات الطلبات')
        ->assertSee('إجمالي المصروفات')
        ->assertDontSee('إجمالي الإيرادات')
        ->assertDontSee('الصافي (الإيرادات − المصروفات)');

    $chart = livewire(DailyComparisonChartWidget::class, ['pageFilters' => []])->instance();
    $getFilters = new ReflectionMethod($chart, 'getFilters');
    $getFilters->setAccessible(true);
    $getData = new ReflectionMethod($chart, 'getData');
    $getData->setAccessible(true);
    expect($getFilters->invoke($chart))->not->toHaveKey('sales_profit')
        ->and(collect($getData->invoke($chart)['datasets'])->pluck('label')->all())->not->toContain('الأرباح (ج.م)');

    $exportColumns = collect(ProductsSalesTableExporter::getColumns())->map->getName()->all();
    expect($exportColumns)->toContain('total_sales')
        ->not->toContain('total_profit')
        ->not->toContain('profit_margin')
        ->not->toContain('unit_cost');

    $report = app(ChannelPerformanceReportService::class)->report(ChannelReportFilters::fromArray([
        'startDate' => now()->subDays(6)->toDateString(),
        'endDate' => now()->toDateString(),
    ]));
    $channelExport = new ChannelComparisonExport($report);
    expect($channelExport->headings())
        ->toContain('صافي المبيعات')
        ->not->toContain('مجمل الربح')
        ->not->toContain('الهامش %')
        ->and(count($channelExport->array()[0]))->toBe(count($channelExport->headings()));

    $summary = mcpJson(BusinessServer::actingAs($user)->tool(SalesSummaryTool::class, ['period' => 'this_month']));
    expect($summary['data']['current'])
        ->toHaveKey('net_sales')
        ->not->toHaveKey('net_profit')
        ->not->toHaveKey('margin')
        ->and($summary['definitions'] ?? [])
        ->not->toHaveKey('net_profit')
        ->not->toHaveKey('margin');

    $products = mcpJson(BusinessServer::actingAs($user)->tool(ProductPerformanceTool::class, ['period' => 'this_month']));
    expect($products['data']['rows'][0])
        ->toHaveKey('net_sales')
        ->not->toHaveKey('net_profit')
        ->not->toHaveKey('margin');

    BusinessServer::actingAs($user)
        ->tool(ProductPerformanceTool::class, ['period' => 'this_month', 'rank_by' => 'net_profit'])
        ->assertHasErrors();

    $equipment = mcpJson(BusinessServer::actingAs($user)->tool(EquipmentAndFeesTool::class, ['period' => 'this_month']));
    expect($equipment['data']['equipment']['totals'])
        ->toHaveKey('revenue')
        ->not->toHaveKey('cost')
        ->not->toHaveKey('profit')
        ->not->toHaveKey('net_revenue')
        ->not->toHaveKey('net_profit');

    $expenses = mcpJson(BusinessServer::actingAs($user)->tool(ExpensesRevenuesTool::class, ['period' => 'this_month']));
    expect($expenses['data'])
        ->toHaveKey('order_revenue')
        ->not->toHaveKey('net')
        ->and($expenses['data']['order_revenue'])->toHaveKey('net');

    BusinessServer::actingAs($user)->tools()->assertNotRegistered([
        DescribeDataModelTool::class,
        RunReadonlyQueryTool::class,
    ]);
    BusinessServer::actingAs($user)->tool(RunReadonlyQueryTool::class, [
        'sql' => 'SELECT COUNT(*) AS n FROM ai_orders',
        'purpose' => 'test',
    ])->assertHasErrors();
});

it('shows profit, margin, cost and net revenue when the role has view_profit', function () {
    seedSalesFixture();
    app(FeatureService::class)->enable(OptionalFeature::REVENUES);
    app(FeatureService::class)->enable(OptionalFeature::EQUIPMENT);
    app(FeatureService::class)->enable(OptionalFeature::AI_ASSISTANT);
    app(FeatureService::class)->enable(OptionalFeature::AI_QUERIES);

    $user = reportViewerUser(withProfit: true);
    actingAs($user);

    expect(ReportVisibility::canViewProfit($user))->toBeTrue()
        ->and(TopProductsByProfitWidget::canView())->toBeTrue()
        ->and(TopCustomersByProfitWidget::canView())->toBeTrue();

    livewire(ProductsSalesStatsWidget::class, ['pageFilters' => []])
        ->assertSee('إجمالي الأرباح')
        ->assertSee('متوسط هامش الربح')
        ->assertSee('أفضل منتج بالربح');

    livewire(ProductsSalesTableWidget::class, ['pageFilters' => []])
        ->assertTableColumnVisible('total_profit')
        ->assertTableColumnVisible('profit_margin');

    livewire(EquipmentReportTable::class, ['pageFilters' => []])
        ->assertTableColumnVisible('net_revenue')
        ->assertTableColumnVisible('cost')
        ->assertTableColumnVisible('profit');

    livewire(ExpensesRevenuesSummaryWidget::class, ['pageFilters' => []])
        ->assertSee('إجمالي الإيرادات')
        ->assertSee('الصافي (الإيرادات − المصروفات)');

    $chart = livewire(DailyComparisonChartWidget::class, ['pageFilters' => []])->instance();
    $getFilters = new ReflectionMethod($chart, 'getFilters');
    $getFilters->setAccessible(true);
    $getData = new ReflectionMethod($chart, 'getData');
    $getData->setAccessible(true);
    expect($getFilters->invoke($chart))->toHaveKey('sales_profit')
        ->and(collect($getData->invoke($chart)['datasets'])->pluck('label')->all())->toContain('الأرباح (ج.م)');

    $exportColumns = collect(ProductsSalesTableExporter::getColumns())->map->getName()->all();
    expect($exportColumns)->toContain('total_profit', 'profit_margin', 'unit_cost');

    $report = app(ChannelPerformanceReportService::class)->report(ChannelReportFilters::fromArray([
        'startDate' => now()->subDays(6)->toDateString(),
        'endDate' => now()->toDateString(),
    ]));
    $channelExport = new ChannelComparisonExport($report);
    expect($channelExport->headings())->toContain('مجمل الربح', 'الهامش %')
        ->and(count($channelExport->array()[0]))->toBe(count($channelExport->headings()));

    $summary = mcpJson(BusinessServer::actingAs($user)->tool(SalesSummaryTool::class, ['period' => 'this_month']));
    expect($summary['data']['current'])->toHaveKeys(['net_profit', 'margin'])
        ->and($summary['definitions'])->toHaveKeys(['net_profit', 'margin']);

    $admin = User::factory()->admin()->create();
    BusinessServer::actingAs($admin)->tools()->assertRegistered([
        DescribeDataModelTool::class,
        RunReadonlyQueryTool::class,
    ]);
});

it('grants view_profit to existing report roles in migration and seeds it for report roles only', function () {
    Permission::query()->where('name', ReportVisibility::PROFIT_PERMISSION)->delete();
    app(PermissionRegistrar::class)->forgetCachedPermissions();

    $reportPerm = Permission::firstOrCreate(['name' => 'view_daily_comparison_report', 'guard_name' => 'web']);
    $posPerm = Permission::firstOrCreate(['name' => 'pos.access', 'guard_name' => 'web']);

    $reportRole = Role::firstOrCreate(['name' => 'legacy_report_role', 'guard_name' => 'web']);
    $reportRole->syncPermissions([$reportPerm]);

    $cashierOnlyRole = Role::firstOrCreate(['name' => 'legacy_cashier_only', 'guard_name' => 'web']);
    $cashierOnlyRole->syncPermissions([$posPerm]);

    $migration = require database_path('migrations/2026_12_02_000001_add_view_profit_permission.php');
    $migration->up();

    expect($reportRole->fresh()->hasPermissionTo(ReportVisibility::PROFIT_PERMISSION))->toBeTrue()
        ->and($cashierOnlyRole->fresh()->hasPermissionTo(ReportVisibility::PROFIT_PERMISSION))->toBeFalse();

    $migration->down();
    expect(Permission::query()->where('name', ReportVisibility::PROFIT_PERMISSION)->exists())->toBeFalse();

    (new RolesAndPermissionsSeeder)->run();

    expect(RolesAndPermissionsSeeder::permissionsCatalog()['التقارير'])->toHaveKey(ReportVisibility::PROFIT_PERMISSION)
        ->and(Role::findByName('viewer', 'web')->hasPermissionTo(ReportVisibility::PROFIT_PERMISSION))->toBeTrue()
        ->and(Role::findByName('watcher', 'web')->hasPermissionTo(ReportVisibility::PROFIT_PERMISSION))->toBeTrue()
        ->and(Role::findByName('cashier', 'web')->hasPermissionTo(ReportVisibility::PROFIT_PERMISSION))->toBeFalse()
        ->and(Role::findByName('kitchen', 'web')->hasPermissionTo(ReportVisibility::PROFIT_PERMISSION))->toBeFalse();
});

it('excludes net collected tax from view_profit net revenue figures in ExpensesRevenuesReportService and ExpensesRevenuesTool', function () {
    app(FeatureService::class)->enable(OptionalFeature::REVENUES);

    $shift = Shift::factory()->create(['start_at' => now()->subHours(2), 'closed' => false]);
    Order::factory()->create([
        'shift_id' => $shift->id,
        'type' => 'takeaway',
        'status' => OrderStatus::COMPLETED,
        'sub_total' => 100,
        'service' => 0,
        'tax' => 14,
        'discount' => 0,
        'fees_total' => 0,
        'equipment_total' => 0,
        'total' => 114,
        'profit' => 60,
    ]);

    $scope = app(ShiftsReportService::class)->shiftIdsQuery(now()->toDateString(), now()->toDateString());
    $summary = app(ExpensesRevenuesReportService::class)->summary($scope);

    expect($summary['orders']['gross'])->toBe(114.0)
        ->and($summary['orders']['net'])->toBe(114.0)
        ->and($summary['net_tax'])->toBe(14.0)
        ->and($summary['total_revenues'])->toBe(100.0)
        ->and($summary['net'])->toBe(100.0);

    $withProfit = reportViewerUser(withProfit: true);
    actingAs($withProfit);
    livewire(ExpensesRevenuesSummaryWidget::class, ['pageFilters' => ['filterType' => 'shifts', 'shifts' => [$shift->id]]])
        ->assertSee('صافي الضريبة (مستبعدة من إجمالي الإيرادات)')
        ->assertSee('100.00');

    $withoutProfit = reportViewerUser(withProfit: false);
    actingAs($withoutProfit);
    livewire(ExpensesRevenuesSummaryWidget::class, ['pageFilters' => ['filterType' => 'shifts', 'shifts' => [$shift->id]]])
        ->assertDontSee('صافي الضريبة (مستبعدة من إجمالي الإيرادات)')
        ->assertDontSee('إجمالي الإيرادات');
});
