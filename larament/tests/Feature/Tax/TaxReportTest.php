<?php

use App\Enums\OptionalFeature;
use App\Enums\OrderStatus;
use App\Enums\SettingKey;
use App\Exports\TaxReportExport;
use App\Filament\Exports\ProductsSalesTableExporter;
use App\Filament\Pages\Reports\TaxReport;
use App\Filament\Widgets\ProductsSalesTableWidget;
use App\Filament\Widgets\Returns\ReturnedProductsTable;
use App\Filament\Widgets\Returns\ReturnLinesTable;
use App\Filament\Widgets\Tax\TaxByCategoryTable;
use App\Filament\Widgets\Tax\TaxByOrderTypeTable;
use App\Filament\Widgets\Tax\TaxByRateTable;
use App\Filament\Widgets\Tax\TaxByRuleTable;
use App\Filament\Widgets\Tax\TaxReportStatsWidget;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderTypeRow;
use App\Models\TaxRule;
use App\Models\Terminal;
use App\Models\User;
use App\Modules\Module;
use App\Modules\WebOrders\Services\WebApiService;
use App\Services\FeatureService;
use App\Services\Orders\OrderReturnService;
use App\Services\Orders\OrderService;
use App\Services\Reports\ReportTerminalScope;
use App\Services\Reports\TaxReportService;
use App\Services\SettingsService;
use App\Services\ShiftService;
use App\Services\Tax\TaxRuleResolver;
use App\Terminals\TerminalSessionResolver;
use App\Terminals\TerminalSessionService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\Support\SafetyNet;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

function createReportTaxRule(?string $name, float $rate, array $orderTypeCodes, array $categoryIds): TaxRule
{
    $rule = TaxRule::create([
        'name' => $name,
        'rate' => $rate,
        'all_categories' => false,
        'is_active' => true,
    ]);
    $rule->categories()->sync($categoryIds);
    $rule->orderTypes()->sync(OrderTypeRow::query()->whereIn('code', $orderTypeCodes)->pluck('id')->all());
    app(TaxRuleResolver::class)->clearMemo();

    return $rule;
}

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    app(FeatureService::class)->enable(OptionalFeature::TAX_RULES);
    app(FeatureService::class)->enable(OptionalFeature::RETURNS);
    app(FeatureService::class)->enableModule(Module::WEB_ORDERS);
    app(SettingsService::class)->set(SettingKey::DINE_IN_SERVICE_CHARGE->value, '0');
});

afterEach(function () {
    Carbon::setTestNow();
});

