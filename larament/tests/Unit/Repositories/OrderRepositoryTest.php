<?php

use App\DTOs\Orders\CreateOrderDTO;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\SettingKey;
use App\Models\Order;
use App\Models\Shift;
use App\Models\User;
use App\Orders\OrderOpening;
use App\Repositories\OrderRepository;
use App\Services\SettingsService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Tests\Unit\TestCase;

uses(TestCase::class);

describe('OrderRepository', function () {
    beforeEach(function () {
        $this->repository = app(OrderRepository::class);
    });

    describe('create', function () {
        it('creates order from DTO', function () {
            $user = User::factory()->create();
            $shift = Shift::factory()->create();

            $createOrderDTO = new CreateOrderDTO(
                typeCode: 'dine_in',
                shiftId: $shift->id,
                userId: $user->id,
                opening: new OrderOpening('T001'),
            );

            $order = $this->repository->create($createOrderDTO, 1);

            expect($order)->toBeInstanceOf(Order::class)
                ->and($order->type)->toBe('dine_in')
                ->and($order->shift_id)->toBe($shift->id)
                ->and($order->user_id)->toBe($user->id)
                ->and($order->dine_table_number)->toBe('T001')
                ->and($order->status)->toBe(OrderStatus::PROCESSING)
                ->and($order->payment_status)->toBe(PaymentStatus::PENDING);
        });

        it('generates sequential order numbers', function () {
            $user = User::factory()->create();
            $shift = Shift::factory()->create();

            $dto1 = new CreateOrderDTO('takeaway', $shift->id, $user->id);
            $dto2 = new CreateOrderDTO('takeaway', $shift->id, $user->id);

            $order1 = $this->repository->create($dto1, 1);
            $order2 = $this->repository->create($dto2, 2);

            expect($order1->order_number)->toBe(1)
                ->and($order2->order_number)->toBe(2);
        });

        it('generates order numbers per shift', function () {
            $user = User::factory()->create();
            $shift1 = Shift::factory()->create();
            $shift2 = Shift::factory()->create();

            $dto1 = new CreateOrderDTO('takeaway', $shift1->id, $user->id);
            $dto2 = new CreateOrderDTO('takeaway', $shift2->id, $user->id);

            $order1 = $this->repository->create($dto1, 1);
            $order2 = $this->repository->create($dto2, 1);

            expect($order1->order_number)->toBe(1)
                ->and($order2->order_number)->toBe(1);
        });
    });

    describe('findById', function () {
        it('finds existing order', function () {
            $order = Order::factory()->create();

            $found = $this->repository->findById($order->id);

            expect($found)->not->toBeNull()
                ->and($found->id)->toBe($order->id);
        });

        it('returns null for non-existing order', function () {
            $found = $this->repository->findById(999);

            expect($found)->toBeNull();
        });
    });

    describe('findByIdOrFail', function () {
        it('finds existing order', function () {
            $order = Order::factory()->create();

            $found = $this->repository->findByIdOrFail($order->id);

            expect($found->id)->toBe($order->id);
        });

        it('throws exception for non-existing order', function () {
            expect(fn () => $this->repository->findByIdOrFail(999))
                ->toThrow(ModelNotFoundException::class);
        });
    });

    describe('getShiftOrders', function () {
        it('returns orders for specific shift', function () {
            $shift1 = Shift::factory()->create();
            $shift2 = Shift::factory()->create();

            Order::factory()->create(['shift_id' => $shift1->id]);
            Order::factory()->create(['shift_id' => $shift1->id]);
            Order::factory()->create(['shift_id' => $shift2->id]);

            $orders = $this->repository->getShiftOrders($shift1->id);

            expect($orders)->toHaveCount(2);
            expect($orders->every(fn ($order) => $order->shift_id === $shift1->id))->toBeTrue();
        });

        it('returns empty collection when no orders', function () {
            $orders = $this->repository->getShiftOrders(999);

            expect($orders)->toHaveCount(0);
        });
    });

    describe('getNextOrderNumber', function () {
        it('returns 1 for first order in shift', function () {
            $shift = Shift::factory()->create();

            $orderNumber = $this->repository->getNextOrderNumber($shift->id, []);

            expect($orderNumber)->toBe(1);
        });

        it('returns incremented number for subsequent orders', function () {
            $shift = Shift::factory()->create();

            Order::factory()->create(['shift_id' => $shift->id, 'order_number' => 5]);

            $orderNumber = $this->repository->getNextOrderNumber($shift->id, []);

            expect($orderNumber)->toBe(6);
        });

        it('handles different shifts independently', function () {
            $shift1 = Shift::factory()->create();
            $shift2 = Shift::factory()->create();

            Order::factory()->create(['shift_id' => $shift1->id, 'order_number' => 5]);
            Order::factory()->create(['shift_id' => $shift2->id, 'order_number' => 3]);

            $orderNumber1 = $this->repository->getNextOrderNumber($shift1->id, []);
            $orderNumber2 = $this->repository->getNextOrderNumber($shift2->id, []);

            expect($orderNumber1)->toBe(6)
                ->and($orderNumber2)->toBe(4);
        });

        it('skips a number already taken by a web order in the same shift', function () {
            $user = User::factory()->create();
            $shift = Shift::factory()->create();

            $this->repository->create(new CreateOrderDTO('takeaway', $shift->id, $user->id), 1);

            Order::factory()->create([
                'shift_id' => $shift->id,
                'type' => 'web_delivery',
                'order_number' => 2,
            ]);

            $orderNumber = $this->repository->getNextOrderNumber($shift->id, [
                'web_delivery',
                'web_takeaway',
            ]);

            expect($orderNumber)->toBe(3);
        });

        it('keeps sequential numbering when the setting is missing or invalid', function () {
            $shift = Shift::factory()->create();
            app(SettingsService::class)->set(SettingKey::ORDER_NUMBER_MODE->value, 'nonsense');

            expect($this->repository->getNextOrderNumber($shift->id, []))->toBe(1);
        });

        it('gives a random three-digit number in random mode', function () {
            $shift = Shift::factory()->create();
            app(SettingsService::class)->set(SettingKey::ORDER_NUMBER_MODE->value, 'random');

            $number = $this->repository->getNextOrderNumber($shift->id, []);

            expect($number)->toBeGreaterThanOrEqual(100)->toBeLessThanOrEqual(999);
        });

        it('never repeats a random number within the same shift, web orders included', function () {
            $user = User::factory()->create();
            $shift = Shift::factory()->create();
            app(SettingsService::class)->set(SettingKey::ORDER_NUMBER_MODE->value, 'random');

            // Every three-digit number but one is already taken.
            $rows = [];
            foreach (range(100, 999) as $number) {
                if ($number === 555) {
                    continue;
                }
                $rows[] = [
                    'shift_id' => $shift->id,
                    'user_id' => $user->id,
                    'type' => $number === 700 ? 'web_delivery' : 'takeaway',
                    'order_number' => (string) $number,
                    'status' => OrderStatus::COMPLETED->value,
                    'payment_status' => PaymentStatus::PENDING->value,
                    'sub_total' => 0, 'tax' => 0, 'service' => 0, 'discount' => 0,
                    'temp_discount_percent' => 0, 'total' => 0, 'profit' => 0,
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
            foreach (array_chunk($rows, 200) as $chunk) {
                Order::insert($chunk);
            }

            expect($this->repository->getNextOrderNumber($shift->id, ['web_delivery']))->toBe(555);

            $this->repository->create(new CreateOrderDTO('takeaway', $shift->id, $user->id), 555);

            // Three digits exhausted: moves on to four digits.
            $next = $this->repository->getNextOrderNumber($shift->id, ['web_delivery']);
            expect($next)->toBeGreaterThanOrEqual(1000)->toBeLessThanOrEqual(9999);
        });

        it('uses the configured digit count for random numbers', function (int $digits, int $min, int $max) {
            $shift = Shift::factory()->create();
            app(SettingsService::class)->set(SettingKey::ORDER_NUMBER_MODE->value, 'random');
            app(SettingsService::class)->set(SettingKey::ORDER_NUMBER_RANDOM_DIGITS->value, (string) $digits);

            foreach (range(1, 20) as $_) {
                $number = $this->repository->getNextOrderNumber($shift->id, []);
                expect($number)->toBeGreaterThanOrEqual($min)->toBeLessThanOrEqual($max);
            }
        })->with([
            'two digits' => [2, 10, 99],
            'five digits' => [5, 10000, 99999],
        ]);

        it('widens to three digits when every two-digit number is taken', function () {
            $user = User::factory()->create();
            $shift = Shift::factory()->create();
            app(SettingsService::class)->set(SettingKey::ORDER_NUMBER_MODE->value, 'random');
            app(SettingsService::class)->set(SettingKey::ORDER_NUMBER_RANDOM_DIGITS->value, '2');

            $rows = [];
            foreach (range(10, 99) as $number) {
                $rows[] = [
                    'shift_id' => $shift->id,
                    'user_id' => $user->id,
                    'type' => 'takeaway',
                    'order_number' => (string) $number,
                    'status' => OrderStatus::COMPLETED->value,
                    'payment_status' => PaymentStatus::PENDING->value,
                    'sub_total' => 0, 'tax' => 0, 'service' => 0, 'discount' => 0,
                    'temp_discount_percent' => 0, 'total' => 0, 'profit' => 0,
                    'created_at' => now(), 'updated_at' => now(),
                ];
            }
            Order::insert($rows);

            $number = $this->repository->getNextOrderNumber($shift->id, []);
            expect($number)->toBeGreaterThanOrEqual(100)->toBeLessThanOrEqual(999);
        });

        it('falls back to three digits when the stored digit count is invalid', function (string $value) {
            $shift = Shift::factory()->create();
            app(SettingsService::class)->set(SettingKey::ORDER_NUMBER_MODE->value, 'random');
            app(SettingsService::class)->set(SettingKey::ORDER_NUMBER_RANDOM_DIGITS->value, $value);

            $number = $this->repository->getNextOrderNumber($shift->id, []);
            expect($number)->toBeGreaterThanOrEqual(100)->toBeLessThanOrEqual(999);
        })->with(['nonsense', '1', '9', '']);

    });

    describe('update', function () {
        it('updates order data', function () {
            $order = Order::factory()->create(['kitchen_notes' => 'Original notes']);

            $result = $this->repository->update($order, ['kitchen_notes' => 'Updated notes']);

            expect($result)->toBeTrue();
            expect($order->fresh()->kitchen_notes)->toBe('Updated notes');
        });
    });

    describe('delete', function () {
        it('deletes order', function () {
            $order = Order::factory()->create();

            $result = $this->repository->delete($order);

            expect($result)->toBeTrue();
            expect(Order::find($order->id))->toBeNull();
        });
    });
});
