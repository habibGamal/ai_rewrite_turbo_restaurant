<?php

namespace App\Services\Orders;

use App\Core\Events\PaymentRecorded;
use App\DTOs\Orders\PaymentDTO;
use App\Enums\PaymentStatus;
use App\Exceptions\OrderException;
use App\Models\Order;
use App\Orders\PaymentMethodCatalog;
use App\Orders\Tenders;
use App\Repositories\PaymentRepository;
use App\Services\OrderHistoryService;

class OrderPaymentService
{
    public function __construct(
        private readonly PaymentRepository $paymentRepository,
        private readonly PaymentMethodCatalog $paymentMethods,
    ) {}

    /**
     * @param  list<string>  $ignoreOrderTypeMethods
     */
    public function pay(Order $order, Tenders $tenders, int $shiftId, array $ignoreOrderTypeMethods = []): Order
    {
        if ($tenders->isEmpty()) {
            $this->updateOrderPaymentStatus($order);

            return $order->refresh();
        }

        $this->assertTendersAllowedForOrder($order, $tenders, $ignoreOrderTypeMethods);

        $totalPaid = $this->paymentRepository->getTotalPaidForOrder($order->id);
        $remaining = $order->total - $totalPaid;

        if ($tenders->count() === 1) {
            foreach ($tenders->amounts() as $method => $amount) {
                $actualPaymentAmount = min($amount, $remaining);

                if ($actualPaymentAmount > 0) {
                    $this->recordPayment($order, (string) $method, $actualPaymentAmount, $shiftId);
                    $this->updateOrderPaymentStatus($order);
                }
            }

            return $order->refresh();
        }

        $totalNewPayments = $tenders->total();

        if (round($totalPaid + $totalNewPayments, 2) > round((float) $order->total, 2)) {
            throw new OrderException(
                "إجمالي المدفوعات ({$totalPaid} + {$totalNewPayments} = ".($totalPaid + $totalNewPayments).
                ') يتجاوز إجمالي الطلب ('.$order->total.')'
            );
        }

        foreach ($tenders->amounts() as $method => $amount) {
            $this->recordPayment($order, (string) $method, $amount, $shiftId);
        }

        $this->updateOrderPaymentStatus($order);

        return $order->refresh();
    }

    /**
     * @param  list<string>  $ignoreOrderTypeMethods
     */
    private function assertTendersAllowedForOrder(Order $order, Tenders $tenders, array $ignoreOrderTypeMethods = []): void
    {
        $orderTypeCode = (string) $order->type;

        foreach (array_keys($tenders->amounts()) as $code) {
            $effectiveOrderType = in_array($code, $ignoreOrderTypeMethods, true) ? null : $orderTypeCode;
            $reason = $this->paymentMethods->rejectionReason($code, $effectiveOrderType);

            if ($reason !== null) {
                throw new OrderException($reason);
            }
        }
    }

    private function recordPayment(Order $order, string $method, float $amount, int $shiftId): void
    {
        $payment = $this->paymentRepository->create(new PaymentDTO(
            amount: $amount,
            method: $method,
            orderId: $order->id,
            shiftId: $shiftId,
        ));

        PaymentRecorded::dispatch($payment, $order);

        app(OrderHistoryService::class)->record(
            orderId: $order->id,
            action: 'payment_added',
            actionName: 'سداد دفعة',
            description: "تم سداد دفعة بقيمة {$amount} ج.م ({$method})",
            details: ['amount' => $amount, 'method' => $method],
            userId: auth()->id() ?? $order->user_id
        );
    }

    private function updateOrderPaymentStatus(Order $order): void
    {
        $totalPaid = $this->paymentRepository->getTotalPaidForOrder($order->id);
        if ($totalPaid >= $order->total) {
            $paymentStatus = PaymentStatus::FULL_PAID;
        } elseif ($totalPaid > 0) {
            $paymentStatus = PaymentStatus::PARTIAL_PAID;
        } else {
            $paymentStatus = PaymentStatus::PENDING;
        }

        $order->update(['payment_status' => $paymentStatus]);
    }
}