it('computes accurate tax report numbers across two rates, 0% exemption, order discount, web order tax, soft-deleted rules, and partial returns by refund day', function () {
    Carbon::setTestNow('2026-12-01 12:00:00');
    ['user' => $admin, 'shift' => $shift] = SafetyNet::till();
    actingAs($admin);

    $bakeryCatId = DB::table('categories')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'name' => 'مخبوزات',
        'parent_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $pastryParentCatId = DB::table('categories')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'name' => 'معجنات',
        'parent_id' => $bakeryCatId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $pastryCatId = DB::table('categories')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'name' => 'كرواسون',
        'parent_id' => $pastryParentCatId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $pastryCat = Category::query()->findOrFail($pastryCatId);
    $drinkCat = Category::factory()->create(['name' => 'مشروبات']);
    $waterCat = Category::factory()->create(['name' => 'مياه']);

    $pastry = SafetyNet::product(price: 100, cost: 40, stock: 50, attributes: ['category_id' => $pastryCat->id, 'product_ref' => 'PASTRY-REP']);
    $drink = SafetyNet::product(price: 50, cost: 15, stock: 50, attributes: ['category_id' => $drinkCat->id]);
    $water = SafetyNet::product(price: 50, cost: 10, stock: 50, attributes: ['category_id' => $waterCat->id]);

    $pastryRule = createReportTaxRule('ضريبة المعجنات', 14.0, ['takeaway'], [$pastryCat->id]);
    $drinkRule = createReportTaxRule(null, 10.0, ['takeaway'], [$drinkCat->id]); // unnamed -> «ضريبة 10%»
    $exemptRule = createReportTaxRule('إعفاء المياه', 0.0, ['takeaway'], [$waterCat->id]);

    // Order 1 on 2026-12-01: 2 pastries (200) + 2 drinks (100) + 1 water (50) = 350; order discount 35 (10% off each line)
    // Tax bases: pastry 180 (14% = 25.20), drink 90 (10% = 9.00), water 45 (0% = 0.00) -> tax = 34.20; total = ceil(350 + 34.20 - 35) = 350
    $order1 = SafetyNet::open($shift, $admin, 'takeaway');
    $orderService = app(OrderService::class);
    $orderService->updateOrderItems($order1->id, [
        ['product_id' => $pastry->id, 'quantity' => 2],
        ['product_id' => $drink->id, 'quantity' => 2],
        ['product_id' => $water->id, 'quantity' => 1],
    ]);
    $order1 = $orderService->applyDiscount($order1->id, 35, 'fixed');
    $order1 = $orderService->completeOrder($order1->id, ['cash' => (float) $order1->total]);
    Order::whereKey($order1->id)->update(['created_at' => Carbon::parse('2026-12-01 12:00:00')]);

    // Soft-delete the unnamed 10% rule afterwards: the report must still resolve it by id.
    $drinkRule->delete();

    // Web order on 2026-12-01 with stored website tax 20.00 and no per-line tax
    $placed = app(WebApiService::class)->placeOrder([
        'user' => ['name' => 'Guest', 'phone' => '01012345678', 'area' => 'Cairo', 'address' => '1 St'],
        'order' => [
            'type' => 'web_delivery',
            'shiftId' => $shift->id,
            'orderNumber' => 'WEB-REP-1',
            'subTotal' => 100,
            'tax' => 20.00,
            'service' => 0,
            'discount' => 0,
            'total' => 120.00,
            'webPreferences' => ['payment_method' => 'cash'],
            'items' => [
                ['quantity' => 1, 'notes' => '', 'posRefObj' => [['productRef' => 'PASTRY-REP', 'quantity' => 1]]],
            ],
        ],
    ]);
    $webOrder = $placed->order->fresh();
    Order::whereKey($webOrder->id)->update([
        'status' => OrderStatus::COMPLETED,
        'created_at' => Carbon::parse('2026-12-01 14:00:00'),
    ]);

    // Partial return on 2026-12-02 (different day!): return 1 of 2 pastries -> refunded tax = 12.60
    Carbon::setTestNow('2026-12-02 10:00:00');
    $pastryItem = $order1->items()->where('product_id', $pastry->id)->firstOrFail();
    $refund = app(OrderReturnService::class)->itemRefund($order1->fresh(), $pastryItem->id, 1);
    app(OrderReturnService::class)->processReturn(
        $order1->fresh(),
        [['order_item_id' => $pastryItem->id, 'quantity' => 1]],
        'partial return',
        [['method' => 'cash', 'amount' => $refund]],
        $shift->id,
    );

    // Day 1 alone (2026-12-01): collected 54.20 (25.20 + 9.00 + 20.00), refunded 0.00
    $day1 = app(TaxReportService::class)->report('2026-12-01', '2026-12-01');
    expect($day1['totals'])->toBe([
        'taxable_net_sales' => 415.0,
        'tax_collected' => 54.2,
        'tax_refunded' => 0.0,
        'net_tax' => 54.2,
    ]);

    // Day 2 alone (2026-12-02): collected 0.00, refunded 12.60 on the refund's day -> net_tax = -12.60
    $day2 = app(TaxReportService::class)->report('2026-12-02', '2026-12-02');
    expect($day2['totals'])->toBe([
        'taxable_net_sales' => 0.0,
        'tax_collected' => 0.0,
        'tax_refunded' => 12.6,
        'net_tax' => -12.6,
    ])
        ->and($day2['by_rate']['rate:14.00']['tax_refunded'])->toBe(12.6)
        ->and($day2['by_rate']['rate:14.00']['net_tax'])->toBe(-12.6);

    // Full period (2026-12-01..2026-12-02):
    $full = app(TaxReportService::class)->report('2026-12-01', '2026-12-02');
    expect($full['totals'])->toBe([
        'taxable_net_sales' => 415.0,
        'tax_collected' => 54.2,
        'tax_refunded' => 12.6,
        'net_tax' => 41.6,
    ])
        ->and($full['by_rate']['rate:14.00'])->toMatchArray([
            'rate' => 14.0,
            'rate_label' => '14%',
            'taxable_net_sales' => 180.0,
            'tax_collected' => 25.2,
            'tax_refunded' => 12.6,
            'net_tax' => 12.6,
        ])
        ->and($full['by_rate']['rate:10.00'])->toMatchArray([
            'rate' => 10.0,
            'rate_label' => '10%',
            'taxable_net_sales' => 90.0,
            'tax_collected' => 9.0,
            'tax_refunded' => 0.0,
            'net_tax' => 9.0,
        ])
        ->and($full['by_rate']['rate:0.00'])->toMatchArray([
            'rate' => 0.0,
            'rate_label' => '0%',
            'taxable_net_sales' => 45.0,
            'tax_collected' => 0.0,
            'tax_refunded' => 0.0,
            'net_tax' => 0.0,
        ])
        ->and($full['by_rate'][TaxReportService::WEB_TAX_KEY])->toMatchArray([
            'rate' => null,
            'rate_label' => TaxReportService::WEB_TAX_LABEL,
            'is_web_tax' => true,
            'taxable_net_sales' => 100.0,
            'tax_collected' => 20.0,
            'tax_refunded' => 0.0,
            'net_tax' => 20.0,
        ])
        ->and($full['by_rule']['rule:'.$pastryRule->id]['rule_name'])->toBe('ضريبة المعجنات')
        ->and($full['by_rule']['rule:'.$pastryRule->id]['net_tax'])->toBe(12.6)
        ->and($full['by_rule']['rule:'.$drinkRule->id]['rule_name'])->toBe('ضريبة 10%')
        ->and($full['by_rule']['rule:'.$drinkRule->id]['net_tax'])->toBe(9.0)
        ->and($full['by_rule']['rule:'.$exemptRule->id]['rule_name'])->toBe('إعفاء المياه')
        ->and($full['by_rule']['rule:'.$exemptRule->id]['taxable_net_sales'])->toBe(45.0)
        ->and($full['by_category']['cat:'.$pastryCat->id]['category_name'])->toBe('مخبوزات › معجنات › كرواسون')
        ->and($full['by_category']['cat:'.$pastryCat->id]['tax_collected'])->toBe(25.2)
        ->and($full['by_category']['cat:'.$pastryCat->id]['tax_refunded'])->toBe(12.6)
        ->and($full['by_category']['cat:'.$drinkCat->id]['tax_collected'])->toBe(9.0)
        ->and($full['by_category']['cat:'.$waterCat->id]['taxable_net_sales'])->toBe(45.0)
        ->and($full['by_category'][TaxReportService::WEB_TAX_KEY])->toMatchArray([
            'category_id' => null,
            'category_name' => TaxReportService::WEB_TAX_CATEGORY_LABEL,
            'taxable_net_sales' => 100.0,
            'tax_collected' => 20.0,
            'tax_refunded' => 0.0,
            'net_tax' => 20.0,
        ])
        ->and(round(array_sum(array_column($full['by_category'], 'taxable_net_sales')), 2))->toBe($full['totals']['taxable_net_sales'])
        ->and(round(array_sum(array_column($full['by_category'], 'tax_collected')), 2))->toBe($full['totals']['tax_collected'])
        ->and(round(array_sum(array_column($full['by_category'], 'tax_refunded')), 2))->toBe($full['totals']['tax_refunded'])
        ->and(round(array_sum(array_column($full['by_category'], 'net_tax')), 2))->toBe($full['totals']['net_tax'])
        ->and($full['by_order_type']['type:takeaway']['tax_collected'])->toBe(34.2)
        ->and($full['by_order_type']['type:takeaway']['tax_refunded'])->toBe(12.6)
        ->and($full['by_order_type']['type:web_delivery']['tax_collected'])->toBe(20.0);

    // Livewire page and widgets render without errors
    $filters = [
        'filterType' => 'period',
        'startDate' => '2026-12-01',
        'endDate' => '2026-12-02',
    ];

    livewire(TaxReport::class)
        ->assertSuccessful()
        ->assertSee('تقرير الضرائب');

    livewire(TaxReportStatsWidget::class, ['pageFilters' => $filters])
        ->assertSee('54.20');
    livewire(TaxByRateTable::class, ['pageFilters' => $filters])
        ->assertSee('ضريبة طلبات الموقع');
    livewire(TaxByRuleTable::class, ['pageFilters' => $filters])
        ->assertSee('ضريبة المعجنات')
        ->assertSee('ضريبة 10%')
        ->assertSee('إعفاء المياه');
    livewire(TaxByCategoryTable::class, ['pageFilters' => $filters])
        ->assertSee('مخبوزات › معجنات › كرواسون')
        ->assertSee(TaxReportService::WEB_TAX_CATEGORY_LABEL);
    livewire(TaxByOrderTypeTable::class, ['pageFilters' => $filters])
        ->assertSuccessful();
});

