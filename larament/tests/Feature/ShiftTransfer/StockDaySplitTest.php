<?php

use App\Enums\MovementReason;
use App\Models\InventoryItem;
use App\Models\InventoryItemMovement;
use App\Models\InventoryItemMovementDaily;
use App\Models\Product;
use App\Models\PurchaseInvoice;
use App\Models\Shift;
use App\Models\SyncOutbox;
use App\Models\User;
use App\Models\Warehouse;
use App\Models\Waste;
use App\Services\InventoryDailyAggregationService;
use App\Services\ShiftTransfer\ShiftTransferException;
use App\Services\ShiftTransfer\ShiftTransferService;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/ShiftTransferFixtures.php';

beforeEach(function () {
    $this->vendor = User::factory()->vendor()->create();
    $this->actingAs($this->vendor);
    $this->service = app(ShiftTransferService::class);
    $this->cut = Carbon::parse('2026-12-02 02:00:00', config('app.timezone'));
});

/** A consumable with live stock and an opening balance, to hang stock days on. */
function stockProduct(float $live): Product
{
    $product = Product::factory()->create(['type' => 'consumable']);
    InventoryItem::query()->updateOrCreate(['product_id' => $product->id, 'warehouse_id' => Warehouse::default()->id], ['quantity' => $live]);

    return $product;
}

function stockMovement(Product $product, string $operation, MovementReason $reason, float $quantity, string $day, string $at, ?object $reference = null): InventoryItemMovement
{
    $movement = InventoryItemMovement::query()->create([
        'product_id' => $product->id,
        'warehouse_id' => Warehouse::default()->id,
        'business_date' => $day,
        'operation' => $operation,
        'reason' => $reason,
        'quantity' => $quantity,
        'referenceable_type' => $reference?->getMorphClass(),
        'referenceable_id' => $reference?->getKey(),
    ]);
    stampAt('inventory_item_movements', $movement->id, $at);

    return $movement;
}

function stockDay(Product $product, string $date, float $start, float $end, ?string $closedAt = '2026-12-02 23:00:00'): InventoryItemMovementDaily
{
    return InventoryItemMovementDaily::query()->create([
        'product_id' => $product->id,
        'warehouse_id' => Warehouse::default()->id,
        'date' => $date,
        'start_quantity' => $start,
        'end_quantity' => $end,
        'closed_at' => $closedAt,
    ]);
}

function dailyOf(Product $product, string $date): ?object
{
    return DB::table('inventory_item_movement_daily')->where('product_id', $product->id)->whereDate('date', $date)->first();
}

/**
 * Stock of a shift that ran two days (cut at 12-02 02:00), all on the stock
 * day 12-01 which started with 100 and ended with 80 (live stock 80):
 *
 *   12-01 09:00 purchase +20   12-01 12:00 sale -30        (before the cut)
 *   12-02 03:00 purchase +5    12-02 08:30 sale -10   12-02 09:00 waste -5   (after the cut)
 *
 * A second product with no movement sat at 40 all along. A purchase invoice
 * and a waste were created after the cut, a purchase invoice before it.
 *
 * @return array<string, mixed>
 */
function stockTwoDays(?string $closedAt = '2026-12-02 23:00:00'): array
{
    $f = twoDayShift();
    $a = stockProduct(80);
    $b = stockProduct(40);

    $early = PurchaseInvoice::factory()->create(['business_date' => '2026-12-01', 'closed_at' => '2026-12-01 09:00:00']);
    $late = PurchaseInvoice::factory()->create(['business_date' => '2026-12-01', 'closed_at' => '2026-12-02 03:00:00']);
    $waste = Waste::factory()->create(['business_date' => '2026-12-01', 'closed_at' => '2026-12-02 09:00:00']);
    stampAt('purchase_invoices', $early->id, '2026-12-01 09:00:00');
    stampAt('purchase_invoices', $late->id, '2026-12-02 03:00:00');
    stampAt('wastes', $waste->id, '2026-12-02 09:00:00');

    $m = [
        stockMovement($a, 'in', MovementReason::PURCHASE, 20, '2026-12-01', '2026-12-01 09:00:00', $early),
        stockMovement($a, 'out', MovementReason::ORDER, 30, '2026-12-01', '2026-12-01 12:00:00', $f['o1']),
        stockMovement($a, 'in', MovementReason::PURCHASE, 5, '2026-12-01', '2026-12-02 03:00:00', $late),
        stockMovement($a, 'out', MovementReason::ORDER, 10, '2026-12-01', '2026-12-02 08:30:00', $f['o4']),
        stockMovement($a, 'out', MovementReason::WASTE, 5, '2026-12-01', '2026-12-02 09:00:00', $waste),
    ];

    $dayA = stockDay($a, '2026-12-01', 100, 80, $closedAt);
    $dayB = stockDay($b, '2026-12-01', 40, 40, $closedAt);

    return $f + compact('a', 'b', 'm', 'early', 'late', 'waste', 'dayA', 'dayB');
}

