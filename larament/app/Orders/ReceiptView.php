<?php

namespace App\Orders;

use App\Enums\OrderStatus;
use App\Models\Order;
use App\Modules\BusinessType;
use App\Services\FeatureService;

final class ReceiptView
{
    /**
     * Format the receipt header number: restaurants keep "Order #x", while
     * every other business type prints "فاتورة #x".
     */
    public static function orderHeading(Order $order): string
    {
        $prefix = app(FeatureService::class)->businessType() === BusinessType::RESTAURANT
            ? 'Order #'
            : 'فاتورة #';

        return $prefix.$order->order_number;
    }

    public static function forOrder(Order $order): array
    {
        $order->loadMissing('items.product');
        $restaurantLines = $order->items->mapWithKeys(function ($item): array {
            $subtotal = round((float) $item->getAttribute('quantity') * (float) $item->getAttribute('price'), 2);
            $discount = (float) ($item->getAttribute('item_discount') ?? 0);
            $product = $item->getRelation('product');

            return [$item->getKey() => [
                'name' => $product?->getAttribute('name'),
                'quantity' => (float) $item->getAttribute('quantity'),
                'price' => (float) $item->getAttribute('price'),
                'subtotal' => $subtotal,
                'discount' => $discount,
                'total' => round($subtotal - $discount, 2),
            ]];
        })->all();
        $external = $order->externalOrders()->where('status', '!=', 'cancelled')->with('items')->orderBy('id')->get();
        $blocks = $external->map(fn ($entry) => [
            'seller_name' => $entry->getAttribute('seller_name'),
            'total' => (float) $entry->getAttribute('total'),
            'items' => $entry->items->map(fn ($item) => [
                'name' => $item->getAttribute('name'),
                'quantity' => (float) $item->getAttribute('quantity'),
                'price' => (float) $item->getAttribute('price'),
                'total' => (float) $item->getAttribute('total'),
            ])->all(),
        ])->all();
        $total = round((float) $external->sum('total'), 2);

        $equipment = $order->equipmentLines()->get()->map(fn ($line) => [
            'name' => $line->getAttribute('name'),
            'quantity' => (int) $line->getAttribute('quantity'),
            'price' => (float) $line->getAttribute('unit_price'),
            'total' => (float) $line->getAttribute('total'),
        ])->all();

        $fees = $order->fees()->get()->map(fn ($fee) => [
            'name' => $fee->getAttribute('name'),
            'amount' => (float) $fee->getAttribute('amount'),
        ])->all();

        return [
            'equipment_lines' => $equipment,
            'fee_lines' => $fees,
            'tax_lines' => self::taxLines($order),
            'restaurant_total' => (float) $order->total,
            'restaurant_lines' => $restaurantLines,
            'external_orders' => $blocks,
            'external_total' => $total,
            'guest_total' => round((float) $order->total + $total, 2),
        ];
    }

    /**
     * Group stored per-line taxes by rate for customer receipts.
     * Returns an empty list when the order has no tax (or is an open non-web
     * order while the tax-rules feature is off), and falls back to a single
     * "الضريبة" row when tax > 0 without per-line tax rows (e.g. web orders).
     *
     * @return list<array{label: string, amount: float}>
     */
    private static function taxLines(Order $order): array
    {
        $orderTax = round((float) ($order->tax ?? 0), 2);
        if ($orderTax <= 0) {
            return [];
        }

        if (
            ! app(FeatureService::class)->taxRulesEnabled()
            && $order->status !== OrderStatus::COMPLETED
            && $order->behavior()->recalculatesTotals()
        ) {
            return [];
        }

        $grouped = [];
        foreach ($order->items as $item) {
            $amount = (float) ($item->getAttribute('tax_amount') ?? 0);
            if ($amount <= 0) {
                continue;
            }

            $rate = round((float) ($item->getAttribute('tax_rate') ?? 0), 2);
            $key = number_format($rate, 2, '.', '');
            if (! isset($grouped[$key])) {
                $grouped[$key] = [
                    'rate' => $rate,
                    'amount' => 0.0,
                ];
            }
            $grouped[$key]['amount'] += $amount;
        }

        if ($grouped === []) {
            return [[
                'label' => 'الضريبة',
                'amount' => $orderTax,
            ]];
        }

        uasort($grouped, static fn (array $a, array $b): int => $b['rate'] <=> $a['rate']);

        $lines = [];
        foreach ($grouped as $entry) {
            $amount = round($entry['amount'], 2);
            if ($amount <= 0) {
                continue;
            }

            $lines[] = [
                'label' => 'ضريبة '.self::formatRate($entry['rate']),
                'amount' => $amount,
            ];
        }

        return $lines;
    }

    private static function formatRate(float $rate): string
    {
        $formatted = number_format($rate, 2, '.', '');
        $trimmed = rtrim(rtrim($formatted, '0'), '.');

        return $trimmed.'%';
    }
}