it('scopes the tax report to the selected terminal tab', function () {
    app(SettingsService::class)->set(SettingKey::FEATURE_MULTI_TERMINAL_ENABLED->value, true);
    openInventoryDay();
    $admin = User::factory()->admin()->create();
    actingAs($admin);

    $front = Terminal::query()->create(['name' => 'منفذ ١']);
    $back = Terminal::query()->create(['name' => 'منفذ ٢']);

    $shift = app(ShiftService::class)->startShift(100, $admin, $front);
    $frontSession = $shift->terminalSessions()->sole();
    $backSession = app(TerminalSessionService::class)
        ->openDrawer($back, User::factory()->cashier()->create(), 50);

    $cat = Category::factory()->create(['name' => 'معجنات']);
    $pastry = SafetyNet::product(price: 100, cost: 40, stock: 50, attributes: ['category_id' => $cat->id]);
    createReportTaxRule('ضريبة 14%', 14.0, ['takeaway'], [$cat->id]);

    $resolver = app(TerminalSessionResolver::class);

    $resolver->setCurrent($frontSession);
    $frontOrder = SafetyNet::open($shift, $admin, 'takeaway');
    $frontOrder = app(OrderService::class)->updateOrderItems($frontOrder->id, [['product_id' => $pastry->id, 'quantity' => 1]]);
    app(OrderService::class)->completeOrder($frontOrder->id, ['cash' => 114]);

    $resolver->setCurrent($backSession);
    $backOrder = SafetyNet::open($shift, $admin, 'takeaway');
    $backOrder = app(OrderService::class)->updateOrderItems($backOrder->id, [['product_id' => $pastry->id, 'quantity' => 2]]);
    app(OrderService::class)->completeOrder($backOrder->id, ['cash' => 228]);

    $resolver->setCurrent(null);
    $resolver->flush();

    app(ReportTerminalScope::class)->set($front->id);
    $frontReport = app(TaxReportService::class)->report(now()->toDateString(), now()->toDateString());
    expect($frontReport['totals']['tax_collected'])->toBe(14.0);

    app(ReportTerminalScope::class)->set($back->id);
    $backReport = app(TaxReportService::class)->report(now()->toDateString(), now()->toDateString());
    expect($backReport['totals']['tax_collected'])->toBe(28.0);

    app(ReportTerminalScope::class)->set(null);
    $allReport = app(TaxReportService::class)->report(now()->toDateString(), now()->toDateString());
    expect($allReport['totals']['tax_collected'])->toBe(42.0);
});

