<?php

use App\Enums\OptionalFeature;
use App\Models\Category;
use App\Models\OrderTypeRow;
use App\Models\TaxRule;
use App\Orders\OrderTypeCatalog;
use App\Services\FeatureService;
use App\Services\Tax\TaxRuleResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

function createResolverRule(
    float $rate,
    array $orderTypeCodes,
    array $categoryIds = [],
    bool $allCategories = false,
    bool $isActive = true,
): TaxRule {
    $rule = TaxRule::create([
        'name' => "ضريبة {$rate}%",
        'rate' => $rate,
        'all_categories' => $allCategories,
        'is_active' => $isActive,
    ]);

    if ($categoryIds !== []) {
        $rule->categories()->sync($categoryIds);
    }

    if ($orderTypeCodes !== []) {
        $orderTypeIds = OrderTypeRow::query()
            ->whereIn('code', $orderTypeCodes)
            ->pluck('id')
            ->all();
        $rule->orderTypes()->sync($orderTypeIds);
    }

    app(TaxRuleResolver::class)->clearMemo();

    return $rule;
}

/** @return array{grandparent: int, parent: int, child: int} */
function createThreeLevelCategoryChain(): array
{
    $grandparent = DB::table('categories')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'name' => 'أغذية',
        'parent_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $parent = DB::table('categories')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'name' => 'مخبوزات',
        'parent_id' => $grandparent,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $child = DB::table('categories')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'name' => 'معجنات',
        'parent_id' => $parent,
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return compact('grandparent', 'parent', 'child');
}

beforeEach(function () {
    app(FeatureService::class)->enable(OptionalFeature::TAX_RULES);
});

it('matches a direct rule on the product category', function () {
    $category = Category::factory()->create(['name' => 'معجنات']);
    $rule = createResolverRule(14.0, ['dine_in'], [$category->id]);

    expect(app(TaxRuleResolver::class)->rateFor($category->id, 'dine_in'))
        ->toBe(['rate' => 14.0, 'rule_id' => $rule->id]);
});

it('picks the parent category rule when the product category has none', function () {
    $chain = createThreeLevelCategoryChain();
    $parentRule = createResolverRule(10.0, ['dine_in'], [$chain['parent']]);

    expect(app(TaxRuleResolver::class)->rateFor($chain['child'], 'dine_in'))
        ->toBe(['rate' => 10.0, 'rule_id' => $parentRule->id]);
});

it('picks the grandparent category rule when neither child nor parent has a rule', function () {
    $chain = createThreeLevelCategoryChain();
    $grandparentRule = createResolverRule(8.0, ['dine_in'], [$chain['grandparent']]);

    expect(app(TaxRuleResolver::class)->rateFor($chain['child'], 'dine_in'))
        ->toBe(['rate' => 8.0, 'rule_id' => $grandparentRule->id]);
});

it('prefers the closest category over ancestor and all-categories rules without stacking', function () {
    $chain = createThreeLevelCategoryChain();
    createResolverRule(5.0, ['dine_in'], allCategories: true);
    createResolverRule(8.0, ['dine_in'], [$chain['grandparent']]);
    createResolverRule(10.0, ['dine_in'], [$chain['parent']]);
    $childRule = createResolverRule(14.0, ['dine_in'], [$chain['child']]);

    expect(app(TaxRuleResolver::class)->rateFor($chain['child'], 'dine_in'))
        ->toBe(['rate' => 14.0, 'rule_id' => $childRule->id]);
});

it('falls back to the all-categories rule for unmatched or null categories', function () {
    $other = Category::factory()->create(['name' => 'مشروبات']);
    $allRule = createResolverRule(5.0, ['dine_in'], allCategories: true);
    $resolver = app(TaxRuleResolver::class);

    expect($resolver->rateFor($other->id, 'dine_in'))->toBe(['rate' => 5.0, 'rule_id' => $allRule->id])
        ->and($resolver->rateFor(null, 'dine_in'))->toBe(['rate' => 5.0, 'rule_id' => $allRule->id]);
});

it('allows a 0% exemption rule to override parent and all-categories rules', function () {
    $chain = createThreeLevelCategoryChain();
    createResolverRule(5.0, ['dine_in'], allCategories: true);
    createResolverRule(10.0, ['dine_in'], [$chain['parent']]);
    $exemptRule = createResolverRule(0.0, ['dine_in'], [$chain['child']]);

    expect(app(TaxRuleResolver::class)->rateFor($chain['child'], 'dine_in'))
        ->toBe(['rate' => 0.0, 'rule_id' => $exemptRule->id]);
});

