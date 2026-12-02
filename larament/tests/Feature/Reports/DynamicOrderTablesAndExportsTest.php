<?php

use App\Enums\OptionalFeature;
use App\Enums\OrderStatus;
use App\Filament\Exports\CurrentShiftOrdersExporter;
use App\Filament\Exports\PeriodShiftOrdersExporter;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\Orders\Pages\ViewOrder;
use App\Filament\Resources\Orders\RelationManagers\PaymentsRelationManager;
use App\Filament\Widgets\ChannelPaymentsWidget;
use App\Filament\Widgets\CurrentShiftCreditCollectionsTable;
use App\Filament\Widgets\CurrentShiftOrdersTable;
use App\Filament\Widgets\PeriodShiftOrdersTable;
use App\Filament\Widgets\Returns\ShiftReturnsTable;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Modules\WebOrders\Filament\Exports\WebOrdersExporter;
use App\Modules\WebOrders\Filament\Widgets\WebOrdersTable;
use App\Orders\Tenders;
use App\Services\ChannelPerformanceReportService;
use App\Services\FeatureService;
use App\Services\Orders\OrderReturnService;
use App\Services\Orders\OrderService;
use App\Services\Reports\Channels\ChannelReportFilters;
use App\Services\ShiftService;
use Filament\Actions\Exports\ExportColumn;
use Tests\Support\SafetyNet;

use function Pest\Laravel\actingAs;
use function Pest\Livewire\livewire;

beforeEach(function () {
    app(FeatureService::class)->updateFeatures([
        OptionalFeature::DEFERRED_PAYMENT->value => true,
        OptionalFeature::RETURNS->value => true,
        OptionalFeature::OUTSOURCED_ORDERS->value => true,
    ]);

    $this->admin = User::factory()->admin()->create();
    actingAs($this->admin);
    openInventoryDay();
});

it('displays arabic labels including archived methods and filters by custom methods across credit, relation, order, and return tables', function () {
    PaymentMethod::query()->create([
        'code' => 'instapay',
        'label' => 'إنستاباي',
        'sort_order' => 4,
        'is_active' => true,
    ]);

    $archived = PaymentMethod::query()->create([
        'code' => 'legacy_wallet',
        'label' => 'محفظة قديمة',
        'sort_order' => 5,
        'is_active' => true,
    ]);

    $shift1 = app(ShiftService::class)->startShift(100, $this->admin);
    $burger = SafetyNet::product(price: 100, cost: 40, stock: 20);
    $customer = Customer::factory()->create(['name' => 'شركة الاختبار']);

    // Order 1: sold on credit in shift 1 (paid 40 cash, remaining 60)
    $creditOrder = SafetyNet::open($shift1, $this->admin, 'companies');
    $creditOrder->update(['customer_id' => $customer->id]);
    SafetyNet::save($creditOrder, [[$burger, 1]]);
    $creditOrder = app(OrderService::class)->completeOrder($creditOrder->id, ['cash' => 40]);

    // Order 2: paid with legacy_wallet, then returned using instapay and legacy_wallet
    $archivedOrder = SafetyNet::open($shift1, $this->admin, 'takeaway');
    SafetyNet::save($archivedOrder, [[$burger, 2]]);
    $archivedOrder = app(OrderService::class)->completeOrder($archivedOrder->id, ['legacy_wallet' => 200]);

    $return1 = app(OrderReturnService::class)->processReturn(
        order: $archivedOrder->fresh(),
        returnItems: [['order_item_id' => $archivedOrder->items()->value('id'), 'quantity' => 1]],
        reason: 'تالف',
        refundDistribution: [['method' => 'instapay', 'amount' => 100]],
        shiftId: $shift1->id,
    );

    $return2 = app(OrderReturnService::class)->processReturn(
        order: $archivedOrder->fresh(),
        returnItems: [['order_item_id' => $archivedOrder->items()->value('id'), 'quantity' => 1]],
        reason: 'قديم',
        refundDistribution: [['method' => 'legacy_wallet', 'amount' => 100]],
        shiftId: $shift1->id,
    );

    app(ShiftService::class)->endShift(140);

    // Shift 2 collects remaining 60 on creditOrder via instapay, then legacy_wallet is archived
    $shift2 = app(ShiftService::class)->startShift(100, $this->admin);
    app(OrderService::class)->collectRemaining($creditOrder->id, Tenders::fromArray(['instapay' => 60]));

    $archived->update(['is_active' => false]);

    $shift1CashPayment = Payment::query()->where('order_id', $creditOrder->id)->where('shift_id', $shift1->id)->firstOrFail();
    $shift2InstapayPayment = Payment::query()->where('order_id', $creditOrder->id)->where('shift_id', $shift2->id)->firstOrFail();
    $archivedPayment = Payment::query()->where('order_id', $archivedOrder->id)->firstOrFail();

    // 1. CreditCollectionsTable displays Arabic labels and filters by custom method
    livewire(CurrentShiftCreditCollectionsTable::class)
        ->assertCanSeeTableRecords([$shift2InstapayPayment])
        ->assertSee('إنستاباي')
        ->filterTable('method', 'instapay')
        ->assertCanSeeTableRecords([$shift2InstapayPayment])
        ->filterTable('method', 'cash')
        ->assertCanNotSeeTableRecords([$shift2InstapayPayment]);

    // 2. PaymentsRelationManager displays Arabic labels (including archived) and filters by custom method
    livewire(PaymentsRelationManager::class, [
        'ownerRecord' => $creditOrder,
        'pageClass' => ViewOrder::class,
    ])
        ->assertCanSeeTableRecords([$shift1CashPayment, $shift2InstapayPayment])
        ->assertSee('كاش')
        ->assertSee('إنستاباي')
        ->filterTable('method', 'instapay')
        ->assertCanSeeTableRecords([$shift2InstapayPayment])
        ->assertCanNotSeeTableRecords([$shift1CashPayment]);

    livewire(PaymentsRelationManager::class, [
        'ownerRecord' => $archivedOrder,
        'pageClass' => ViewOrder::class,
    ])
        ->assertCanSeeTableRecords([$archivedPayment])
        ->assertSee('محفظة قديمة');

    // 3. OrderResource filters by configured (including custom and archived) payment methods
    livewire(ListOrders::class)
        ->assertCanSeeTableRecords([$creditOrder, $archivedOrder])
        ->filterTable('payment_method', 'instapay')
        ->assertCanSeeTableRecords([$creditOrder])
        ->assertCanNotSeeTableRecords([$archivedOrder])
        ->filterTable('payment_method', 'legacy_wallet')
        ->assertCanSeeTableRecords([$archivedOrder])
        ->assertCanNotSeeTableRecords([$creditOrder]);

    // 4. ShiftReturnsTable displays Arabic labels (including archived) and filters by refund method
    livewire(ShiftReturnsTable::class, ['pageFilters' => ['filterType' => 'shifts', 'shifts' => [$shift1->id]]])
        ->assertCanSeeTableRecords([$return1, $return2])
        ->assertSee('إنستاباي')
        ->assertSee('محفظة قديمة')
        ->filterTable('refund_method', 'legacy_wallet')
        ->assertCanSeeTableRecords([$return2])
        ->assertCanNotSeeTableRecords([$return1]);
});

