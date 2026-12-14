<?php

namespace App\Services;

use App\Models\OrderItemChange;
use App\Models\User;
use App\Services\Reports\ReportTerminalScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

class CashierCommissionReportService
{
    /**
     * Get cashier performance data query.
     */
    public function getCashierCommissionQuery(array $shiftIds = [], ?Carbon $startDate = null, ?Carbon $endDate = null): Builder
    {
        $terminalScope = app(ReportTerminalScope::class);

        // 1. Orders subquery
        $ordersSub = $terminalScope->orders(
            DB::table('orders')
                ->select([
                    'user_id',
                    DB::raw('COUNT(id) as orders_count'),
                    DB::raw('COALESCE(SUM(total), 0) as orders_total_value'),
                    DB::raw('COUNT(CASE WHEN discount > 0 THEN 1 END) as orders_with_discount_count'),
                    DB::raw('COALESCE(SUM(CASE WHEN discount > 0 THEN total ELSE 0 END), 0) as orders_with_discount_value'),
                    DB::raw('COUNT(CASE WHEN discount = 0 OR discount IS NULL THEN 1 END) as orders_without_discount_count'),
                    DB::raw('COALESCE(SUM(CASE WHEN discount = 0 OR discount IS NULL THEN total ELSE 0 END), 0) as orders_without_discount_value'),
                    DB::raw('COALESCE(SUM(discount), 0) as total_discount_amount'),
                ])
                ->whereNotNull('user_id'),
            'orders.terminal_id',
        );

        if (! empty($shiftIds)) {
            $ordersSub->whereIn('shift_id', $shiftIds);
        } elseif ($startDate && $endDate) {
            $ordersSub->whereBetween('created_at', [$startDate, $endDate]);
        }
        $ordersSub->groupBy('user_id');

        // 2. Item changes subquery
        $changesSub = DB::table('order_item_changes')
            ->select([
                'order_item_changes.user_id',
                DB::raw("COALESCE(SUM(CASE WHEN change_type = 'added' OR delta > 0 THEN (CASE WHEN change_type = 'added' THEN new_quantity ELSE delta END) ELSE 0 END), 0) as items_added_count"),
                DB::raw("COALESCE(SUM(CASE WHEN change_type = 'added' OR delta > 0 THEN (CASE WHEN change_type = 'added' THEN new_quantity ELSE delta END) * unit_price ELSE 0 END), 0) as items_added_value"),
                DB::raw("COALESCE(SUM(CASE WHEN change_type = 'removed' OR delta < 0 THEN (CASE WHEN change_type = 'removed' THEN old_quantity ELSE ABS(delta) END) ELSE 0 END), 0) as items_removed_count"),
                DB::raw("COALESCE(SUM(CASE WHEN change_type = 'removed' OR delta < 0 THEN (CASE WHEN change_type = 'removed' THEN old_quantity ELSE ABS(delta) END) * unit_price ELSE 0 END), 0) as items_removed_value"),
            ])
            ->whereNotNull('order_item_changes.user_id');

        $this->applyChangesScope($changesSub, $shiftIds, $startDate, $endDate);
        $changesSub->groupBy('order_item_changes.user_id');

        // Main users query
        return User::query()
            ->leftJoinSub($ordersSub, 'cashier_orders', function ($join) {
                $join->on('users.id', '=', 'cashier_orders.user_id');
            })
            ->leftJoinSub($changesSub, 'cashier_changes', function ($join) {
                $join->on('users.id', '=', 'cashier_changes.user_id');
            })
            ->select([
                'users.id',
                'users.name',
                'users.email',
                DB::raw('COALESCE(cashier_orders.orders_count, 0) as orders_count'),
                DB::raw('COALESCE(cashier_orders.orders_total_value, 0) as orders_total_value'),
                DB::raw('COALESCE(cashier_orders.orders_with_discount_count, 0) as orders_with_discount_count'),
                DB::raw('COALESCE(cashier_orders.orders_with_discount_value, 0) as orders_with_discount_value'),
                DB::raw('COALESCE(cashier_orders.orders_without_discount_count, 0) as orders_without_discount_count'),
                DB::raw('COALESCE(cashier_orders.orders_without_discount_value, 0) as orders_without_discount_value'),
                DB::raw('COALESCE(cashier_orders.total_discount_amount, 0) as total_discount_amount'),
                DB::raw('COALESCE(cashier_changes.items_added_count, 0) as items_added_count'),
                DB::raw('COALESCE(cashier_changes.items_added_value, 0) as items_added_value'),
                DB::raw('COALESCE(cashier_changes.items_removed_count, 0) as items_removed_count'),
                DB::raw('COALESCE(cashier_changes.items_removed_value, 0) as items_removed_value'),
                DB::raw('(COALESCE(cashier_changes.items_added_count, 0) - COALESCE(cashier_changes.items_removed_count, 0)) as net_items_count'),
                DB::raw('(COALESCE(cashier_changes.items_added_value, 0) - COALESCE(cashier_changes.items_removed_value, 0)) as net_items_value'),
            ])
            ->where(function ($query) {
                $query->whereNotNull('cashier_orders.orders_count')
                    ->orWhereNotNull('cashier_changes.items_added_count');
            });
    }

