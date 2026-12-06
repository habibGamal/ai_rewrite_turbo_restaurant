<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\AuditLog;
use App\Models\ExpenceType;
use App\Models\Expense;
use App\Models\Order;
use App\Models\OrderReturn;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\Revenue;
use App\Models\RevenueType;
use App\Models\Shift;
use App\Models\Terminal;
use App\Models\TerminalSession;
use App\Models\User;
use App\Services\ShiftTransfer\ShiftFigures;
use App\Terminals\TerminalSessionService;
use Illuminate\Support\Facades\DB;

/** Stamp a row's created_at (models do not let tests set it). */
function stampAt(string $table, int $id, string $at): void
{
    DB::table($table)->where('id', $id)->update(['created_at' => $at, 'updated_at' => $at]);
}

/**
 * A closed shift that ran two days. One drawer, opening cash 100.
 *
 * 2026-12-01 12:00 order #1 cash 100         (before the cut)
 * 2026-12-01 18:00 order #2 card 60          (before the cut)
 * 2026-12-01 23:50 order #3 80, paid cash 09:00 next day (deferred)
 * 2026-12-02 08:30 order #4 cash 50          (after the cut)
 * expenses 10 (12-01 13:00) and 15 (12-02 12:00); revenues cash 20 (12-01 14:00) and card 30 (12-02 15:00)
 * cash refund 25 on 12-02 10:00 for order #1
 * audit rows on 12-01 12:30 and 12-02 08:35
 * Cut: 12-02 02:00.
 *
 * @return array<string, mixed>
 */
function twoDayShift(?Terminal $terminal = null): array
{
    $terminal ??= Terminal::default();
    $cashier = User::factory()->cashier()->create(['name' => 'كاشير أول']);
    $second = User::factory()->cashier()->create(['name' => 'كاشير ثان']);

    $shift = Shift::query()->create([
        'user_id' => $cashier->id,
        'start_at' => '2026-12-01 10:00:00',
        'end_at' => '2026-12-02 22:00:00',
        'business_date' => '2026-12-01',
        'start_cash' => 100,
        'closed' => true,
    ]);
    $session = app(TerminalSessionService::class)->openOn($shift, $terminal, $cashier, 100);

    $make = function (int $number, float $total, string $at, User $by) use ($shift, $terminal): Order {
        $order = Order::factory()->create([
            'shift_id' => $shift->id,
            'user_id' => $by->id,
            'terminal_id' => $terminal->id,
            'status' => OrderStatus::COMPLETED->value,
            'payment_status' => PaymentStatus::FULL_PAID->value,
            'order_number' => $number,
            'sub_total' => $total,
            'total' => $total,
        ]);
        stampAt('orders', $order->id, $at);

        return $order;
    };
    $pay = function (Order $order, string $method, float $amount, string $at) use ($shift, $session): Payment {
        $payment = Payment::query()->create([
            'order_id' => $order->id,
            'amount' => $amount,
            'method' => $method,
            'shift_id' => $shift->id,
            'terminal_session_id' => $session->id,
        ]);
        stampAt('payments', $payment->id, $at);

        return $payment;
    };

    $o1 = $make(1, 100, '2026-12-01 12:00:00', $cashier);
    $o2 = $make(2, 60, '2026-12-01 18:00:00', $cashier);
    $o3 = $make(3, 80, '2026-12-01 23:50:00', $cashier);
    $o4 = $make(4, 50, '2026-12-02 08:30:00', $second);
    $p1 = $pay($o1, 'cash', 100, '2026-12-01 12:00:00');
    $p2 = $pay($o2, 'card', 60, '2026-12-01 18:00:00');
    $p3 = $pay($o3, 'cash', 80, '2026-12-02 09:00:00');
    $p4 = $pay($o4, 'cash', 50, '2026-12-02 08:30:00');

    $type = ExpenceType::query()->create(['name' => 'نثريات']);
    $e1 = Expense::query()->create(['shift_id' => $shift->id, 'expence_type_id' => $type->id, 'amount' => 10, 'terminal_session_id' => $session->id]);
    $e2 = Expense::query()->create(['shift_id' => $shift->id, 'expence_type_id' => $type->id, 'amount' => 15, 'terminal_session_id' => $session->id]);
    stampAt('expenses', $e1->id, '2026-12-01 13:00:00');
    stampAt('expenses', $e2->id, '2026-12-02 12:00:00');

    $revenueType = RevenueType::factory()->create();
    $r1 = Revenue::factory()->create(['shift_id' => $shift->id, 'revenue_type_id' => $revenueType->id, 'amount' => 20, 'terminal_session_id' => $session->id]);
    $r2 = Revenue::factory()->card()->create(['shift_id' => $shift->id, 'revenue_type_id' => $revenueType->id, 'amount' => 30, 'terminal_session_id' => $session->id]);
    stampAt('revenues', $r1->id, '2026-12-01 14:00:00');
    stampAt('revenues', $r2->id, '2026-12-02 15:00:00');

    $return = OrderReturn::query()->create([
        'order_id' => $o1->id,
        'user_id' => $second->id,
        'shift_id' => $shift->id,
        'total_refund' => 25,
        'reason' => 'اختبار',
        'terminal_session_id' => $session->id,
    ]);
    Refund::query()->create(['order_return_id' => $return->id, 'amount' => 25, 'method' => 'cash']);
    stampAt('order_returns', $return->id, '2026-12-02 10:00:00');

    $audits = [];
    foreach ([['2026-12-01 12:30:00', $o1], ['2026-12-02 08:35:00', $o4]] as [$at, $order]) {
        $log = AuditLog::query()->create([
            'auditable_type' => $order->getMorphClass(),
            'auditable_id' => $order->id,
            'shift_id' => $shift->id,
            'business_date' => '2026-12-01',
            'user_id' => $cashier->id,
            'action' => 'updated',
            'context' => 'test',
        ]);
        DB::table('audit_logs')->where('id', $log->id)->update(['created_at' => $at]);
        $audits[] = $log;
    }

    closeFigures($shift, realShortage: 20);

    return compact('shift', 'session', 'cashier', 'second', 'terminal', 'o1', 'o2', 'o3', 'o4', 'p1', 'p2', 'p3', 'p4', 'e1', 'e2', 'r1', 'r2', 'return', 'audits');
}

