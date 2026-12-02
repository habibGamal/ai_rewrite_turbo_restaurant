<?php

use App\Enums\OptionalFeature;
use App\Enums\SettingKey;
use App\Filament\Widgets\CurrentShiftMoneyInfoStats;
use App\Filament\Widgets\CurrentShiftOrdersTable;
use App\Filament\Widgets\PeriodShiftMoneyInfoStats;
use App\Filament\Widgets\PeriodShiftOrdersTable;
use App\Filament\Widgets\Returns\ReturnsReportStats;
use App\Models\Customer;
use App\Models\ExternalOrder;
use App\Models\ExternalOrderCollection;
use App\Models\ExternalSeller;
use App\Models\PaymentMethod;
use App\Models\Terminal;
use App\Models\User;
use App\Orders\Tenders;
use App\Services\FeatureService;
use App\Services\Orders\OrderReturnService;
use App\Services\Orders\OrderService;
use App\Services\Reports\ReportTerminalScope;
use App\Services\Reports\ReturnsAggregates;
use App\Services\SettingsService;
use App\Services\ShiftService;
use App\Services\ShiftsReportService;
use App\Terminals\TerminalSessionResolver;
use App\Terminals\TerminalSessionService;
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

it('excludes custom non-cash methods from terminal breakdown and shift closing while aggregating all methods dynamically', function () {
    PaymentMethod::query()->create([
        'code' => 'instapay',
        'label' => 'إنستاباي',
        'sort_order' => 4,
        'is_active' => true,
    ]);

    PaymentMethod::query()->create([
        'code' => 'old_wallet',
        'label' => 'محفظة قديمة',
        'sort_order' => 5,
        'is_active' => false,
    ]);

    $shift = app(ShiftService::class)->startShift(100, $this->admin);
    $session = $shift->terminalSessions()->sole();
    $burger = SafetyNet::product(price: 50, cost: 20, stock: 20);

    $order = SafetyNet::open($shift, $this->admin, 'takeaway');
    SafetyNet::save($order, [[$burger, 3]]); // 150
    app(OrderService::class)->completeOrder($order->id, [
        'cash' => 60,
        'instapay' => 90,
    ]);

    $seller = ExternalSeller::query()->create(['name' => 'مخبز', 'is_active' => true]);
    $externalOrder = ExternalOrder::query()->create([
        'host_order_id' => $order->id,
        'external_seller_id' => $seller->id,
        'seller_name' => $seller->name,
        'total' => 50,
    ]);
    ExternalOrderCollection::query()->create([
        'external_order_id' => $externalOrder->id,
        'shift_id' => $shift->id,
        'terminal_session_id' => $session->id,
        'method' => 'cash',
        'amount' => 20,
        'user_id' => $this->admin->id,
    ]);
    ExternalOrderCollection::query()->create([
        'external_order_id' => $externalOrder->id,
        'shift_id' => $shift->id,
        'terminal_session_id' => $session->id,
        'method' => 'instapay',
        'amount' => 30,
        'user_id' => $this->admin->id,
    ]);

    app(OrderReturnService::class)->processReturn(
        order: $order->fresh(),
        returnItems: [['order_item_id' => $order->items()->value('id'), 'quantity' => 1]],
        reason: 'اختبار',
        refundDistribution: [
            ['method' => 'cash', 'amount' => 10],
            ['method' => 'instapay', 'amount' => 40],
        ],
        shiftId: $shift->id,
    );

    $breakdown = app(TerminalSessionService::class)->breakdown($session->fresh());

    expect($breakdown['opening'])->toBe(100.0)
        ->and($breakdown['payments'])->toBe(60.0)
        ->and($breakdown['external'])->toBe(20.0)
        ->and($breakdown['refunds'])->toBe(10.0)
        ->and($breakdown['expected'])->toBe(170.0);

    $closed = app(ShiftService::class)->endShift(170.0);

    expect((float) $closed->end_cash)->toBe(170.0)
        ->and((float) $closed->losses_amount)->toBe(0.0)
        ->and($closed->has_deficit)->toBeFalse();

    $shiftStats = app(ShiftsReportService::class)->calculateShiftStats($closed);
    $periodStats = app(ShiftsReportService::class)->calculatePeriodStats(null, null, [$closed->id]);
    $returnsSummary = app(ReturnsAggregates::class)->forShifts([$closed->id]);

    foreach ([$shiftStats, $periodStats] as $stats) {
        expect((float) $stats['availableCash'])->toBe(170.0)
            ->and((float) $stats['cashPayments'])->toBe(60.0)
            ->and((float) $stats['totalPayments'])->toBe(150.0)
            ->and((float) $stats['cashRefunds'])->toBe(10.0);

        $codes = array_column($stats['paymentMethods'], 'code');
        expect($codes)->toBe(['cash', 'card', 'talabat_card', 'instapay'])
            ->not->toContain('old_wallet');

        $instapay = collect($stats['paymentMethods'])->firstWhere('code', 'instapay');
        expect($instapay)->toMatchArray([
            'code' => 'instapay',
            'label' => 'إنستاباي',
            'amount' => 90.0,
            'is_cash' => false,
            'is_active' => true,
        ]);
    }

    expect($returnsSummary['cashRefunds'])->toBe(10.0)
        ->and(array_column($returnsSummary['refundMethods'], 'code'))->toBe(['cash', 'card', 'talabat_card', 'instapay'])
        ->not->toContain('old_wallet');
});

