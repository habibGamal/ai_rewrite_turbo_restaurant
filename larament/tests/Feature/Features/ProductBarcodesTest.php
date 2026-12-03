<?php

use App\Enums\InventoryMovementOperation;
use App\Enums\MovementReason;
use App\Enums\OptionalFeature;
use App\Enums\OrderStatus;
use App\Enums\ProductType;
use App\Enums\SettingKey;
use App\Filament\Exports\CashierItemChangesTableExporter;
use App\Filament\Exports\CostHistoryReportExporter;
use App\Filament\Exports\ItemLedgerReportExporter;
use App\Filament\Exports\ProductsSalesTableExporter;
use App\Filament\Exports\StockReportExporter;
use App\Filament\Pages\VendorConsole;
use App\Filament\Widgets\CashierItemChangesTableWidget;
use App\Filament\Widgets\ChannelProductsWidget;
use App\Filament\Widgets\CostHistoryReportTable;
use App\Filament\Widgets\InventoryItemsTableWidget;
use App\Filament\Widgets\ItemLedgerReportTable;
use App\Filament\Widgets\ProductsSalesGroupedWidget;
use App\Filament\Widgets\ProductsSalesTableWidget;
use App\Filament\Widgets\Returns\ReturnedProductsTable;
use App\Filament\Widgets\Returns\ReturnLinesTable;
use App\Filament\Widgets\StockReportTable;
use App\Models\Category;
use App\Models\InventoryItemMovement;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderItemChange;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Models\Product;
use App\Models\ProductCostHistory;
use App\Models\Shift;
use App\Models\User;
use App\Models\Warehouse;
use App\Modules\Manufacturing\Filament\Exports\ManufacturingYieldOrderExporter;
use App\Modules\Manufacturing\Filament\Exports\ManufacturingYieldReportExporter;
use App\Modules\Manufacturing\Filament\Widgets\ManufacturingYieldOrderTable;
use App\Modules\Manufacturing\Filament\Widgets\ManufacturingYieldReportTable;
use App\Modules\Module;
use App\Modules\Restaurant\Filament\Widgets\KitchenPerformanceSlowestProductsWidget;
use App\Modules\Restaurant\Filament\Widgets\KitchenPerformanceWasteCandidatesWidget;
use App\Services\FeatureService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

uses(RefreshDatabase::class);

it('defaults product barcodes to off and wires the vendor console toggle and Inertia prop', function () {
    $features = app(FeatureService::class);

    expect($features->productBarcodesEnabled())->toBeFalse()
        ->and(OptionalFeature::standalone())->toContain(OptionalFeature::PRODUCT_BARCODES)
        ->and(OptionalFeature::PRODUCT_BARCODES->permissions())->toBe([])
        ->and(OptionalFeature::fromKey('product_barcodes'))->toBe(OptionalFeature::PRODUCT_BARCODES)
        ->and(OptionalFeature::PRODUCT_BARCODES->disabledErrorMessage())->toBe('ميزة إظهار باركود الأصناف غير مفعلة حالياً.')
        ->and(SettingKey::FEATURE_PRODUCT_BARCODES_ENABLED->isVendorOwned())->toBeTrue()
        ->and($features->toInertiaProps())->toHaveKey('product_barcodes', false);

    $vendor = User::factory()->vendor()->create();
    actingAs($vendor);

    livewire(VendorConsole::class)
        ->assertSuccessful()
        ->assertFormFieldExists('features.'.SettingKey::FEATURE_PRODUCT_BARCODES_ENABLED->value)
        ->fillForm([
            'features.'.SettingKey::FEATURE_PRODUCT_BARCODES_ENABLED->value => true,
        ])
        ->call('save')
        ->assertHasNoErrors();

    expect($features->productBarcodesEnabled())->toBeTrue()
        ->and($features->toInertiaProps())->toHaveKey('product_barcodes', true);
});