    /**
     * Get summary stats across all cashiers.
     */
    public function getSummaryStats(array $shiftIds = [], ?Carbon $startDate = null, ?Carbon $endDate = null): array
    {
        $query = $this->getCashierCommissionQuery($shiftIds, $startDate, $endDate);
        $records = $query->get();

        return [
            'total_cashiers' => $records->count(),
            'total_orders' => (int) $records->sum('orders_count'),
            'total_orders_value' => (float) $records->sum('orders_total_value'),
            'orders_with_discount_count' => (int) $records->sum('orders_with_discount_count'),
            'orders_with_discount_value' => (float) $records->sum('orders_with_discount_value'),
            'orders_without_discount_count' => (int) $records->sum('orders_without_discount_count'),
            'orders_without_discount_value' => (float) $records->sum('orders_without_discount_value'),
            'total_discount_amount' => (float) $records->sum('total_discount_amount'),
            'total_items_added' => (float) $records->sum('items_added_count'),
            'total_items_added_value' => (float) $records->sum('items_added_value'),
            'total_items_removed' => (float) $records->sum('items_removed_count'),
            'total_items_removed_value' => (float) $records->sum('items_removed_value'),
            'net_items_value' => (float) $records->sum('net_items_value'),
        ];
    }

    /**
     * Get statistics for a specific cashier.
     */
    public function getCashierStats(int $userId, array $shiftIds = [], ?Carbon $startDate = null, ?Carbon $endDate = null): array
    {
        $query = $this->getCashierCommissionQuery($shiftIds, $startDate, $endDate)
            ->where('users.id', $userId);
        $record = $query->first();

        if (! $record) {
            return [
                'orders_count' => 0,
                'orders_total_value' => 0.0,
                'orders_with_discount_count' => 0,
                'orders_with_discount_value' => 0.0,
                'orders_without_discount_count' => 0,
                'orders_without_discount_value' => 0.0,
                'total_discount_amount' => 0.0,
                'items_added_count' => 0.0,
                'items_added_value' => 0.0,
                'items_removed_count' => 0.0,
                'items_removed_value' => 0.0,
                'net_items_count' => 0.0,
                'net_items_value' => 0.0,
            ];
        }

        return [
            'orders_count' => (int) $record->getAttribute('orders_count'),
            'orders_total_value' => (float) $record->getAttribute('orders_total_value'),
            'orders_with_discount_count' => (int) $record->getAttribute('orders_with_discount_count'),
            'orders_with_discount_value' => (float) $record->getAttribute('orders_with_discount_value'),
            'orders_without_discount_count' => (int) $record->getAttribute('orders_without_discount_count'),
            'orders_without_discount_value' => (float) $record->getAttribute('orders_without_discount_value'),
            'total_discount_amount' => (float) $record->getAttribute('total_discount_amount'),
            'items_added_count' => (float) $record->getAttribute('items_added_count'),
            'items_added_value' => (float) $record->getAttribute('items_added_value'),
            'items_removed_count' => (float) $record->getAttribute('items_removed_count'),
            'items_removed_value' => (float) $record->getAttribute('items_removed_value'),
            'net_items_count' => (float) $record->getAttribute('net_items_count'),
            'net_items_value' => (float) $record->getAttribute('net_items_value'),
        ];
    }

