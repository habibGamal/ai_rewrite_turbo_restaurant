<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderItem;
use App\Repositories\OrderRepository;
use App\Services\Tax\TaxRuleResolver;
use Illuminate\Support\Facades\DB;

class OrderCalculationService
{
    public function __construct(
        private readonly OrderRepository $orderRepository,
        private readonly TaxRuleResolver $taxRuleResolver,
    ) {}

    public function calculateOrderTotals(Order $order): Order
    {
        $order->load(['items.product', 'customer']);

        // Calculate subtotal
        $subtotal = (float) $order->items->sum(fn ($item) => $item->total);

        // Calculate service charge
        $serviceCharge = $this->calculateServiceCharge($order, $subtotal);

        // Apply discount if set
        $discount = $this->calculateDiscount($order, $subtotal);

        // Calculate per-line tax only for orders whose behaviour recalculates totals;
        // web orders preserve the website's stored tax untouched.
        if ($order->behavior()->recalculatesTotals()) {
            $tax = $this->calculateAndApplyItemTaxes($order, $discount);
        } else {
            $tax = (float) ($order->tax ?? 0);
        }

        // Fees and equipment are added after service and discount, which
        // stay on the item subtotal only. Their columns are kept up to date
        // by the fees and equipment services before they call this.
        $charges = (float) $order->fees_total + (float) $order->equipment_total;

        // Calculate total
        $total = ceil($subtotal + $serviceCharge + $tax - $discount + $charges);

        // Calculate profit (tax is not income)
        $profit = $this->calculateProfit($order, $total, $tax);

        // Update order
        $this->orderRepository->update($order, [
            'sub_total' => $subtotal,
            'service' => $serviceCharge,
            'tax' => $tax,
            'discount' => $discount,
            'total' => $total,
            'profit' => $profit,
        ]);

        return $order->refresh();
    }

    /**
     * Item discounts replace an order-level discount.
     *
     * @param  array<int, array<string, mixed>>  $lines
     */
    public function clearOrderDiscountForItemDiscounts(Order $order, array $lines): void
    {
        $hasItemDiscounts = collect($lines)->some(fn ($item) => ($item['item_discount'] ?? 0) > 0);

        if ($hasItemDiscounts && ($order->discount > 0 || $order->temp_discount_percent > 0)) {
            $this->orderRepository->update($order, [
                'discount' => 0,
                'temp_discount_percent' => 0,
            ]);
        }
    }

    public function applyDiscount(Order $order, float $discount, string $discountType): Order
    {
        $order->items()->update([
            'item_discount' => 0,
            'item_discount_type' => null,
            'item_discount_percent' => null,
        ]);

        // Reset existing discounts
        $updateData = [
            'discount' => 0,
            'temp_discount_percent' => 0,
        ];

        // Apply new discount
        if ($discountType === 'percent') {
            $updateData['temp_discount_percent'] = $discount;
        } else {
            $updateData['discount'] = $discount;
        }

        $this->orderRepository->update($order, $updateData);
        $order->refresh();

        // Recalculate totals
        return $this->calculateOrderTotals($order);
    }

    private function calculateServiceCharge(Order $order, float $subtotal): float
    {
        return $order->behavior()->serviceAmount($order, $subtotal);
    }