it('returns 404 and hides navigation when tax rules feature is off, and returns 403 without view_tax_report', function () {
    $admin = User::factory()->admin()->create();
    actingAs($admin);

    get(TaxReport::getUrl(panel: 'admin'))->assertOk();
    expect(TaxReport::canAccess())->toBeTrue();

    // User with access_admin_panel + view_reports but WITHOUT view_tax_report -> 403
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $accessAdmin = Permission::firstOrCreate(['name' => 'access_admin_panel', 'guard_name' => 'web']);
    $viewReports = Permission::firstOrCreate(['name' => 'view_reports', 'guard_name' => 'web']);
    $noTaxRole = Role::firstOrCreate(['name' => 'no_tax_report_role', 'guard_name' => 'web']);
    $noTaxRole->syncPermissions([$accessAdmin, $viewReports]);
    $restricted = User::factory()->create();
    $restricted->syncRoles([$noTaxRole]);

    actingAs($restricted);
    expect(TaxReport::canAccess())->toBeFalse();
    get(TaxReport::getUrl(panel: 'admin'))->assertForbidden();

    // Feature off -> 404 and hidden even for admin
    actingAs($admin);
    app(FeatureService::class)->disable(OptionalFeature::TAX_RULES);
    expect(TaxReport::canAccess())->toBeFalse();
    get(TaxReport::getUrl(panel: 'admin'))->assertNotFound();
});