it('renders dynamic per-method columns in sort_order and filters by custom and archived methods in shift and period order tables', function () {
    PaymentMethod::query()->create([
        'code' => 'vodafone_cash',
        'label' => 'فودافون كاش',
        'sort_order' => 0,
        'is_active' => true,
    ]);

    $archivedUsed = PaymentMethod::query()->create([
        'code' => 'old_wallet',
        'label' => 'محفظة قديمة',
        'sort_order' => 10,
        'is_active' => true,
    ]);

    PaymentMethod::query()->create([
        'code' => 'never_used',
        'label' => 'وسيلة مهملة',
        'sort_order' => 11,
        'is_active' => false,
    ]);

    $shift = app(ShiftService::class)->startShift(100, $this->admin);
    $burger = SafetyNet::product(price: 100, cost: 40, stock: 20);

    $order1 = SafetyNet::open($shift, $this->admin, 'takeaway');
    SafetyNet::save($order1, [[$burger, 1]]);
    $order1 = app(OrderService::class)->completeOrder($order1->id, ['vodafone_cash' => 75, 'cash' => 25]);

    $order2 = SafetyNet::open($shift, $this->admin, 'takeaway');
    SafetyNet::save($order2, [[$burger, 1]]);
    $order2 = app(OrderService::class)->completeOrder($order2->id, ['old_wallet' => 100]);

    $archivedUsed->update(['is_active' => false]);

    $periodFilters = ['pageFilters' => ['filterType' => 'shifts', 'shifts' => [$shift->id]]];

    foreach ([
        livewire(CurrentShiftOrdersTable::class),
        livewire(PeriodShiftOrdersTable::class, $periodFilters),
    ] as $table) {
        $table->assertSuccessful()
            ->assertTableColumnExists('vodafone_cash')
            ->assertTableColumnExists('cash')
            ->assertTableColumnExists('card')
            ->assertTableColumnExists('talabat_card')
            ->assertTableColumnExists('old_wallet')
            ->assertTableColumnDoesNotExist('never_used')
            ->assertTableColumnStateSet('vodafone_cash', '75.00', (string) $order1->getKey())
            ->assertTableColumnStateSet('old_wallet', '100.00', (string) $order2->getKey())
            ->assertSee('فودافون كاش')
            ->assertSee('محفظة قديمة')
            ->assertSeeInOrder(['مدفوع فودافون كاش', 'مدفوع كاش', 'مدفوع فيزا', 'مدفوع فيزا طلبات', 'مدفوع محفظة قديمة'])
            ->assertDontSee('مدفوع وسيلة مهملة')
            ->filterTable('payment_method', 'vodafone_cash')
            ->assertCanSeeTableRecords([$order1])
            ->assertCanNotSeeTableRecords([$order2])
            ->filterTable('payment_method', 'old_wallet')
            ->assertCanSeeTableRecords([$order2])
            ->assertCanNotSeeTableRecords([$order1]);
    }
});

