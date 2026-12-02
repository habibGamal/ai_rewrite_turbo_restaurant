<?php

use App\Enums\OrderStatus;
use App\Enums\SettingKey;
use App\Filament\Pages\Reports\CurrentShiftReport;
use App\Filament\Pages\Reports\DailyComparisonReport;
use App\Filament\Pages\Reports\PeriodShiftReport;
use App\Filament\Pages\Reports\ShiftLogsReport;
use App\Filament\Pages\ShiftMoney\ShiftMoneyPage;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Widgets\ShiftMoney\ShiftMoneyExpensesTable;
use App\Filament\Widgets\ShiftMoney\ShiftMoneyRevenuesTable;
use App\Filament\Widgets\ShiftMoney\ShiftMoneySummaryStats;
use App\Mcp\Servers\BusinessServer;
use App\Mcp\Tools\SalesBreakdownTool;
use App\Mcp\Tools\ShiftsTool;
use App\Models\Category;
use App\Models\Customer;
use App\Models\ExpenceType;
use App\Models\Expense;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Revenue;
use App\Models\RevenueType;
use App\Models\Shift;
use App\Models\Terminal;
use App\Models\TerminalSession;
use App\Models\User;
use App\Services\ChannelPerformanceReportService;
use App\Services\DailyComparisonReportService;
use App\Services\ProductsSalesReportService;
use App\Services\Reports\Channels\ChannelReportFilters;
use App\Services\Reports\ExpensesRevenuesReportService;
use App\Services\Reports\ReportTerminalScope;
use App\Services\Reports\ReturnsAggregates;
use App\Services\SettingsService;
use App\Services\ShiftLoggingService;
use App\Services\ShiftMoneyService;
use App\Services\ShiftService;
use App\Services\ShiftsReportService;
use App\Terminals\TerminalDeviceService;
use App\Terminals\TerminalException;
use App\Terminals\TerminalSessionResolver;
use App\Terminals\TerminalSessionService;
use App\Terminals\UserTerminalLock;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\ToggleButtons;
use Filament\Schemas\Schema;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Mcp/helpers.php';
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\artisan;
use function Pest\Laravel\post;
use function Pest\Livewire\livewire;

function enableMultiTerminal(bool $enabled = true): void
{
    app(SettingsService::class)->set(SettingKey::FEATURE_MULTI_TERMINAL_ENABLED->value, $enabled);
    app(SettingsService::class)->set(SettingKey::MAX_TERMINALS->value, '3');
}

function lockSale(TerminalSession $session, float $total, ?User $cashier = null, ?Product $product = null): Order
{
    $resolver = app(TerminalSessionResolver::class);
    $resolver->setCurrent($session);

    $customer = Customer::factory()->create();
    $order = Order::factory()->create([
        'shift_id' => $session->shift_id,
        'terminal_id' => $session->terminal_id,
        'user_id' => $cashier?->id ?? $session->user_id,
        'customer_id' => $customer->id,
        'type' => 'takeaway',
        'status' => OrderStatus::COMPLETED,
        'total' => $total,
        'profit' => $total * 0.5,
        'discount' => 0,
    ]);

    $prod = $product ?? Product::factory()->create(['category_id' => Category::factory()->create()->id]);
    OrderItem::factory()->create([
        'order_id' => $order->id,
        'product_id' => $prod->id,
        'quantity' => 1,
        'price' => $total,
        'cost' => $total * 0.5,
        'total' => $total,
    ]);

    Payment::query()->create([
        'order_id' => $order->id,
        'shift_id' => $session->shift_id,
        'amount' => $total,
        'method' => 'cash',
        'paid_at' => now(),
    ]);

    $resolver->flush();

    return $order;
}