it('exports the tax report workbook to Excel with all four sheets', function () {
    ['user' => $admin, 'shift' => $shift] = SafetyNet::till();
    actingAs($admin);

    $cat = Category::factory()->create(['name' => 'معجنات']);
    $pastry = SafetyNet::product(price: 100, cost: 40, stock: 50, attributes: ['category_id' => $cat->id]);
    createReportTaxRule('ضريبة 14%', 14.0, ['takeaway'], [$cat->id]);

    $order = SafetyNet::open($shift, $admin, 'takeaway');
    $order = app(OrderService::class)->updateOrderItems($order->id, [['product_id' => $pastry->id, 'quantity' => 1]]);
    app(OrderService::class)->completeOrder($order->id, ['cash' => 114]);

    $start = now()->subDays(6)->toDateString();
    $end = now()->toDateString();

    Excel::fake();

    livewire(TaxReport::class)
        ->callAction('exportTaxReport');

    Excel::assertDownloaded("tax-report-{$start}-{$end}.xlsx", function (TaxReportExport $export): bool {
        $sheets = $export->sheets();

        $sheet2Rows = $sheets[2]->array();

        return count($sheets) === 4
            && $sheets[0]->title() === 'حسب النسبة'
            && $sheets[1]->title() === 'حسب القاعدة'
            && $sheets[2]->title() === 'حسب الفئة'
            && $sheets[3]->title() === 'حسب نوع الطلب'
            && $sheets[0]->array()[0][0] === '14%'
            && $sheets[0]->array()[0][2] === 14.0
            && $sheet2Rows[count($sheet2Rows) - 1][0] === 'الإجمالي';
    });
});

it('toggles the tax column on ProductsSalesPerformanceReport and refunded tax column on ReturnsReport by feature flag', function () {
    ['user' => $admin, 'shift' => $shift] = SafetyNet::till();
    actingAs($admin);

    $cat = Category::factory()->create(['name' => 'معجنات']);
    $pastry = SafetyNet::product(price: 100, cost: 40, stock: 50, attributes: ['category_id' => $cat->id]);
    createReportTaxRule('ضريبة 14%', 14.0, ['takeaway'], [$cat->id]);

    $order = SafetyNet::open($shift, $admin, 'takeaway');
    $order = app(OrderService::class)->updateOrderItems($order->id, [['product_id' => $pastry->id, 'quantity' => 1]]);
    $order = app(OrderService::class)->completeOrder($order->id, ['cash' => 114]);
    $item = $order->items()->sole();

    app(OrderReturnService::class)->processReturn(
        $order->fresh(),
        [['order_item_id' => $item->id, 'quantity' => 1]],
        'return',
        [['method' => 'cash', 'amount' => 114.0]],
        $shift->id,
    );

    $productFilters = [
        'filterType' => 'period',
        'startDate' => now()->subDays(6)->toDateString(),
        'endDate' => now()->toDateString(),
    ];
    $returnFilters = [
        'filterType' => 'shifts',
        'shifts' => [$shift->id],
    ];

    // Feature ON: columns and export column visible
    livewire(ProductsSalesTableWidget::class, ['pageFilters' => $productFilters])
        ->assertTableColumnVisible('total_tax');
    expect(collect(ProductsSalesTableExporter::getColumns())->map->getName()->all())
        ->toContain('total_tax');

    livewire(ReturnLinesTable::class, ['pageFilters' => $returnFilters])
        ->assertTableColumnVisible('tax_amount');
    livewire(ReturnedProductsTable::class, ['pageFilters' => $returnFilters])
        ->assertTableColumnVisible('tax_amount');

    // Feature OFF: columns and export column hidden
    app(FeatureService::class)->disable(OptionalFeature::TAX_RULES);

    livewire(ProductsSalesTableWidget::class, ['pageFilters' => $productFilters])
        ->assertTableColumnHidden('total_tax');
    expect(collect(ProductsSalesTableExporter::getColumns())->map->getName()->all())
        ->not->toContain('total_tax');

    livewire(ReturnLinesTable::class, ['pageFilters' => $returnFilters])
        ->assertTableColumnHidden('tax_amount');
    livewire(ReturnedProductsTable::class, ['pageFilters' => $returnFilters])
        ->assertTableColumnHidden('tax_amount');
});