/** The stock tables the operations may touch, for exact before/after comparison. */
function stockState(): array
{
    $state = [];
    foreach (['inventory_item_movement_daily' => ['updated_at'], 'inventory_item_movements' => [], 'inventory_items' => [], 'purchase_invoices' => ['updated_at'], 'wastes' => ['updated_at']] as $table => $skip) {
        $state[$table] = DB::table($table)->orderBy('id')->get()->map(fn ($row) => collect((array) $row)->except($skip)->all())->all();
    }

    return $state;
}

it('splits the stock day with the shift and keeps the live stock', function () {
    $f = stockTwoDays();
    $items = DB::table('inventory_items')->orderBy('id')->get()->all();

    $preview = $this->service->previewSplit($f['shift'], $this->cut);
    expect($preview->stock)->toMatchArray(['status' => 'split', 'to' => '2026-12-02', 'movements' => 3, 'documents' => 2]);

    $this->service->split($f['shift'], $this->cut, 'نسي الإغلاق');

    $d1 = dailyOf($f['a'], '2026-12-01');
    $d2 = dailyOf($f['a'], '2026-12-02');
    expect((float) $d1->start_quantity)->toBe(100.0)
        ->and((float) $d1->incoming_quantity)->toBe(20.0)->and((float) $d1->sales_quantity)->toBe(30.0)->and((float) $d1->return_waste_quantity)->toBe(0.0)
        ->and((float) $d1->end_quantity)->toBe(90.0)
        ->and((float) $d2->start_quantity)->toBe(90.0)
        ->and((float) $d2->incoming_quantity)->toBe(5.0)->and((float) $d2->sales_quantity)->toBe(10.0)->and((float) $d2->return_waste_quantity)->toBe(5.0)
        ->and((float) $d2->end_quantity)->toBe(80.0)
        ->and($d2->closed_at)->toBe($d1->closed_at)
        ->and($d1->closed_at)->toBe('2026-12-02 23:00:00');

    // The product with no movement gets a quiet second day
    $quiet = dailyOf($f['b'], '2026-12-02');
    expect((float) $quiet->start_quantity)->toBe(40.0)->and((float) $quiet->end_quantity)->toBe(40.0)->and((float) $quiet->sales_quantity)->toBe(0.0);

    // Movements and documents after the cut moved, the rest stayed
    $dates = fn (array $movements) => collect($movements)->map(fn ($m) => substr((string) DB::table('inventory_item_movements')->where('id', $m->id)->value('business_date'), 0, 10))->all();
    expect($dates($f['m']))->toBe(['2026-12-01', '2026-12-01', '2026-12-02', '2026-12-02', '2026-12-02'])
        ->and(substr((string) DB::table('purchase_invoices')->where('id', $f['early']->id)->value('business_date'), 0, 10))->toBe('2026-12-01')
        ->and(substr((string) DB::table('purchase_invoices')->where('id', $f['late']->id)->value('business_date'), 0, 10))->toBe('2026-12-02')
        ->and(substr((string) DB::table('wastes')->where('id', $f['waste']->id)->value('business_date'), 0, 10))->toBe('2026-12-02');

    // Not one live quantity changed
    expect(DB::table('inventory_items')->orderBy('id')->get()->all())->toEqual($items);
});

