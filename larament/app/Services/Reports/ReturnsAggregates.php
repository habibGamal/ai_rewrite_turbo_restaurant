<?php

namespace App\Services\Reports;

use App\Models\PaymentMethod;
use App\Orders\PaymentMethodCatalog;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Returns as reports need them. A refund belongs to the shift (and day) that
 * paid it, not to the original order's. Its profit impact is the refund minus
 * its tax share and minus the cost of what went back to stock; a damaged line
 * loses the refund minus its tax share.
 *
 * A returned line is an item, a custom fee (by amount, quantity 0) or an
 * equipment line. Fee and equipment refunds lose their whole amount (equipment
 * cost was consumed and stays on the order), never move stock, and are left
 * out of the restocked / damaged and quantity figures, which are about items.
 */
class ReturnsAggregates
{
    /**
     * @param  QueryBuilder|array<int|string>  $shiftIds
     * @return array{returnsCount: int, returnsAmount: float, cashRefunds: float, cardRefunds: float, talabatCardRefunds: float, refundMethods: list<array{code: string, label: string, amount: float, is_cash: bool, is_active: bool}>, returnsProfitImpact: float, taxRefunds: float, restockedQuantity: float, damagedQuantity: float, damagedAmount: float, itemsRefunds: float, feesRefunds: float, equipmentRefunds: float}
     */
    public function forShifts(QueryBuilder|array $shiftIds): array
    {
        $scope = fn () => $shiftIds instanceof QueryBuilder ? clone $shiftIds : $shiftIds;

        return $this->summary(
            app(ReportTerminalScope::class)->money(
                DB::table('order_returns')->whereIn('order_returns.shift_id', $scope()),
                'order_returns.terminal_session_id',
            ),
        );
    }

    /**
     * Returns made between two dates (by when the refund was paid).
     *
     * @return array{returnsCount: int, returnsAmount: float, cashRefunds: float, cardRefunds: float, talabatCardRefunds: float, refundMethods: list<array{code: string, label: string, amount: float, is_cash: bool, is_active: bool}>, returnsProfitImpact: float, taxRefunds: float, restockedQuantity: float, damagedQuantity: float, damagedAmount: float, itemsRefunds: float, feesRefunds: float, equipmentRefunds: float}
     */
    public function forPeriod(?string $startDate, ?string $endDate): array
    {
        return $this->summary($this->periodQuery($startDate, $endDate));
    }

    public function periodQuery(?string $startDate, ?string $endDate, string $column = 'order_returns.created_at'): QueryBuilder
    {
        return app(ReportTerminalScope::class)->money(
            DB::table('order_returns')
                ->when($startDate, fn ($query) => $query->where($column, '>=', Carbon::parse($startDate)->startOfDay()))
                ->when($endDate, fn ($query) => $query->where($column, '<=', Carbon::parse($endDate)->endOfDay())),
            'order_returns.terminal_session_id',
        );
    }

    /**
     * Returned item lines (not fees or equipment) joined to the original order
     * (when present) and its item, for grouping by product.
     */
    public function linesQuery(QueryBuilder $returns): QueryBuilder
    {
        return DB::table('order_return_items as ori')
            ->joinSub((clone $returns)->select('order_returns.*'), 'orr', 'orr.id', '=', 'ori.order_return_id')
            ->leftJoin('order_items as roi', 'roi.id', '=', 'ori.order_item_id')
            ->leftJoin('orders as ro', 'ro.id', '=', 'orr.order_id')
            ->whereRaw(self::isItemLineSql('ori'));
    }

    /**
     * Every returned line (items, fees and equipment) joined to the original
     * order (when present), for grouping by an order attribute (type, hour, date...).
     * roi is null on fee, equipment, and direct barcode return lines.
     */
    public function allLinesQuery(QueryBuilder $returns): QueryBuilder
    {
        return DB::table('order_return_items as ori')
            ->joinSub((clone $returns)->select('order_returns.*'), 'orr', 'orr.id', '=', 'ori.order_return_id')
            ->leftJoin('order_items as roi', 'roi.id', '=', 'ori.order_item_id')
            ->leftJoin('orders as ro', 'ro.id', '=', 'orr.order_id');
    }

    /** SQL: true when a return line represents a product (order item or direct barcode return). */
    public static function isItemLineSql(string $items = 'ori'): string
    {
        return "({$items}.order_item_id IS NOT NULL OR {$items}.product_id IS NOT NULL)";
    }