    /**
     * Get removed items summary aggregated by user and item name (optionally scoped to one user).
     *
     * Joined back onto OrderItemChange by representative MIN(id) so Filament tables,
     * summarizers, and queued exports have a unique primary key per group without
     * losing rows when ExportCsv runs find() on the outer query.
     *
     * @return Builder<OrderItemChange>
     */
    public function getRemovedItemsSummaryQuery(
        array $shiftIds = [],
        ?Carbon $startDate = null,
        ?Carbon $endDate = null,
        bool $empty = false,
        ?int $userId = null
    ): Builder {
        $removedQtyExpr = "CASE WHEN order_item_changes.change_type = 'removed' THEN order_item_changes.old_quantity ELSE ABS(order_item_changes.delta) END";

        $removedSub = DB::table('order_item_changes')
            ->select([
                DB::raw('MIN(order_item_changes.id) as rep_id'),
                'order_item_changes.user_id',
                'order_item_changes.product_name as item_name',
                DB::raw('COUNT(*) as removals_count'),
                DB::raw("COALESCE(SUM({$removedQtyExpr}), 0) as removed_quantity"),
                DB::raw("COALESCE(SUM(({$removedQtyExpr}) * order_item_changes.unit_price), 0) as removed_value"),
            ])
            ->where(function (QueryBuilder $query): void {
                $query->where('order_item_changes.change_type', 'removed')
                    ->orWhere('order_item_changes.delta', '<', 0);
            });

        if ($userId !== null) {
            $removedSub->where('order_item_changes.user_id', $userId);
        } else {
            $removedSub->whereNotNull('order_item_changes.user_id');
        }

        $this->applyChangesScope($removedSub, $shiftIds, $startDate, $endDate, $empty);
        $removedSub->groupBy('order_item_changes.user_id', 'order_item_changes.product_name');

        return OrderItemChange::query()
            ->joinSub($removedSub, 'removed_summary', 'order_item_changes.id', '=', 'removed_summary.rep_id')
            ->leftJoin('users', 'users.id', '=', 'removed_summary.user_id')
            ->select([
                'order_item_changes.id',
                'removed_summary.user_id',
                'users.name as user_name',
                'removed_summary.item_name',
                'removed_summary.removals_count',
                'removed_summary.removed_quantity',
                'removed_summary.removed_value',
            ]);
    }

    private function applyChangesScope(
        QueryBuilder $query,
        array $shiftIds = [],
        ?Carbon $startDate = null,
        ?Carbon $endDate = null,
        bool $empty = false
    ): void {
        if ($empty) {
            $query->whereRaw('1 = 0');

            return;
        }

        $terminalScope = app(ReportTerminalScope::class);
        $joinedOrders = false;

        if (! empty($shiftIds)) {
            $query->join('orders', 'orders.id', '=', 'order_item_changes.order_id')
                ->whereIn('orders.shift_id', $shiftIds);
            $joinedOrders = true;
        } elseif ($startDate && $endDate) {
            $query->whereBetween('order_item_changes.created_at', [$startDate, $endDate]);
        }

        if ($terminalScope->active()) {
            if (! $joinedOrders) {
                $query->join('orders', 'orders.id', '=', 'order_item_changes.order_id');
            }
            $terminalScope->orders($query, 'orders.terminal_id');
        }
    }
}