it('opens the second day when the first is still the open day', function () {
    $f = stockTwoDays(closedAt: null);

    $this->service->split($f['shift'], $this->cut, 'سبب');

    $d1 = dailyOf($f['a'], '2026-12-01');
    $d2 = dailyOf($f['a'], '2026-12-02');
    expect($d1->closed_at)->toBe('2026-12-02 02:00:00')
        ->and($d2->closed_at)->toBeNull()
        ->and($d2->created_at)->toBe('2026-12-02 02:00:00')
        ->and((float) $d1->end_quantity)->toBe(90.0)
        ->and((float) $d2->start_quantity)->toBe(90.0)
        ->and((float) $d2->end_quantity)->toBe(80.0)
        ->and(app(InventoryDailyAggregationService::class)->dayStatus()->toDateString())->toBe('2026-12-02');
});

it('keeps the stock day as it is when the second day already exists', function () {
    $f = stockTwoDays();
    stockDay($f['a'], '2026-12-02', 80, 80, null);
    $before = stockState();

    $preview = $this->service->previewSplit($f['shift'], $this->cut);
    expect($preview->warnings)->toContain('يوجد يوم مخزون بالتاريخ نفسه، لذا سيبقى تاريخ المخزون دون تغيير.')
        ->and($preview->stock['status'])->toBe('skipped');

    $transfer = $this->service->split($f['shift'], $this->cut, 'سبب');

    // The shift is split, the stock is not
    expect(Shift::query()->whereKey($transfer->target_shift_id)->exists())->toBeTrue()
        ->and(stockState())->toEqual($before);
});

it('does nothing to stock when the split stays inside one business day', function () {
    $f = stockTwoDays();
    DB::table('shifts')->where('id', $f['shift']->id)->update(['business_date' => '2026-12-02']);
    $before = stockState();

    $this->service->split($f['shift']->refresh(), Carbon::parse('2026-12-02 12:00:00', config('app.timezone')), 'سبب');

    expect(stockState())->toEqual($before);
});

it('undoes a stock split exactly', function () {
    $f = stockTwoDays();
    $before = stockState();

    $transfer = $this->service->split($f['shift'], $this->cut, 'سبب');
    expect(DB::table('inventory_item_movement_daily')->count())->toBe(4);

    $this->service->undo($transfer, reason: 'خطأ');

    expect(stockState())->toEqual($before)
        ->and(DB::table('inventory_item_movement_daily')->count())->toBe(2);
});

it('undoes a split of the open day exactly', function () {
    $f = stockTwoDays(closedAt: null);
    $before = stockState();

    $this->service->undo($this->service->split($f['shift'], $this->cut, 'سبب'));

    expect(stockState())->toEqual($before);
});

it('refuses to undo once stock was recorded on the new day', function () {
    $f = stockTwoDays();
    $transfer = $this->service->split($f['shift'], $this->cut, 'سبب');

    stockMovement($f['a'], 'out', MovementReason::ORDER, 1, '2026-12-02', now()->addMinute()->toDateTimeString());

    expect(fn () => $this->service->undo($transfer))->toThrow(ShiftTransferException::class, 'حركات مخزون جديدة');
});

it('queues both stock days and the re-dated documents when paired', function () {
    $f = stockTwoDays();
    pairPlatform();
    SyncOutbox::query()->delete();

    $this->service->split($f['shift'], $this->cut, 'سبب');

    $queued = fn (string $type) => SyncOutbox::query()->where('doc_type', $type);
    expect($queued('inventory_day')->pluck('doc_key')->unique()->sort()->values()->all())->toBe(['2026-12-01', '2026-12-02'])
        ->and($queued('purchase_invoice')->pluck('doc_uuid')->all())->toBe([$f['late']->uuid])
        ->and($queued('waste')->pluck('doc_uuid')->all())->toBe([$f['waste']->uuid]);
});

