<?php

namespace App\Services\Reports;

use App\Enums\OrderStatus;
use App\Models\Category;
use App\Models\TaxRule;
use App\Orders\OrderTypeCatalog;
use Carbon\Carbon;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * «تقرير الضرائب»: taxable net sales, collected tax, refunded tax, and net tax
 * across completed orders and returns in scope, broken down by rate, rule,
 * category, and order type.
 *
 * Taxable net sales per item line mirrors OrderCalculationService:
 *   line_net = max(0, price * quantity - clamped_item_discount)
 *   tax_base = line_net - (order_level_discount * line_net / order_net_sum)
 */
class TaxReportService
{
    public const WEB_TAX_KEY = 'web_tax';

    public const WEB_TAX_LABEL = 'ضريبة طلبات الموقع';

    public const WEB_TAX_CATEGORY_LABEL = 'ضريبة طلبات الموقع (غير موزعة على الفئات)';

    /**
     * Normalise report filters into [startDate, endDate, shiftIds] using the
     * same convention as ProductsSalesPerformanceReport.
     *
     * @param  array<string, mixed>|null  $filters
     * @return array{0: ?string, 1: ?string, 2: ?array<int|string>}
     */
    public static function scopeFromFilters(?array $filters): array
    {
        $filters ??= [];

        if (($filters['filterType'] ?? 'period') === 'shifts') {
            return [null, null, array_values((array) ($filters['shifts'] ?? []))];
        }

        return [
            $filters['startDate'] ?? now()->subDays(6)->startOfDay()->toDateString(),
            $filters['endDate'] ?? now()->endOfDay()->toDateString(),
            null,
        ];
    }

    /**
     * Full tax report payload used by the widgets and Excel export.
     *
     * @param  array<int|string>|null  $shiftIds
     * @return array{
     *     totals: array{taxable_net_sales: float, tax_collected: float, tax_refunded: float, net_tax: float},
     *     by_rate: array<string, array{rate: ?float, rate_label: string, is_web_tax: bool, taxable_net_sales: float, tax_collected: float, tax_refunded: float, net_tax: float}>,
     *     by_rule: array<string, array{rule_id: ?int, rule_name: string, rate_label: string, taxable_net_sales: float, tax_collected: float, tax_refunded: float, net_tax: float}>,
     *     by_category: array<string, array{category_id: ?int, category_name: string, taxable_net_sales: float, tax_collected: float, tax_refunded: float, net_tax: float}>,
     *     by_order_type: array<string, array{order_type: string, order_type_label: string, taxable_net_sales: float, tax_collected: float, tax_refunded: float, net_tax: float}>
     * }
     */
    public function report(?string $startDate = null, ?string $endDate = null, ?array $shiftIds = null): array
    {
        $byRate = $this->byRate($startDate, $endDate, $shiftIds);
        $byRule = $this->byRule($startDate, $endDate, $shiftIds);
        $byCategory = $this->byCategory($startDate, $endDate, $shiftIds);
        $byOrderType = $this->byOrderType($startDate, $endDate, $shiftIds);

        $totals = [
            'taxable_net_sales' => round(array_sum(array_column($byOrderType, 'taxable_net_sales')), 2),
            'tax_collected' => round(array_sum(array_column($byOrderType, 'tax_collected')), 2),
            'tax_refunded' => round(array_sum(array_column($byOrderType, 'tax_refunded')), 2),
            'net_tax' => round(array_sum(array_column($byOrderType, 'net_tax')), 2),
        ];

        return [
            'totals' => $totals,
            'by_rate' => $byRate,
            'by_rule' => $byRule,
            'by_category' => $byCategory,
            'by_order_type' => $byOrderType,
        ];
    }