    /** SQL: product ID for both order-linked and direct barcode return item lines. */
    public static function productIdSql(string $items = 'ori', string $orderItems = 'roi'): string
    {
        return "COALESCE({$items}.product_id, {$orderItems}.product_id)";
    }

    /** SQL: order type for a return, falling back to Direct Sale for unreferenced returns. */
    public static function orderTypeSql(string $orders = 'ro', string $returns = 'orr'): string
    {
        return "COALESCE({$orders}.type, {$returns}.order_type, 'instant_sale')";
    }

    /** SQL: the line's quantity when it is an item, else 0. */
    public static function itemQuantitySql(string $items = 'ori'): string
    {
        return 'CASE WHEN '.self::isItemLineSql($items)." THEN {$items}.quantity ELSE 0 END";
    }

    /**
     * Refunded amount per fee name key, for returns in scope.
     *
     * @return array<string, float>
     */
    public function feeRefundsByName(QueryBuilder $returns): array
    {
        return DB::table('order_return_items as ori')
            ->whereIn('ori.order_return_id', (clone $returns)->select('order_returns.id'))
            ->join('order_fees as rf', 'rf.id', '=', 'ori.order_fee_id')
            ->groupBy('rf.name_key')
            ->selectRaw('rf.name_key as name_key, SUM(ori.refund_amount) as amount')
            ->pluck('amount', 'name_key')
            ->map(fn ($amount): float => round((float) $amount, 2))
            ->all();
    }

    /**
     * Refunded uses and amount per equipment id, for returns in scope.
     *
     * @return array<int, array{uses: int, amount: float}>
     */
    public function equipmentRefundsByEquipment(QueryBuilder $returns, ?string $orderType = null): array
    {
        return DB::table('order_return_items as ori')
            ->whereIn('ori.order_return_id', (clone $returns)->select('order_returns.id'))
            ->join('order_equipment as reqp', 'reqp.id', '=', 'ori.order_equipment_id')
            ->when($orderType, fn ($query, $type) => $query
                ->join('orders as ro', 'ro.id', '=', 'reqp.order_id')
                ->where('ro.type', $type))
            ->whereNotNull('reqp.equipment_id')
            ->groupBy('reqp.equipment_id')
            ->selectRaw('reqp.equipment_id as equipment_id, SUM(ori.quantity) as uses, SUM(ori.refund_amount) as amount')
            ->get()
            ->mapWithKeys(fn ($row): array => [(int) $row->equipment_id => ['uses' => (int) $row->uses, 'amount' => round((float) $row->amount, 2)]])
            ->all();
    }

    /** SQL for one line's profit impact: refund − tax − cost of what went back to stock. */
    public static function profitImpactSql(string $items = 'ori', string $orderItems = 'roi'): string
    {
        return "{$items}.refund_amount - COALESCE({$items}.tax_amount, 0) - CASE WHEN {$items}.restocked = 1 THEN {$items}.quantity * COALESCE({$items}.unit_cost, {$orderItems}.cost, 0) ELSE 0 END";
    }

    /**
     * Refund amount and profit impact grouped by an expression over the
     * joined lines (e.g. "ro.type" or "DATE(orr.created_at)").
     *
     * Grouped by the select alias, not by repeating the expression: MySQL
     * merges the orr derived table into the outer query and then may no
     * longer see that the GROUP BY copy of an expression over orr matches
     * the SELECT copy, failing with 1055 under ONLY_FULL_GROUP_BY.
     *
     * @return array<string, array{count: int, amount: float, profit_impact: float, quantity: float}>
     */
    public function groupedBy(QueryBuilder $returns, string $expression): array
    {
        $groupExpression = (string) preg_replace('/\bro\.type\b/', self::orderTypeSql(), $expression);

        $rows = $this->allLinesQuery($returns)
            ->selectRaw("{$groupExpression} as group_key")
            ->selectRaw('COUNT(DISTINCT orr.id) as returns_count')
            ->selectRaw('COALESCE(SUM(ori.refund_amount), 0) as amount')
            ->selectRaw('COALESCE(SUM('.self::profitImpactSql().'), 0) as profit_impact')
            ->selectRaw('COALESCE(SUM('.self::itemQuantitySql().'), 0) as quantity')
            ->groupBy('group_key')
            ->get();

        $result = [];
        foreach ($rows as $row) {
            $result[(string) $row->group_key] = [
                'count' => (int) $row->returns_count,
                'amount' => round((float) $row->amount, 2),
                'profit_impact' => round((float) $row->profit_impact, 2),
                'quantity' => (float) $row->quantity,
            ];
        }

        return $result;
    }