it('aggregates and renders channel payment mix across active and used archived methods ordered by sort_order with deterministic colors', function () {
    PaymentMethod::query()->create([
        'code' => 'vodafone_cash',
        'label' => 'فودافون كاش',
        'sort_order' => 0,
        'is_active' => true,
    ]);

    $archivedUsed = PaymentMethod::query()->create([
        'code' => 'old_wallet',
        'label' => 'محفظة قديمة',
        'sort_order' => 10,
        'is_active' => true,
    ]);

    PaymentMethod::query()->create([
        'code' => 'never_used',
        'label' => 'وسيلة مهملة',
        'sort_order' => 11,
        'is_active' => false,
    ]);

    $shift = app(ShiftService::class)->startShift(100, $this->admin);
    $burger = SafetyNet::product(price: 100, cost: 40, stock: 20);

    $delivery = SafetyNet::open($shift, $this->admin, 'delivery');
    SafetyNet::save($delivery, [[$burger, 1]]);
    app(OrderService::class)->completeOrder($delivery->id, ['cash' => 25, 'vodafone_cash' => 75]);

    $takeaway = SafetyNet::open($shift, $this->admin, 'takeaway');
    SafetyNet::save($takeaway, [[$burger, 1]]);
    app(OrderService::class)->completeOrder($takeaway->id, ['old_wallet' => 100]);

    $archivedUsed->update(['is_active' => false]);

    $filters = ChannelReportFilters::fromArray([
        'startDate' => now()->subDay()->toDateString(),
        'endDate' => now()->toDateString(),
    ]);

    $mix = app(ChannelPerformanceReportService::class)->paymentMix($filters);

    expect(array_keys($mix['delivery']['methods']))->toBe(['vodafone_cash', 'cash'])
        ->and($mix['delivery']['methods'])->toBe(['vodafone_cash' => 75.0, 'cash' => 25.0])
        ->and($mix['takeaway']['methods'])->toBe(['old_wallet' => 100.0]);

    $vodafoneColor = ChannelPaymentsWidget::colorFor('vodafone_cash');
    expect($vodafoneColor)->toStartWith('#')
        ->and($vodafoneColor)->toBe(ChannelPaymentsWidget::colorFor('vodafone_cash'))
        ->and($vodafoneColor)->not->toBe('#64748b');

    livewire(ChannelPaymentsWidget::class, ['pageFilters' => []])
        ->assertSuccessful()
        ->assertSeeInOrder(['فودافون كاش', 'كاش', 'فيزا', 'فيزا طلبات', 'محفظة قديمة'])
        ->assertSee('75.0%')
        ->assertSee($vodafoneColor)
        ->assertDontSee('وسيلة مهملة');
});

