<?php

namespace App\Services\ShiftTransfer;

use App\Enums\OrderStatus;
use App\Models\Shift;
use App\Services\Reports\ReportTerminalScope;
use App\Services\ShiftsReportService;
use Illuminate\Support\Facades\DB;

/**
 * The money figures of one shift as the split and move previews show them.
 * Everything is read straight from the tables (all sales points together), so
 * "before" and "after" can be compared to the cent.
 */
class ShiftFigures
{
    public function __construct(private readonly ShiftsReportService $reports) {}

    /**
     * @return array<string, mixed>
     */
    public function of(Shift $shift): array
    {
        $id = $shift->getKey();

        $payments = DB::table('payments')
            ->where('shift_id', $id)
            ->groupBy('method')
            ->selectRaw('method, SUM(amount) as amount')
            ->pluck('amount', 'method')
            ->map(fn ($amount): float => round((float) $amount, 2))
            ->sortKeys()
            ->all();

        $orders = DB::table('orders')->where('shift_id', $id);

        return [
            'shift_id' => $id,
            'cashier_id' => $shift->user_id,
            'start_at' => $shift->start_at?->toDateTimeString(),
            'end_at' => $shift->end_at?->toDateTimeString(),
            'business_date' => $shift->business_date?->toDateString(),
            'orders_count' => (clone $orders)->count(),
            'completed_count' => (clone $orders)->where('status', OrderStatus::COMPLETED->value)->count(),
            'sales' => round((float) (clone $orders)->where('status', OrderStatus::COMPLETED->value)->sum('total'), 2),
            'payments' => $payments,
            'payments_total' => round(array_sum($payments), 2),
            'expenses' => round((float) DB::table('expenses')->where('shift_id', $id)->sum('amount'), 2),
            'revenues' => round((float) DB::table('revenues')->where('shift_id', $id)->sum('amount'), 2),
            'refunds' => round((float) DB::table('order_returns')->where('shift_id', $id)->sum('total_refund'), 2),
            'start_cash' => round((float) $shift->start_cash, 2),
            'expected_cash' => $this->expectedCash($shift),
            'real_cash' => $shift->real_cash !== null ? round((float) $shift->real_cash, 2) : null,
            'losses' => $shift->losses_amount !== null ? round((float) $shift->losses_amount, 2) : null,
        ];
    }

    /**
     * The expected drawer cash of a shift, with the same formula and scope the
     * shift was closed with («النقدية المتاحة» across all sales points).
     */
    public function expectedCash(Shift $shift): float
    {
        return app(ReportTerminalScope::class)->unscoped(
            fn (): float => round((float) $this->reports->calculateShiftStats($shift)['availableCash'], 2)
        );
    }
}