describe('UserTerminalLock and ReportTerminalScope precedence', function () {
    it('forces ReportTerminalScope::id() to the locked user terminal regardless of filters, while ignoring lock when multi-terminal is off or user is vendor', function () {
        $admin = User::factory()->admin()->create();
        actingAs($admin);
        openInventoryDay();
        enableMultiTerminal(true);

        $t1 = Terminal::query()->create(['name' => 'منفذ ١']);
        $t2 = Terminal::query()->create(['name' => 'منفذ ٢']);

        $lockedAdmin = User::factory()->admin()->create(['terminal_id' => $t1->id]);
        actingAs($lockedAdmin);

        $scope = app(ReportTerminalScope::class);
        $scope->setFromFilters(['terminal' => 'all']);
        expect($scope->id())->toBe($t1->id);

        $scope->set($t2->id);
        expect($scope->id())->toBe($t1->id);

        // unscoped() temporarily yields whole-shift access even for locked users
        $unscopedId = $scope->unscoped(fn (): ?int => $scope->id());
        expect($unscopedId)->toBeNull()
            ->and($scope->id())->toBe($t1->id);

        // Unlocked admin honors user filter picks
        actingAs($admin);
        $scope->set($t2->id);
        expect($scope->id())->toBe($t2->id);
        $scope->setFromFilters(['terminal' => 'all']);
        expect($scope->id())->toBeNull();

        // Multi-terminal off ignores saved users.terminal_id
        actingAs($lockedAdmin);
        enableMultiTerminal(false);
        expect(UserTerminalLock::forUser($lockedAdmin))->toBeNull()
            ->and($scope->id())->toBeNull();

        // Vendor is never locked even if terminal_id is set
        enableMultiTerminal(true);
        artisan('pos:vendor', ['--password' => 'vendor-secret-1'])->assertSuccessful();
        $vendor = User::query()->onlyVendor()->sole();
        $vendor->forceFill(['terminal_id' => $t1->id])->save();
        expect($vendor->fresh()->isVendor())->toBeTrue()
            ->and(UserTerminalLock::forUser($vendor->fresh()))->toBeNull();
    });

    it('memoizes Terminal exists per user:terminal key, switches cleanly across users, and clears on resetCache', function () {
        $admin = User::factory()->admin()->create();
        actingAs($admin);
        enableMultiTerminal(true);

        $t1 = Terminal::query()->create(['name' => 'منفذ ١']);
        $t2 = Terminal::query()->create(['name' => 'منفذ ٢']);
        $u1 = User::factory()->admin()->create(['terminal_id' => $t1->id]);
        $u2 = User::factory()->admin()->create(['terminal_id' => $t2->id]);

        DB::enableQueryLog();
        DB::flushQueryLog();

        expect(UserTerminalLock::forUser($u1))->toBe($t1->id)
            ->and(UserTerminalLock::forUser($u1))->toBe($t1->id)
            ->and(UserTerminalLock::forUser($u1))->toBe($t1->id);

        $terminalQueriesForU1 = collect(DB::getQueryLog())
            ->filter(fn (array $q): bool => str_contains((string) $q['query'], '"terminals"'))
            ->count();
        expect($terminalQueriesForU1)->toBe(1);

        // Switching user runs its own check for u2:t2 and caches it
        expect(UserTerminalLock::forUser($u2))->toBe($t2->id)
            ->and(UserTerminalLock::forUser($u2))->toBe($t2->id);
        $terminalQueriesTotal = collect(DB::getQueryLog())
            ->filter(fn (array $q): bool => str_contains((string) $q['query'], '"terminals"'))
            ->count();
        expect($terminalQueriesTotal)->toBe(2);

        // Disabling multi-terminal is honored immediately despite cached terminal existence
        enableMultiTerminal(false);
        expect(UserTerminalLock::forUser($u1))->toBeNull();

        // resetCache() clears memoized entries cleanly
        enableMultiTerminal(true);
        UserTerminalLock::resetCache();
        DB::flushQueryLog();
        expect(UserTerminalLock::forUser($u1))->toBe($t1->id);
        $afterReset = collect(DB::getQueryLog())
            ->filter(fn (array $q): bool => str_contains((string) $q['query'], '"terminals"'))
            ->count();
        expect($afterReset)->toBe(1);
        DB::disableQueryLog();
    });
});