    /**
     * @param  array<int|string>|null  $shiftIds
     * @return array<string, array{rate: ?float, rate_label: string, is_web_tax: bool, taxable_net_sales: float, tax_collected: float, tax_refunded: float, net_tax: float}>
     */
    public function byRate(?string $startDate = null, ?string $endDate = null, ?array $shiftIds = null): array
    {
        $orderTotals = $this->orderTotalsSubquery($startDate, $endDate, $shiftIds);
        $lineTaxBase = $this->lineTaxBaseSql();

        $lineRows = DB::table('order_items as oi')
            ->joinSub(clone $orderTotals, 'ot', 'ot.order_id', '=', 'oi.order_id')
            ->whereRaw('NOT (ot.order_tax > 0 AND ot.has_line_tax = 0)')
            ->selectRaw('ROUND(COALESCE(oi.tax_rate, 0), 2) as rate_key')
            ->selectRaw("COALESCE(SUM({$lineTaxBase}), 0) as taxable_net_sales")
            ->selectRaw('COALESCE(SUM(COALESCE(oi.tax_amount, 0)), 0) as tax_collected')
            ->groupBy('rate_key')
            ->orderByDesc('rate_key')
            ->get();

        $refundedLineRows = $this->returnLinesQuery($startDate, $endDate, $shiftIds)
            ->whereRaw('(COALESCE(roi.tax_amount, 0) > 0 OR roi.tax_rule_id IS NOT NULL OR COALESCE(roi.tax_rate, 0) > 0)')
            ->selectRaw('ROUND(COALESCE(roi.tax_rate, 0), 2) as rate_key')
            ->selectRaw('COALESCE(SUM(COALESCE(ori.tax_amount, 0)), 0) as tax_refunded')
            ->groupBy('rate_key')
            ->pluck('tax_refunded', 'rate_key')
            ->all();

        $rows = [];
        $collectedByRate = [];
        foreach ($lineRows as $row) {
            $rateKey = $this->rateKey((float) $row->rate_key);
            $collectedByRate[$rateKey] = [
                'rate' => round((float) $row->rate_key, 2),
                'taxable_net_sales' => round((float) $row->taxable_net_sales, 2),
                'tax_collected' => round((float) $row->tax_collected, 2),
            ];
        }

        $refundedByRate = [];
        foreach ($refundedLineRows as $rawRate => $amount) {
            $rateKey = $this->rateKey((float) $rawRate);
            $refundedByRate[$rateKey] = round(($refundedByRate[$rateKey] ?? 0.0) + (float) $amount, 2);
        }

        $allRateKeys = array_unique([...array_keys($collectedByRate), ...array_keys($refundedByRate)]);
        usort($allRateKeys, fn (string $a, string $b): int => (float) $b <=> (float) $a);

        foreach ($allRateKeys as $rateKey) {
            $rate = (float) $rateKey;
            $collected = $collectedByRate[$rateKey]['tax_collected'] ?? 0.0;
            $refunded = $refundedByRate[$rateKey] ?? 0.0;
            $netSales = $collectedByRate[$rateKey]['taxable_net_sales'] ?? 0.0;

            $rows['rate:'.$rateKey] = [
                'rate' => $rate,
                'rate_label' => self::formatRate($rate).'%',
                'is_web_tax' => false,
                'taxable_net_sales' => $netSales,
                'tax_collected' => $collected,
                'tax_refunded' => $refunded,
                'net_tax' => round($collected - $refunded, 2),
            ];
        }

        if (($webTax = $this->webOrderTaxSummary($orderTotals, $startDate, $endDate, $shiftIds)) !== null) {
            $rows[self::WEB_TAX_KEY] = [
                'rate' => null,
                'rate_label' => self::WEB_TAX_LABEL,
                'is_web_tax' => true,
                ...$webTax,
            ];
        }

        return $rows;
    }

