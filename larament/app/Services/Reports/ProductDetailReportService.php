<?php

namespace App\Services\Reports;

use App\Enums\OrderStatus;
use App\Models\Product;
use App\Services\ProductsSalesReportService;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Sales of a single product inside the same scope as the products sales
 * performance report: completed orders in the report's shifts (or dates),
 * narrowed to the picked sales point.
 */
class ProductDetailReportService
{
    private const PROFIT_SQL = 'order_items.total - (order_items.cost * order_items.quantity)';

    /**
     * @param  array<int|string>|null  $shiftIds  null = use the dates
     */
    public function itemsQuery(int $productId, ?string $startDate, ?string $endDate, ?array $shiftIds): QueryBuilder
    {
        $query = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->where('order_items.product_id', $productId)
            ->where('orders.status', OrderStatus::COMPLETED);

        app(ReportTerminalScope::class)->orders($query, 'orders.terminal_id');

        if ($shiftIds !== null) {
            return $shiftIds === []
                ? $query->whereRaw('1 = 0')
                : $query->whereIn('orders.shift_id', $shiftIds);
        }

        return $query->whereBetween('orders.created_at', [
            Carbon::parse($startDate ?? now()->subDays(29)->toDateString())->startOfDay(),
            Carbon::parse($endDate ?? now()->toDateString())->endOfDay(),
        ]);
    }

    /**
     * @param  array<int|string>|null  $shiftIds
     * @return array{quantity: float, sales: float, profit: float, orders: int, avg_price: float, returned_quantity: float, refunds: float, net_quantity: float, net_sales: float, net_profit: float, margin: float, first_sale: ?string, last_sale: ?string}
     */
    public function summary(int $productId, ?string $startDate, ?string $endDate, ?array $shiftIds): array
    {
        $row = $this->itemsQuery($productId, $startDate, $endDate, $shiftIds)
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0) as quantity')
            ->selectRaw('COALESCE(SUM(order_items.total), 0) as sales')
            ->selectRaw('COALESCE(SUM('.self::PROFIT_SQL.'), 0) as profit')
            ->selectRaw('COUNT(DISTINCT orders.id) as orders_count')
            ->selectRaw('MIN(orders.created_at) as first_sale')
            ->selectRaw('MAX(orders.created_at) as last_sale')
            ->first();

        $returns = app(ProductsSalesReportService::class)
            ->productReturnsQuery($startDate, $endDate, $shiftIds)
            ->where('roi.product_id', $productId)
            ->first();

        $quantity = (float) $row->quantity;
        $sales = (float) $row->sales;
        $profit = (float) $row->profit;
        $returnedQuantity = (float) ($returns->returned_quantity ?? 0);
        $refunds = (float) ($returns->refund_amount ?? 0);
        $profitImpact = (float) ($returns->profit_impact ?? 0);

        return [
            'quantity' => $quantity,
            'sales' => $sales,
            'profit' => $profit,
            'orders' => (int) $row->orders_count,
            'avg_price' => $quantity > 0 ? $sales / $quantity : 0.0,
            'returned_quantity' => $returnedQuantity,
            'refunds' => $refunds,
            'net_quantity' => $quantity - $returnedQuantity,
            'net_sales' => $sales - $refunds,
            'net_profit' => $profit - $profitImpact,
            'margin' => $sales > 0 ? $profit / $sales * 100 : 0.0,
            'first_sale' => $row->first_sale,
            'last_sale' => $row->last_sale,
        ];
    }

    /**
     * Sales of the previous period of the same length, for the growth figures.
     * Only meaningful for date periods, not for picked shifts.
     *
     * @return array{quantity: float, sales: float, profit: float}|null
     */
    public function previousPeriod(int $productId, ?string $startDate, ?string $endDate, ?array $shiftIds): ?array
    {
        if ($shiftIds !== null || $startDate === null || $endDate === null) {
            return null;
        }

        $start = Carbon::parse($startDate)->startOfDay();
        $end = Carbon::parse($endDate)->startOfDay();
        $days = $start->diffInDays($end) + 1;

        $row = $this->itemsQuery(
            $productId,
            $start->copy()->subDays($days)->toDateString(),
            $start->copy()->subDay()->toDateString(),
            null,
        )
            ->selectRaw('COALESCE(SUM(order_items.quantity), 0) as quantity')
            ->selectRaw('COALESCE(SUM(order_items.total), 0) as sales')
            ->selectRaw('COALESCE(SUM('.self::PROFIT_SQL.'), 0) as profit')
            ->first();

        return ['quantity' => (float) $row->quantity, 'sales' => (float) $row->sales, 'profit' => (float) $row->profit];
    }

    /**
     * One row per day that had sales: date, quantity, sales, profit.
     *
     * @return Collection<int, \stdClass>
     */
    public function dailyTrend(int $productId, ?string $startDate, ?string $endDate, ?array $shiftIds): Collection
    {
        return $this->itemsQuery($productId, $startDate, $endDate, $shiftIds)
            ->selectRaw('DATE(orders.created_at) as day')
            ->selectRaw('SUM(order_items.quantity) as quantity')
            ->selectRaw('SUM(order_items.total) as sales')
            ->selectRaw('SUM('.self::PROFIT_SQL.') as profit')
            ->groupBy('day')
            ->orderBy('day')
            ->get();
    }

    /**
     * @return Collection<int, \stdClass>
     */
    public function byOrderType(int $productId, ?string $startDate, ?string $endDate, ?array $shiftIds): Collection
    {
        return $this->itemsQuery($productId, $startDate, $endDate, $shiftIds)
            ->selectRaw('orders.type as type')
            ->selectRaw('SUM(order_items.quantity) as quantity')
            ->selectRaw('SUM(order_items.total) as sales')
            ->selectRaw('SUM('.self::PROFIT_SQL.') as profit')
            ->groupBy('type')
            ->orderByDesc('sales')
            ->get();
    }

    /**
     * Quantity and sales per hour of the day (0-23).
     *
     * @return Collection<int, \stdClass>
     */
    public function byHour(int $productId, ?string $startDate, ?string $endDate, ?array $shiftIds): Collection
    {
        $hour = DB::connection()->getDriverName() === 'sqlite'
            ? "CAST(strftime('%H', orders.created_at) AS INTEGER)"
            : 'HOUR(orders.created_at)';

        return $this->itemsQuery($productId, $startDate, $endDate, $shiftIds)
            ->selectRaw("{$hour} as hour")
            ->selectRaw('SUM(order_items.quantity) as quantity')
            ->selectRaw('SUM(order_items.total) as sales')
            ->groupBy('hour')
            ->orderBy('hour')
            ->get();
    }

    /** Ids of the product's order lines in scope, for the orders table. */
    public function itemIdsQuery(int $productId, ?string $startDate, ?string $endDate, ?array $shiftIds): QueryBuilder
    {
        return $this->itemsQuery($productId, $startDate, $endDate, $shiftIds)->select('order_items.id');
    }

    public function find(int $productId): Product
    {
        return Product::query()->with('category')->findOrFail($productId);
    }
}