it('ignores inactive and soft-deleted rules', function () {
    $category = Category::factory()->create(['name' => 'مشروبات']);
    createResolverRule(25.0, ['dine_in'], [$category->id], isActive: false);
    $deleted = createResolverRule(30.0, ['dine_in'], [$category->id]);
    $deleted->delete();

    expect(app(TaxRuleResolver::class)->rateFor($category->id, 'dine_in'))
        ->toBe(['rate' => 0.0, 'rule_id' => null]);
});

it('returns 0 when the order type does not match any rule', function () {
    $category = Category::factory()->create(['name' => 'معجنات']);
    createResolverRule(14.0, ['dine_in'], [$category->id]);

    expect(app(TaxRuleResolver::class)->rateFor($category->id, 'takeaway'))
        ->toBe(['rate' => 0.0, 'rule_id' => null]);
});

it('returns 0 and an empty rate map when the tax rules feature is off', function () {
    $category = Category::factory()->create(['name' => 'معجنات']);
    createResolverRule(14.0, ['dine_in'], [$category->id]);
    app(FeatureService::class)->disable(OptionalFeature::TAX_RULES);

    $resolver = app(TaxRuleResolver::class);

    expect($resolver->rateFor($category->id, 'dine_in'))->toBe(['rate' => 0.0, 'rule_id' => null])
        ->and($resolver->ratesForOrderType('dine_in'))->toBe([]);
});

it('ignores web order types in rateFor and returns empty from ratesForOrderType', function () {
    $category = Category::factory()->create(['name' => 'معجنات']);
    createResolverRule(14.0, ['dine_in', 'web_delivery', 'web_takeaway'], [$category->id]);

    $resolver = app(TaxRuleResolver::class);

    expect($resolver->rateFor($category->id, 'web_delivery'))->toBe(['rate' => 0.0, 'rule_id' => null])
        ->and($resolver->rateFor($category->id, 'web_takeaway'))->toBe(['rate' => 0.0, 'rule_id' => null])
        ->and($resolver->ratesForOrderType('web_delivery'))->toBe([])
        ->and($resolver->ratesForOrderType('web_takeaway'))->toBe([]);
});

it('builds a complete category-to-rate map in ratesForOrderType', function () {
    $chain = createThreeLevelCategoryChain();
    $water = Category::factory()->create(['name' => 'مياه']);
    $other = Category::factory()->create(['name' => 'مشروبات']);

    createResolverRule(5.0, ['dine_in'], allCategories: true);
    createResolverRule(14.0, ['dine_in'], [$chain['parent']]);
    createResolverRule(0.0, ['dine_in'], [$water->id]);

    $map = app(TaxRuleResolver::class)->ratesForOrderType('dine_in');

    expect($map[$chain['child']])->toBe(14.0)
        ->and($map[$water->id])->toBe(0.0)
        ->and($map[$other->id])->toBe(5.0);
});

it('resolves N items in a constant number of database queries', function () {
    $cats = Category::factory()->count(3)->create();
    createResolverRule(14.0, ['takeaway'], [$cats[0]->id]);
    createResolverRule(10.0, ['takeaway'], [$cats[1]->id]);

    $resolver = app(TaxRuleResolver::class);
    app(FeatureService::class)->taxRulesEnabled();
    app(OrderTypeCatalog::class)->all();

    $resolver->clearMemo();
    DB::flushQueryLog();
    DB::enableQueryLog();
    $resolver->rateFor($cats[0]->id, 'takeaway');
    $queriesForOne = count(DB::getQueryLog());

    $resolver->clearMemo();
    DB::flushQueryLog();
    for ($i = 0; $i < 30; $i++) {
        $resolver->rateFor($cats[$i % 3]->id, 'takeaway');
    }
    $queriesForThirty = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queriesForOne)->toBeLessThanOrEqual(4)
        ->and($queriesForThirty)->toBe($queriesForOne);
});

it('clears the resolver memo automatically when a TaxRule is saved or deleted', function () {
    $category = Category::factory()->create(['name' => 'مقبلات']);
    $resolver = app(TaxRuleResolver::class);

    // Warm memo before creating rule
    expect($resolver->rateFor($category->id, 'takeaway')['rate'])->toBe(0.0);

    $rule = TaxRule::create(['name' => 'جديدة', 'rate' => 5.0, 'all_categories' => false, 'is_active' => true]);
    $rule->categories()->sync([$category->id]);
    $rule->orderTypes()->sync([OrderTypeRow::where('code', 'takeaway')->value('id')]);
    $resolver->clearMemo();

    expect($resolver->rateFor($category->id, 'takeaway')['rate'])->toBe(5.0);

    // Updating the rule fires saved and clears memo automatically
    $rule->update(['rate' => 7.0]);
    expect($resolver->rateFor($category->id, 'takeaway')['rate'])->toBe(7.0);

    // Deleting the rule fires deleted and clears memo automatically
    $rule->delete();
    expect($resolver->rateFor($category->id, 'takeaway')['rate'])->toBe(0.0);
});
