<?php

namespace App\Orders;

use App\Enums\PaymentStatus;
use App\Models\ExternalOrder;
use App\Models\Order;
use App\Models\Payment;
use App\Services\SettingsService;

final readonly class ReceiptPayment
{
    /**
     * @param  list<array{code: string, label: string, amount: float}>  $methods
     */
    public function __construct(
        public float $paid,
        public float $remaining,
        public bool $partial,
        public bool $unpaid = false,
        public bool $showPaymentMethods = true,
        public array $methods = [],
    ) {}

    public static function forOrder(Order $order): self
    {
        $order->loadMissing(['payments', 'externalOrders.collections']);

        $paid = round((float) $order->payments->sum('amount'), 2);
        $remaining = round(max(0, (float) $order->total - $paid), 2);
        $methods = self::buildMethodsBreakdown($order);

        return new self(
            paid: $paid,
            remaining: $remaining,
            partial: $order->payment_status === PaymentStatus::PARTIAL_PAID,
            unpaid: $order->payment_status === PaymentStatus::PENDING && $methods === [],
            showPaymentMethods: app(SettingsService::class)->showPaymentMethodsOnReceipt(),
            methods: $methods,
        );
    }

    /**
     * @return array{
     *     paid: float,
     *     remaining: float,
     *     partial: bool,
     *     unpaid: bool,
     *     showPaymentMethods: bool,
     *     methods: list<array{code: string, label: string, amount: float}>
     * }
     */
    public function toArray(): array
    {
        return [
            'paid' => $this->paid,
            'remaining' => $this->remaining,
            'partial' => $this->partial,
            'unpaid' => $this->unpaid,
            'showPaymentMethods' => $this->showPaymentMethods,
            'methods' => $this->methods,
        ];
    }

    /**
     * Combine restaurant payments and non-cancelled external seller collections
     * per method code, ordered by configured payment method sort_order.
     *
     * @return list<array{code: string, label: string, amount: float}>
     */
    private static function buildMethodsBreakdown(Order $order): array
    {
        $centsByCode = [];

        foreach ($order->payments as $payment) {
            if (! $payment instanceof Payment) {
                continue;
            }

            self::accumulateCents($centsByCode, (string) $payment->getAttribute('method'), (float) $payment->getAttribute('amount'));
        }

        foreach ($order->externalOrders as $externalOrder) {
            if (! $externalOrder instanceof ExternalOrder || $externalOrder->getAttribute('status') === 'cancelled') {
                continue;
            }

            foreach ($externalOrder->collections as $collection) {
                self::accumulateCents(
                    $centsByCode,
                    (string) $collection->getAttribute('method'),
                    (float) $collection->getAttribute('amount'),
                );
            }
        }

        if ($centsByCode === []) {
            return [];
        }

        $catalog = app(PaymentMethodCatalog::class);
        $methods = [];

        foreach ($catalog->all() as $method) {
            if (! isset($centsByCode[$method->code])) {
                continue;
            }

            $methods[] = [
                'code' => $method->code,
                'label' => $method->label,
                'amount' => round($centsByCode[$method->code] / 100, 2),
            ];
            unset($centsByCode[$method->code]);
        }

        foreach ($centsByCode as $code => $cents) {
            $methods[] = [
                'code' => $code,
                'label' => $catalog->labelFor($code),
                'amount' => round($cents / 100, 2),
            ];
        }

        return $methods;
    }

    /**
     * @param  array<string, int>  $centsByCode
     */
    private static function accumulateCents(array &$centsByCode, string $code, float $amount): void
    {
        $cents = (int) round($amount * 100);

        if ($code === '' || $cents <= 0) {
            return;
        }

        $centsByCode[$code] = ($centsByCode[$code] ?? 0) + $cents;
    }
}