    /**
     * @param  array<int|string>|null  $shiftIds
     * @return array<string, array{rule_id: ?int, rule_name: string, rate_label: string, taxable_net_sales: float, tax_collected: float, tax_refunded: float, net_tax: float}>
     */
    public function byRule(?string $startDate = null, ?string $endDate = null, ?array $shiftIds = null): array
    {
        $orderTotals = $this->orderTotalsSubquery($startDate, $endDate, $shiftIds);
        $lineTaxBase = $this->lineTaxBaseSql();

        $lineRows = DB::table('order_items as oi')
            ->joinSub(clone $orderTotals, 'ot', 'ot.order_id', '=', 'oi.order_id')
            ->whereRaw('NOT (ot.order_tax > 0 AND ot.has_line_tax = 0)')
            ->selectRaw('oi.tax_rule_id as rule_id')
            ->selectRaw('ROUND(COALESCE(oi.tax_rate, 0), 2) as rate_key')
            ->selectRaw("COALESCE(SUM({$lineTaxBase}), 0) as taxable_net_sales")
            ->selectRaw('COALESCE(SUM(COALESCE(oi.tax_amount, 0)), 0) as tax_collected')
            ->groupBy('oi.tax_rule_id', 'rate_key')
            ->get();

        $refundRows = $this->returnLinesQuery($startDate, $endDate, $shiftIds)
            ->whereRaw('(COALESCE(roi.tax_amount, 0) > 0 OR roi.tax_rule_id IS NOT NULL OR COALESCE(roi.tax_rate, 0) > 0)')
            ->selectRaw('roi.tax_rule_id as rule_id')
            ->selectRaw('ROUND(COALESCE(roi.tax_rate, 0), 2) as rate_key')
            ->selectRaw('COALESCE(SUM(COALESCE(ori.tax_amount, 0)), 0) as tax_refunded')
            ->groupBy('roi.tax_rule_id', 'rate_key')
            ->get();

        $ruleIds = array_values(array_unique(array_filter(
            [...$lineRows->pluck('rule_id')->all(), ...$refundRows->pluck('rule_id')->all()],
            fn ($id): bool => $id !== null,
        )));

        $rules = $ruleIds === []
            ? collect()
            : TaxRule::withTrashed()->whereIn('id', $ruleIds)->get()->keyBy('id');

        $buckets = [];
        foreach ($lineRows as $row) {
            $key = $row->rule_id !== null
                ? 'rule:'.(int) $row->rule_id
                : 'norule:'.$this->rateKey((float) $row->rate_key);

            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'rule_id' => $row->rule_id !== null ? (int) $row->rule_id : null,
                    'rate' => round((float) $row->rate_key, 2),
                    'taxable_net_sales' => 0.0,
                    'tax_collected' => 0.0,
                    'tax_refunded' => 0.0,
                ];
            }