it('shows the barcode column on products sales, stock, and item ledger tables only when enabled', function () {
    $admin = User::factory()->admin()->create();
    actingAs($admin);

    $shift = Shift::factory()->active()->create(['user_id' => $admin->id, 'start_at' => now()->startOfDay()]);
    $category = Category::factory()->create(['name' => 'مشروبات']);
    $warehouse = Warehouse::default();

    $product = Product::factory()->create([
        'name' => 'قهوة مختصة',
        'barcode' => '6221000012345',
        'category_id' => $category->id,
        'type' => ProductType::Consumable,
        'price' => 50,
        'cost' => 25,
    ]);

    $order = Order::factory()->create([
        'user_id' => $admin->id,
        'shift_id' => $shift->id,
        'type' => 'takeaway',
        'status' => OrderStatus::COMPLETED,
        'sub_total' => 50,
        'total' => 50,
        'profit' => 25,
    ]);

    OrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'quantity' => 1,
        'price' => 50,
        'cost' => 25,
        'total' => 50,
    ]);

    $movement = InventoryItemMovement::withoutEvents(fn () => InventoryItemMovement::create([
        'product_id' => $product->id,
        'warehouse_id' => $warehouse->id,
        'user_id' => $admin->id,
        'operation' => InventoryMovementOperation::IN,
        'reason' => MovementReason::PURCHASE,
        'quantity' => 10,
        'unit_cost' => 25,
        'total_cost' => 250,
        'business_date' => now()->toDateString(),
    ]));

    $features = app(FeatureService::class);
    $today = now()->toDateString();

    // Flag OFF: table columns hidden, exporters omit barcode
    expect($features->productBarcodesEnabled())->toBeFalse();

    livewire(ProductsSalesTableWidget::class, ['pageFilters' => ['startDate' => $today, 'endDate' => $today]])
        ->assertTableColumnHidden('barcode')
        ->assertCanSeeTableRecords([$product])
        ->assertDontSee('6221000012345');

    livewire(StockReportTable::class, ['pageFilters' => ['startDate' => $today, 'endDate' => $today]])
        ->assertTableColumnHidden('barcode')
        ->assertCanSeeTableRecords([$product])
        ->assertDontSee('6221000012345');

    livewire(ItemLedgerReportTable::class, ['pageFilters' => ['startDate' => $today, 'endDate' => $today]])
        ->assertTableColumnHidden('product.barcode')
        ->assertCanSeeTableRecords([$movement])
        ->assertDontSee('6221000012345');

    livewire(InventoryItemsTableWidget::class, ['pageFilters' => ['startDate' => $today, 'endDate' => $today]])
        ->assertTableColumnHidden('barcode')
        ->assertDontSee('6221000012345');

    foreach ([
        ProductsSalesTableExporter::getColumns(),
        StockReportExporter::getColumns(),
        ItemLedgerReportExporter::getColumns(),
        CostHistoryReportExporter::getColumns(),
        ManufacturingYieldReportExporter::getColumns(),
        ManufacturingYieldOrderExporter::getColumns(),
        CashierItemChangesTableExporter::getColumns(),
    ] as $columns) {
        $names = array_map(fn ($col) => $col->getName(), $columns);
        expect($names)->not->toContain('barcode')
            ->and($names)->not->toContain('product.barcode')
            ->and($names)->not->toContain('product_barcode');
    }

    // Flag ON: table columns visible and show the barcode, exporters include barcode
    $features->enable(OptionalFeature::PRODUCT_BARCODES);

    livewire(ProductsSalesTableWidget::class, ['pageFilters' => ['startDate' => $today, 'endDate' => $today]])
        ->assertTableColumnVisible('barcode')
        ->assertCanSeeTableRecords([$product])
        ->assertSee('6221000012345');

    livewire(StockReportTable::class, ['pageFilters' => ['startDate' => $today, 'endDate' => $today]])
        ->assertTableColumnVisible('barcode')
        ->assertCanSeeTableRecords([$product])
        ->assertSee('6221000012345');

    livewire(ItemLedgerReportTable::class, ['pageFilters' => ['startDate' => $today, 'endDate' => $today]])
        ->assertTableColumnVisible('product.barcode')
        ->assertCanSeeTableRecords([$movement])
        ->assertSee('6221000012345');

    livewire(InventoryItemsTableWidget::class, ['pageFilters' => ['startDate' => $today, 'endDate' => $today]])
        ->assertTableColumnVisible('barcode')
        ->assertSee('6221000012345');

    expect(array_map(fn ($col) => $col->getName(), ProductsSalesTableExporter::getColumns()))->toContain('barcode')
        ->and(array_map(fn ($col) => $col->getName(), StockReportExporter::getColumns()))->toContain('barcode')
        ->and(array_map(fn ($col) => $col->getName(), ItemLedgerReportExporter::getColumns()))->toContain('product.barcode')
        ->and(array_map(fn ($col) => $col->getName(), CostHistoryReportExporter::getColumns()))->toContain('product_barcode')
        ->and(array_map(fn ($col) => $col->getName(), ManufacturingYieldReportExporter::getColumns()))->toContain('product_barcode')
        ->and(array_map(fn ($col) => $col->getName(), ManufacturingYieldOrderExporter::getColumns()))->toContain('product_barcode')
        ->and(array_map(fn ($col) => $col->getName(), CashierItemChangesTableExporter::getColumns()))->toContain('product.barcode');
});