    /**
     * @return array{returnsCount: int, returnsAmount: float, cashRefunds: float, cardRefunds: float, talabatCardRefunds: float, refundMethods: list<array{code: string, label: string, amount: float, is_cash: bool, is_active: bool}>, returnsProfitImpact: float, taxRefunds: float, restockedQuantity: float, damagedQuantity: float, damagedAmount: float, itemsRefunds: float, feesRefunds: float, equipmentRefunds: float}
     */
    private function summary(QueryBuilder $returns): array
    {
        $ids = (clone $returns)->select('order_returns.id');

        $header = (clone $returns)
            ->selectRaw('COUNT(*) as returns_count, COALESCE(SUM(order_returns.total_refund), 0) as amount')
            ->first();

        $refundRows = DB::table('refunds')
            ->whereIn('order_return_id', clone $ids)
            ->select('method')
            ->selectRaw('COALESCE(SUM(amount), 0) as total')
            ->groupBy('method')
            ->get();

        $amountsByMethod = [];
        foreach ($refundRows as $row) {
            $amountsByMethod[(string) $row->method] = round((float) $row->total, 2);
        }

        $refundMethods = app(PaymentMethodCatalog::class)->summarizeAmounts($amountsByMethod);

        $isItemSql = self::isItemLineSql('ori');

        $lines = DB::table('order_return_items as ori')
            ->leftJoin('order_items as roi', 'roi.id', '=', 'ori.order_item_id')
            ->whereIn('ori.order_return_id', clone $ids)
            ->selectRaw('COALESCE(SUM('.self::profitImpactSql().'), 0) as profit_impact')
            ->selectRaw('COALESCE(SUM(COALESCE(ori.tax_amount, 0)), 0) as tax_refunds')
            ->selectRaw("COALESCE(SUM(CASE WHEN {$isItemSql} AND ori.restocked = 1 THEN ori.quantity ELSE 0 END), 0) as restocked_qty")
            ->selectRaw("COALESCE(SUM(CASE WHEN {$isItemSql} AND ori.restocked = 0 THEN ori.quantity ELSE 0 END), 0) as damaged_qty")
            ->selectRaw("COALESCE(SUM(CASE WHEN {$isItemSql} AND ori.restocked = 0 THEN ori.refund_amount ELSE 0 END), 0) as damaged_amount")
            ->selectRaw("COALESCE(SUM(CASE WHEN {$isItemSql} THEN ori.refund_amount ELSE 0 END), 0) as items_refunds")
            ->selectRaw('COALESCE(SUM(CASE WHEN ori.order_fee_id IS NOT NULL THEN ori.refund_amount ELSE 0 END), 0) as fees_refunds')
            ->selectRaw('COALESCE(SUM(CASE WHEN ori.order_equipment_id IS NOT NULL THEN ori.refund_amount ELSE 0 END), 0) as equipment_refunds')
            ->first();

        return [
            'returnsCount' => (int) ($header->returns_count ?? 0),
            'returnsAmount' => round((float) ($header->amount ?? 0), 2),
            'cashRefunds' => round((float) ($amountsByMethod[PaymentMethod::CODE_CASH] ?? 0.0), 2),
            'cardRefunds' => round((float) ($amountsByMethod[PaymentMethod::CODE_CARD] ?? 0.0), 2),
            'talabatCardRefunds' => round((float) ($amountsByMethod[PaymentMethod::CODE_TALABAT_CARD] ?? 0.0), 2),
            'refundMethods' => $refundMethods,
            'returnsProfitImpact' => round((float) ($lines->profit_impact ?? 0), 2),
            'taxRefunds' => round((float) ($lines->tax_refunds ?? 0), 2),
            'restockedQuantity' => (float) ($lines->restocked_qty ?? 0),
            'damagedQuantity' => (float) ($lines->damaged_qty ?? 0),
            'damagedAmount' => round((float) ($lines->damaged_amount ?? 0), 2),
            'itemsRefunds' => round((float) ($lines->items_refunds ?? 0), 2),
            'feesRefunds' => round((float) ($lines->fees_refunds ?? 0), 2),
            'equipmentRefunds' => round((float) ($lines->equipment_refunds ?? 0), 2),
        ];
    }
}
