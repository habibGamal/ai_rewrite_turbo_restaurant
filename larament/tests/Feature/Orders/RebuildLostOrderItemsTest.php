<?php

use App\Enums\ProductType;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\Shift;
use App\Services\Repairs\LostOrderItemsRebuildService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

beforeEach(function () {
    $this->logs = storage_path('framework/testing/shift-logs-'.uniqid());
    File::ensureDirectoryExists($this->logs);
});

afterEach(function () {
    File::deleteDirectory($this->logs);
});

/**
 * Write log lines in the format ShiftLoggingService produces (Monolog line + context JSON + extra []).
 *
 * @param  array<int, array{0: int, 1: array<int, array<string, mixed>>}>  $saves
 */
function writeShiftLog(string $dir, Shift $shift, array $saves): void
{
    $lines = [];
    foreach ($saves as [$orderId, $differences]) {
        $context = [
            'timestamp' => '2026-10-11 22:13:50',
            'shift_id' => $shift->id,
            'user_id' => 1,
            'action' => "حفظ تعديلات الطلب رقم #{$orderId}",
            'details' => ['order_id' => $orderId, 'differences' => $differences, 'total_changes' => count($differences)],
        ];
        $lines[] = "[2026-10-11 22:13:50] production.INFO: حفظ تعديلات الطلب رقم #{$orderId} "
            .json_encode($context, JSON_UNESCAPED_UNICODE).' []';
    }
    File::put("{$dir}/shift_{$shift->id}_".$shift->created_at->format('Y-m-d').'.log', implode("\n", $lines)."\n");
}

/** Simulate the old cascade: the product row and all its order lines disappear. */
function hardDeleteProduct(Product $product): void
{
    DB::table('order_items')->where('product_id', $product->id)->delete();
    DB::table('products')->where('id', $product->id)->delete();
}

function lostOrder(Shift $shift, float $subTotal, float $profit): Order
{
    return Order::factory()->create([
        'shift_id' => $shift->id,
        'status' => 'completed',
        'sub_total' => $subTotal,
        'tax' => 0,
        'service' => 0,
        'discount' => 0,
        'total' => $subTotal,
        'profit' => $profit,
        'created_at' => '2026-10-11 22:07:37',
    ]);
}

it('rebuilds a deleted product line from the shift log with the price and cost implied by the order', function () {
    $shift = Shift::factory()->create();
    $meal = Product::factory()->create(['type' => ProductType::Manufactured, 'name' => 'وجبه نصف فراخ وتلت مشكل (اجل)', 'price' => 700]);
    $mealId = $meal->id;
    $order = lostOrder($shift, 30800, 11765.60);
    OrderItem::factory()->create(['order_id' => $order->id, 'product_id' => $mealId, 'quantity' => 44, 'price' => 700, 'cost' => 432.6, 'total' => 30800]);
    hardDeleteProduct($meal);

    writeShiftLog($this->logs, $shift, [
        [$order->id, [['type' => 'added', 'product_id' => $mealId, 'product_name' => 'وجبه نصف فراخ وتلت مشكل (اجل)', 'quantity' => 37]]],
        [$order->id, []],
        [$order->id, [['type' => 'quantity_changed', 'product_id' => $mealId, 'product_name' => 'وجبه نصف فراخ وتلت مشكل (اجل)', 'old_quantity' => 37, 'new_quantity' => 44, 'difference' => 7]]],
    ]);

    $service = app(LostOrderItemsRebuildService::class);
    $plan = $service->plan(logsPath: $this->logs);

    expect($plan['unresolved'])->toBe([])
        ->and($plan['orders'])->toHaveCount(1)
        ->and($plan['orders'][0]['lines'][0])->toMatchArray([
            'product_id' => $mealId,
            'quantity' => 44.0,
            'unit_price' => 700.0,
            'total' => 30800.0,
            'unit_cost' => 432.6,
        ]);

    // Preview changes nothing.
    expect(Product::find($mealId))->toBeNull()
        ->and(OrderItem::where('order_id', $order->id)->count())->toBe(0);

    $result = $service->apply($plan);

    expect($result)->toBe(['products' => 1, 'lines' => 1]);

    $restored = Product::find($mealId);
    expect($restored)->not->toBeNull()
        ->and($restored->is_active)->toBeFalse()
        ->and($restored->name)->toBe('وجبه نصف فراخ وتلت مشكل (اجل)')
        ->and($restored->category->name)->toBe(LostOrderItemsRebuildService::CATEGORY_NAME);

    $line = OrderItem::where('order_id', $order->id)->sole();
    expect((float) $line->quantity)->toBe(44.0)
        ->and((float) $line->total)->toBe(30800.0)
        ->and($line->created_at->toDateTimeString())->toBe('2026-10-11 22:07:37');

    // Running again finds nothing left to rebuild.
    expect($service->plan(logsPath: $this->logs)['orders'])->toBe([]);
});