    private function calculateAndApplyItemTaxes(Order $order, float $discount): float
    {
        $items = $order->items->filter(fn ($item): bool => $item instanceof OrderItem);
        if ($items->isEmpty()) {
            return 0.0;
        }

        $netAfterItemDiscount = [];
        $hasItemDiscounts = false;

        foreach ($items as $item) {
            $lineGross = (float) $item->price * (float) $item->quantity;
            $rawItemDiscount = (float) ($item->item_discount ?? 0);
            if ($rawItemDiscount > 0) {
                $hasItemDiscounts = true;
            }
            $lineDiscount = min(max(0.0, $rawItemDiscount), $lineGross);
            $netAfterItemDiscount[$item->id] = max(0.0, $lineGross - $lineDiscount);
        }

        $netSum = array_sum($netAfterItemDiscount);
        $orderLevelDiscount = $hasItemDiscounts ? 0.0 : $discount;

        $totalTax = 0.0;
        $changed = [];

        foreach ($items as $item) {
            $lineNet = $netAfterItemDiscount[$item->id];
            $orderShare = $netSum > 0 ? $orderLevelDiscount * $lineNet / $netSum : 0.0;
            $taxBase = max(0.0, $lineNet - $orderShare);

            $resolved = $this->taxRuleResolver->rateFor($item->product?->category_id, (string) $order->type);
            $rate = round($resolved['rate'], 2);
            $taxAmount = round($taxBase * $rate / 100, 2);
            $ruleId = $resolved['rule_id'];

            $totalTax += $taxAmount;

            $currentRate = round((float) ($item->tax_rate ?? 0), 2);
            $currentAmount = round((float) ($item->tax_amount ?? 0), 2);
            $currentRuleId = $item->tax_rule_id !== null ? (int) $item->tax_rule_id : null;

            if (
                abs($currentRate - $rate) >= 0.005
                || abs($currentAmount - $taxAmount) >= 0.005
                || $currentRuleId !== $ruleId
            ) {
                $changed[$item->id] = [
                    'tax_rate' => $rate,
                    'tax_amount' => $taxAmount,
                    'tax_rule_id' => $ruleId,
                ];
            }
        }

        if ($changed !== []) {
            $this->bulkUpdateItemTaxes($changed);
        }

        return round($totalTax, 2);
    }

    /**
     * @param  array<int, array{tax_rate: float, tax_amount: float, tax_rule_id: int|null}>  $changed
     */
    private function bulkUpdateItemTaxes(array $changed): void
    {
        foreach (array_chunk($changed, 200, preserve_keys: true) as $chunk) {
            $ids = [];
            $rateCases = [];
            $amountCases = [];
            $ruleCases = [];
            $rateBindings = [];
            $amountBindings = [];
            $ruleBindings = [];

            foreach ($chunk as $itemId => $values) {
                $id = (int) $itemId;
                $ids[] = $id;

                $rateCases[] = 'WHEN ? THEN ?';
                $rateBindings[] = $id;
                $rateBindings[] = $values['tax_rate'];

                $amountCases[] = 'WHEN ? THEN ?';
                $amountBindings[] = $id;
                $amountBindings[] = $values['tax_amount'];

                if ($values['tax_rule_id'] === null) {
                    $ruleCases[] = 'WHEN ? THEN NULL';
                    $ruleBindings[] = $id;
                } else {
                    $ruleCases[] = 'WHEN ? THEN ?';
                    $ruleBindings[] = $id;
                    $ruleBindings[] = $values['tax_rule_id'];
                }
            }

            $idPlaceholders = implode(', ', array_fill(0, count($ids), '?'));
            $sql = sprintf(
                'UPDATE order_items SET tax_rate = CASE id %s END, tax_amount = CASE id %s END, tax_rule_id = CASE id %s END WHERE id IN (%s)',
                implode(' ', $rateCases),
                implode(' ', $amountCases),
                implode(' ', $ruleCases),
                $idPlaceholders,
            );

            DB::update($sql, [...$rateBindings, ...$amountBindings, ...$ruleBindings, ...$ids]);
        }
    }

    private function calculateDiscount(Order $order, float $subtotal): float
    {
        if ($order->items->contains('item_discount', '>', 0)) {
            return (float) $order->items->sum('item_discount');
        }

        // Use order-level discount if no item discounts, never more than the items:
        // fees and equipment can't be discounted away.
        if ($order->temp_discount_percent > 0) {
            return min(max(0.0, (float) $order->temp_discount_percent), 100.0) / 100 * $subtotal;
        }

        return min(max(0.0, (float) ($order->discount ?? 0)), max(0.0, $subtotal));
    }

    /**
     * Total minus tax, the items' cost, and the equipment cost. Fees have no cost.
     */
    public function calculateProfit(Order $order, float $total, ?float $tax = null): float
    {
        $totalCost = $order->items->sum(fn ($item) => $item->cost * $item->quantity);
        $taxAmount = $tax ?? (float) ($order->tax ?? 0);

        return $total - $taxAmount - $totalCost - (float) $order->equipment_cost;
    }
}