it('exports orders with dynamic custom and archived payment method columns and supports custom methods in WebOrdersTable while keeping web_payment_method untouched', function () {
    PaymentMethod::query()->create([
        'code' => 'vodafone_cash',
        'label' => 'فودافون كاش',
        'sort_order' => 0,
        'is_active' => true,
    ]);

    $archivedUsed = PaymentMethod::query()->create([
        'code' => 'old_wallet',
        'label' => 'محفظة قديمة',
        'sort_order' => 10,
        'is_active' => true,
    ]);

    PaymentMethod::query()->create([
        'code' => 'never_used',
        'label' => 'وسيلة مهملة',
        'sort_order' => 11,
        'is_active' => false,
    ]);

    $shift = app(ShiftService::class)->startShift(100, $this->admin);
    $burger = SafetyNet::product(price: 100, cost: 40, stock: 20);

    $order1 = SafetyNet::open($shift, $this->admin, 'takeaway');
    SafetyNet::save($order1, [[$burger, 1]]);
    $order1 = app(OrderService::class)->completeOrder($order1->id, ['vodafone_cash' => 75, 'cash' => 25])->fresh(['customer', 'user', 'shift', 'payments']);

    $webOrder1 = Order::factory()->create([
        'type' => 'web_delivery',
        'status' => OrderStatus::PENDING,
        'shift_id' => $shift->id,
        'user_id' => $this->admin->id,
        'total' => 100,
        'web_preferences' => ['payment_method' => 'card'],
    ]);
    Payment::factory()->create(['order_id' => $webOrder1->id, 'shift_id' => $shift->id, 'method' => 'vodafone_cash', 'amount' => 100]);

    $webOrder2 = Order::factory()->create([
        'type' => 'web_delivery',
        'status' => OrderStatus::PENDING,
        'shift_id' => $shift->id,
        'user_id' => $this->admin->id,
        'total' => 150,
        'web_preferences' => ['payment_method' => 'cash'],
    ]);
    Payment::factory()->create(['order_id' => $webOrder2->id, 'shift_id' => $shift->id, 'method' => 'old_wallet', 'amount' => 150]);

    $archivedUsed->update(['is_active' => false]);

    // 1. Dynamic columns in CurrentShiftOrdersExporter, PeriodShiftOrdersExporter, WebOrdersExporter
    foreach ([CurrentShiftOrdersExporter::class, PeriodShiftOrdersExporter::class, WebOrdersExporter::class] as $exporterClass) {
        $columnNames = array_map(fn (ExportColumn $column): string => $column->getName(), $exporterClass::getColumns());
        expect($columnNames)->toContain('payment_methods', 'vodafone_cash_amount', 'cash_amount', 'card_amount', 'talabat_card_amount', 'old_wallet_amount')
            ->not->toContain('never_used_amount');
        expect(array_search('vodafone_cash_amount', $columnNames, true))
            ->toBeLessThan(array_search('cash_amount', $columnNames, true));
    }

    $currentColumnNames = array_map(fn (ExportColumn $column): string => $column->getName(), CurrentShiftOrdersExporter::getColumns());
    $currentRow = CurrentShiftOrdersExporter::test(options: ['shift_ids' => [$shift->id]])->export($order1);
    $currentData = array_combine($currentColumnNames, $currentRow);
    expect($currentData['payment_methods'])->toBe('فودافون كاش, كاش')
        ->and($currentData['vodafone_cash_amount'])->toBe('75.00')
        ->and($currentData['cash_amount'])->toBe('25.00')
        ->and($currentData['old_wallet_amount'])->toBe('0.00');

    $periodColumnNames = array_map(fn (ExportColumn $column): string => $column->getName(), PeriodShiftOrdersExporter::getColumns());
    $periodRow = PeriodShiftOrdersExporter::test(options: ['scope' => [null, null, [$shift->id]]])->export($order1);
    $periodData = array_combine($periodColumnNames, $periodRow);
    expect($periodData['payment_methods'])->toBe('فودافون كاش, كاش')
        ->and($periodData['vodafone_cash_amount'])->toBe('75.00');

    $webColumnNames = array_map(fn (ExportColumn $column): string => $column->getName(), WebOrdersExporter::getColumns());
    $webRow = WebOrdersExporter::test()->export($webOrder2->fresh(['customer', 'driver', 'user', 'payments']));
    $webData = array_combine($webColumnNames, $webRow);
    expect($webData['payment_methods'])->toBe('محفظة قديمة')
        ->and($webData['old_wallet_amount'])->toBe('150.00');

    // 2. WebOrdersTable supports custom/archived methods and keeps web_payment_method untouched
    livewire(WebOrdersTable::class)
        ->assertSuccessful()
        ->assertTableColumnExists('vodafone_cash')
        ->assertTableColumnExists('old_wallet')
        ->assertTableColumnDoesNotExist('never_used')
        ->assertSee('فودافون كاش')
        ->assertSee('محفظة قديمة')
        ->filterTable('payment_method', 'vodafone_cash')
        ->assertCanSeeTableRecords([$webOrder1])
        ->assertCanNotSeeTableRecords([$webOrder2])
        ->filterTable('payment_method', 'old_wallet')
        ->assertCanSeeTableRecords([$webOrder2])
        ->assertCanNotSeeTableRecords([$webOrder1])
        ->resetTableFilters()
        ->filterTable('web_payment_method', 'card')
        ->assertCanSeeTableRecords([$webOrder1])
        ->assertCanNotSeeTableRecords([$webOrder2]);
});