/**
 * Store the closing figures the way ShiftService::endShift does: expected cash
 * from the report formula, counted cash short by $realShortage.
 */
function closeFigures(Shift $shift, float $realShortage = 0.0): Shift
{
    $end = app(ShiftFigures::class)->expectedCash($shift->refresh());
    $real = round($end - $realShortage, 2);
    DB::table('shifts')->where('id', $shift->id)->update([
        'end_cash' => $end,
        'real_cash' => $real,
        'losses_amount' => round($realShortage, 2),
        'has_deficit' => $realShortage > 0,
        'closed' => true,
    ]);
    foreach (TerminalSession::query()->where('shift_id', $shift->id)->get() as $session) {
        $session->forceFill(['expected_cash' => app(TerminalSessionService::class)->expectedCash($session)])->saveQuietly();
    }

    return $shift->refresh();
}

/**
 * Every row the operations touch, for exact before/after comparison.
 *
 * @return array<string, mixed>
 */
function transferState(): array
{
    $state = [];
    foreach (['orders', 'payments', 'expenses', 'revenues', 'order_returns', 'refunds', 'external_order_collections', 'external_seller_settlements', 'terminal_sessions', 'terminal_session_handovers'] as $table) {
        $state[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => collect((array) $row)->except(['updated_at'])->all())->all();
    }
    $state['shifts'] = DB::table('shifts')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();
    $state['audit_logs'] = DB::table('audit_logs')->whereNotIn('context', ['shift_split', 'shift_order_move'])->orderBy('id')->get()->map(fn ($row) => (array) $row)->all();

    return $state;
}

/**
 * A small closed shift for moves: orders numbered 1, 2 and 5, each paid in
 * cash at once (50 each), one drawer per given terminal.
 *
 * @param  list<Terminal>  $terminals
 * @return array<string, mixed>
 */
function smallShift(array $terminals = [], string $day = '2026-12-05'): array
{
    $terminals = $terminals ?: [Terminal::default()];
    $cashier = User::factory()->cashier()->create();
    $shift = Shift::query()->create([
        'user_id' => $cashier->id,
        'start_at' => "$day 10:00:00",
        'end_at' => "$day 20:00:00",
        'business_date' => $day,
        'start_cash' => 100 * count($terminals),
        'closed' => true,
    ]);

    $sessions = [];
    foreach ($terminals as $terminal) {
        $sessions[$terminal->id] = app(TerminalSessionService::class)->openOn($shift, $terminal, $cashier, 100);
    }

    $orders = [];
    foreach ([1, 2, 5] as $i => $number) {
        $terminal = $terminals[$i % count($terminals)];
        $order = Order::factory()->create([
            'shift_id' => $shift->id, 'user_id' => $cashier->id, 'terminal_id' => $terminal->id,
            'status' => OrderStatus::COMPLETED->value, 'payment_status' => PaymentStatus::FULL_PAID->value,
            'order_number' => $number, 'sub_total' => 50, 'total' => 50,
        ]);
        stampAt('orders', $order->id, "$day 1".(1 + $i).':00:00');
        $payment = Payment::query()->create(['order_id' => $order->id, 'amount' => 50, 'method' => 'cash', 'shift_id' => $shift->id, 'terminal_session_id' => $sessions[$terminal->id]->id]);
        stampAt('payments', $payment->id, "$day 1".(1 + $i).':00:00');
        $orders[$number] = $order;
    }

    closeFigures($shift);

    return compact('shift', 'sessions', 'orders', 'cashier');
}
