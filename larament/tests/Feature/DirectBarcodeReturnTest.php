<?php

use App\Enums\InventoryMovementOperation;
use App\Enums\MovementReason;
use App\Enums\OptionalFeature;
use App\Enums\ProductType;
use App\Models\Category;
use App\Models\InventoryItem;
use App\Models\InventoryItemMovement;
use App\Models\OrderReturn;
use App\Models\OrderReturnItem;
use App\Models\OrderTypeRow;
use App\Models\Product;
use App\Models\ProductComponent;
use App\Models\Refund;
use App\Models\Terminal;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\FeatureService;
use App\Services\ShiftsReportService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Support\SafetyNet;

beforeEach(function () {
    $this->seed(RolesAndPermissionsSeeder::class);
    app(FeatureService::class)->updateFeatures([
        OptionalFeature::RETURNS->value => true,
        OptionalFeature::DIRECT_ITEM_RETURNS->value => true,
    ]);

    ['user' => $this->user, 'shift' => $this->shift] = SafetyNet::till();
    OrderTypeRow::query()->where('code', 'instant_sale')->update(['is_active' => true]);

    $this->shirt = SafetyNet::product(price: 120, cost: 50, stock: 10, attributes: ['barcode' => '111222333444']);
    $this->socks = SafetyNet::product(price: 30, cost: 10, stock: 5, attributes: ['barcode' => '555666777888']);
});

it('processes a direct barcode return without an order reference and updates stock and shift cash', function () {
    $uuid = (string) Str::uuid();

    $response = $this->postJson(route('pos.direct-returns.store'), [
        'client_uuid' => $uuid,
        'type' => 'instant_sale',
        'refund_method' => 'cash',
        'reason' => 'مقاس غير مناسب',
        'items' => [
            ['product_id' => $this->shirt->id, 'quantity' => 2, 'unit_price' => 120],
            ['product_id' => $this->socks->id, 'quantity' => 1, 'unit_price' => 30],
        ],
    ])->assertOk();

    $response->assertJsonPath('return.total_refund', 270)
        ->assertJsonPath('net', -270)
        ->assertJsonPath('exchange_order', null)
        ->assertJsonPath('duplicate', false);

    $return = OrderReturn::query()->sole();
    expect($return->order_id)->toBeNull()
        ->and($return->isDirect())->toBeTrue()
        ->and($return->order_type)->toBe('instant_sale')
        ->and($return->client_uuid)->toBe($uuid)
        ->and((float) $return->total_refund)->toBe(270.0)
        ->and($return->reverse_stock)->toBeTrue()
        ->and($return->reason)->toBe('مقاس غير مناسب');

    expect(OrderReturnItem::count())->toBe(2);
    $shirtLine = OrderReturnItem::query()->where('product_id', $this->shirt->id)->sole();
    expect($shirtLine->order_item_id)->toBeNull()
        ->and((float) $shirtLine->quantity)->toBe(2.0)
        ->and((float) $shirtLine->refund_amount)->toBe(240.0)
        ->and((float) $shirtLine->default_unit_price)->toBe(120.0)
        ->and((float) $shirtLine->unit_price)->toBe(120.0)
        ->and((float) $shirtLine->unit_cost)->toBe(50.0)
        ->and((float) $shirtLine->tax_amount)->toBe(0.0)
        ->and($shirtLine->restocked)->toBeTrue()
        ->and($shirtLine->isPriceModified())->toBeFalse();

    $refund = Refund::query()->sole();
    expect($refund->method)->toBe('cash')
        ->and((float) $refund->amount)->toBe(270.0);

    expect(SafetyNet::stock($this->shirt))->toBe(12.0)
        ->and(SafetyNet::stock($this->socks))->toBe(6.0);

    $movement = InventoryItemMovement::query()
        ->where('product_id', $this->shirt->id)
        ->where('reason', MovementReason::ORDER_RETURN)
        ->sole();
    expect($movement->operation)->toBe(InventoryMovementOperation::IN)
        ->and($movement->referenceable_type)->toBe(OrderReturn::class)
        ->and($movement->referenceable_id)->toBe($return->id)
        ->and((float) $movement->quantity)->toBe(2.0);

    $stats = app(ShiftsReportService::class)->calculateShiftStats($this->shift->fresh());
    expect((float) $stats['cashRefunds'])->toBe(270.0)
        ->and((float) $stats['availableCash'])->toBe((float) $this->shift->start_cash - 270.0);
});

it('allows modifying the per-piece return price below or above current sell price and logs the override', function () {
    Log::spy();

    $this->postJson(route('pos.direct-returns.store'), [
        'client_uuid' => (string) Str::uuid(),
        'type' => 'instant_sale',
        'refund_method' => 'card',
        'items' => [
            ['product_id' => $this->shirt->id, 'quantity' => 2, 'unit_price' => 150],
            ['product_id' => $this->socks->id, 'quantity' => 1, 'unit_price' => 20],
        ],
    ])->assertOk()
        ->assertJsonPath('return.total_refund', 320);

    $shirtLine = OrderReturnItem::query()->where('product_id', $this->shirt->id)->sole();
    $socksLine = OrderReturnItem::query()->where('product_id', $this->socks->id)->sole();

    expect((float) $shirtLine->default_unit_price)->toBe(120.0)
        ->and((float) $shirtLine->unit_price)->toBe(150.0)
        ->and((float) $shirtLine->refund_amount)->toBe(300.0)
        ->and($shirtLine->isPriceModified())->toBeTrue()
        ->and((float) $socksLine->default_unit_price)->toBe(30.0)
        ->and((float) $socksLine->unit_price)->toBe(20.0)
        ->and((float) $socksLine->refund_amount)->toBe(20.0)
        ->and($socksLine->isPriceModified())->toBeTrue();

    // Card refund does not reduce cash in drawer.
    $stats = app(ShiftsReportService::class)->calculateShiftStats($this->shift->fresh());
    expect((float) $stats['cardRefunds'])->toBe(320.0)
        ->and((float) $stats['availableCash'])->toBe((float) $this->shift->start_cash);

    Log::shouldHaveReceived('info')->withArgs(function (string $message, array $context): bool {
        return $message === 'Direct barcode return processed'
            && count($context['modified_prices'] ?? []) === 2;
    });
});