            $buckets[$key]['taxable_net_sales'] += (float) $row->taxable_net_sales;
            $buckets[$key]['tax_collected'] += (float) $row->tax_collected;
        }

        foreach ($refundRows as $row) {
            $key = $row->rule_id !== null
                ? 'rule:'.(int) $row->rule_id
                : 'norule:'.$this->rateKey((float) $row->rate_key);

            if (! isset($buckets[$key])) {
                $buckets[$key] = [
                    'rule_id' => $row->rule_id !== null ? (int) $row->rule_id : null,
                    'rate' => round((float) $row->rate_key, 2),
                    'taxable_net_sales' => 0.0,
                    'tax_collected' => 0.0,
                    'tax_refunded' => 0.0,
                ];
            }

            $buckets[$key]['tax_refunded'] += (float) $row->tax_refunded;
        }

        $rows = [];
        foreach ($buckets as $key => $bucket) {
            $ruleId = $bucket['rule_id'];
            $rate = $bucket['rate'];

            if ($ruleId !== null) {
                /** @var TaxRule|null $rule */
                $rule = $rules->get($ruleId);
                $ruleRate = $rule !== null ? (float) $rule->rate : $rate;
                $ruleName = $rule !== null && filled($rule->name)
                    ? (string) $rule->name
                    : 'ضريبة '.self::formatRate($ruleRate).'%';
                $rateLabel = self::formatRate($ruleRate).'%';
            } else {
                $ruleName = $rate > 0 ? 'ضريبة '.self::formatRate($rate).'%' : 'بدون قاعدة (معفى)';
                $rateLabel = self::formatRate($rate).'%';
            }

            $collected = round($bucket['tax_collected'], 2);
            $refunded = round($bucket['tax_refunded'], 2);

            $rows[$key] = [
                'rule_id' => $ruleId,
                'rule_name' => $ruleName,
                'rate_label' => $rateLabel,
                'taxable_net_sales' => round($bucket['taxable_net_sales'], 2),
                'tax_collected' => $collected,
                'tax_refunded' => $refunded,
                'net_tax' => round($collected - $refunded, 2),
            ];
        }

        if (($webTax = $this->webOrderTaxSummary($orderTotals, $startDate, $endDate, $shiftIds)) !== null) {
            $rows[self::WEB_TAX_KEY] = [
                'rule_id' => null,
                'rule_name' => self::WEB_TAX_LABEL,
                'rate_label' => '—',
                ...$webTax,
            ];
        }

        uasort($rows, fn (array $a, array $b): int => $b['net_tax'] <=> $a['net_tax'] ?: $b['taxable_net_sales'] <=> $a['taxable_net_sales']);

        return $rows;
    }

    /**
     * @param  array<int|string>|null  $shiftIds
     * @return array<string, array{category_id: ?int, category_name: string, taxable_net_sales: float, tax_collected: float, tax_refunded: float, net_tax: float}>
     */
    public function byCategory(?string $startDate = null, ?string $endDate = null, ?array $shiftIds = null): array
    {
        $orderTotals = $this->orderTotalsSubquery($startDate, $endDate, $shiftIds);
        $lineTaxBase = $this->lineTaxBaseSql();

        $lineRows = DB::table('order_items as oi')
            ->joinSub(clone $orderTotals, 'ot', 'ot.order_id', '=', 'oi.order_id')
            ->whereRaw('NOT (ot.order_tax > 0 AND ot.has_line_tax = 0)')
            ->leftJoin('products as p', 'p.id', '=', 'oi.product_id')
            ->leftJoin('categories as c', 'c.id', '=', 'p.category_id')
            ->selectRaw('COALESCE(c.id, 0) as cat_id')
            ->selectRaw("COALESCE(SUM({$lineTaxBase}), 0) as taxable_net_sales")
            ->selectRaw('COALESCE(SUM(COALESCE(oi.tax_amount, 0)), 0) as tax_collected')
            ->groupBy('cat_id')
            ->get();

        $refundRows = $this->returnLinesQuery($startDate, $endDate, $shiftIds)
            ->leftJoin('products as rp', 'rp.id', '=', 'roi.product_id')
            ->leftJoin('categories as rc', 'rc.id', '=', 'rp.category_id')
            ->whereRaw('(COALESCE(roi.tax_amount, 0) > 0 OR roi.tax_rule_id IS NOT NULL OR COALESCE(roi.tax_rate, 0) > 0)')
            ->selectRaw('COALESCE(rc.id, 0) as cat_id')
            ->selectRaw('COALESCE(SUM(COALESCE(ori.tax_amount, 0)), 0) as tax_refunded')
            ->groupBy('cat_id')
            ->get()
            ->keyBy(fn ($row): string => 'cat:'.(int) $row->cat_id);

        /** @var Collection<int, Category> $categories */
        $categories = Category::query()
            ->select(['id', 'name', 'parent_id'])
            ->get()
            ->keyBy('id');

        $rows = [];
        foreach ($lineRows as $row) {
            $catId = (int) $row->cat_id;
            $key = 'cat:'.$catId;
            $collected = round((float) $row->tax_collected, 2);
            $refunded = round((float) ($refundRows->get($key)->tax_refunded ?? 0), 2);

            $rows[$key] = [
                'category_id' => $catId,
                'category_name' => $this->categoryPath($catId, $categories),
                'taxable_net_sales' => round((float) $row->taxable_net_sales, 2),
                'tax_collected' => $collected,
                'tax_refunded' => $refunded,
                'net_tax' => round($collected - $refunded, 2),
            ];
        }

        foreach ($refundRows as $key => $refundRow) {
            if (isset($rows[$key])) {
                continue;
            }

            $catId = (int) $refundRow->cat_id;
            $refunded = round((float) $refundRow->tax_refunded, 2);

            $rows[$key] = [
                'category_id' => $catId,
                'category_name' => $this->categoryPath($catId, $categories),
                'taxable_net_sales' => 0.0,
                'tax_collected' => 0.0,
                'tax_refunded' => $refunded,
                'net_tax' => round(-$refunded, 2),
            ];
        }

        if (($webTax = $this->webOrderTaxSummary($orderTotals, $startDate, $endDate, $shiftIds)) !== null) {
            $rows[self::WEB_TAX_KEY] = [
                'category_id' => null,
                'category_name' => self::WEB_TAX_CATEGORY_LABEL,
                ...$webTax,
            ];
        }

        uasort($rows, fn (array $a, array $b): int => $b['net_tax'] <=> $a['net_tax'] ?: $b['taxable_net_sales'] <=> $a['taxable_net_sales']);

        return $rows;
    }

    /**
     * @param  array<int|string>|null  $shiftIds
     * @return array<string, array{order_type: string, order_type_label: string, taxable_net_sales: float, tax_collected: float, tax_refunded: float, net_tax: float}>
     */
    public function byOrderType(?string $startDate = null, ?string $endDate = null, ?array $shiftIds = null): array
    {
        $orderTotals = $this->orderTotalsSubquery($startDate, $endDate, $shiftIds);
        $orderNetAfterDiscount = $this->orderNetAfterDiscountSql();

        $collectedRows = DB::query()
            ->fromSub(clone $orderTotals, 'ot')
            ->select('ot.order_type')
            ->selectRaw("COALESCE(SUM({$orderNetAfterDiscount}), 0) as taxable_net_sales")
            ->selectRaw('COALESCE(SUM(ot.order_tax), 0) as tax_collected')
            ->groupBy('ot.order_type')
            ->get()
            ->keyBy(fn ($row): string => (string) $row->order_type);

        $orderTypeSql = ReturnsAggregates::orderTypeSql();

        $refundedRows = $this->returnLinesQuery($startDate, $endDate, $shiftIds)
            ->where('ori.tax_amount', '>', 0)
            ->selectRaw("{$orderTypeSql} as order_type")
            ->selectRaw('COALESCE(SUM(COALESCE(ori.tax_amount, 0)), 0) as tax_refunded')
            ->groupBy('order_type')
            ->pluck('tax_refunded', 'order_type')
            ->all();

        $types = array_unique([...$collectedRows->keys()->all(), ...array_map('strval', array_keys($refundedRows))]);
        $catalog = app(OrderTypeCatalog::class);

        $rows = [];
        foreach ($types as $typeCode) {
            $collectedRow = $collectedRows->get($typeCode);
            $collected = round((float) ($collectedRow->tax_collected ?? 0), 2);
            $refunded = round((float) ($refundedRows[$typeCode] ?? 0), 2);
            $netSales = round((float) ($collectedRow->taxable_net_sales ?? 0), 2);

            $rows['type:'.$typeCode] = [
                'order_type' => $typeCode,
                'order_type_label' => $catalog->display($typeCode)->label,
                'taxable_net_sales' => $netSales,
                'tax_collected' => $collected,
                'tax_refunded' => $refunded,
                'net_tax' => round($collected - $refunded, 2),
            ];
        }

        uasort($rows, fn (array $a, array $b): int => $b['net_tax'] <=> $a['net_tax'] ?: $b['taxable_net_sales'] <=> $a['taxable_net_sales']);

        return $rows;
    }

    /**
     * @param  array<int|string>|null  $shiftIds
     */
    public function hasData(?string $startDate = null, ?string $endDate = null, ?array $shiftIds = null): bool
    {
        if ($this->scopedOrdersQuery($startDate, $endDate, $shiftIds)->exists()) {
            return true;
        }

        return $this->scopedReturnsQuery($startDate, $endDate, $shiftIds)->exists();
    }

    /**
     * @param  array<int|string>|null  $shiftIds
     */
    private function scopedOrdersQuery(?string $startDate, ?string $endDate, ?array $shiftIds): QueryBuilder
    {
        $query = app(ReportTerminalScope::class)->orders(
            DB::table('orders as o')->where('o.status', OrderStatus::COMPLETED->value),
            'o.terminal_id',
        );

        if ($shiftIds !== null) {
            if ($shiftIds === []) {
                return $query->whereRaw('1 = 0');
            }

            return $query->whereIn('o.shift_id', $shiftIds);
        }

        return $query
            ->when($startDate, fn (QueryBuilder $q) => $q->where('o.created_at', '>=', Carbon::parse($startDate)->startOfDay()))
            ->when($endDate, fn (QueryBuilder $q) => $q->where('o.created_at', '<=', Carbon::parse($endDate)->endOfDay()));
    }

    /**
     * @param  array<int|string>|null  $shiftIds
     */
    private function scopedReturnsQuery(?string $startDate, ?string $endDate, ?array $shiftIds): QueryBuilder
    {
        if ($shiftIds !== null) {
            return app(ReportTerminalScope::class)->money(
                DB::table('order_returns')
                    ->whereIn('order_returns.shift_id', $shiftIds === [] ? [0] : $shiftIds),
                'order_returns.terminal_session_id',
            );
        }

        return app(ReturnsAggregates::class)->periodQuery($startDate, $endDate);
    }

    /**
     * @param  array<int|string>|null  $shiftIds
     */
    private function returnLinesQuery(?string $startDate, ?string $endDate, ?array $shiftIds): QueryBuilder
    {
        return app(ReturnsAggregates::class)
            ->linesQuery($this->scopedReturnsQuery($startDate, $endDate, $shiftIds));
    }

    /**
     * Per-order totals subquery so line-level queries can prorate order-level
     * discounts identically to OrderCalculationService without N+1 queries.
     *
     * @param  array<int|string>|null  $shiftIds
     */
    private function orderTotalsSubquery(?string $startDate, ?string $endDate, ?array $shiftIds): QueryBuilder
    {
        $clampedItemDiscount = $this->clampedItemDiscountSql();
        $lineNet = $this->lineNetSql();

        return $this->scopedOrdersQuery($startDate, $endDate, $shiftIds)
            ->leftJoin('order_items as oi', 'oi.order_id', '=', 'o.id')
            ->select([
                'o.id as order_id',
                'o.type as order_type',
                'o.tax as order_tax',
                'o.discount as order_discount',
            ])
            ->selectRaw("COALESCE(SUM({$clampedItemDiscount}), 0) as item_discounts_sum")
            ->selectRaw("COALESCE(SUM({$lineNet}), 0) as net_sum")
            ->selectRaw('MAX(CASE WHEN COALESCE(oi.tax_amount, 0) > 0 OR oi.tax_rule_id IS NOT NULL THEN 1 ELSE 0 END) as has_line_tax')
            ->groupBy('o.id', 'o.type', 'o.tax', 'o.discount');
    }

    private function clampedItemDiscountSql(): string
    {
        return 'CASE WHEN COALESCE(oi.item_discount, 0) <= 0 THEN 0 WHEN COALESCE(oi.item_discount, 0) >= (oi.price * oi.quantity) THEN (oi.price * oi.quantity) ELSE COALESCE(oi.item_discount, 0) END';
    }

    private function lineNetSql(): string
    {
        $discount = $this->clampedItemDiscountSql();

        return "CASE WHEN (oi.price * oi.quantity) - ({$discount}) > 0 THEN (oi.price * oi.quantity) - ({$discount}) ELSE 0 END";
    }

    private function orderLevelDiscountSql(): string
    {
        return 'CASE WHEN COALESCE(ot.order_discount, 0) - ot.item_discounts_sum <= 0 THEN 0 WHEN COALESCE(ot.order_discount, 0) - ot.item_discounts_sum >= ot.net_sum THEN ot.net_sum ELSE COALESCE(ot.order_discount, 0) - ot.item_discounts_sum END';
    }

    private function orderNetAfterDiscountSql(): string
    {
        $orderDiscount = $this->orderLevelDiscountSql();

        return "CASE WHEN ot.net_sum - ({$orderDiscount}) > 0 THEN ot.net_sum - ({$orderDiscount}) ELSE 0 END";
    }

    private function lineTaxBaseSql(): string
    {
        $lineNet = $this->lineNetSql();
        $orderDiscount = $this->orderLevelDiscountSql();

        return "CASE WHEN ot.net_sum > 0 THEN ({$lineNet}) - (1.0 * ({$orderDiscount}) * ({$lineNet}) / ot.net_sum) ELSE 0 END";
    }

    /**
     * Header-only website order tax (and its fallback refunds), or null when zero.
     *
     * @param  array<int|string>|null  $shiftIds
     * @return array{taxable_net_sales: float, tax_collected: float, tax_refunded: float, net_tax: float}|null
     */
    private function webOrderTaxSummary(QueryBuilder $orderTotals, ?string $startDate, ?string $endDate, ?array $shiftIds): ?array
    {
        $orderNetAfterDiscount = $this->orderNetAfterDiscountSql();
        $webCollected = DB::query()
            ->fromSub(clone $orderTotals, 'ot')
            ->whereRaw('ot.order_tax > 0 AND ot.has_line_tax = 0')
            ->selectRaw("COALESCE(SUM({$orderNetAfterDiscount}), 0) as taxable_net_sales")
            ->selectRaw('COALESCE(SUM(ot.order_tax), 0) as tax_collected')
            ->first();

        $webRefunded = round((float) ($this->returnLinesQuery($startDate, $endDate, $shiftIds)
            ->whereRaw('COALESCE(roi.tax_amount, 0) = 0 AND roi.tax_rule_id IS NULL AND COALESCE(roi.tax_rate, 0) = 0 AND COALESCE(ori.tax_amount, 0) > 0')
            ->selectRaw('COALESCE(SUM(COALESCE(ori.tax_amount, 0)), 0) as tax_refunded')
            ->value('tax_refunded') ?? 0.0), 2);

        $collected = round((float) ($webCollected->tax_collected ?? 0), 2);

        if ($collected === 0.0 && $webRefunded === 0.0) {
            return null;
        }

        return [
            'taxable_net_sales' => round((float) ($webCollected->taxable_net_sales ?? 0), 2),
            'tax_collected' => $collected,
            'tax_refunded' => $webRefunded,
            'net_tax' => round($collected - $webRefunded, 2),
        ];
    }

    /**
     * Walk ancestors from the preloaded categories map to build «مخبوزات › معجنات › كرواسون».
     *
     * @param  Collection<int, Category>  $categories
     */
    private function categoryPath(int $categoryId, Collection $categories): string
    {
        if ($categoryId === 0) {
            return 'غير مصنف';
        }

        $names = [];
        $visited = [];
        $currentId = $categoryId;

        while ($currentId !== null && ! isset($visited[$currentId])) {
            $visited[$currentId] = true;
            $category = $categories->get($currentId);
            if (! $category instanceof Category) {
                break;
            }

            array_unshift($names, (string) $category->name);
            $currentId = $category->parent_id !== null ? (int) $category->parent_id : null;
        }

        return $names === [] ? 'غير مصنف' : implode(' › ', $names);
    }

    private function rateKey(float $rate): string
    {
        return number_format(round($rate, 2), 2, '.', '');
    }

    public static function formatRate(float $rate): string
    {
        $formatted = rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.');

        return $formatted === '' ? '0' : $formatted;
    }
}