describe('Scoped report services, tabs and Livewire report pages', function () {
    beforeEach(function () {
        $this->unlockedAdmin = User::factory()->admin()->create();
        actingAs($this->unlockedAdmin);
        openInventoryDay();
        enableMultiTerminal(true);

        $this->t1 = Terminal::query()->create(['name' => 'منفذ ١']);
        $this->t2 = Terminal::query()->create(['name' => 'منفذ ٢']);
        $this->lockedAdmin = User::factory()->admin()->create(['terminal_id' => $this->t1->id]);

        $this->shift = app(ShiftService::class)->startShift(100, $this->unlockedAdmin, $this->t1);
        $this->s1 = $this->shift->terminalSessions()->sole();
        $this->s2 = app(TerminalSessionService::class)
            ->openDrawer($this->t2, User::factory()->cashier()->create(), 50);

        $this->prod = Product::factory()->create(['category_id' => Category::factory()->create()->id]);
        $this->o1 = lockSale($this->s1, 200, $this->lockedAdmin, $this->prod);
        $this->o2 = lockSale($this->s2, 300, $this->unlockedAdmin, $this->prod);

        // Return 40 on t2
        $ret2 = OrderReturn::query()->create([
            'order_id' => $this->o2->id,
            'user_id' => $this->unlockedAdmin->id,
            'shift_id' => $this->shift->id,
            'terminal_session_id' => $this->s2->id,
            'total_refund' => 40,
            'reverse_stock' => false,
        ]);
        OrderReturnItem::query()->create([
            'order_return_id' => $ret2->id,
            'order_item_id' => $this->o2->items()->sole()->id,
            'quantity' => 1,
            'refund_amount' => 40,
        ]);

        // Expenses: 25 on s1, 60 on s2
        $expType = ExpenceType::factory()->create();
        Expense::query()->create([
            'shift_id' => $this->shift->id,
            'expence_type_id' => $expType->id,
            'amount' => 25,
            'terminal_session_id' => $this->s1->id,
        ]);
        Expense::query()->create([
            'shift_id' => $this->shift->id,
            'expence_type_id' => $expType->id,
            'amount' => 60,
            'terminal_session_id' => $this->s2->id,
        ]);
    });

    it('returns terminal-only figures for locked users across report services and full figures for unlocked users', function () {
        $start = now()->startOfDay()->format('Y-m-d');
        $end = now()->endOfDay()->format('Y-m-d');
        $range = ['startDate' => $start, 'endDate' => $end, 'terminal' => 'all'];

        // Locked user: even with terminal=all, sees only t1 (200 sales, 0 returns, 25 expenses)
        actingAs($this->lockedAdmin);
        $scope = app(ReportTerminalScope::class);
        $scope->setFromFilters($range);

        $productsSummary = app(ProductsSalesReportService::class)->getPeriodSummary($start, $end);
        expect((float) $productsSummary['total_quantity'])->toBe(1.0)
            ->and((float) $productsSummary['total_sales'])->toBe(200.0);

        $dailySummary = app(DailyComparisonReportService::class)->getPeriodSummary($start, $end);
        expect((int) $dailySummary['total_orders'])->toBe(1)
            ->and((float) $dailySummary['total_sales'])->toBe(200.0);

        $shiftIdsQuery = Shift::query()->whereKey($this->shift->id)->select('id')->toBase();

        $expensesSummary = app(ExpensesRevenuesReportService::class)->summary($shiftIdsQuery);
        expect((float) $expensesSummary['orders']['gross'])->toBe(200.0)
            ->and((float) $expensesSummary['orders']['refunds'])->toBe(0.0)
            ->and((float) $expensesSummary['expenses'])->toBe(25.0);

        $channel = app(ChannelPerformanceReportService::class)->report(
            ChannelReportFilters::fromArray(['startDate' => $start, 'endDate' => $end]),
        );
        expect((int) $channel['totals']['orders'])->toBe(1)
            ->and((float) $channel['totals']['net_sales'])->toBe(200.0);

        $returnsTotals = app(ReturnsAggregates::class)->forPeriod($start, $end);
        expect((float) $returnsTotals['returnsAmount'])->toBe(0.0);

        // Unlocked user sees all terminals combined (500 gross - 40 return = 460 net, 85 expenses)
        actingAs($this->unlockedAdmin);
        $scope->setFromFilters($range);

        $unlockedProducts = app(ProductsSalesReportService::class)->getPeriodSummary($start, $end);
        expect((float) $unlockedProducts['total_quantity'])->toBe(2.0)
            ->and((float) $unlockedProducts['total_sales'])->toBe(500.0);

        $unlockedReturns = app(ReturnsAggregates::class)->forPeriod($start, $end);
        expect((float) $unlockedReturns['returnsAmount'])->toBe(40.0);

        $unlockedExpenses = app(ExpensesRevenuesReportService::class)->summary($shiftIdsQuery);
        expect((float) $unlockedExpenses['orders']['gross'])->toBe(500.0)
            ->and((float) $unlockedExpenses['orders']['refunds'])->toBe(40.0)
            ->and((float) $unlockedExpenses['expenses'])->toBe(85.0);
    });

    it('locks report page tabs and filters PeriodShiftReport shifts dropdown to locked terminal shifts', function () {
        // Create another shift exclusively on t2
        app(TerminalSessionService::class)->closeAllOpen($this->shift, $this->unlockedAdmin);
        app(ShiftService::class)->endShift(0);
        $t2OnlyShift = app(ShiftService::class)->startShift(50, $this->unlockedAdmin, $this->t2);

        actingAs($this->lockedAdmin);

        // DailyComparisonReport: locked user gets terminal locked to t1 even when attempting to set filters.terminal='all'
        $dailyPage = livewire(DailyComparisonReport::class)
            ->set('filters.terminal', 'all')
            ->assertSet('filters.terminal', 'all'); // server still enforces t1 inside ReportTerminalScope

        $toggleButtons = collect($dailyPage->instance()->filtersForm(Schema::make($dailyPage->instance()))->getFlatComponents(true))
            ->first(fn ($c) => $c instanceof ToggleButtons && $c->getName() === ReportTerminalScope::FILTER);
        expect($toggleButtons)->not->toBeNull()
            ->and($toggleButtons->isOptionDisabled('all', 'الكل'))->toBeTrue()
            ->and($toggleButtons->isOptionDisabled((string) $this->t2->id, $this->t2->name))->toBeTrue()
            ->and($toggleButtons->isOptionDisabled((string) $this->t1->id, $this->t1->name))->toBeFalse();

        // Visible tabs even when only 1 terminal exists and locked user has 0 sessions on a shift
        $this->t2->update(['is_active' => false]);
        expect(ReportTerminalScope::tabs([$t2OnlyShift->id]))->toHaveKey((string) $this->t1->id);

        // PeriodShiftReport shifts dropdown only lists shifts where locked terminal had a session
        $periodPage = livewire(PeriodShiftReport::class);
        $shiftSelect = collect($periodPage->instance()->filtersForm(Schema::make($periodPage->instance()))->getFlatComponents(withActions: false, withHidden: true))
            ->first(fn ($c) => $c instanceof Select && $c->getName() === 'shifts');
        expect($shiftSelect)->not->toBeNull();
        $options = $shiftSelect->getOptions();
        expect($options)->toHaveKey($this->shift->id)
            ->and($options)->not->toHaveKey($t2OnlyShift->id);

        // CurrentShiftReport opens fine for locked user
        livewire(CurrentShiftReport::class)->assertOk();
    });

    it('filters ShiftLogsReport dropdown and log entries to the selected or locked terminal', function () {
        actingAs($this->unlockedAdmin);
        app(TerminalSessionResolver::class)->setCurrent($this->s1);
        app(ShiftLoggingService::class)->logAction('حفظ تعديلات الطلب', ['order_id' => $this->o1->id]);
        app(TerminalSessionResolver::class)->setCurrent($this->s2);
        app(ShiftLoggingService::class)->logAction('حفظ تعديلات الطلب', ['order_id' => $this->o2->id]);
        app(TerminalSessionResolver::class)->setCurrent(null);
        app(TerminalSessionResolver::class)->setTerminal(null);
        app(ShiftLoggingService::class)->logAction('حفظ تعديلات الطلب', ['order_id' => 999999]);
        app(ShiftLoggingService::class)->logAction('ملاحظة عامة للوردية', ['note' => 'shift-wide']);

        // Create another shift exclusively on t2
        app(TerminalSessionService::class)->closeAllOpen($this->shift, $this->unlockedAdmin);
        app(ShiftService::class)->endShift(0);
        $t2OnlyShift = app(ShiftService::class)->startShift(50, $this->unlockedAdmin, $this->t2);

        actingAs($this->lockedAdmin);
        $component = livewire(ShiftLogsReport::class)
            ->set('data.shift_id', $this->shift->id);

        $entries = $component->get('logEntries');
        $orderIdsInLog = collect($entries)->pluck('context.order_id')->filter()->values()->all();
        expect($orderIdsInLog)->toContain($this->o1->id)
            ->and($orderIdsInLog)->not->toContain($this->o2->id)
            ->and($orderIdsInLog)->not->toContain(999999)
            ->and(collect($entries)->pluck('message')->implode(' '))->toContain('ملاحظة عامة للوردية');

        // Switching to a shift that t1 never participated in clears logEntries
        $component->set('data.shift_id', $t2OnlyShift->id);
        expect($component->get('logEntries'))->toBe([])
            ->and($component->get('selectedShiftInfo'))->toBeNull();
    });
});