it('is idempotent on client_uuid', function () {
    $uuid = (string) Str::uuid();
    $payload = [
        'client_uuid' => $uuid,
        'type' => 'instant_sale',
        'refund_method' => 'cash',
        'items' => [
            ['product_id' => $this->shirt->id, 'quantity' => 1, 'unit_price' => 120],
        ],
    ];

    $first = $this->postJson(route('pos.direct-returns.store'), $payload)
        ->assertOk()
        ->assertJsonPath('duplicate', false)
        ->json('return.id');

    $this->postJson(route('pos.direct-returns.store'), $payload)
        ->assertOk()
        ->assertJsonPath('return.id', $first)
        ->assertJsonPath('duplicate', true);

    expect(OrderReturn::count())->toBe(1)
        ->and(Refund::count())->toBe(1)
        ->and(SafetyNet::stock($this->shirt))->toBe(11.0);
});

it('restocks manufactured item components and respects terminal separation warehouse', function () {
    $raw = SafetyNet::product(price: 10, cost: 8, stock: 20, attributes: ['type' => ProductType::RawMaterial]);
    $category = Category::factory()->create();
    $combo = Product::factory()->create([
        'category_id' => $category->id,
        'type' => ProductType::Manufactured,
        'price' => 80,
        'cost' => 16,
        'is_active' => true,
    ]);
    ProductComponent::create([
        'product_id' => $combo->id,
        'component_id' => $raw->id,
        'quantity' => 2,
    ]);

    app(FeatureService::class)->updateFeatures([
        OptionalFeature::MULTI_TERMINAL->value => true,
        OptionalFeature::TERMINAL_SEPARATION->value => true,
    ]);
    $branchWarehouse = Warehouse::factory()->create(['is_active' => true, 'is_default' => false]);
    $terminal = Terminal::create([
        'name' => 'فرع جانبي',
        'warehouse_id' => $branchWarehouse->id,
        'is_active' => true,
        'is_default' => false,
    ]);
    $this->user->update(['terminal_id' => $terminal->id]);
    openInventoryDay($raw);

    $this->postJson(route('pos.direct-returns.store'), [
        'client_uuid' => (string) Str::uuid(),
        'type' => 'instant_sale',
        'refund_method' => 'cash',
        'items' => [
            ['product_id' => $combo->id, 'quantity' => 3, 'unit_price' => 80],
        ],
    ])->assertOk();

    $branchStock = (float) InventoryItem::query()
        ->where('product_id', $raw->id)
        ->where('warehouse_id', $branchWarehouse->id)
        ->value('quantity');

    expect($branchStock)->toBe(6.0);
    $line = OrderReturnItem::query()->where('product_id', $combo->id)->sole();
    expect((float) $line->unit_cost)->toBe(16.0);
});

it('rejects disabled feature, unauthorized cashier, non-positive prices, inactive products, and raw materials', function () {
    $cashier = User::factory()->create();
    $cashier->assignRole('cashier');
    auth()->login($cashier);

    $this->postJson(route('pos.direct-returns.store'), [
        'client_uuid' => (string) Str::uuid(),
        'items' => [['product_id' => $this->shirt->id, 'quantity' => 1, 'unit_price' => 120]],
    ])->assertForbidden();

    auth()->login($this->user);

    $this->postJson(route('pos.direct-returns.store'), [
        'client_uuid' => (string) Str::uuid(),
        'items' => [['product_id' => $this->shirt->id, 'quantity' => 1, 'unit_price' => 0]],
    ])->assertStatus(422);

    $inactive = SafetyNet::product(price: 50, cost: 20, stock: 5, attributes: ['is_active' => false]);
    $this->postJson(route('pos.direct-returns.store'), [
        'client_uuid' => (string) Str::uuid(),
        'items' => [['product_id' => $inactive->id, 'quantity' => 1, 'unit_price' => 50]],
    ])->assertStatus(422);

    $raw = SafetyNet::product(price: 10, cost: 8, stock: 5, attributes: ['type' => ProductType::RawMaterial]);
    $this->postJson(route('pos.direct-returns.store'), [
        'client_uuid' => (string) Str::uuid(),
        'items' => [['product_id' => $raw->id, 'quantity' => 1, 'unit_price' => 10]],
    ])->assertStatus(422);

    app(FeatureService::class)->disable(OptionalFeature::DIRECT_ITEM_RETURNS);
    $this->postJson(route('pos.direct-returns.store'), [
        'client_uuid' => (string) Str::uuid(),
        'items' => [['product_id' => $this->shirt->id, 'quantity' => 1, 'unit_price' => 120]],
    ])->assertNotFound();
});
