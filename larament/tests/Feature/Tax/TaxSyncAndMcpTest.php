<?php

use App\Enums\OptionalFeature;
use App\Mcp\Resources\GlossaryResource;
use App\Mcp\Servers\BusinessServer;
use App\Mcp\Support\AiViews;
use App\Mcp\Tools\DescribeDataModelTool;
use App\Models\Category;
use App\Models\OrderTypeRow;
use App\Models\TaxRule;
use App\Models\User;
use App\Services\FeatureService;
use App\Services\Orders\OrderService;
use App\Services\Tax\TaxRuleResolver;
use App\Sync\Builders\OrderBuilder;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\Support\SafetyNet;

require_once __DIR__.'/../Mcp/helpers.php';

it('includes tax_rate and tax_amount on OrderBuilder item payloads', function () {
    pairPlatform();
    app(FeatureService::class)->enable(OptionalFeature::TAX_RULES);

    ['user' => $cashier, 'shift' => $shift] = SafetyNet::till();
    $category = Category::factory()->create(['name' => 'معجنات']);
    $product = SafetyNet::product(price: 100, cost: 40, stock: 20, attributes: ['category_id' => $category->id]);

    $rule = TaxRule::create(['name' => 'ضريبة 14%', 'rate' => 14.0, 'all_categories' => false, 'is_active' => true]);
    $rule->categories()->sync([$category->id]);
    $rule->orderTypes()->sync([OrderTypeRow::where('code', 'takeaway')->value('id')]);
    app(TaxRuleResolver::class)->clearMemo();

    $order = SafetyNet::open($shift, $cashier, 'takeaway');
    $order = app(OrderService::class)->updateOrderItems($order->id, [
        ['product_id' => $product->id, 'quantity' => 2],
    ]);
    $order = app(OrderService::class)->completeOrder($order->id, ['cash' => 228]);

    $payload = app(OrderBuilder::class)->build((string) $order->fresh()->uuid);

    expect($payload)->not->toBeNull()
        ->and($payload['tax'])->toBe('28.00')
        ->and($payload['items'][0]['tax_rate'])->toBe('14.00')
        ->and($payload['items'][0]['tax_amount'])->toBe('28.00');
});

it('exposes tax_rate and tax_amount in ai_order_items, DescribeDataModelTool, and glossary, and refreshes views via migration', function () {
    AiViews::ensure();

    $columns = Schema::getColumnListing('ai_order_items');
    expect($columns)->toContain('tax_rate', 'tax_amount');

    app(FeatureService::class)->enable(OptionalFeature::AI_ASSISTANT);
    app(FeatureService::class)->enable(OptionalFeature::AI_QUERIES);
    $admin = User::factory()->admin()->create();

    $model = mcpJson(BusinessServer::actingAs($admin)->tool(DescribeDataModelTool::class));
    $orderItemsView = collect($model['data']['views'])->firstWhere('view', 'ai_order_items');

    expect($orderItemsView)->not->toBeNull()
        ->and($orderItemsView['columns'])->toHaveKeys(['tax_rate', 'tax_amount'])
        ->and($orderItemsView['columns']['tax_rate'])->not->toBe('')
        ->and($orderItemsView['columns']['tax_amount'])->not->toBe('');

    BusinessServer::actingAs($admin)->resource(GlossaryResource::class)
        ->assertOk()
        ->assertSee(['الضريبة', 'Excluded from profit']);

    // Verify migration calls AiViews::installAvailable() on non-sqlite drivers
    $mockConnection = Mockery::mock(Connection::class);
    $mockConnection->shouldReceive('getDriverName')->andReturn('mysql');
    $mockConnection->shouldReceive('statement')->atLeast()->once()->andReturn(true);
    DB::shouldReceive('connection')->andReturn($mockConnection);

    $migration = require database_path('migrations/2026_12_09_000002_refresh_ai_views_for_tax_rules.php');
    $migration->up();

    Mockery::close();
});