it('shows the barcode column on blade, document, returns, cashier changes, and kitchen widgets when enabled', function () {
    $admin = User::factory()->admin()->create();
    actingAs($admin);

    $shift = Shift::factory()->active()->create(['user_id' => $admin->id, 'start_at' => now()->startOfDay()]);
    $category = Category::factory()->create(['name' => 'مأكولات']);
    $product = Product::factory()->create([
        'name' => 'ساندوتش',
        'barcode' => '6229998887776',
        'category_id' => $category->id,
        'type' => ProductType::Consumable,
        'price' => 40,
        'cost' => 20,
    ]);

    $order = Order::factory()->create([
        'user_id' => $admin->id,
        'shift_id' => $shift->id,
        'type' => 'takeaway',
        'status' => OrderStatus::COMPLETED,
        'sub_total' => 40,
        'total' => 40,
        'profit' => 20,
    ]);

    $orderItem = OrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'quantity' => 2,
        'price' => 40,
        'cost' => 20,
        'total' => 80,
    ]);

    OrderItemChange::create([
        'order_id' => $order->id,
        'user_id' => $admin->id,
        'product_id' => $product->id,
        'product_name' => $product->name,
        'change_type' => 'added',
        'old_quantity' => 0,
        'new_quantity' => 2,
        'delta' => 2,
        'unit_price' => 40,
        'total_price' => 80,
    ]);

    $return = OrderReturn::create([
        'order_id' => $order->id,
        'user_id' => $admin->id,
        'shift_id' => $shift->id,
        'total_refund' => 40,
        'reason' => 'تجربة',
    ]);

    OrderReturnItem::create([
        'order_return_id' => $return->id,
        'order_item_id' => $orderItem->id,
        'quantity' => 1,
        'refund_amount' => 40,
        'restocked' => true,
    ]);

    ProductCostHistory::create([
        'product_id' => $product->id,
        'old_cost' => 15,
        'new_cost' => 20,
        'method' => 'weighted_average',
        'user_id' => $admin->id,
    ]);

    $today = now()->toDateString();
    $features = app(FeatureService::class);
    $features->enable(OptionalFeature::RETURNS);
    $features->setModules([Module::RESTAURANT, Module::MANUFACTURING]);

    // OFF
    livewire(ChannelProductsWidget::class, ['pageFilters' => ['startDate' => $today, 'endDate' => $today]])
        ->assertDontSee('الباركود')
        ->assertDontSee('6229998887776');

    livewire(ProductsSalesGroupedWidget::class, ['pageFilters' => ['startDate' => $today, 'endDate' => $today], 'expandedCategories' => [$category->id]])
        ->assertDontSee('الباركود')
        ->assertDontSee('6229998887776');

    livewire(CashierItemChangesTableWidget::class, ['userId' => $admin->id])
        ->assertTableColumnHidden('product.barcode');

    livewire(ReturnedProductsTable::class, ['pageFilters' => ['filterType' => 'shifts', 'shifts' => [$shift->id]]])
        ->assertTableColumnHidden('barcode');

    livewire(ReturnLinesTable::class, ['pageFilters' => ['filterType' => 'shifts', 'shifts' => [$shift->id]]])
        ->assertTableColumnHidden('barcode');

    livewire(CostHistoryReportTable::class, ['pageFilters' => ['startDate' => $today, 'endDate' => $today]])
        ->assertTableColumnHidden('product_barcode');

    livewire(ManufacturingYieldReportTable::class, ['pageFilters' => ['startDate' => $today, 'endDate' => $today]])
        ->assertTableColumnHidden('product_barcode');

    livewire(ManufacturingYieldOrderTable::class, ['pageFilters' => ['startDate' => $today, 'endDate' => $today]])
        ->assertTableColumnHidden('product_barcode');

    livewire(KitchenPerformanceSlowestProductsWidget::class)
        ->assertTableColumnHidden('barcode');

    livewire(KitchenPerformanceWasteCandidatesWidget::class)
        ->assertTableColumnHidden('barcode');

    // ON
    $features->enable(OptionalFeature::PRODUCT_BARCODES);

    livewire(ChannelProductsWidget::class, ['pageFilters' => ['startDate' => $today, 'endDate' => $today]])
        ->assertSee('الباركود')
        ->assertSee('6229998887776');

    livewire(ProductsSalesGroupedWidget::class, ['pageFilters' => ['startDate' => $today, 'endDate' => $today], 'expandedCategories' => [$category->id]])
        ->assertSee('الباركود')
        ->assertSee('6229998887776');

    livewire(CashierItemChangesTableWidget::class, ['userId' => $admin->id])
        ->assertTableColumnVisible('product.barcode')
        ->assertSee('6229998887776');

    livewire(ReturnedProductsTable::class, ['pageFilters' => ['filterType' => 'shifts', 'shifts' => [$shift->id]]])
        ->assertTableColumnVisible('barcode')
        ->assertSee('6229998887776');

    livewire(ReturnLinesTable::class, ['pageFilters' => ['filterType' => 'shifts', 'shifts' => [$shift->id]]])
        ->assertTableColumnVisible('barcode')
        ->assertSee('6229998887776');

    livewire(CostHistoryReportTable::class, ['pageFilters' => ['startDate' => $today, 'endDate' => $today]])
        ->assertTableColumnVisible('product_barcode')
        ->assertSee('6229998887776');

    livewire(ManufacturingYieldReportTable::class, ['pageFilters' => ['startDate' => $today, 'endDate' => $today]])
        ->assertTableColumnVisible('product_barcode');

    livewire(ManufacturingYieldOrderTable::class, ['pageFilters' => ['startDate' => $today, 'endDate' => $today]])
        ->assertTableColumnVisible('product_barcode');

    livewire(KitchenPerformanceSlowestProductsWidget::class)
        ->assertTableColumnVisible('barcode');

    livewire(KitchenPerformanceWasteCandidatesWidget::class)
        ->assertTableColumnVisible('barcode');
});