describe('UserResource terminal_id field', function () {
    it('shows and saves terminal_id only when multi-terminal is enabled', function () {
        $admin = User::factory()->admin()->create();
        actingAs($admin);

        enableMultiTerminal(true);
        $terminal = Terminal::query()->create(['name' => 'منفذ الاستقبال']);

        $roleId = Role::firstOrCreate(['name' => 'admin', 'guard_name' => 'web'])->id;

        livewire(CreateUser::class)
            ->assertFormFieldExists('terminal_id')
            ->assertFormFieldVisible('terminal_id')
            ->fillForm([
                'name' => 'كاشير مخصص',
                'email' => 'locked-cashier@example.com',
                'password' => 'secret123',
                'passwordConfirmation' => 'secret123',
                'roles' => [$roleId],
                'terminal_id' => $terminal->id,
            ])
            ->call('create')
            ->assertHasNoFormErrors();

        $created = User::query()->where('email', 'locked-cashier@example.com')->sole();
        expect($created->terminal_id)->toBe($terminal->id);

        livewire(EditUser::class, ['record' => $created->id])
            ->assertFormSet(['terminal_id' => $terminal->id]);

        enableMultiTerminal(false);
        livewire(CreateUser::class)->assertFormFieldHidden('terminal_id');
    });
});

