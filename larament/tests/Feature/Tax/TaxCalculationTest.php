<?php

use App\Enums\OptionalFeature;
use App\Enums\SettingKey;
use App\Models\Category;
use App\Models\OrderTypeRow;
use App\Models\Product;
use App\Models\TaxRule;
use App\Modules\Module;
use App\Modules\WebOrders\Services\WebApiService;
use App\Services\FeatureService;
use App\Services\Orders\OrderCalculationService;
use App\Services\Orders\OrderService;
use App\Services\SettingsService;
use App\Services\Tax\TaxRuleResolver;
use Illuminate\Support\Facades\DB;
use Tests\Support\SafetyNet;

function createCalculationRule(float $rate, array $orderTypeCodes, array $categoryIds): TaxRule
{
    $rule = TaxRule::create([
        'name' => "ضريبة {$rate}%",
        'rate' => $rate,
        'all_categories' => false,
        'is_active' => true,
    ]);
    $rule->categories()->sync($categoryIds);
    $rule->orderTypes()->sync(OrderTypeRow::query()->whereIn('code', $orderTypeCodes)->pluck('id')->all());
    app(TaxRuleResolver::class)->clearMemo();

    return $rule;
}

beforeEach(function () {
    app(FeatureService::class)->enable(OptionalFeature::TAX_RULES);
    app(SettingsService::class)->set(SettingKey::DINE_IN_SERVICE_CHARGE->value, '0');
    ['user' => $this->user, 'shift' => $this->shift] = SafetyNet::till();

    $this->pastryCat = Category::factory()->create(['name' => 'معجنات']);
    $this->drinkCat = Category::factory()->create(['name' => 'مشروبات']);
    $this->pastry = SafetyNet::product(price: 100, cost: 40, stock: 50, attributes: ['category_id' => $this->pastryCat->id, 'product_ref' => 'PASTRY']);
    $this->drink = SafetyNet::product(price: 50, cost: 15, stock: 50, attributes: ['category_id' => $this->drinkCat->id]);
});

it('calculates per-line tax after item discounts and stamps tax columns on order items', function () {
    $pastryRule = createCalculationRule(14.0, ['takeaway'], [$this->pastryCat->id]);
    $drinkRule = createCalculationRule(10.0, ['takeaway'], [$this->drinkCat->id]);

    $order = SafetyNet::open($this->shift, $this->user, 'takeaway');
    $order = app(OrderService::class)->updateOrderItems($order->id, [
        ['product_id' => $this->pastry->id, 'quantity' => 2, 'item_discount' => 40],
        ['product_id' => $this->drink->id, 'quantity' => 1],
    ]);

    // Pastry: (200 - 40) * 14% = 22.40; Drink: 50 * 10% = 5.00 -> tax = 27.40
    expect((float) $order->sub_total)->toBe(250.0)
        ->and((float) $order->discount)->toBe(40.0)
        ->and((float) $order->tax)->toBe(27.4)
        ->and((float) $order->total)->toBe(238.0); // ceil(250 + 27.4 - 40)

    $pastryItem = $order->items()->where('product_id', $this->pastry->id)->firstOrFail();
    $drinkItem = $order->items()->where('product_id', $this->drink->id)->firstOrFail();

    expect((float) $pastryItem->tax_rate)->toBe(14.0)
        ->and((float) $pastryItem->tax_amount)->toBe(22.4)
        ->and($pastryItem->tax_rule_id)->toBe($pastryRule->id)
        ->and((float) $drinkItem->tax_rate)->toBe(10.0)
        ->and((float) $drinkItem->tax_amount)->toBe(5.0)
        ->and($drinkItem->tax_rule_id)->toBe($drinkRule->id);
});

it('spreads a fixed order discount proportionally by line net value before taxing', function () {
    createCalculationRule(14.0, ['takeaway'], [$this->pastryCat->id]);
    createCalculationRule(10.0, ['takeaway'], [$this->drinkCat->id]);

    $order = SafetyNet::open($this->shift, $this->user, 'takeaway');
    $orderService = app(OrderService::class);
    $orderService->updateOrderItems($order->id, [
        ['product_id' => $this->pastry->id, 'quantity' => 2],
        ['product_id' => $this->drink->id, 'quantity' => 2],
    ]);
    $order = $orderService->applyDiscount($order->id, 30, 'fixed');

    // 30 split across 200 and 100 -> shares 20 and 10 -> bases 180 (14% = 25.20) and 90 (10% = 9.00)
    expect((float) $order->tax)->toBe(34.2)
        ->and((float) $order->total)->toBe(305.0);
});

