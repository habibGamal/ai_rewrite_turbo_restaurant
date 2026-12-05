<?php

namespace App\Services;

use App\Enums\OrderStatus;
use App\Enums\ProductType;
use App\Models\Category;
use App\Models\Order;
use App\Models\Product;
use App\Services\Reports\OrderLineSales;
use App\Services\Reports\ReportOrderTypesService;
use App\Services\Reports\ReportTerminalScope;
use App\Services\Reports\ReturnsAggregates;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class ProductsSalesReportService
{
    public function getOrdersQuery(?string $startDate = null, ?string $endDate = null, ?array $shiftIds = null)
    {
        $query = app(ReportTerminalScope::class)->orders(
            Order::query()->where('status', OrderStatus::COMPLETED),
            'orders.terminal_id',
        );

        OrderLineSales::scopeToShifts($query->getQuery(), 'orders', $startDate, $endDate, $shiftIds);

        return $query;
    }

    public function getProductsSalesPerformanceQuery(?string $startDate = null, ?string $endDate = null, ?array $shiftIds = null, ?int $mainCategoryId = null, ?int $subCategoryId = null)
    {
        $subCategoryIdSql = 'CASE WHEN categories.parent_id IS NULL THEN NULL ELSE categories.id END';
        $subCategoryNameSql = 'CASE WHEN categories.parent_id IS NULL THEN NULL ELSE categories.name END';

        // Get products with sales data aggregated by order type
        $query = Product::query()
            ->whereNot('products.type', ProductType::RawMaterial)
            ->select([
                'products.id',
                'products.name',
                'products.barcode',
                'products.price',
                'products.cost',
                'products.type',
                'categories.name as category_name',
                'main_categories.id as main_category_id',
                'main_categories.name as main_category_name',
                // Total sales across all order types
                DB::raw('COALESCE(SUM(order_items.quantity), 0) as total_quantity'),
                DB::raw('COALESCE(SUM('.OrderLineSales::netSql().'), 0) as total_sales'),
                DB::raw('COALESCE(SUM(order_items.tax_amount), 0) as total_tax'),
                DB::raw('COALESCE(SUM('.OrderLineSales::profitSql().'), 0) as total_profit'),
                // Returns paid in the same scope (restocked vs damaged), and the net figures.
                DB::raw('MAX(COALESCE(prt.returned_quantity, 0)) as returned_quantity'),
                DB::raw('MAX(COALESCE(prt.restocked_quantity, 0)) as restocked_quantity'),
                DB::raw('MAX(COALESCE(prt.damaged_quantity, 0)) as damaged_quantity'),
                DB::raw('MAX(COALESCE(prt.refund_amount, 0)) as total_refunds'),
                DB::raw('COALESCE(SUM(order_items.quantity), 0) - MAX(COALESCE(prt.returned_quantity, 0)) as net_quantity'),
                DB::raw('COALESCE(SUM('.OrderLineSales::netSql().'), 0) - MAX(COALESCE(prt.refund_amount, 0)) as net_sales'),
                DB::raw('COALESCE(SUM('.OrderLineSales::profitSql().'), 0) - MAX(COALESCE(prt.profit_impact, 0)) as net_profit'),
            ])
            ->leftJoinSub($this->productReturnsQuery($startDate, $endDate, $shiftIds), 'prt', 'prt.product_id', '=', 'products.id')
            ->selectRaw("{$subCategoryIdSql} as sub_category_id")
            ->selectRaw("{$subCategoryNameSql} as sub_category_name")
            ->leftJoin('categories', 'products.category_id', '=', 'categories.id')
            ->leftJoin('categories as main_categories', 'main_categories.id', '=', DB::raw('COALESCE(categories.parent_id, categories.id)'))
            ->leftJoin('order_items', 'products.id', '=', 'order_items.product_id')
            ->join('orders', function ($join) use ($startDate, $endDate, $shiftIds) {
                $join->on('order_items.order_id', '=', 'orders.id')
                    ->where('orders.status', OrderStatus::COMPLETED);
                app(ReportTerminalScope::class)->orders($join, 'orders.terminal_id');

                OrderLineSales::scopeToShifts($join, 'orders', $startDate, $endDate, $shiftIds);
            })
            ->tap(fn ($q) => OrderLineSales::joinItemDiscountFlag($q))
            ->groupBy(
                'products.id',
                'products.name',
                'products.barcode',
                'products.price',
                'products.cost',
                'products.type',
                'categories.id',
                'categories.name',
                'categories.parent_id',
                'main_categories.id',
                'main_categories.name',
            )
            ->groupByRaw($subCategoryIdSql)
            ->groupByRaw($subCategoryNameSql)
            ->when($subCategoryId !== null, fn ($filtered) => $filtered->where('products.category_id', $subCategoryId))
            ->when($mainCategoryId !== null && $subCategoryId === null, function ($filtered) use ($mainCategoryId) {
                $filtered->where(function ($inner) use ($mainCategoryId) {
                    $inner->where('categories.id', $mainCategoryId)
                        ->orWhere('categories.parent_id', $mainCategoryId);
                });
            });

        foreach ($this->getReportOrderTypes($startDate, $endDate, $shiftIds) as $type) {
            $code = $type['code'];
            foreach (['quantity' => 'order_items.quantity', 'sales' => OrderLineSales::netSql(), 'profit' => OrderLineSales::profitSql()] as $metric => $expression) {
                $query->selectRaw("COALESCE(SUM(CASE WHEN orders.type = ? THEN {$expression} ELSE 0 END), 0) as type_{$code}_{$metric}", [$code]);
            }
        }

        return $query;
    }

    /**
     * Returned quantities and refunds per product, for returns paid in the
     * report's shifts (picked, or started in the period), like the shift report.
     */
    public function productReturnsQuery(?string $startDate = null, ?string $endDate = null, ?array $shiftIds = null): QueryBuilder
    {
        $aggregates = app(ReturnsAggregates::class);

        $scope = $shiftIds ?? app(ShiftsReportService::class)->shiftIdsQuery(
            $startDate ?? now()->subDays(30)->toDateString(),
            $endDate ?? now()->toDateString(),
        );
        $returns = app(ReportTerminalScope::class)->money(
            DB::table('order_returns')->whereIn('order_returns.shift_id', $scope === [] ? [0] : $scope),
            'order_returns.terminal_session_id',
        );

        $productIdSql = ReturnsAggregates::productIdSql();

        return $aggregates->linesQuery($returns)
            ->selectRaw("{$productIdSql} as product_id")
            ->selectRaw('SUM(ori.quantity) as returned_quantity')
            ->selectRaw('SUM(CASE WHEN ori.restocked = 1 THEN ori.quantity ELSE 0 END) as restocked_quantity')
            ->selectRaw('SUM(CASE WHEN ori.restocked = 1 THEN 0 ELSE ori.quantity END) as damaged_quantity')
            ->selectRaw('SUM(ori.refund_amount) as refund_amount')
            ->selectRaw('SUM('.ReturnsAggregates::profitImpactSql().') as profit_impact')
            ->groupByRaw($productIdSql);
    }

    public function getReportOrderTypes(?string $startDate = null, ?string $endDate = null, ?array $shiftIds = null): array
    {
        return app(ReportOrderTypesService::class)->forQuery($this->getOrdersQuery($startDate ?? now()->subDays(30)->toDateString(), $endDate ?? now()->toDateString(), $shiftIds));
    }

    /**
     * Get period statistics summary
     */
    public function getPeriodSummary(?string $startDate = null, ?string $endDate = null, ?array $shiftIds = null, ?int $mainCategoryId = null, ?int $subCategoryId = null): array
    {
        $summary = DB::table('products as p')
            ->whereNot('p.type', ProductType::RawMaterial)
            ->leftJoin('categories', 'p.category_id', '=', 'categories.id')
            ->select([
                DB::raw('COUNT(DISTINCT order_items.product_id) as total_products'),
                DB::raw('SUM('.OrderLineSales::netSql().') as total_sales'),
                DB::raw('SUM('.OrderLineSales::profitSql().') as total_profit'),
                DB::raw('SUM(order_items.quantity) as total_quantity'),
            ])
            ->join('order_items', 'p.id', '=', 'order_items.product_id')
            ->join('orders', function ($join) use ($startDate, $endDate, $shiftIds) {
                $join->on('order_items.order_id', '=', 'orders.id')
                    ->where('orders.status', OrderStatus::COMPLETED);
                app(ReportTerminalScope::class)->orders($join, 'orders.terminal_id');

                OrderLineSales::scopeToShifts($join, 'orders', $startDate, $endDate, $shiftIds);
            })
            ->tap(fn ($q) => OrderLineSales::joinItemDiscountFlag($q))
            ->when($subCategoryId !== null, fn ($filtered) => $filtered->where('p.category_id', $subCategoryId))
            ->when($mainCategoryId !== null && $subCategoryId === null, function ($filtered) use ($mainCategoryId) {
                $filtered->where(function ($inner) use ($mainCategoryId) {
                    $inner->where('categories.id', $mainCategoryId)
                        ->orWhere('categories.parent_id', $mainCategoryId);
                });
            })
            ->first();

        $mostProductQuery = DB::table('products as p')
            ->whereNot('p.type', ProductType::RawMaterial)
            ->leftJoin('categories', 'p.category_id', '=', 'categories.id')
            ->select([
                'p.id',
                'p.name',
                DB::raw('SUM(order_items.quantity) as total_quantity'),
                DB::raw('SUM('.OrderLineSales::netSql().') as total_sales'),
                DB::raw('SUM('.OrderLineSales::profitSql().') as total_profit'),
            ])
            ->join('order_items', 'p.id', '=', 'order_items.product_id')
            ->join('orders', function ($join) use ($startDate, $endDate, $shiftIds) {
                $join->on('order_items.order_id', '=', 'orders.id')
                    ->where('orders.status', OrderStatus::COMPLETED);
                app(ReportTerminalScope::class)->orders($join, 'orders.terminal_id');

                OrderLineSales::scopeToShifts($join, 'orders', $startDate, $endDate, $shiftIds);
            })
            ->tap(fn ($q) => OrderLineSales::joinItemDiscountFlag($q))
            ->when($subCategoryId !== null, fn ($filtered) => $filtered->where('p.category_id', $subCategoryId))
            ->when($mainCategoryId !== null && $subCategoryId === null, function ($filtered) use ($mainCategoryId) {
                $filtered->where(function ($inner) use ($mainCategoryId) {
                    $inner->where('categories.id', $mainCategoryId)
                        ->orWhere('categories.parent_id', $mainCategoryId);
                });
            })
            ->groupBy('p.id', 'p.name');

        $mostProfitableProduct = (clone $mostProductQuery)
            ->orderByDesc('total_profit')
            ->limit(1)
            ->first();

        $bestSellingProduct = (clone $mostProductQuery)
            ->orderByDesc('total_sales')
            ->limit(1)
            ->first();

        if (! $summary || ! $summary->total_sales) {
            return [
                'total_products' => 0,
                'total_sales' => 0,
                'total_profit' => 0,
                'total_quantity' => 0,
                'avg_profit_margin' => 0,
                'best_selling_product' => null,
                'most_profitable_product' => null,
            ];
        }

        return [
            'total_products' => (int) $summary->total_products,
            'total_sales' => (float) $summary->total_sales,
            'total_profit' => (float) $summary->total_profit,
            'total_quantity' => (float) $summary->total_quantity,
            // Weighted margin: total profit over total sales, not an average of line margins.
            'avg_profit_margin' => (float) $summary->total_sales > 0 ? (float) $summary->total_profit * 100 / (float) $summary->total_sales : 0.0,
            'best_selling_product' => $bestSellingProduct,
            'most_profitable_product' => $mostProfitableProduct,
        ];
    }

    /**
     * How the shift report's sales (order totals) break down against this
     * report's item sales after discount, for the same orders; and the same
     * for profit (orders.profit against item profit after discount).
     *
     * @return array{orders_total: float, items_sales: float, service: float, tax: float, fees: float, equipment: float, other: float, orders_profit: float, items_profit: float, equipment_profit: float, profit_other: float}
     */
    public function shiftReportReconciliation(?string $startDate = null, ?string $endDate = null, ?array $shiftIds = null, float $itemsSales = 0.0, float $itemsProfit = 0.0): array
    {
        $row = $this->getOrdersQuery($startDate, $endDate, $shiftIds)
            ->toBase()
            ->selectRaw('COALESCE(SUM(orders.total), 0) as orders_total')
            ->selectRaw('COALESCE(SUM(orders.service), 0) as service')
            ->selectRaw('COALESCE(SUM(orders.tax), 0) as tax')
            ->selectRaw('COALESCE(SUM(orders.fees_total), 0) as fees')
            ->selectRaw('COALESCE(SUM(orders.equipment_total), 0) as equipment')
            ->selectRaw('COALESCE(SUM(orders.equipment_cost), 0) as equipment_cost')
            ->selectRaw('COALESCE(SUM(orders.profit), 0) as orders_profit')
            ->first();

        $ordersTotal = (float) ($row->orders_total ?? 0);
        $service = (float) ($row->service ?? 0);
        $tax = (float) ($row->tax ?? 0);
        $fees = (float) ($row->fees ?? 0);
        $equipment = (float) ($row->equipment ?? 0);
        $ordersProfit = (float) ($row->orders_profit ?? 0);
        // Service and fees have no cost; equipment counts after its cost. Tax is never profit.
        $equipmentProfit = $equipment - (float) ($row->equipment_cost ?? 0);

        return [
            'orders_total' => round($ordersTotal, 2),
            'items_sales' => round($itemsSales, 2),
            'service' => round($service, 2),
            'tax' => round($tax, 2),
            'fees' => round($fees, 2),
            'equipment' => round($equipment, 2),
            // Rounding the order total up, and raw-material lines.
            'other' => round($ordersTotal - $itemsSales - $service - $tax - $fees - $equipment, 2),
            'orders_profit' => round($ordersProfit, 2),
            'items_profit' => round($itemsProfit, 2),
            'equipment_profit' => round($equipmentProfit, 2),
            // Rounding, raw-material lines, and orders whose stored profit is stale.
            'profit_other' => round($ordersProfit - $itemsProfit - $service - $fees - $equipmentProfit, 2),
        ];
    }

    /**
     * Get order type performance summary
     */
    public function getOrderTypePerformance(?string $startDate = null, ?string $endDate = null, ?array $shiftIds = null, ?int $mainCategoryId = null, ?int $subCategoryId = null): array
    {

        $performanceData = app(ReportTerminalScope::class)->orders(
            DB::table('orders as o')
                ->select([
                    'o.type',
                    DB::raw('COUNT(DISTINCT o.id) as total_orders'),
                    DB::raw('SUM(oi.quantity) as total_quantity'),
                    DB::raw('SUM('.OrderLineSales::netSql('oi', 'o').') as total_sales'),
                    DB::raw('SUM('.OrderLineSales::profitSql('oi', 'o').') as total_profit'),
                ])
                ->leftJoin('order_items as oi', 'o.id', '=', 'oi.order_id')
                ->tap(fn ($q) => OrderLineSales::joinItemDiscountFlag($q, 'o'))
                ->leftJoin('products as p', 'oi.product_id', '=', 'p.id')
                ->leftJoin('categories', 'p.category_id', '=', 'categories.id')
                ->where('o.status', OrderStatus::COMPLETED),
            'o.terminal_id',
        )
            ->when($subCategoryId !== null, fn ($filtered) => $filtered->where('p.category_id', $subCategoryId))
            ->when($mainCategoryId !== null && $subCategoryId === null, function ($filtered) use ($mainCategoryId) {
                $filtered->where(function ($inner) use ($mainCategoryId) {
                    $inner->where('categories.id', $mainCategoryId)
                        ->orWhere('categories.parent_id', $mainCategoryId);
                });
            })
            ->tap(fn ($query) => OrderLineSales::scopeToShifts($query, 'o', $startDate, $endDate, $shiftIds))
            ->groupBy('o.type')
            ->get();

        $data = $performanceData->keyBy('type');

        return array_map(function (array $type) use ($data): array {
            $item = $data->get($type['code']);

            return $type + [
                'quantity' => (float) ($item->total_quantity ?? 0),
                'sales' => (float) ($item->total_sales ?? 0),
                'profit' => (float) ($item->total_profit ?? 0),
                'total_quantity' => (float) ($item->total_quantity ?? 0),
                'total_sales' => (float) ($item->total_sales ?? 0),
                'total_profit' => (float) ($item->total_profit ?? 0),
                'total_orders' => (int) ($item->total_orders ?? 0),
                'unique_customers' => (int) ($item->unique_customers ?? 0),
            ];
        }, app(ReportOrderTypesService::class)->forQuery($this->getOrdersQuery($startDate, $endDate, $shiftIds)));
    }

    /**
     * Sales grouped main category → sub-category → product, with subtotals.
     *
     * @return list<array{
     *     main_category_id: int,
     *     main_category_name: string,
     *     total_quantity: float,
     *     total_sales: float,
     *     total_profit: float,
     *     sub_categories: list<array{
     *         sub_category_id: int|null,
     *         sub_category_name: string|null,
     *         total_quantity: float,
     *         total_sales: float,
     *         total_profit: float,
     *         products: list<array{id: int, name: string, barcode: ?string, total_quantity: float, total_sales: float, total_profit: float}>
     *     }>
     * }>
     */
    public function groupedProductSales(?string $startDate = null, ?string $endDate = null, ?array $shiftIds = null, ?int $mainCategoryId = null, ?int $subCategoryId = null): array
    {
        $rows = $this->getProductsSalesPerformanceQuery($startDate, $endDate, $shiftIds, $mainCategoryId, $subCategoryId)
            ->orderBy('main_category_name')
            ->orderBy('sub_category_name')
            ->orderBy('products.name')
            ->get();

        $groups = [];

        foreach ($rows as $row) {
            $mainId = (int) $row->main_category_id;
            $subId = $row->sub_category_id !== null ? (int) $row->sub_category_id : null;
            $subKey = $subId === null ? 'direct' : (string) $subId;
            $quantity = (float) $row->total_quantity;
            $sales = (float) $row->total_sales;
            $profit = (float) $row->total_profit;

            if (! isset($groups[$mainId])) {
                $groups[$mainId] = [
                    'main_category_id' => $mainId,
                    'main_category_name' => (string) $row->main_category_name,
                    'total_quantity' => 0.0,
                    'total_sales' => 0.0,
                    'total_profit' => 0.0,
                    'sub_categories' => [],
                ];
            }

            if (! isset($groups[$mainId]['sub_categories'][$subKey])) {
                $groups[$mainId]['sub_categories'][$subKey] = [
                    'sub_category_id' => $subId,
                    'sub_category_name' => $subId === null ? null : (string) $row->sub_category_name,
                    'total_quantity' => 0.0,
                    'total_sales' => 0.0,
                    'total_profit' => 0.0,
                    'products' => [],
                ];
            }

            $groups[$mainId]['sub_categories'][$subKey]['products'][] = [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'barcode' => filled($row->barcode) ? (string) $row->barcode : null,
                'total_quantity' => $quantity,
                'total_sales' => $sales,
                'total_profit' => $profit,
            ];
            $groups[$mainId]['sub_categories'][$subKey]['total_quantity'] += $quantity;
            $groups[$mainId]['sub_categories'][$subKey]['total_sales'] += $sales;
            $groups[$mainId]['sub_categories'][$subKey]['total_profit'] += $profit;
            $groups[$mainId]['total_quantity'] += $quantity;
            $groups[$mainId]['total_sales'] += $sales;
            $groups[$mainId]['total_profit'] += $profit;
        }

        return array_values(array_map(function (array $group): array {
            $group['sub_categories'] = array_values($group['sub_categories']);

            return $group;
        }, $groups));
    }

    /**
     * Get summary of all main categories with sales in the period/shifts.
     *
     * @return list<array{
     *     main_category_id: int,
     *     main_category_name: string,
     *     total_quantity: float,
     *     total_sales: float,
     *     total_profit: float,
     *     products_count: int
     * }>
     */
    public function getMainCategoriesSalesSummary(?string $startDate = null, ?string $endDate = null, ?array $shiftIds = null, ?int $mainCategoryId = null, ?int $subCategoryId = null): array
    {
        $query = DB::table('products as p')
            ->whereNot('p.type', ProductType::RawMaterial)
            ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
            ->leftJoin('categories as mc', 'mc.id', '=', DB::raw('COALESCE(c.parent_id, c.id)'))
            ->join('order_items as oi', 'p.id', '=', 'oi.product_id')
            ->join('orders as o', function ($join) use ($startDate, $endDate, $shiftIds) {
                $join->on('oi.order_id', '=', 'o.id')
                    ->where('o.status', OrderStatus::COMPLETED);
                app(ReportTerminalScope::class)->orders($join, 'o.terminal_id');

                OrderLineSales::scopeToShifts($join, 'o', $startDate, $endDate, $shiftIds);
            })
            ->tap(fn ($q) => OrderLineSales::joinItemDiscountFlag($q, 'o'))
            ->when($subCategoryId !== null, fn ($filtered) => $filtered->where('p.category_id', $subCategoryId))
            ->when($mainCategoryId !== null && $subCategoryId === null, function ($filtered) use ($mainCategoryId) {
                $filtered->where(function ($inner) use ($mainCategoryId) {
                    $inner->where('c.id', $mainCategoryId)
                        ->orWhere('c.parent_id', $mainCategoryId);
                });
            });

        /** @var Collection<int, object> $rows */
        $rows = $query->select([
            DB::raw('COALESCE(mc.id, 0) as main_category_id'),
            DB::raw('COALESCE(mc.name, "غير مصنف") as main_category_name'),
            DB::raw('COALESCE(SUM(oi.quantity), 0) as total_quantity'),
            DB::raw('COALESCE(SUM('.OrderLineSales::netSql('oi', 'o').'), 0) as total_sales'),
            DB::raw('COALESCE(SUM('.OrderLineSales::profitSql('oi', 'o').'), 0) as total_profit'),
            DB::raw('COUNT(DISTINCT p.id) as products_count'),
        ])
            ->groupBy('mc.id', 'mc.name')
            ->orderBy('main_category_name')
            ->get();

        return $rows->map(fn (object $row): array => [
            'main_category_id' => (int) $row->main_category_id,
            'main_category_name' => (string) $row->main_category_name,
            'total_quantity' => (float) $row->total_quantity,
            'total_sales' => (float) $row->total_sales,
            'total_profit' => (float) $row->total_profit,
            'products_count' => (int) $row->products_count,
        ])->all();
    }

    /**
     * Sales rolled up by product group (retail model): all sizes and colours
     * of a model in one row, with how many of its SKUs sold and the best one.
     *
     * @return list<array{
     *     group_id: int,
     *     group_name: string,
     *     total_quantity: float,
     *     total_sales: float,
     *     total_profit: float,
     *     variants_sold: int,
     *     variants_total: int,
     *     top_variant: string|null
     * }>
     */
    public function getProductGroupSales(?string $startDate = null, ?string $endDate = null, ?array $shiftIds = null, ?int $mainCategoryId = null, ?int $subCategoryId = null): array
    {
        $perVariant = DB::table('products as p')
            ->join('product_groups as g', 'g.id', '=', 'p.product_group_id')
            ->leftJoin('categories as c', 'p.category_id', '=', 'c.id')
            ->join('order_items as oi', 'p.id', '=', 'oi.product_id')
            ->join('orders as o', function ($join) use ($startDate, $endDate, $shiftIds) {
                $join->on('oi.order_id', '=', 'o.id')
                    ->where('o.status', OrderStatus::COMPLETED);
                app(ReportTerminalScope::class)->orders($join, 'o.terminal_id');

                OrderLineSales::scopeToShifts($join, 'o', $startDate, $endDate, $shiftIds);
            })
            ->tap(fn ($q) => OrderLineSales::joinItemDiscountFlag($q, 'o'))
            ->when($subCategoryId !== null, fn ($filtered) => $filtered->where('p.category_id', $subCategoryId))
            ->when($mainCategoryId !== null && $subCategoryId === null, function ($filtered) use ($mainCategoryId) {
                $filtered->where(function ($inner) use ($mainCategoryId) {
                    $inner->where('c.id', $mainCategoryId)
                        ->orWhere('c.parent_id', $mainCategoryId);
                });
            })
            ->select([
                'g.id as group_id',
                'g.name as group_name',
                'p.id as product_id',
                'p.variant_label',
                DB::raw('SUM(oi.quantity) as quantity'),
                DB::raw('SUM('.OrderLineSales::netSql('oi', 'o').') as sales'),
                DB::raw('SUM('.OrderLineSales::profitSql('oi', 'o').') as profit'),
            ])
            ->groupBy('g.id', 'g.name', 'p.id', 'p.variant_label')
            ->get();

        if ($perVariant->isEmpty()) {
            return [];
        }

        $variantCounts = DB::table('products')
            ->whereIn('product_group_id', $perVariant->pluck('group_id')->unique()->all())
            ->selectRaw('product_group_id, COUNT(*) as total')
            ->groupBy('product_group_id')
            ->pluck('total', 'product_group_id');

        return $perVariant
            ->groupBy('group_id')
            ->map(function ($rows, $groupId) use ($variantCounts): array {
                $top = $rows->sortByDesc(fn (object $row): float => (float) $row->quantity)->first();

                return [
                    'group_id' => (int) $groupId,
                    'group_name' => (string) $rows->first()->group_name,
                    'total_quantity' => (float) $rows->sum(fn (object $row): float => (float) $row->quantity),
                    'total_sales' => (float) $rows->sum(fn (object $row): float => (float) $row->sales),
                    'total_profit' => (float) $rows->sum(fn (object $row): float => (float) $row->profit),
                    'variants_sold' => $rows->count(),
                    'variants_total' => (int) ($variantCounts[$groupId] ?? $rows->count()),
                    'top_variant' => $top?->variant_label,
                ];
            })
            ->sortByDesc('total_sales')
            ->values()
            ->all();
    }

    public static function nullableFilterId(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * Get category performance summary, rolled up to the main category or by secondary category.
     */
    public function getCategoryPerformance(
        ?string $startDate = null,
        ?string $endDate = null,
        ?array $shiftIds = null,
        ?int $mainCategoryId = null,
        ?int $subCategoryId = null,
        string $mode = 'main'
    ) {
        $isSecondary = ($mode === 'secondary');

        $query = Category::query();

        if ($isSecondary) {
            $query->whereNotNull('categories.parent_id')
                ->leftJoin('categories as parent_categories', 'categories.parent_id', '=', 'parent_categories.id')
                ->when($mainCategoryId !== null, fn ($q) => $q->where('categories.parent_id', $mainCategoryId))
                ->when($subCategoryId !== null, fn ($q) => $q->where('categories.id', $subCategoryId));
        } else {
            $query->whereNull('categories.parent_id')
                ->when($mainCategoryId !== null, fn ($q) => $q->where('categories.id', $mainCategoryId))
                ->when($subCategoryId !== null && $mainCategoryId === null, function ($q) use ($subCategoryId) {
                    $q->whereIn('categories.id', function ($sub) use ($subCategoryId) {
                        $sub->selectRaw('CASE WHEN parent_id IS NULL THEN id ELSE parent_id END')
                            ->from('categories')
                            ->where('id', $subCategoryId);
                    });
                });
        }

        $selects = [
            DB::raw('categories.id as id'),
            DB::raw('COALESCE(categories.name, "غير مصنف") as category_name'),
            DB::raw('COUNT(DISTINCT products.id) as products_count'),
            DB::raw('COALESCE(SUM(order_items.quantity), 0) as total_quantity'),
            DB::raw('COALESCE(SUM('.OrderLineSales::netSql().'), 0) as total_sales'),
            DB::raw('COALESCE(SUM('.OrderLineSales::profitSql().'), 0) as total_profit'),
        ];

        if ($isSecondary) {
            $selects[] = DB::raw('COALESCE(parent_categories.name, "غير محدد") as parent_category_name');
        }

        $query->select($selects);

        if ($isSecondary) {
            $query->leftJoin('products', function ($join) {
                $join->on('products.category_id', '=', 'categories.id')
                    ->whereNot('products.type', ProductType::RawMaterial);
            });
        } else {
            $query->leftJoin('products', function ($join) use ($subCategoryId) {
                $join->whereRaw('products.category_id in (select tree.id from categories as tree where tree.id = categories.id or tree.parent_id = categories.id)')
                    ->whereNot('products.type', ProductType::RawMaterial)
                    ->when($subCategoryId !== null, fn ($productJoin) => $productJoin->where('products.category_id', $subCategoryId));
            });
        }

        $query->leftJoin('order_items', function ($join) use ($startDate, $endDate, $shiftIds) {
            $join->on('products.id', '=', 'order_items.product_id')
                ->whereExists(function ($query) use ($startDate, $endDate, $shiftIds) {
                    $query->select(DB::raw(1))
                        ->from('orders')
                        ->whereColumn('orders.id', 'order_items.order_id')
                        ->where('orders.status', OrderStatus::COMPLETED);
                    app(ReportTerminalScope::class)->orders($query, 'orders.terminal_id');

                    OrderLineSales::scopeToShifts($query, 'orders', $startDate, $endDate, $shiftIds);
                });
        });

        $query->leftJoin('orders', function ($join) use ($startDate, $endDate, $shiftIds) {
            $join->on('order_items.order_id', '=', 'orders.id')
                ->where('orders.status', OrderStatus::COMPLETED);
            app(ReportTerminalScope::class)->orders($join, 'orders.terminal_id');

            OrderLineSales::scopeToShifts($join, 'orders', $startDate, $endDate, $shiftIds);
        });
        OrderLineSales::joinItemDiscountFlag($query);

        $groupBys = ['categories.id', 'categories.name'];
        if ($isSecondary) {
            $groupBys[] = 'parent_categories.name';
        }

        return $query->groupBy($groupBys);
    }

    /**
     * Get period info for display
     */
    public function getPeriodInfo(?string $startDate = null, ?string $endDate = null, ?array $shiftIds = null): array
    {
        if ($shiftIds !== null) {
            $count = count($shiftIds);

            if ($count === 0) {
                return [
                    'title' => 'تقرير أداء المنتجات',
                    'description' => 'لا توجد شفتات محددة لعرض بيانات المبيعات والأرباح',
                ];
            }

            return [
                'title' => 'تقرير أداء المنتجات',
                'description' => sprintf('أداء المبيعات والأرباح للشفتات المحددة (%d شفت)', $count),
            ];
        }

        if (! $startDate && ! $endDate) {
            return [
                'title' => 'تقرير أداء المنتجات - جميع الفترات',
                'description' => 'أداء المبيعات والأرباح لجميع المنتجات عبر جميع أنواع الطلبات',
            ];
        }

        $start = $startDate ? Carbon::parse($startDate) : null;
        $end = $endDate ? Carbon::parse($endDate) : null;

        if ($start && $end) {
            return [
                'title' => 'تقرير أداء المنتجات',
                'description' => sprintf(
                    'أداء المبيعات والأرباح من %s إلى %s',
                    $start->format('d/m/Y'),
                    $end->format('d/m/Y')
                ),
            ];
        } elseif ($start) {
            return [
                'title' => 'تقرير أداء المنتجات',
                'description' => sprintf('أداء المبيعات والأرباح من %s حتى الآن', $start->format('d/m/Y')),
            ];
        } else {
            return [
                'title' => 'تقرير أداء المنتجات',
                'description' => sprintf('أداء المبيعات والأرباح حتى %s', $end->format('d/m/Y')),
            ];
        }
    }
}