describe('POS desk and drawers enforcement for locked users', function () {
    beforeEach(function () {
        $this->unlockedAdmin = User::factory()->admin()->create();
        actingAs($this->unlockedAdmin);
        openInventoryDay();
        enableMultiTerminal(true);

        $this->t1 = Terminal::query()->create(['name' => 'منفذ ١']);
        $this->t2 = Terminal::query()->create(['name' => 'منفذ ٢']);
        $this->lockedUser = User::factory()->admin()->create(['terminal_id' => $this->t1->id]);
    });

    it('restricts OrderController::index desk props and orders to locked terminal', function () {
        $shift = app(ShiftService::class)->startShift(100, $this->lockedUser, $this->t1);
        $s1 = $shift->terminalSessions()->sole();
        $s2 = app(TerminalSessionService::class)->openDrawer($this->t2, User::factory()->cashier()->create(), 50);

        $o1 = lockSale($s1, 100, $this->lockedUser);
        $o2 = lockSale($s2, 200, $this->unlockedAdmin);

        $expType = ExpenceType::factory()->create();
        $e1 = Expense::query()->create(['shift_id' => $shift->id, 'expence_type_id' => $expType->id, 'amount' => 10, 'terminal_session_id' => $s1->id]);
        Expense::query()->create(['shift_id' => $shift->id, 'expence_type_id' => $expType->id, 'amount' => 20, 'terminal_session_id' => $s2->id]);

        actingAs($this->lockedUser);
        $token = (string) app(TerminalDeviceService::class)->bind(request(), $this->t1, $this->lockedUser)->getValue();

        $this->withCookie(TerminalDeviceService::COOKIE, $token)
            ->get(route('orders.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('lockedTerminalId', $this->t1->id)
                ->has('orders', 1)
                ->where('orders.0.id', $o1->id)
                ->has('expenses', 1)
                ->where('expenses.0.id', $e1->id));

        // Unlocked user taking over s1 still sees orders from all terminals with lockedTerminalId = null
        app(TerminalSessionService::class)->handover($s1, $this->unlockedAdmin);
        actingAs($this->unlockedAdmin);
        $this->withCookie(TerminalDeviceService::COOKIE, $token)
            ->get(route('orders.index'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->where('lockedTerminalId', null)
                ->has('orders', 2));
    });

    it('refuses open, handover and closeOther on another terminal while allowing own terminal', function () {
        $otherUser = User::factory()->cashier()->create();
        $shift = app(ShiftService::class)->startShift(100, $this->unlockedAdmin, $this->t1);
        $s1 = $shift->terminalSessions()->sole();
        $s2 = app(TerminalSessionService::class)->openDrawer($this->t2, $otherUser, 50);

        $expectedMessage = 'هذا المستخدم مخصص لمنفذ البيع «منفذ ١» ولا يمكنه العمل على منفذ بيع آخر.';

        // Service level refusal on open & handover for another terminal
        app(TerminalSessionService::class)->close($s2, $this->unlockedAdmin);
        expect(fn () => app(TerminalSessionService::class)->openDrawer($this->t2, $this->lockedUser, 50))
            ->toThrow(TerminalException::class, $expectedMessage);

        $s2Reopened = app(TerminalSessionService::class)->openDrawer($this->t2, $otherUser, 50);
        expect(fn () => app(TerminalSessionService::class)->handover($s2Reopened, $this->lockedUser, 'note'))
            ->toThrow(TerminalException::class, $expectedMessage);

        // HTTP closeOther refusal on t2 session
        actingAs($this->lockedUser);
        post(route('terminals.sessions.close', $s2Reopened), ['note' => 'closing other'])
            ->assertSessionHasErrors(['error' => $expectedMessage]);
        expect($s2Reopened->fresh()->isOpen())->toBeTrue();

        // Handover on own terminal (t1) succeeds
        $tokenT1 = (string) app(TerminalDeviceService::class)->bind(request(), $this->t1, $this->lockedUser)->getValue();
        $this->withCookie(TerminalDeviceService::COOKIE, $tokenT1)
            ->post(route('terminals.handover.store'), ['note' => 'my drawer'])
            ->assertRedirect(route('orders.index'));
        expect($s1->fresh()->user_id)->toBe($this->lockedUser->id);
    });

    it('refuses locked users from saving, completing, cancelling or printing another terminal order while allowing own terminal and unlocked/feature-off', function () {
        app(SettingsService::class)->set(SettingKey::FEATURE_TERMINAL_SEPARATION_ENABLED->value, false);

        $shift = app(ShiftService::class)->startShift(100, $this->lockedUser, $this->t1);
        $s1 = $shift->terminalSessions()->sole();
        app(TerminalSessionService::class)->openDrawer($this->t2, User::factory()->cashier()->create(), 50);

        $product = Product::factory()->create(['category_id' => Category::factory()->create()->id, 'price' => 50, 'cost' => 20]);

        $ownOrder = Order::factory()->create([
            'shift_id' => $shift->id,
            'terminal_id' => $this->t1->id,
            'user_id' => $this->lockedUser->id,
            'type' => 'takeaway',
            'status' => OrderStatus::PROCESSING,
            'total' => 50,
            'sub_total' => 50,
        ]);
        OrderItem::factory()->create([
            'order_id' => $ownOrder->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 50,
            'cost' => 20,
            'total' => 50,
        ]);

        $otherOrder = Order::factory()->create([
            'shift_id' => $shift->id,
            'terminal_id' => $this->t2->id,
            'user_id' => $this->unlockedAdmin->id,
            'type' => 'takeaway',
            'status' => OrderStatus::PROCESSING,
            'total' => 50,
            'sub_total' => 50,
        ]);
        OrderItem::factory()->create([
            'order_id' => $otherOrder->id,
            'product_id' => $product->id,
            'quantity' => 1,
            'price' => 50,
            'cost' => 20,
            'total' => 50,
        ]);

        $tokenT1 = (string) app(TerminalDeviceService::class)->bind(request(), $this->t1, $this->lockedUser)->getValue();
        $expectedMessage = UserTerminalLock::denialMessage($this->lockedUser);

        actingAs($this->lockedUser);

        // Refused on another terminal's order across save, complete, cancel, manage, print
        $this->withCookie(TerminalDeviceService::COOKIE, $tokenT1)
            ->get(route('orders.manage', $otherOrder))
            ->assertForbidden();

        $this->withCookie(TerminalDeviceService::COOKIE, $tokenT1)
            ->postJson(route('orders.save', $otherOrder), [
                'items' => [['product_id' => $product->id, 'quantity' => 1, 'price' => 50]],
            ])
            ->assertForbidden()
            ->assertJsonPath('message', $expectedMessage);

        $this->withCookie(TerminalDeviceService::COOKIE, $tokenT1)
            ->postJson(route('orders.complete', $otherOrder), [
                'cash' => 50,
                'print' => false,
            ])
            ->assertForbidden()
            ->assertJsonPath('message', $expectedMessage);

        $this->withCookie(TerminalDeviceService::COOKIE, $tokenT1)
            ->postJson(route('orders.cancel', $otherOrder))
            ->assertForbidden()
            ->assertJsonPath('message', $expectedMessage);

        $this->withCookie(TerminalDeviceService::COOKIE, $tokenT1)
            ->postJson(route('print', $otherOrder))
            ->assertForbidden()
            ->assertJsonPath('message', $expectedMessage);

        // Allowed on own terminal's order
        $this->withCookie(TerminalDeviceService::COOKIE, $tokenT1)
            ->post(route('orders.save', $ownOrder), [
                'items' => [['product_id' => $product->id, 'quantity' => 1, 'price' => 50]],
            ])
            ->assertRedirect();

        $this->withCookie(TerminalDeviceService::COOKIE, $tokenT1)
            ->post(route('orders.complete', $ownOrder), [
                'cash' => 50,
                'print' => false,
            ])
            ->assertRedirect();
        expect($ownOrder->fresh()->status)->toBe(OrderStatus::COMPLETED);

        // Unlocked admin restores full access when multi-terminal is back on
        app(TerminalSessionService::class)->handover($s1, $this->unlockedAdmin);
        actingAs($this->unlockedAdmin);
        app()->forgetScopedInstances();
        $this->withCookie(TerminalDeviceService::COOKIE, $tokenT1)
            ->post(route('orders.cancel', $otherOrder))
            ->assertRedirect();
        expect($otherOrder->fresh()->status)->toBe(OrderStatus::CANCELLED);

        // Multi-terminal off restores access for user even with terminal_id saved
        app(TerminalSessionService::class)->closeAllOpen($shift, $this->unlockedAdmin);
        app(ShiftService::class)->endShift(0);
        enableMultiTerminal(false);
        $singleShift = app(ShiftService::class)->startShift(100, $this->lockedUser);
        app()->forgetScopedInstances();
        actingAs($this->lockedUser);
        $this->get(route('orders.manage', $otherOrder))->assertOk();
    });

    it('filters instant return candidates and refuses returning another terminal order for locked users', function () {
        app(SettingsService::class)->set(SettingKey::FEATURE_TERMINAL_SEPARATION_ENABLED->value, false);
        app(SettingsService::class)->set(SettingKey::FEATURE_RETURNS_ENABLED->value, true);

        $product = Product::factory()->create(['category_id' => Category::factory()->create()->id, 'price' => 100, 'cost' => 50]);

        // Shift 1: receipt #77 on t1
        $shift1 = app(ShiftService::class)->startShift(100, $this->unlockedAdmin, $this->t1);
        $s1 = $shift1->terminalSessions()->sole();
        $ownOrder = lockSale($s1, 100, $this->lockedUser, $product);
        $ownOrder->update(['order_number' => 77]);
        app(TerminalSessionService::class)->closeAllOpen($shift1, $this->unlockedAdmin);
        app(ShiftService::class)->endShift(0);

        // Shift 2: receipt #77 on t2
        $shift2 = app(ShiftService::class)->startShift(50, $this->unlockedAdmin, $this->t2);
        $s2 = $shift2->terminalSessions()->sole();
        $otherOrder = lockSale($s2, 100, $this->unlockedAdmin, $product);
        $otherOrder->update(['order_number' => 77]);
        app(TerminalSessionService::class)->closeAllOpen($shift2, $this->unlockedAdmin);
        app(ShiftService::class)->endShift(0);

        // Shift 3 (current shift, opened by lockedUser on t1, also t2 opened by another cashier)
        $currentShift = app(ShiftService::class)->startShift(100, $this->lockedUser, $this->t1);
        app(TerminalSessionService::class)->openDrawer($this->t2, User::factory()->cashier()->create(), 50);

        $tokenT1 = (string) app(TerminalDeviceService::class)->bind(request(), $this->t1, $this->lockedUser)->getValue();
        $expectedMessage = UserTerminalLock::denialMessage($this->lockedUser);
        app()->forgetScopedInstances();

        actingAs($this->lockedUser);

        // Lookup by exact #otherOrder->id returns 403 JSON with denialMessage
        $this->withCookie(TerminalDeviceService::COOKIE, $tokenT1)
            ->withCredentials()
            ->getJson(route('pos.instant-returns.lookup', ['number' => '#'.$otherOrder->id]))
            ->assertForbidden()
            ->assertJsonPath('message', $expectedMessage);
        app()->forgetScopedInstances();

        // Lookup by receipt number 77 across prior shifts returns ONLY ownOrder (otherOrder filtered out)
        actingAs($this->lockedUser);
        $this->withCookie(TerminalDeviceService::COOKIE, $tokenT1)
            ->withCredentials()
            ->getJson(route('pos.instant-returns.lookup', ['number' => '77']))
            ->assertOk()
            ->assertJsonPath('order.id', $ownOrder->id);
        app()->forgetScopedInstances();

        // Unlocked admin looking up 77 sees both candidates (t1 and t2)
        app(TerminalSessionService::class)->handover($currentShift->terminalSessions()->where('terminal_id', $this->t1->id)->firstOrFail(), $this->unlockedAdmin);
        actingAs($this->unlockedAdmin);
        app()->forgetScopedInstances();
        $this->withCookie(TerminalDeviceService::COOKIE, $tokenT1)
            ->withCredentials()
            ->getJson(route('pos.instant-returns.lookup', ['number' => '77']))
            ->assertOk()
            ->assertJsonCount(2, 'candidates');
        app()->forgetScopedInstances();

        // Switch back to lockedUser for return execution checks
        app(TerminalSessionService::class)->handover($currentShift->terminalSessions()->where('terminal_id', $this->t1->id)->firstOrFail(), $this->lockedUser);
        actingAs($this->lockedUser);
        app()->forgetScopedInstances();

        // Instant return store on another terminal's order is refused (403 + denialMessage)
        $otherItem = $otherOrder->items()->sole();
        $this->withCookie(TerminalDeviceService::COOKIE, $tokenT1)
            ->withCredentials()
            ->postJson(route('pos.instant-returns.store'), [
                'order_id' => $otherOrder->id,
                'items' => [['order_item_id' => $otherItem->id, 'quantity' => 1, 'restocked' => true]],
                'tenders' => [],
                'reason' => 'تجربة',
                'refund_method' => 'cash',
            ])
            ->assertForbidden()
            ->assertJsonPath('message', $expectedMessage);
        app()->forgetScopedInstances();

        // Instant return store on own terminal's order succeeds
        $ownItem = $ownOrder->items()->sole();
        actingAs($this->lockedUser);
        $this->withCookie(TerminalDeviceService::COOKIE, $tokenT1)
            ->withCredentials()
            ->postJson(route('pos.instant-returns.store'), [
                'order_id' => $ownOrder->id,
                'items' => [['order_item_id' => $ownItem->id, 'quantity' => 1, 'restocked' => true]],
                'tenders' => [],
                'reason' => 'مرتجع سليم',
                'refund_method' => 'cash',
            ])
            ->assertOk();
    });
});

describe('ShiftMoney scoping for locked users', function () {
    beforeEach(function () {
        $this->unlockedAdmin = User::factory()->admin()->create();
        actingAs($this->unlockedAdmin);
        openInventoryDay();
        enableMultiTerminal(true);

        $this->t1 = Terminal::query()->create(['name' => 'منفذ ١']);
        $this->t2 = Terminal::query()->create(['name' => 'منفذ ٢']);
        $this->lockedAdmin = User::factory()->admin()->create(['terminal_id' => $this->t1->id]);

        $this->shift = app(ShiftService::class)->startShift(100, $this->unlockedAdmin, $this->t1);
        $this->s1 = $this->shift->terminalSessions()->sole();
        $this->s2 = app(TerminalSessionService::class)->openDrawer($this->t2, User::factory()->cashier()->create(), 50);

        $this->expType = ExpenceType::factory()->create();
        $this->revType = RevenueType::factory()->create();

        $this->e1 = Expense::query()->create(['shift_id' => $this->shift->id, 'expence_type_id' => $this->expType->id, 'amount' => 15, 'terminal_session_id' => $this->s1->id]);
        $this->e2 = Expense::query()->create(['shift_id' => $this->shift->id, 'expence_type_id' => $this->expType->id, 'amount' => 35, 'terminal_session_id' => $this->s2->id]);
        $this->r1 = Revenue::query()->create(['shift_id' => $this->shift->id, 'revenue_type_id' => $this->revType->id, 'amount' => 40, 'method' => 'cash', 'terminal_session_id' => $this->s1->id]);
        $this->r2 = Revenue::query()->create(['shift_id' => $this->shift->id, 'revenue_type_id' => $this->revType->id, 'amount' => 90, 'method' => 'cash', 'terminal_session_id' => $this->s2->id]);
    });

    it('scopes ShiftMoneyPage, tables, summary stats and mutations while keeping closed-shift recompute whole-shift', function () {
        app(TerminalSessionService::class)->closeAllOpen($this->shift, $this->unlockedAdmin);
        app(ShiftService::class)->endShift(0);
        $this->shift->refresh();
        // Create a shift exclusively on t2 to verify ShiftMoneyPage dropdown hides it
        $t2OnlyShift = app(ShiftService::class)->startShift(75, $this->unlockedAdmin, $this->t2);

        actingAs($this->lockedAdmin);
        app(SettingsService::class)->set(SettingKey::FEATURE_REVENUES_ENABLED->value, true);
        app(SettingsService::class)->set(SettingKey::FEATURE_CLOSED_SHIFT_EDITS_ENABLED->value, true);

        // ShiftMoneySummaryStats sees only t1: start_cash=100, expenses=15, revenues=40, expected=125
        $summary = app(ShiftMoneyService::class)->summary($this->shift);
        expect($summary['start_cash'])->toBe(100.0)
            ->and($summary['expenses'])->toBe(15.0)
            ->and($summary['revenues'])->toBe(40.0)
            ->and($summary['expected_cash'])->toBe(125.0);

        livewire(ShiftMoneySummaryStats::class, ['pageFilters' => ['shift_id' => $this->shift->id]])->assertOk();

        // Expenses & Revenues tables show only t1's rows
        livewire(ShiftMoneyExpensesTable::class, ['pageFilters' => ['shift_id' => $this->shift->id]])
            ->assertCanSeeTableRecords([$this->e1])
            ->assertCanNotSeeTableRecords([$this->e2]);

        livewire(ShiftMoneyRevenuesTable::class, ['pageFilters' => ['shift_id' => $this->shift->id]])
            ->assertCanSeeTableRecords([$this->r1])
            ->assertCanNotSeeTableRecords([$this->r2]);

        // ShiftMoneyPage dropdown excludes shifts where locked terminal had no session
        $page = livewire(ShiftMoneyPage::class);
        $select = collect($page->instance()->filtersForm(Schema::make($page->instance()))->getFlatComponents(true))
            ->first(fn ($c) => $c instanceof Select && $c->getName() === 'shift_id');
        expect($select)->not->toBeNull()
            ->and($select->getOptions())->toHaveKey($this->shift->id)
            ->and($select->getOptions())->not->toHaveKey($t2OnlyShift->id);

        // Server-side guards refuse empty session with prompt message and another terminal's session with denial message
        expect(fn () => app(ShiftMoneyService::class)->addExpense($this->shift, [
            'expence_type_id' => $this->expType->id,
            'amount' => 10,
        ], 'تعديل'))
            ->toThrow(ValidationException::class, 'اختر منفذ البيع.');

        expect(fn () => app(ShiftMoneyService::class)->addExpense($this->shift, [
            'expence_type_id' => $this->expType->id,
            'amount' => 10,
            'terminal_session_id' => $this->s2->id,
        ], 'تعديل'))
            ->toThrow(ValidationException::class);

        expect(fn () => app(ShiftMoneyService::class)->updateExpense($this->e2, ['amount' => 50], 'تعديل'))
            ->toThrow(AuthorizationException::class);

        // Mutating own terminal's expense recomputes whole-shift end_cash using unscoped()
        // Whole shift before: s1 (100 - 15 + 40 = 125) + s2 (50 - 35 + 90 = 105) = 230
        // Update e1 from 15 to 25 -> whole shift should become 220, NOT 115!
        app(ShiftMoneyService::class)->updateExpense($this->e1, ['amount' => 25], 'تصحيح مصروف منفذ ١');
        expect((float) $this->shift->fresh()->end_cash)->toBe(220.0);
    });
});

describe('Whole-shift close, shiftIdsQuery unscoped(), and MCP analytics isolation', function () {
    beforeEach(function () {
        $this->unlockedAdmin = User::factory()->admin()->create();
        actingAs($this->unlockedAdmin);
        openInventoryDay();
        enableMultiTerminal(true);

        $this->t1 = Terminal::query()->create(['name' => 'منفذ ١']);
        $this->t2 = Terminal::query()->create(['name' => 'منفذ ٢']);
        $this->t3 = Terminal::query()->create(['name' => 'منفذ ٣']);
        $this->lockedOnT1 = User::factory()->admin()->create(['terminal_id' => $this->t1->id]);
        $this->lockedOnT3 = User::factory()->admin()->create(['terminal_id' => $this->t3->id]);
    });

    it('stores whole-shift end_cash when a locked user (even with no session in the shift) ends a shift across two terminals', function () {
        $shift = app(ShiftService::class)->startShift(100, $this->unlockedAdmin, $this->t1);
        $s1 = $shift->terminalSessions()->sole();
        $s2 = app(TerminalSessionService::class)->openDrawer($this->t2, User::factory()->cashier()->create(), 50);

        lockSale($s1, 200, $this->lockedOnT1);
        lockSale($s2, 300, $this->unlockedAdmin);

        $expType = ExpenceType::factory()->create();
        Expense::query()->create(['shift_id' => $shift->id, 'expence_type_id' => $expType->id, 'amount' => 25, 'terminal_session_id' => $s1->id]);
        Expense::query()->create(['shift_id' => $shift->id, 'expence_type_id' => $expType->id, 'amount' => 60, 'terminal_session_id' => $s2->id]);

        app(TerminalSessionService::class)->closeAllOpen($shift, $this->unlockedAdmin);

        // t3 had NO session in this shift; verify unscoped() bypasses shiftIdsQuery() lock AND endShift() stores whole-shift 565
        actingAs($this->lockedOnT3);
        expect(app(ShiftsReportService::class)->shiftIdsQuery(shiftIds: [$shift->id])->pluck('id')->all())->toBe([])
            ->and(app(ReportTerminalScope::class)->unscoped(
                fn (): array => app(ShiftsReportService::class)->shiftIdsQuery(shiftIds: [$shift->id])->pluck('id')->all()
            ))->toBe([$shift->id]);

        // Whole shift expected cash = (100 + 200 - 25) + (50 + 300 - 60) = 275 + 290 = 565
        $ended = app(ShiftService::class)->endShift(0);
        expect((float) $ended->fresh()->end_cash)->toBe(565.0);
    });

    it('keeps MCP SalesBreakdownTool and ShiftsTool whole-shop for locked users matching unlocked results', function () {
        $shift = app(ShiftService::class)->startShift(100, $this->unlockedAdmin, $this->t1);
        $s1 = $shift->terminalSessions()->sole();
        $s2 = app(TerminalSessionService::class)->openDrawer($this->t2, User::factory()->cashier()->create(), 50);

        lockSale($s1, 200, $this->lockedOnT1);
        $o2 = lockSale($s2, 300, $this->unlockedAdmin);

        $ret2 = OrderReturn::query()->create([
            'order_id' => $o2->id,
            'user_id' => $this->unlockedAdmin->id,
            'shift_id' => $shift->id,
            'terminal_session_id' => $s2->id,
            'total_refund' => 40,
            'reverse_stock' => false,
        ]);
        OrderReturnItem::query()->create([
            'order_return_id' => $ret2->id,
            'order_item_id' => $o2->items()->sole()->id,
            'quantity' => 1,
            'refund_amount' => 40,
        ]);

        // Pre-seed scope filter as locked user before invoking MCP tools
        actingAs($this->lockedOnT1);
        app(ReportTerminalScope::class)->setFromFilters(['terminal' => (string) $this->t1->id]);

        $lockedSales = mcpJson(BusinessServer::actingAs($this->lockedOnT1)->tool(SalesBreakdownTool::class, [
            'group_by' => 'channel',
            'period' => 'today',
        ]))['data'];
        $unlockedSales = mcpJson(BusinessServer::actingAs($this->unlockedAdmin)->tool(SalesBreakdownTool::class, [
            'group_by' => 'channel',
            'period' => 'today',
        ]))['data'];

        expect($lockedSales)->toBe($unlockedSales)
            ->and((float) $lockedSales['rows'][0]['net_sales'])->toBe(460.0);

        $lockedShifts = mcpJson(BusinessServer::actingAs($this->lockedOnT1)->tool(ShiftsTool::class, [
            'period' => 'today',
        ]))['data'];
        $unlockedShifts = mcpJson(BusinessServer::actingAs($this->unlockedAdmin)->tool(ShiftsTool::class, [
            'period' => 'today',
        ]))['data'];

        expect($lockedShifts)->toBe($unlockedShifts)
            ->and($lockedShifts['shifts_in_period'])->toBe(1)
            ->and((float) $lockedShifts['shifts'][0]['net_sales'])->toBe(460.0);
    });
});
