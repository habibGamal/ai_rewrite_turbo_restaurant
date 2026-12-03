<?php

namespace App\Services\Reports;

use App\Services\ShiftsReportService;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Item-line sales after discount, so product figures add up to the order
 * totals the shift report shows.
 *
 * order_items.total is the line before any discount. OrderCalculationService
 * either uses item discounts (orders.discount = their sum) or one order-level
 * discount, never both. A line's net sales are:
 *  - line with an item discount: total minus that discount (capped at the total);
 *  - other line of an order that uses item discounts: total;
 *  - order-level discount: total minus its share of orders.discount,
 *    by the line's weight in orders.sub_total.
 *
 * The rest of the order total (service, tax, fees, equipment, rounding up)
 * is not item sales and stays out of product figures.
 */
final class OrderLineSales
{
    public static function netSql(string $items = 'order_items', string $orders = 'orders'): string
    {
        return '(CASE'
            ." WHEN COALESCE({$items}.item_discount, 0) > 0"
            ." THEN {$items}.total - (CASE WHEN {$items}.item_discount > {$items}.total THEN {$items}.total ELSE {$items}.item_discount END)"
            .' WHEN '.self::flagAlias($orders).'.order_id IS NOT NULL'
            ." THEN {$items}.total"
            ." WHEN COALESCE({$orders}.discount, 0) > 0 AND {$orders}.sub_total > 0"
            ." THEN {$items}.total - ({$orders}.discount * {$items}.total / {$orders}.sub_total)"
            ." ELSE {$items}.total END)";
    }

    /**
     * Joins the flag netSql() needs: which orders use item discounts. Call it
     * on every query that uses netSql()/profitSql(), after joining the orders.
     * A join (not a correlated subquery) keeps MariaDB's ONLY_FULL_GROUP_BY happy.
     */
    public static function joinItemDiscountFlag(QueryBuilder|EloquentBuilder $query, string $orders = 'orders'): void
    {
        $query->leftJoinSub(
            DB::table('order_items')
                ->select('order_id')
                ->where('item_discount', '>', 0)
                ->groupBy('order_id'),
            self::flagAlias($orders),
            self::flagAlias($orders).'.order_id',
            '=',
            "{$orders}.id",
        );
    }

    private static function flagAlias(string $orders): string
    {
        return "{$orders}_item_discounted";
    }

    public static function profitSql(string $items = 'order_items', string $orders = 'orders'): string
    {
        return '('.self::netSql($items, $orders)." - ({$items}.cost * {$items}.quantity))";
    }

    /**
     * Limits orders to the report's shifts: the picked shifts, or the shifts
     * that started in the period (the shift period report's rule), so an
     * overnight shift is never split between two days.
     *
     * @param  array<int|string>|null  $shiftIds  null = use the dates
     */
    public static function scopeToShifts(QueryBuilder $query, string $orders, ?string $startDate, ?string $endDate, ?array $shiftIds, int $defaultDays = 30): void
    {
        if ($shiftIds !== null) {
            $shiftIds === []
                ? $query->whereRaw('1 = 0')
                : $query->whereIn("{$orders}.shift_id", $shiftIds);

            return;
        }

        $query->whereIn("{$orders}.shift_id", app(ShiftsReportService::class)->shiftIdsQuery(
            $startDate ?? now()->subDays($defaultDays)->toDateString(),
            $endDate ?? now()->toDateString(),
        ));
    }
}
