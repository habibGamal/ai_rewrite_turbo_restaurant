<?php

use App\Enums\OptionalFeature;
use App\Models\Category;
use App\Models\OrderTypeRow;
use App\Models\TaxRule;
use App\Orders\OrderTypeCatalog;
use App\Services\FeatureService;
use App\Services\Orders\OrderService;
use App\Services\Tax\TaxRuleResolver;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\Support\SafetyNet;

use function Pest\Laravel\actingAs;

function createPropTaxRule(float $rate, array $orderTypeCodes, array $categoryIds): TaxRule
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
    ['user' => $this->user, 'shift' => $this->shift] = SafetyNet::till();
    actingAs($this->user);

    $this->pastryCat = Category::factory()->create(['name' => 'معجنات']);
    $this->drinkCat = Category::factory()->create(['name' => 'مشروبات']);
    $this->pastry = SafetyNet::product(price: 100, cost: 40, stock: 50, attributes: ['category_id' => $this->pastryCat->id]);
});

it('sends taxRates and category_id on ManageOrder and instant sale when tax_rules feature is on and updates taxRates on type change', function () {
    app(FeatureService::class)->enable(OptionalFeature::TAX_RULES);

    createPropTaxRule(14.0, ['takeaway'], [$this->pastryCat->id]);
    createPropTaxRule(10.0, ['dine_in'], [$this->pastryCat->id]);
    createPropTaxRule(5.0, ['takeaway'], [$this->drinkCat->id]);

    $order = SafetyNet::open($this->shift, $this->user, 'takeaway');
    $order = app(OrderService::class)->updateOrderItems($order->id, [
        ['product_id' => $this->pastry->id, 'quantity' => 1],
    ]);

    $this->get(route('orders.manage', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Orders/ManageOrder')
            ->where('features.tax_rules', true)
            ->where("taxRates.{$this->pastryCat->id}", 14)
            ->where("taxRates.{$this->drinkCat->id}", 5)
            ->where('order.items.0.category_id', $this->pastryCat->id)
            ->where('order.items.0.product.category_id', $this->pastryCat->id)
            ->has('categories')
        );

    // Changing order type updates order.type and taxRates on reload.
    $this->post(route('orders.updateType', $order), [
        'type' => 'dine_in',
        'table_number' => '1',
    ])->assertRedirect();

    $this->get(route('orders.manage', $order->fresh()))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Orders/ManageOrder')
            ->where('order.type', 'dine_in')
            ->where("taxRates.{$this->pastryCat->id}", 10)
            ->where("taxRates.{$this->drinkCat->id}", 0)
        );

    // Instant sale tab payload also receives taxRates for its type when enabled.
    OrderTypeRow::query()->where('code', 'instant_sale')->update(['is_active' => true]);
    createPropTaxRule(14.0, ['instant_sale'], [$this->pastryCat->id]);
    createPropTaxRule(5.0, ['instant_sale'], [$this->drinkCat->id]);
    app(OrderTypeCatalog::class)->flush();

    $this->get(route('orders.index'))
        ->assertOk()
        ->assertInertia(function (Assert $page) {
            $tabs = $page->toArray()['props']['tabs'];
            $instantTab = collect($tabs)->firstWhere('code', 'instant_sale');
            expect($instantTab['instant']['taxRates'][(string) $this->pastryCat->id] ?? null)->toEqual(14)
                ->and($instantTab['instant']['taxRates'][(string) $this->drinkCat->id] ?? null)->toEqual(5);
        });
});

it('sends empty taxRates on ManageOrder and instant sale when tax_rules feature is off', function () {
    app(FeatureService::class)->disable(OptionalFeature::TAX_RULES);

    createPropTaxRule(14.0, ['takeaway', 'instant_sale'], [$this->pastryCat->id]);

    $order = SafetyNet::open($this->shift, $this->user, 'takeaway');
    $order = app(OrderService::class)->updateOrderItems($order->id, [
        ['product_id' => $this->pastry->id, 'quantity' => 1],
    ]);

    $this->get(route('orders.manage', $order))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('Orders/ManageOrder')
            ->where('features.tax_rules', false)
            ->where('taxRates', [])
            ->where('order.items.0.category_id', $this->pastryCat->id)
            ->where('order.items.0.product.category_id', $this->pastryCat->id)
        );

    OrderTypeRow::query()->where('code', 'instant_sale')->update(['is_active' => true]);
    app(OrderTypeCatalog::class)->flush();
    $this->get(route('orders.index'))
        ->assertOk()
        ->assertInertia(function (Assert $page) {
            $tabs = $page->toArray()['props']['tabs'];
            $instantTab = collect($tabs)->firstWhere('code', 'instant_sale');
            expect($instantTab['instant']['taxRates'])->toBe([]);
        });
});