it('keeps surviving lines and prices two lost products using prices learned from other orders', function () {
    $shift = Shift::factory()->create();
    $kept = Product::factory()->create(['type' => ProductType::Manufactured]);
    $a = Product::factory()->create(['type' => ProductType::Manufactured, 'name' => 'نص فراخ + 4 كفتة']);
    $b = Product::factory()->create(['type' => ProductType::Manufactured, 'name' => 'وجبة كفتة']);
    [$aId, $bId] = [$a->id, $b->id];

    // Order 1: only product A lost (teaches A = 370).
    $one = lostOrder($shift, 14060, 5000);
    // Order 2: surviving line 100 + A x2 (740) + B x3 (3 x 150 = 450) = 1290.
    $two = lostOrder($shift, 1290, 400);
    OrderItem::factory()->create(['order_id' => $two->id, 'product_id' => $kept->id, 'quantity' => 1, 'price' => 100, 'cost' => 40, 'total' => 100]);
    hardDeleteProduct($a);
    hardDeleteProduct($b);

    writeShiftLog($this->logs, $shift, [
        [$one->id, [['type' => 'added', 'product_id' => $aId, 'product_name' => 'نص فراخ + 4 كفتة', 'quantity' => 30]]],
        [$one->id, [['type' => 'quantity_changed', 'product_id' => $aId, 'product_name' => 'نص فراخ + 4 كفتة', 'old_quantity' => 30, 'new_quantity' => 38]]],
        [$two->id, [
            ['type' => 'added', 'product_id' => $kept->id, 'product_name' => $kept->name, 'quantity' => 1],
            ['type' => 'added', 'product_id' => $aId, 'product_name' => 'نص فراخ + 4 كفتة', 'quantity' => 2],
            ['type' => 'added', 'product_id' => $bId, 'product_name' => 'وجبة كفتة', 'quantity' => 4],
        ]],
        [$two->id, [['type' => 'quantity_changed', 'product_id' => $bId, 'product_name' => 'وجبة كفتة', 'old_quantity' => 4, 'new_quantity' => 3]]],
    ]);

    $plan = app(LostOrderItemsRebuildService::class)->plan(logsPath: $this->logs);

    expect($plan['unresolved'])->toBe([])
        ->and($plan['orders'])->toHaveCount(2);

    $second = collect($plan['orders'])->firstWhere('order_id', $two->id);
    $lines = collect($second['lines'])->keyBy('product_id');
    expect($lines)->toHaveCount(2)
        ->and($lines[$aId]['unit_price'])->toBe(370.0)
        ->and($lines[$bId]['unit_price'])->toBe(150.0)
        ->and($lines[$bId]['quantity'])->toBe(3.0)
        // Missing cost = 1290 - 400 - 40 = 850, split by line value (740 / 450).
        ->and(round($lines[$aId]['unit_cost'] * 2 + $lines[$bId]['unit_cost'] * 3, 2))->toBe(850.0);

    expect($plan['products'])->toHaveCount(2);
});

it('reports orders it cannot explain instead of guessing', function () {
    $shift = Shift::factory()->create();
    $gone = Product::factory()->create(['type' => ProductType::Manufactured]);
    $noLog = lostOrder($shift, 500, 100);
    $removed = lostOrder($shift, 300, 100);
    hardDeleteProduct($gone);

    writeShiftLog($this->logs, $shift, [
        [$removed->id, [['type' => 'added', 'product_id' => $gone->id, 'product_name' => 'x', 'quantity' => 1]]],
        [$removed->id, [['type' => 'removed', 'product_id' => $gone->id, 'product_name' => 'x', 'quantity' => 1]]],
    ]);

    $plan = app(LostOrderItemsRebuildService::class)->plan(logsPath: $this->logs);

    expect($plan['orders'])->toBe([])
        ->and(collect($plan['unresolved'])->pluck('order_id')->sort()->values()->all())->toBe([$noLog->id, $removed->id]);
});

it('previews without changes and applies with --apply', function () {
    $shift = Shift::factory()->create();
    $meal = Product::factory()->create(['type' => ProductType::Manufactured, 'name' => 'وجبة']);
    $mealId = $meal->id;
    $order = lostOrder($shift, 200, 80);
    hardDeleteProduct($meal);
    writeShiftLog($this->logs, $shift, [
        [$order->id, [['type' => 'added', 'product_id' => $mealId, 'product_name' => 'وجبة', 'quantity' => 2]]],
    ]);

    $this->artisan('orders:rebuild-lost-items', ['--logs' => $this->logs])->assertSuccessful();
    expect(OrderItem::where('order_id', $order->id)->count())->toBe(0);

    $this->artisan('orders:rebuild-lost-items', ['--logs' => $this->logs, '--apply' => true])->assertSuccessful();
    expect(OrderItem::where('order_id', $order->id)->count())->toBe(1)
        ->and(Product::find($mealId)?->is_active)->toBeFalse();
});
