<?php

namespace App\Orders;

use App\Exceptions\OrderException;
use App\Models\Order;
use App\Models\PaymentMethod;

final class GuestBill
{
    public function due(Order $order): float
    {
        $restaurant = max(0, (float) $order->total - (float) $order->payments()->sum('amount'));
        $external = $order->externalOrders()->where('status', '!=', 'cancelled')->withSum('collections', 'amount')->get();

        return round($restaurant + $external->sum(fn ($item) => max(0, (float) $item->getAttribute('total') - (float) $item->getAttribute('collections_sum_amount'))), 2);
    }

    /** @return array{restaurant: Tenders, collections: list<array{external_order_id: int, method: string, amount: float}>} */
    public function split(Order $order, Tenders $tenders): array
    {
        $due = (int) round($this->due($order) * 100);
        $tenderTotal = (int) round($tenders->total() * 100);
        if ($tenderTotal < $due || ($tenders->count() > 1 && $tenderTotal > $due)) {
            throw new OrderException('المبلغ المدفوع لا يطابق المطلوب من العميل');
        }

        $amounts = array_map(fn (float $amount): int => (int) round($amount * 100), $tenders->amounts());
        if ($tenders->count() === 1 && $tenderTotal > $due) {
            $key = array_key_first($amounts);
            $amounts[$key] = $due;
        }

        $allocationOrder = $this->allocationOrder(array_keys($amounts));

        $collections = [];
        $external = $order->externalOrders()->where('status', '!=', 'cancelled')->orderBy('id')->withSum('collections', 'amount')->get();
        foreach ($external as $item) {
            $remaining = max(0, (int) round(((float) $item->getAttribute('total') - (float) $item->getAttribute('collections_sum_amount')) * 100));
            foreach ($allocationOrder as $method) {
                $amount = min($remaining, $amounts[$method] ?? 0);
                if ($amount > 0) {
                    $collections[] = ['external_order_id' => (int) $item->getKey(), 'method' => $method, 'amount' => (float) ($amount / 100)];
                    $amounts[$method] -= $amount;
                    $remaining -= $amount;
                }
            }
        }

        return ['restaurant' => new Tenders(array_map(fn (int $amount): float => $amount / 100, $amounts)), 'collections' => $collections];
    }

    /**
     * Cash is allocated first to external sellers, followed by remaining
     * tendered methods in configured PaymentMethodCatalog sort_order.
     *
     * @param  list<string>  $tenderedCodes
     * @return list<string>
     */
    private function allocationOrder(array $tenderedCodes): array
    {
        $ordered = [];

        if (in_array(PaymentMethod::CODE_CASH, $tenderedCodes, true)) {
            $ordered[] = PaymentMethod::CODE_CASH;
        }

        foreach (app(PaymentMethodCatalog::class)->all() as $method) {
            if ($method->code === PaymentMethod::CODE_CASH) {
                continue;
            }

            if (in_array($method->code, $tenderedCodes, true)) {
                $ordered[] = $method->code;
            }
        }

        foreach ($tenderedCodes as $code) {
            if (! in_array($code, $ordered, true)) {
                $ordered[] = $code;
            }
        }

        return $ordered;
    }
}
