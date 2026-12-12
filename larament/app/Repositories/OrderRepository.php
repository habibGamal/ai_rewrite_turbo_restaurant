<?php

namespace App\Repositories;

use App\DTOs\Orders\CreateOrderDTO;
use App\Enums\OrderNumberMode;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\SettingKey;
use App\Models\Order;
use App\Models\Shift;
use App\Services\SettingsService;
use Illuminate\Database\Eloquent\Collection;

class OrderRepository
{
    /** Random picks tried before enumerating the free numbers of a width. */
    private const RANDOM_PICK_TRIES = 50;

    public function create(CreateOrderDTO $orderDTO, int $orderNumber): Order
    {
        return Order::create([
            'type' => $orderDTO->typeCode,
            'shift_id' => $orderDTO->shiftId,
            'user_id' => $orderDTO->userId,
            'dine_table_number' => $orderDTO->opening->tableNumber,
            'customer_id' => $orderDTO->customerId,
            'driver_id' => $orderDTO->driverId,
            'kitchen_notes' => $orderDTO->kitchenNotes,
            'order_notes' => $orderDTO->orderNotes,
            'order_number' => $orderNumber,
            'status' => OrderStatus::PROCESSING,
            'payment_status' => PaymentStatus::PENDING,
            'sub_total' => 0,
            'tax' => 0,
            'service' => 0,
            'discount' => 0,
            'temp_discount_percent' => 0,
            'total' => 0,
            'profit' => 0,
        ]);
    }

    public function findById(int $id): ?Order
    {
        return Order::find($id);
    }

    public function findByIdOrFail(int $id): Order
    {
        return Order::findOrFail($id);
    }

    public function getShiftOrders(int $shiftId): Collection
    {
        return Order::where('shift_id', $shiftId)
            // payments & externalOrders.collections: the cashier screen shows paid / remaining / methods for every order.
            ->with(['customer', 'driver', 'table', 'items.product', 'kitchenTicket.items', 'payments', 'externalOrders.collections'])
            ->orderBy('created_at', 'asc')
            ->get();
    }

    /**
     * Completed credit orders with an outstanding balance (pending or partial_paid) for the given type codes.
     *
     * @param  list<string>  $codes
     * @return Collection<int, Order>
     */
    public function receivablesForTypes(array $codes): Collection
    {
        if ($codes === []) {
            return new Collection;
        }

        return Order::query()
            ->with(['customer', 'payments'])
            ->where('status', OrderStatus::COMPLETED)
            ->whereIn('payment_status', [PaymentStatus::PENDING, PaymentStatus::PARTIAL_PAID])
            ->whereIn('type', $codes)
            ->orderBy('created_at')
            ->get()
            ->filter(function (Order $order): bool {
                $paid = (float) $order->payments->sum('amount');

                return round((float) $order->total - $paid, 2) > 0;
            })
            ->values();
    }

    /**
     * The number for the next order the POS opens in the shift. Holds a lock
     * on the shift row, so it must run inside the transaction that creates
     * the order: concurrent openings (several terminals in one shift) then
     * never get the same number.
     *
     * Sequential mode continues after the highest POS-numbered order
     * ($excludedCodes are the order types that keep their own number, such
     * as web orders). Random mode follows the «order_number_mode» setting.
     *
     * @param  list<string>  $excludedCodes
     */
    public function getNextOrderNumber(int $shiftId, array $excludedCodes): int
    {
        Shift::whereKey($shiftId)->lockForUpdate()->first();

        if ($this->numberMode() === OrderNumberMode::RANDOM) {
            return $this->randomOrderNumber($shiftId);
        }

        $lastOrder = Order::where('shift_id', $shiftId)
            ->whereNotIn('type', $excludedCodes)
            ->orderBy('order_number', 'desc')
            ->first();
        $nextNumber = $lastOrder ? $lastOrder->order_number + 1 : 1;
        while (Order::where('shift_id', $shiftId)->where('order_number', $nextNumber)->exists()) {
            $nextNumber++;
        }

        return $nextNumber;
    }

    private function numberMode(): OrderNumberMode
    {
        $stored = app(SettingsService::class)->get(
            SettingKey::ORDER_NUMBER_MODE->value,
            SettingKey::ORDER_NUMBER_MODE->defaultValue(),
        );

        return OrderNumberMode::tryFrom((string) $stored) ?? OrderNumberMode::SEQUENTIAL;
    }

    /**
     * A random number not used by any order of the shift (web orders
     * included). Starts at the configured width (order_number_random_digits,
     * default 3 = 100–999) and moves to one more digit only when every
     * number of the current width is taken.
     */
    private function randomOrderNumber(int $shiftId): int
    {
        /** @var array<int, true> $used */
        $used = [];
        foreach (Order::where('shift_id', $shiftId)->pluck('order_number') as $number) {
            if (is_numeric($number)) {
                $used[(int) $number] = true;
            }
        }

        $digits = $this->randomDigits();
        while (true) {
            $min = 10 ** ($digits - 1);
            $max = 10 ** $digits - 1;

            // Cheap path: a few random picks almost always hit a free number.
            for ($try = 0; $try < self::RANDOM_PICK_TRIES; $try++) {
                $candidate = random_int($min, $max);
                if (! array_key_exists($candidate, $used)) {
                    return $candidate;
                }
            }

            // The width is crowded: enumerate what is still free.
            $free = [];
            for ($number = $min; $number <= $max; $number++) {
                if (! array_key_exists($number, $used)) {
                    $free[] = $number;
                }
            }

            if (count($free) > 0) {
                return $free[random_int(0, count($free) - 1)];
            }

            $digits++;
        }
    }

    /** Starting width for random numbers, clamped to the allowed range. */
    private function randomDigits(): int
    {
        $stored = app(SettingsService::class)->get(
            SettingKey::ORDER_NUMBER_RANDOM_DIGITS->value,
            SettingKey::ORDER_NUMBER_RANDOM_DIGITS->defaultValue(),
        );

        if (! SettingKey::ORDER_NUMBER_RANDOM_DIGITS->validate($stored)) {
            return (int) SettingKey::ORDER_NUMBER_RANDOM_DIGITS->defaultValue();
        }

        return (int) $stored;
    }

    public function update(Order $order, array $data): bool
    {
        return $order->update($data);
    }

    public function delete(Order $order): bool
    {
        return $order->delete();
    }
}
