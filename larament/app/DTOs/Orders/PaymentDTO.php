<?php

namespace App\DTOs\Orders;

use BackedEnum;
use InvalidArgumentException;

class PaymentDTO
{
    public readonly string $method;

    public function __construct(
        public readonly float $amount,
        string|BackedEnum $method,
        public readonly int $orderId,
        public readonly int $shiftId,
    ) {
        if ($amount <= 0) {
            throw new InvalidArgumentException('Payment amount must be greater than zero');
        }

        $normalized = $method instanceof BackedEnum ? (string) $method->value : trim($method);
        if ($normalized === '') {
            throw new InvalidArgumentException('Payment method code cannot be empty');
        }

        $this->method = $normalized;
    }

    public static function fromArray(array $data): self
    {
        return new self(
            amount: (float) $data['amount'],
            method: $data['method'],
            orderId: $data['order_id'],
            shiftId: $data['shift_id'],
        );
    }

    public function toArray(): array
    {
        return [
            'amount' => $this->amount,
            'method' => $this->method,
            'order_id' => $this->orderId,
            'shift_id' => $this->shiftId,
        ];
    }
}