it('renders dynamic active and archived-with-activity payment and refund stats and dispatches filterUpdate', function () {
    PaymentMethod::query()->create([
        'code' => 'instapay',
        'label' => 'إنستاباي',
        'sort_order' => 4,
        'is_active' => true,
    ]);

    $archivedUsed = PaymentMethod::query()->create([
        'code' => 'archived_used',
        'label' => 'محفظة مؤرشفة',
        'sort_order' => 5,
        'is_active' => true,
    ]);

    PaymentMethod::query()->create([
        'code' => 'archived_unused',
        'label' => 'وسيلة مهملة',
        'sort_order' => 6,
        'is_active' => false,
    ]);

    $shift = app(ShiftService::class)->startShift(100, $this->admin);
    $burger = SafetyNet::product(price: 100, cost: 40, stock: 30);

    // Order 1 paid with instapay (100)
    $order1 = SafetyNet::open($shift, $this->admin, 'takeaway');
    SafetyNet::save($order1, [[$burger, 1]]);
    $order1 = app(OrderService::class)->completeOrder($order1->id, ['instapay' => 100]);

    // Order 2 paid with archived_used (200), partially returned with archived_used (100)
    $order2 = SafetyNet::open($shift, $this->admin, 'takeaway');
    SafetyNet::save($order2, [[$burger, 2]]);
    $order2 = app(OrderService::class)->completeOrder($order2->id, ['archived_used' => 200]);

    app(OrderReturnService::class)->processReturn(
        order: $order2->fresh(),
        returnItems: [['order_item_id' => $order2->items()->value('id'), 'quantity' => 1]],
        reason: 'مرتجع مخصص',
        refundDistribution: [['method' => 'archived_used', 'amount' => 100]],
        shiftId: $shift->id,
    );

    // Archive archived_used after taking payment & refund
    $archivedUsed->update(['is_active' => false]);

    $periodFilters = ['pageFilters' => ['filterType' => 'shifts', 'shifts' => [$shift->id]]];

    // 1. CurrentShiftMoneyInfoStats & PeriodShiftMoneyInfoStats with DEFERRED_PAYMENT on
    foreach ([
        livewire(CurrentShiftMoneyInfoStats::class),
        livewire(PeriodShiftMoneyInfoStats::class, $periodFilters),
    ] as $component) {
        $component->assertSuccessful()
            ->assertSee('النقود المدفوعة كاش')
            ->assertSee('النقود المدفوعة فيزا')
            ->assertSee('النقود المدفوعة فيزا طلبات')
            ->assertSee('النقود المدفوعة إنستاباي')
            ->assertSee('100.00 جنيه')
            ->assertSee('النقود المدفوعة محفظة مؤرشفة')
            ->assertSee('200.00 جنيه')
            ->assertDontSee('وسيلة مهملة')
            ->assertSee('300.00 جنيه') // total received in إجمالي المحصل
            ->assertSee('محفظة مؤرشفة 100.00') // dynamic refund split in ReturnsStats
            ->assertSeeHtml("payment_method: 'instapay'")
            ->assertSeeHtml("payment_method: 'archived_used'");
    }

    // 2. CreditReconciliationStats when DEFERRED_PAYMENT is off uses dynamic description
    app(FeatureService::class)->updateFeatures([
        OptionalFeature::DEFERRED_PAYMENT->value => false,
    ]);

    livewire(CurrentShiftMoneyInfoStats::class)
        ->assertSuccessful()
        ->assertSee('300.00 جنيه')
        ->assertSee('كاش + فيزا + فيزا طلبات + إنستاباي + محفظة مؤرشفة')
        ->assertDontSee('وسيلة مهملة');

    // 3. ReturnsReportStats renders dynamic refund cards
    livewire(ReturnsReportStats::class, $periodFilters)
        ->assertSuccessful()
        ->assertSee('رد كاش')
        ->assertSee('رد فيزا')
        ->assertSee('رد فيزا طلبات')
        ->assertSee('رد إنستاباي')
        ->assertSee('رد محفظة مؤرشفة')
        ->assertSee('100.00 جنيه')
        ->assertDontSee('وسيلة مهملة');

    // 4. Clicking stat card dispatches filterUpdate -> filters CurrentShiftOrdersTable & PeriodShiftOrdersTable
    livewire(CurrentShiftOrdersTable::class)
        ->dispatch('filterUpdate', filter: ['payment_method' => 'instapay'])
        ->assertCanSeeTableRecords([$order1])
        ->assertCanNotSeeTableRecords([$order2]);

    livewire(PeriodShiftOrdersTable::class, $periodFilters)
        ->dispatch('filterUpdate', filter: ['payment_method' => 'archived_used'])
        ->assertCanSeeTableRecords([$order2])
        ->assertCanNotSeeTableRecords([$order1]);
});