/** Three stock days with an order of the first shift's day sold on the first. */
function stockMoveDays(): array
{
    $first = smallShift(day: '2026-12-04');
    $last = smallShift(day: '2026-12-06');
    $p = stockProduct(102);
    $order = $first['orders'][1];

    $m = [
        stockMovement($p, 'out', MovementReason::ORDER, 3, '2026-12-04', '2026-12-04 11:00:00', $order),
        stockMovement($p, 'in', MovementReason::ORDER_RETURN, 1, '2026-12-04', '2026-12-04 15:00:00', $order),
        stockMovement($p, 'out', MovementReason::ORDER, 2, '2026-12-04', '2026-12-04 12:00:00', $first['orders'][2]),
        stockMovement($p, 'in', MovementReason::PURCHASE, 10, '2026-12-05', '2026-12-05 09:00:00'),
        stockMovement($p, 'out', MovementReason::ORDER, 4, '2026-12-06', '2026-12-06 11:00:00', $last['orders'][1]),
    ];
    stockDay($p, '2026-12-04', 100, 96);
    stockDay($p, '2026-12-05', 96, 106);
    stockDay($p, '2026-12-06', 106, 102);

    return compact('first', 'last', 'p', 'order', 'm');
}

it('moves the stock of moved orders to the receiving day and rebuilds the days between', function () {
    $s = stockMoveDays();
    $items = DB::table('inventory_items')->orderBy('id')->get()->all();

    $preview = $this->service->previewMove($s['first']['shift'], $s['last']['shift'], [$s['order']->id]);
    expect($preview->stock)->toMatchArray(['status' => 'moved', 'to' => '2026-12-06', 'movements' => 2]);

    $this->service->moveOrders($s['first']['shift'], $s['last']['shift'], [$s['order']->id], 'سبب');

    $day = fn (string $date) => dailyOf($s['p'], $date);
    $row = fn ($d) => [(float) $d->start_quantity, (float) $d->sales_quantity, (float) $d->return_sales_quantity, (float) $d->end_quantity];
    expect($row($day('2026-12-04')))->toBe([100.0, 2.0, 0.0, 98.0])
        ->and($row($day('2026-12-05')))->toBe([98.0, 0.0, 0.0, 108.0])
        ->and($row($day('2026-12-06')))->toBe([108.0, 7.0, 1.0, 102.0])
        ->and(collect($s['m'])->map(fn ($m) => substr((string) DB::table('inventory_item_movements')->where('id', $m->id)->value('business_date'), 0, 10))->all())
        ->toBe(['2026-12-06', '2026-12-06', '2026-12-04', '2026-12-05', '2026-12-06'])
        ->and(DB::table('inventory_items')->orderBy('id')->get()->all())->toEqual($items);
});

it('undoes an order move together with its stock days', function () {
    $s = stockMoveDays();
    $before = stockState();

    $transfer = $this->service->moveOrders($s['first']['shift'], $s['last']['shift'], [$s['order']->id], 'سبب');
    expect(stockState())->not->toEqual($before);

    $this->service->undo($transfer);

    expect(stockState())->toEqual($before);
});

it('leaves stock alone when a day between the moved dates has no rows', function () {
    $s = stockMoveDays();
    DB::table('inventory_item_movement_daily')->whereDate('date', '2026-12-06')->delete();
    $before = stockState();

    $preview = $this->service->previewMove($s['first']['shift'], $s['last']['shift'], [$s['order']->id]);
    expect($preview->stock['status'])->toBe('skipped')->and(collect($preview->warnings)->contains(fn ($w) => str_contains($w, 'سيبقى تاريخ المخزون دون تغيير')))->toBeTrue();

    $this->service->moveOrders($s['first']['shift'], $s['last']['shift'], [$s['order']->id], 'سبب');

    expect(stockState())->toEqual($before);
});

it('queues every rebuilt stock day for an order move when paired', function () {
    $s = stockMoveDays();
    pairPlatform();
    SyncOutbox::query()->delete();

    $this->service->moveOrders($s['first']['shift'], $s['last']['shift'], [$s['order']->id], 'سبب');

    expect(SyncOutbox::query()->where('doc_type', 'inventory_day')->pluck('doc_key')->unique()->sort()->values()->all())->toBe(['2026-12-04', '2026-12-05', '2026-12-06']);
});
