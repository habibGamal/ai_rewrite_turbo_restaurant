<?php

use App\DTOs\Orders\PaymentDTO;
use App\Enums\PaymentMethod;

describe('PaymentDTO', function () {
    it('can be created with valid data', function () {
        $dto = new PaymentDTO(
            amount: 100.50,
            method: 'cash',
            orderId: 1,
            shiftId: 1
        );

        expect($dto->amount)->toBe(100.50)
            ->and($dto->method)->toBe('cash')
            ->and($dto->orderId)->toBe(1)
            ->and($dto->shiftId)->toBe(1);
    });

    it('can be created from array with any string code', function () {
        $data = [
            'amount' => 75.25,
            'method' => 'instapay',
            'order_id' => 2,
            'shift_id' => 1,
        ];

        $dto = PaymentDTO::fromArray($data);

        expect($dto->amount)->toBe(75.25)
            ->and($dto->method)->toBe('instapay')
            ->and($dto->orderId)->toBe(2)
            ->and($dto->shiftId)->toBe(1);
    });

    it('normalizes legacy enum values to string code', function () {
        $dto = new PaymentDTO(
            amount: 50.00,
            method: PaymentMethod::TALABAT_CARD,
            orderId: 3,
            shiftId: 2
        );

        $array = $dto->toArray();

        expect($dto->method)->toBe('talabat_card')
            ->and($array)->toBe([
                'amount' => 50.00,
                'method' => 'talabat_card',
                'order_id' => 3,
                'shift_id' => 2,
            ]);
    });

    it('throws exception when amount is zero', function () {
        expect(fn () => new PaymentDTO(
            amount: 0.00,
            method: 'cash',
            orderId: 1,
            shiftId: 1
        ))->toThrow(InvalidArgumentException::class, 'Payment amount must be greater than zero');
    });

    it('throws exception when amount is negative', function () {
        expect(fn () => new PaymentDTO(
            amount: -10.00,
            method: 'cash',
            orderId: 1,
            shiftId: 1
        ))->toThrow(InvalidArgumentException::class, 'Payment amount must be greater than zero');
    });

    it('accepts custom payment method codes', function () {
        $cashPayment = new PaymentDTO(10.00, 'cash', 1, 1);
        $cardPayment = new PaymentDTO(20.00, 'card', 1, 1);
        $customPayment = new PaymentDTO(30.00, 'vodafone_cash', 1, 1);

        expect($cashPayment->method)->toBe('cash')
            ->and($cardPayment->method)->toBe('card')
            ->and($customPayment->method)->toBe('vodafone_cash');
    });
});