it('includes item barcode and features.product_barcodes in the cashier order payloads', function () {
    $admin = User::factory()->admin()->create();
    actingAs($admin);

    $shift = Shift::factory()->active()->create(['user_id' => $admin->id, 'start_at' => now()->startOfDay()]);
    $category = Category::factory()->create();
    $product = Product::factory()->create([
        'name' => 'تيشيرت قطن',
        'barcode' => '6221112223334',
        'category_id' => $category->id,
        'type' => ProductType::Consumable,
        'price' => 120,
        'cost' => 60,
        'is_active' => true,
    ]);

    $order = Order::factory()->create([
        'user_id' => $admin->id,
        'shift_id' => $shift->id,
        'type' => 'takeaway',
        'status' => OrderStatus::PROCESSING,
        'sub_total' => 120,
        'total' => 120,
    ]);

    OrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $product->id,
        'quantity' => 1,
        'price' => 120,
        'cost' => 60,
        'total' => 120,
    ]);

    $features = app(FeatureService::class);

    get(route('orders.manage', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('features.product_barcodes', false)
            ->where('order.items.0.barcode', '6221112223334')
            ->where('order.items.0.product.barcode', '6221112223334')
        );

    $features->enable(OptionalFeature::PRODUCT_BARCODES);

    get(route('orders.manage', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('features.product_barcodes', true)
            ->where('order.items.0.barcode', '6221112223334')
            ->where('order.items.0.product.barcode', '6221112223334')
        );

    // Web orders payload when module enabled
    $features->enableModule(Module::WEB_ORDERS);
    $webOrder = Order::factory()->create([
        'user_id' => $admin->id,
        'shift_id' => $shift->id,
        'type' => 'web_delivery',
        'status' => OrderStatus::PENDING,
        'sub_total' => 120,
        'total' => 120,
    ]);
    OrderItem::factory()->create([
        'order_id' => $webOrder->id,
        'product_id' => $product->id,
        'quantity' => 1,
        'price' => 120,
        'cost' => 60,
        'total' => 120,
    ]);

    get(route('web-orders.manage', $webOrder))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->where('features.product_barcodes', true)
            ->where('order.items.0.barcode', '6221112223334')
            ->where('order.items.0.product.barcode', '6221112223334')
        );
});