it('spreads a percent order discount across lines before taxing', function () {
    createCalculationRule(14.0, ['takeaway'], [$this->pastryCat->id]);
    createCalculationRule(10.0, ['takeaway'], [$this->drinkCat->id]);

    $order = SafetyNet::open($this->shift, $this->user, 'takeaway');
    $orderService = app(OrderService::class);
    $orderService->updateOrderItems($order->id, [
        ['product_id' => $this->pastry->id, 'quantity' => 2],
        ['product_id' => $this->drink->id, 'quantity' => 2],
    ]);
    $order = $orderService->applyDiscount($order->id, 10, 'percent');

    expect((float) $order->tax)->toBe(34.2)
        ->and((float) $order->total)->toBe(305.0);
});

it('rounds each line tax to 2 decimals and keeps ceil rounding on the order total', function () {
    createCalculationRule(14.0, ['takeaway'], [$this->pastryCat->id]);
    $odd = SafetyNet::product(price: 33.33, cost: 10, stock: 10, attributes: ['category_id' => $this->pastryCat->id]);

    $order = SafetyNet::open($this->shift, $this->user, 'takeaway');
    $order = app(OrderService::class)->updateOrderItems($order->id, [
        ['product_id' => $odd->id, 'quantity' => 1],
    ]);

    // 33.33 * 14% = 4.6662 -> 4.67; 33.33 + 4.67 = 38.00
    expect((float) $order->tax)->toBe(4.67)
        ->and((float) $order->total)->toBe(38.0);
});

it('does not tax service charge, custom fees, or equipment and excludes tax from profit', function () {
    app(FeatureService::class)->enable(OptionalFeature::CUSTOM_FEES);
    app(FeatureService::class)->enable(OptionalFeature::EQUIPMENT);
    app(SettingsService::class)->set(SettingKey::DINE_IN_SERVICE_CHARGE->value, '0.12');
    createCalculationRule(14.0, ['dine_in'], [$this->pastryCat->id]);

    $order = SafetyNet::open($this->shift, $this->user, 'dine_in', '1');
    $order = app(OrderService::class)->updateOrderItems($order->id, [
        ['product_id' => $this->pastry->id, 'quantity' => 1],
    ]);

    $order->fees()->create(['name' => 'رسوم', 'name_key' => 'رسوم', 'amount' => 20, 'user_id' => $this->user->id]);
    $order->forceFill(['fees_total' => 20, 'equipment_total' => 30, 'equipment_cost' => 10])->save();
    $order = app(OrderCalculationService::class)->calculateOrderTotals($order->fresh());

    // Subtotal 100, service 12, tax 14 (on 100 only), charges 50 -> total 176; profit = 176 - 14 - 40 - 10 = 112
    expect((float) $order->service)->toBe(12.0)
        ->and((float) $order->tax)->toBe(14.0)
        ->and((float) $order->total)->toBe(176.0)
        ->and((float) $order->profit)->toBe(112.0);

    $completed = app(OrderService::class)->completeOrder($order->id, ['cash' => 176]);
    expect((float) $completed->profit)->toBe(112.0);
});

