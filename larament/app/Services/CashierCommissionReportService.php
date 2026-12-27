<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Models\OrderItemChange;
use App\Models\Product;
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

        // 3. Fallback sold items from order_items for orders without added order_item_changes (e.g. instant sales)
        $directItemsSub = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->select([
                'orders.user_id',
                DB::raw('COALESCE(SUM(order_items.quantity), 0) as items_added_count'),
                DB::raw('COALESCE(SUM(COALESCE(order_items.total, order_items.quantity * order_items.price)), 0) as items_added_value'),
            ])
            ->whereNotNull('orders.user_id')
            ->where('orders.status', '!=', OrderStatus::CANCELLED->value)
            ->whereNotExists(function (QueryBuilder $exists): void {
                $exists->select(DB::raw(1))
                    ->from('order_item_changes')
                    ->whereColumn('order_item_changes.order_id', 'orders.id')
                    ->where(function (QueryBuilder $q): void {
                        $q->where('order_item_changes.change_type', 'added')
                            ->orWhere('order_item_changes.delta', '>', 0);
                    });
            });

        $this->applyOrdersScope($directItemsSub, $shiftIds, $startDate, $endDate);
        $directItemsSub->groupBy('orders.user_id');

        // Main users query
        return User::query()
            ->leftJoinSub($ordersSub, 'cashier_orders', function ($join) {
                $join->on('users.id', '=', 'cashier_orders.user_id');
            })
            ->leftJoinSub($changesSub, 'cashier_changes', function ($join) {
                $join->on('users.id', '=', 'cashier_changes.user_id');
            })
            ->leftJoinSub($directItemsSub, 'cashier_direct_items', function ($join) {
                $join->on('users.id', '=', 'cashier_direct_items.user_id');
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
                DB::raw('(COALESCE(cashier_changes.items_added_count, 0) + COALESCE(cashier_direct_items.items_added_count, 0)) as items_added_count'),
                DB::raw('(COALESCE(cashier_changes.items_added_value, 0) + COALESCE(cashier_direct_items.items_added_value, 0)) as items_added_value'),
                DB::raw('COALESCE(cashier_changes.items_removed_count, 0) as items_removed_count'),
                DB::raw('COALESCE(cashier_changes.items_removed_value, 0) as items_removed_value'),
                DB::raw('((COALESCE(cashier_changes.items_added_count, 0) + COALESCE(cashier_direct_items.items_added_count, 0)) - COALESCE(cashier_changes.items_removed_count, 0)) as net_items_count'),
                DB::raw('((COALESCE(cashier_changes.items_added_value, 0) + COALESCE(cashier_direct_items.items_added_value, 0)) - COALESCE(cashier_changes.items_removed_value, 0)) as net_items_value'),
            ])
            ->where(function ($query) {
                $query->whereNotNull('cashier_orders.orders_count')
                    ->orWhereNotNull('cashier_changes.items_added_count')
                    ->orWhereNotNull('cashier_direct_items.items_added_count');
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
     * Get removed items summary aggregated by user and item name.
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
        bool $empty = false
    ): Builder {
        $removedQtyExpr = "CASE WHEN order_item_changes.change_type = 'removed' THEN COALESCE(order_item_changes.old_quantity, ABS(order_item_changes.delta), 0) ELSE COALESCE(ABS(order_item_changes.delta), 0) END";

        $removedSub = DB::table('order_item_changes')
            ->select([
                DB::raw('MIN(order_item_changes.id) as rep_id'),
                'order_item_changes.user_id',
                'order_item_changes.product_name as item_name',
                DB::raw("COALESCE(SUM({$removedQtyExpr}), 0) as removed_quantity"),
                DB::raw("COALESCE(SUM(({$removedQtyExpr}) * order_item_changes.unit_price), 0) as removed_value"),
            ])
            ->whereNotNull('order_item_changes.user_id')
            ->where(function (QueryBuilder $query): void {
                $query->where('order_item_changes.change_type', 'removed')
                    ->orWhere('order_item_changes.delta', '<', 0);
            });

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
                'removed_summary.removed_quantity',
                'removed_summary.removed_value',
            ]);
    }

    /**
     * Get final total items sold / removed summary for a single cashier, aggregated by product.
     *
     * Combines `order_item_changes` recorded for the cashier with `order_items` from
     * non-cancelled orders that do not write added `order_item_changes` (such as instant sales).
     *
     * With `$withoutDiscount`, every order whose `discount` is above zero (it holds item and
     * order discounts alike) is left out entirely, with all its lines and item changes.
     *
     * @return Builder<Product>
     */
    public function getCashierItemsSummaryQuery(
        int $userId,
        array $shiftIds = [],
        ?Carbon $startDate = null,
        ?Carbon $endDate = null,
        bool $empty = false,
        bool $withoutDiscount = false
    ): Builder {
        $addedQtyExpr = "CASE WHEN order_item_changes.change_type = 'added' OR order_item_changes.delta > 0 THEN (CASE WHEN order_item_changes.change_type = 'added' THEN COALESCE(order_item_changes.new_quantity, order_item_changes.delta, 0) ELSE COALESCE(order_item_changes.delta, 0) END) ELSE 0 END";
        $removedQtyExpr = "CASE WHEN order_item_changes.change_type = 'removed' OR order_item_changes.delta < 0 THEN (CASE WHEN order_item_changes.change_type = 'removed' THEN COALESCE(order_item_changes.old_quantity, ABS(order_item_changes.delta), 0) ELSE COALESCE(ABS(order_item_changes.delta), 0) END) ELSE 0 END";

        $changesSub = DB::table('order_item_changes')
            ->select([
                'order_item_changes.product_id',
                DB::raw("COALESCE(SUM({$addedQtyExpr}), 0) as items_sold_count"),
                DB::raw("COALESCE(SUM(({$addedQtyExpr}) * order_item_changes.unit_price), 0) as items_sold_value"),
                DB::raw("COALESCE(SUM({$removedQtyExpr}), 0) as items_removed_count"),
                DB::raw("COALESCE(SUM(({$removedQtyExpr}) * order_item_changes.unit_price), 0) as items_removed_value"),
            ])
            ->where('order_item_changes.user_id', $userId)
            ->whereNotNull('order_item_changes.product_id');

        $this->applyChangesScope($changesSub, $shiftIds, $startDate, $endDate, $empty);

        if ($withoutDiscount) {
            // Aliased: applyChangesScope may already have joined `orders`.
            $changesSub->whereNotExists(function (QueryBuilder $exists): void {
                $exists->select(DB::raw(1))
                    ->from('orders as discounted_orders')
                    ->whereColumn('discounted_orders.id', 'order_item_changes.order_id')
                    ->where('discounted_orders.discount', '>', 0);
            });
        }

        $changesSub->groupBy('order_item_changes.product_id');

        $directItemsSub = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->select([
                'order_items.product_id',
                DB::raw('COALESCE(SUM(order_items.quantity), 0) as items_sold_count'),
                DB::raw('COALESCE(SUM(COALESCE(order_items.total, order_items.quantity * order_items.price)), 0) as items_sold_value'),
            ])
            ->where('orders.user_id', $userId)
            ->where('orders.status', '!=', OrderStatus::CANCELLED->value)
            ->whereNotExists(function (QueryBuilder $exists): void {
                $exists->select(DB::raw(1))
                    ->from('order_item_changes')
                    ->whereColumn('order_item_changes.order_id', 'orders.id')
                    ->where(function (QueryBuilder $q): void {
                        $q->where('order_item_changes.change_type', 'added')
                            ->orWhere('order_item_changes.delta', '>', 0);
                    });
            });

        $this->applyOrdersScope($directItemsSub, $shiftIds, $startDate, $endDate, $empty);

        if ($withoutDiscount) {
            $directItemsSub->where(function (QueryBuilder $query): void {
                $query->whereNull('orders.discount')
                    ->orWhere('orders.discount', '<=', 0);
            });
        }

        $directItemsSub->groupBy('order_items.product_id');

        $combinedSub = DB::table('products as summary_products')
            ->leftJoinSub($changesSub, 'change_items', 'summary_products.id', '=', 'change_items.product_id')
            ->leftJoinSub($directItemsSub, 'direct_items', 'summary_products.id', '=', 'direct_items.product_id')
            ->select([
                'summary_products.id as product_id',
                'summary_products.name as item_name',
                DB::raw('(COALESCE(change_items.items_sold_count, 0) + COALESCE(direct_items.items_sold_count, 0)) as items_sold_count'),
                DB::raw('(COALESCE(change_items.items_sold_value, 0) + COALESCE(direct_items.items_sold_value, 0)) as items_sold_value'),
                DB::raw('COALESCE(change_items.items_removed_count, 0) as items_removed_count'),
                DB::raw('COALESCE(change_items.items_removed_value, 0) as items_removed_value'),
                DB::raw('((COALESCE(change_items.items_sold_count, 0) + COALESCE(direct_items.items_sold_count, 0)) - COALESCE(change_items.items_removed_count, 0)) as net_quantity'),
                DB::raw('((COALESCE(change_items.items_sold_value, 0) + COALESCE(direct_items.items_sold_value, 0)) - COALESCE(change_items.items_removed_value, 0)) as net_value'),
            ])
            ->where(function (QueryBuilder $query): void {
                $query->whereNotNull('change_items.product_id')
                    ->orWhereNotNull('direct_items.product_id');
            });

        return Product::query()
            ->joinSub($combinedSub, 'items_summary', 'products.id', '=', 'items_summary.product_id')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->select([
                'products.id',
                'products.category_id',
                'items_summary.item_name',
                'categories.name as category_name',
                'items_summary.items_sold_count',
                'items_summary.items_sold_value',
                'items_summary.items_removed_count',
                'items_summary.items_removed_value',
                'items_summary.net_quantity',
                'items_summary.net_value',
            ]);
    }

    private function applyOrdersScope(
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

        if (! empty($shiftIds)) {
            $query->whereIn('orders.shift_id', $shiftIds);
        } elseif ($startDate && $endDate) {
            $query->whereBetween('orders.created_at', [$startDate, $endDate]);
        }

        $terminalScope = app(ReportTerminalScope::class);
        if ($terminalScope->active()) {
            $terminalScope->orders($query, 'orders.terminal_id');
        }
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