it('scopes dynamic payment methods per terminal, respects sort_order, and handles archived refund-only methods and pay-later reconciliation', function () {
    app(SettingsService::class)->set(SettingKey::FEATURE_MULTI_TERMINAL_ENABLED->value, true);

    $front = Terminal::query()->create(['name' => 'منفذ ١']);
    $back = Terminal::query()->create(['name' => 'منفذ ٢']);

    $vodafone = PaymentMethod::query()->create([
        'code' => 'vodafone_cash',
        'label' => 'فودافون كاش',
        'sort_order' => 0,
        'is_active' => true,
    ]);

    $archivedUsedOnFront = PaymentMethod::query()->create([
        'code' => 'front_archived',
        'label' => 'محفظة أمامية',
        'sort_order' => 10,
        'is_active' => true,
    ]);

    $shift1 = app(ShiftService::class)->startShift(100, $this->admin, $front);
    $frontSession = $shift1->terminalSessions()->sole();
    $backCashier = User::factory()->cashier()->create();
    $backSession = app(TerminalSessionService::class)->openDrawer($back, $backCashier, 50);

    $burger = SafetyNet::product(price: 100, cost: 40, stock: 30);

    // Front order: 100 paid with front_archived (then archived), plus pay-later order of 100 with 40 vodafone_cash now
    app(TerminalSessionResolver::class)->setCurrent($frontSession);
    $frontOrder = SafetyNet::open($shift1, $this->admin, 'takeaway');
    SafetyNet::save($frontOrder, [[$burger, 1]]);
    app(OrderService::class)->completeOrder($frontOrder->id, ['front_archived' => 100]);

    $customer = Customer::factory()->create();
    $creditOrder = SafetyNet::open($shift1, $this->admin, 'companies');
    $creditOrder->update(['customer_id' => $customer->id]);
    SafetyNet::save($creditOrder, [[$burger, 1]]);
    app(OrderService::class)->completeOrder($creditOrder->id, ['vodafone_cash' => 40]);

    // Back order: 30 cash + 70 vodafone_cash
    app(TerminalSessionResolver::class)->setCurrent($backSession);
    $backOrder = SafetyNet::open($shift1, $this->admin, 'takeaway');
    SafetyNet::save($backOrder, [[$burger, 1]]);
    app(OrderService::class)->completeOrder($backOrder->id, ['cash' => 30, 'vodafone_cash' => 70]);
    app(TerminalSessionResolver::class)->flush();

    $archivedUsedOnFront->update(['is_active' => false]);

    $reports = app(ShiftsReportService::class);
    $scope = app(ReportTerminalScope::class);

    // Back terminal scope should NOT include front_archived
    $scope->set($back->id);
    $backStats = $reports->calculateShiftStats($shift1->fresh());
    expect(array_column($backStats['paymentMethods'], 'code'))
        ->toBe(['vodafone_cash', 'cash', 'card', 'talabat_card'])
        ->and((float) $backStats['availableCash'])->toBe(80.0)
        ->and((float) $backStats['totalPayments'])->toBe(100.0);

    // Front terminal scope should include front_archived and sort vodafone_cash first
    $scope->set($front->id);
    $frontStats = $reports->calculateShiftStats($shift1->fresh());
    expect(array_column($frontStats['paymentMethods'], 'code'))
        ->toBe(['vodafone_cash', 'cash', 'card', 'talabat_card', 'front_archived'])
        ->and((float) $frontStats['availableCash'])->toBe(100.0)
        ->and((float) $frontStats['totalPayments'])->toBe(140.0);

    // Reset terminal scope and close shift 1, then collect remaining 60 on shift 2 via vodafone_cash and refund frontOrder via front_archived
    $scope->set(null);
    app(TerminalSessionService::class)->closeAllOpen($shift1, $this->admin);
    $closed1 = app(ShiftService::class)->endShift(180);
    expect((float) $closed1->end_cash)->toBe(180.0);

    $shift2 = app(ShiftService::class)->startShift(200, $this->admin, $front);
    app(OrderService::class)->collectRemaining($creditOrder->id, Tenders::fromArray(['vodafone_cash' => 60]));

    // Force a refund row using archived method in shift 2 to verify archived refund-only activity shows in shift 2
    $return2 = app(OrderReturnService::class)->processReturn(
        order: $frontOrder->fresh(),
        returnItems: [['order_item_id' => $frontOrder->items()->value('id'), 'quantity' => 1]],
        reason: 'مرتجع قديم',
        refundDistribution: [['method' => 'vodafone_cash', 'amount' => 100]],
        shiftId: $shift2->id,
    );
    $return2->refunds()->update(['method' => 'front_archived']);

    $s1 = $reports->calculateShiftStats($closed1->fresh());
    $s2 = $reports->calculateShiftStats($shift2->fresh());
    $period = $reports->calculatePeriodStats(null, null, [$closed1->id, $shift2->id]);

    foreach ([$s1, $s2, $period] as $stats) {
        expect(round((float) $stats['sales'] - $stats['uncollectedCredit'] + $stats['previousCollections'], 2))
            ->toBe(round((float) $stats['totalPayments'], 2));
    }

    expect(array_column($s2['paymentMethods'], 'code'))->toContain('front_archived')
        ->and(array_column($s2['refundMethods'], 'code'))->toContain('front_archived')
        ->and((float) $s2['availableCash'])->toBe(200.0);
});