it('preserves stored website tax on web orders across calculateOrderTotals and applyDiscount', function () {
    app(FeatureService::class)->enableModule(Module::WEB_ORDERS);
    createCalculationRule(20.0, ['dine_in', 'web_delivery', 'web_takeaway'], [$this->pastryCat->id]);

    $placed = app(WebApiService::class)->placeOrder([
        'user' => ['name' => 'Guest', 'phone' => '01012345678', 'area' => 'Cairo', 'address' => '1 St'],
        'order' => [
            'type' => 'web_delivery',
            'shiftId' => $this->shift->id,
            'orderNumber' => 'WEB-TAX-1',
            'subTotal' => 100,
            'tax' => 14.00,
            'service' => 10,
            'discount' => 0,
            'total' => 124.00,
            'webPreferences' => ['payment_method' => 'cash'],
            'items' => [
                ['quantity' => 1, 'notes' => '', 'posRefObj' => [['productRef' => 'PASTRY', 'quantity' => 1]]],
            ],
        ],
    ]);

    $webOrder = $placed->order->fresh();
    expect((float) $webOrder->tax)->toBe(14.0)
        ->and((float) $webOrder->profit)->toBe(70.0); // 124 - 14 tax - 40 cost

    $recomputed = app(OrderCalculationService::class)->calculateOrderTotals($webOrder);
    expect((float) $recomputed->tax)->toBe(14.0)
        ->and((float) $recomputed->items->first()->tax_amount)->toBe(0.0)
        ->and($recomputed->items->first()->tax_rule_id)->toBeNull();

    $discounted = app(OrderService::class)->applyDiscount($webOrder->id, 10, 'fixed');
    expect((float) $discounted->tax)->toBe(14.0)
        ->and((float) $discounted->discount)->toBe(10.0)
        ->and((float) $discounted->total)->toBe(114.0)
        ->and((float) $discounted->profit)->toBe(60.0);
});

it('keeps completed orders unchanged on later rule edits or feature off while open orders recompute to 0 when feature is off', function () {
    $rule = createCalculationRule(14.0, ['takeaway'], [$this->pastryCat->id]);
    $orderService = app(OrderService::class);

    $completed = SafetyNet::open($this->shift, $this->user, 'takeaway');
    $completed = $orderService->updateOrderItems($completed->id, [
        ['product_id' => $this->pastry->id, 'quantity' => 1],
    ]);
    $completed = $orderService->completeOrder($completed->id, ['cash' => 114]);

    $open = SafetyNet::open($this->shift, $this->user, 'takeaway');
    $open = $orderService->updateOrderItems($open->id, [
        ['product_id' => $this->pastry->id, 'quantity' => 1],
    ]);

    $rule->update(['rate' => 20.0]);
    expect((float) $completed->fresh()->tax)->toBe(14.0)
        ->and((float) $completed->fresh()->items->first()->tax_amount)->toBe(14.0);

    app(FeatureService::class)->disable(OptionalFeature::TAX_RULES);

    expect((float) $completed->fresh()->tax)->toBe(14.0);

    $recomputedOpen = app(OrderCalculationService::class)->calculateOrderTotals($open->fresh());
    expect((float) $recomputedOpen->tax)->toBe(0.0)
        ->and((float) $recomputedOpen->total)->toBe(100.0)
        ->and((float) $recomputedOpen->items->first()->tax_rate)->toBe(0.0)
        ->and((float) $recomputedOpen->items->first()->tax_amount)->toBe(0.0)
        ->and($recomputedOpen->items->first()->tax_rule_id)->toBeNull();
});

it('issues no order_items update queries when recomputing unchanged items', function () {
    createCalculationRule(14.0, ['takeaway'], [$this->pastryCat->id]);
    createCalculationRule(10.0, ['takeaway'], [$this->drinkCat->id]);

    $products = collect(range(1, 5))->map(fn (int $idx): Product => SafetyNet::product(
        price: 20 * $idx,
        cost: 10,
        stock: 50,
        attributes: ['category_id' => $idx % 2 === 0 ? $this->pastryCat->id : $this->drinkCat->id],
    ));

    $order = SafetyNet::open($this->shift, $this->user, 'takeaway');
    $order = app(OrderService::class)->updateOrderItems($order->id, $products->map(
        fn (Product $p): array => ['product_id' => $p->id, 'quantity' => 1],
    )->all());

    DB::flushQueryLog();
    DB::enableQueryLog();
    app(OrderCalculationService::class)->calculateOrderTotals($order->fresh());
    $itemUpdateQueries = array_filter(
        DB::getQueryLog(),
        static fn (array $entry): bool => str_contains(strtolower($entry['query']), 'update') && str_contains(strtolower($entry['query']), 'order_items'),
    );
    DB::disableQueryLog();

    expect($itemUpdateQueries)->toBeEmpty();
});
