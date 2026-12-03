<?php

use App\Enums\OptionalFeature;
use App\Enums\OrderStatus;
use App\Enums\SettingKey;
use App\Filament\Pages\VendorConsole;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReturn;
use App\Models\OrderTypeRow;
use App\Models\Product;
use App\Models\TaxRule;
use App\Models\User;
use App\Modules\Module;
use App\Modules\WebOrders\Services\WebApiService;
use App\Orders\OrderTypeCatalog;
use App\Services\FeatureService;
use App\Services\Orders\OrderCalculationService;
use App\Services\Orders\OrderReturnService;
use App\Services\Orders\OrderService;
use App\Services\Orders\ReturnRefundCalculator;
use App\Services\SettingsService;
use App\Services\Tax\TaxRuleResolver;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Tests\Support\SafetyNet;

use function Pest\Laravel\actingAs;
use function Pest\Livewire\livewire;

function makeTaxRule(
    float $rate,
    array $orderTypeCodes,
    array $categoryIds = [],
    bool $allCategories = false,
    bool $isActive = true,
    ?string $name = null,
): TaxRule {
    $rule = TaxRule::create([
        'name' => $name ?? "ضريبة {$rate}%",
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

function enableTaxRules(): void
{
    app(FeatureService::class)->enable(OptionalFeature::TAX_RULES);
}

it('defaults tax rules feature to off, wires metadata, permissions, vendor console, and Inertia props', function () {
    $features = app(FeatureService::class);

    expect($features->taxRulesEnabled())->toBeFalse()
        ->and(OptionalFeature::standalone())->toContain(OptionalFeature::TAX_RULES)
        ->and(OptionalFeature::TAX_RULES->permissions())->toBe(['manage_tax_rules', 'view_tax_report'])
        ->and(OptionalFeature::fromKey('tax_rules'))->toBe(OptionalFeature::TAX_RULES)
        ->and(OptionalFeature::TAX_RULES->disabledErrorMessage())->toBe('ميزة الضرائب المخصصة غير مفعلة حالياً.')
        ->and(SettingKey::FEATURE_TAX_RULES_ENABLED->isVendorOwned())->toBeTrue()
        ->and(SettingKey::FEATURE_TAX_RULES_ENABLED->label())->toBe('ضرائب مخصصة حسب الفئة ونوع الطلب')
        ->and(SettingKey::FEATURE_TAX_RULES_ENABLED->helperText())->toBe('يتيح تحديد نسبة ضريبة لكل مجموعة من الفئات وأنواع الطلبات، مثل 14% على المعجنات في الصالة.')
        ->and($features->toInertiaProps())->toHaveKey('tax_rules', false);

    // Permissions exist from migration and admin role gets them when feature is enabled
    expect(Permission::where('name', 'manage_tax_rules')->exists())->toBeTrue()
        ->and(Permission::where('name', 'view_tax_report')->exists())->toBeTrue();

    $admin = User::factory()->admin()->create();
    expect($admin->can('manage_tax_rules'))->toBeFalse()
        ->and($admin->can('view_tax_report'))->toBeFalse();

    $vendor = User::factory()->vendor()->create();
    actingAs($vendor);

    livewire(VendorConsole::class)
        ->assertSuccessful()
        ->assertFormFieldExists('features.'.SettingKey::FEATURE_TAX_RULES_ENABLED->value)
        ->fillForm([
            'features.'.SettingKey::FEATURE_TAX_RULES_ENABLED->value => true,
        ])
        ->call('save')
        ->assertHasNoErrors();

    expect($features->taxRulesEnabled())->toBeTrue()
        ->and($features->toInertiaProps())->toHaveKey('tax_rules', true)
        ->and($admin->can('manage_tax_rules'))->toBeTrue()
        ->and($admin->can('view_tax_report'))->toBeTrue();

    $adminRole = Role::where('name', 'admin')->firstOrFail();
    expect($adminRole->hasPermissionTo('manage_tax_rules'))->toBeTrue()
        ->and($adminRole->hasPermissionTo('view_tax_report'))->toBeTrue();
});

it('resolves ancestor matching, closest category wins, all-categories fallback, 0% exemption, and ignores inactive or deleted rules', function () {
    enableTaxRules();

    // Create a 3-level hierarchy (grandparent -> parent -> child)
    $grandparentId = DB::table('categories')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'name' => 'أغذية',
        'parent_id' => null,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $parentId = DB::table('categories')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'name' => 'مخبوزات',
        'parent_id' => $grandparentId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $childId = DB::table('categories')->insertGetId([
        'uuid' => (string) Str::uuid(),
        'name' => 'معجنات',
        'parent_id' => $parentId,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    $water = Category::factory()->create(['name' => 'مياه']);
    $other = Category::factory()->create(['name' => 'مشروبات']);

    $allRule = makeTaxRule(5.0, ['dine_in'], allCategories: true);
    $grandparentRule = makeTaxRule(8.0, ['dine_in'], [$grandparentId]);
    $parentRule = makeTaxRule(10.0, ['dine_in'], [$parentId]);
    $childRule = makeTaxRule(14.0, ['dine_in'], [$childId]);
    $exemptRule = makeTaxRule(0.0, ['dine_in'], [$water->id]);
    makeTaxRule(25.0, ['dine_in'], [$other->id], isActive: false);
    $deletedRule = makeTaxRule(30.0, ['dine_in'], [$other->id]);
    $deletedRule->delete();

    $resolver = app(TaxRuleResolver::class);

    // Closest category wins: child (14%) > parent (10%) > grandparent (8%) > all_categories (5%)
    expect($resolver->rateFor($childId, 'dine_in'))->toBe(['rate' => 14.0, 'rule_id' => $childRule->id])
        ->and($resolver->rateFor($parentId, 'dine_in'))->toBe(['rate' => 10.0, 'rule_id' => $parentRule->id])
        ->and($resolver->rateFor($grandparentId, 'dine_in'))->toBe(['rate' => 8.0, 'rule_id' => $grandparentRule->id])
        // 0% exemption overrides all_categories (5%)
        ->and($resolver->rateFor($water->id, 'dine_in'))->toBe(['rate' => 0.0, 'rule_id' => $exemptRule->id])
        // Inactive and soft-deleted rules ignored -> falls back to all_categories (5%)
        ->and($resolver->rateFor($other->id, 'dine_in'))->toBe(['rate' => 5.0, 'rule_id' => $allRule->id])
        // Null category falls back to all_categories
        ->and($resolver->rateFor(null, 'dine_in'))->toBe(['rate' => 5.0, 'rule_id' => $allRule->id])
        // Unmatched order type returns 0 / null
        ->and($resolver->rateFor($childId, 'takeaway'))->toBe(['rate' => 0.0, 'rule_id' => null]);

    // Check ancestor matching when child has no direct rule
    $childRule->update(['is_active' => false]);
    expect($resolver->rateFor($childId, 'dine_in'))->toBe(['rate' => 10.0, 'rule_id' => $parentRule->id]);

    $parentRule->update(['is_active' => false]);
    expect($resolver->rateFor($childId, 'dine_in'))->toBe(['rate' => 8.0, 'rule_id' => $grandparentRule->id]);

    // ratesForOrderType maps every category
    $map = $resolver->ratesForOrderType('dine_in');
    expect($map[$childId])->toBe(8.0)
        ->and($map[$water->id])->toBe(0.0)
        ->and($map[$other->id])->toBe(5.0);
});

it('returns 0 when feature is off or order type belongs to WebOrders module', function () {
    $category = Category::factory()->create(['name' => 'معجنات']);
    makeTaxRule(14.0, ['dine_in', 'web_delivery', 'web_takeaway'], [$category->id]);

    $resolver = app(TaxRuleResolver::class);

    // Feature off -> 0 and empty ratesForOrderType
    expect($resolver->rateFor($category->id, 'dine_in'))->toBe(['rate' => 0.0, 'rule_id' => null])
        ->and($resolver->ratesForOrderType('dine_in'))->toBe([]);

    // Feature on -> dine_in resolves, web order types always return 0 / empty
    enableTaxRules();
    expect($resolver->rateFor($category->id, 'dine_in')['rate'])->toBe(14.0)
        ->and($resolver->rateFor($category->id, 'web_delivery'))->toBe(['rate' => 0.0, 'rule_id' => null])
        ->and($resolver->rateFor($category->id, 'web_takeaway'))->toBe(['rate' => 0.0, 'rule_id' => null])
        ->and($resolver->ratesForOrderType('web_delivery'))->toBe([])
        ->and($resolver->ratesForOrderType('web_takeaway'))->toBe([]);
});

it('calculates per-line tax bases across item discounts, fixed order discounts, percent order discounts, and rounding', function () {
    enableTaxRules();
    app(SettingsService::class)->set(SettingKey::DINE_IN_SERVICE_CHARGE->value, '0');
    ['user' => $user, 'shift' => $shift] = SafetyNet::till();

    $pastryCat = Category::factory()->create(['name' => 'معجنات']);
    $drinkCat = Category::factory()->create(['name' => 'مشروبات']);

    $pastry = SafetyNet::product(price: 100, cost: 40, stock: 50, attributes: ['category_id' => $pastryCat->id]);
    $drink = SafetyNet::product(price: 50, cost: 15, stock: 50, attributes: ['category_id' => $drinkCat->id]);

    $pastryRule = makeTaxRule(14.0, ['takeaway'], [$pastryCat->id]);
    $drinkRule = makeTaxRule(10.0, ['takeaway'], [$drinkCat->id]);

    $orderService = app(OrderService::class);

    // 1. Item discount: pastry 2x100 - 40 item discount = 160 net -> 14% = 22.40; drink 1x50 = 50 -> 10% = 5.00
    $order = SafetyNet::open($shift, $user, 'takeaway');
    $order = $orderService->updateOrderItems($order->id, [
        ['product_id' => $pastry->id, 'quantity' => 2, 'item_discount' => 40],
        ['product_id' => $drink->id, 'quantity' => 1],
    ]);

    expect((float) $order->sub_total)->toBe(250.0)
        ->and((float) $order->discount)->toBe(40.0)
        ->and((float) $order->tax)->toBe(27.4) // 22.40 + 5.00
        ->and((float) $order->total)->toBe(238.0); // ceil(250 + 27.4 - 40 = 237.4) = 238

    $pastryItem = $order->items()->where('product_id', $pastry->id)->firstOrFail();
    $drinkItem = $order->items()->where('product_id', $drink->id)->firstOrFail();
    expect((float) $pastryItem->tax_rate)->toBe(14.0)
        ->and((float) $pastryItem->tax_amount)->toBe(22.4)
        ->and($pastryItem->tax_rule_id)->toBe($pastryRule->id)
        ->and((float) $drinkItem->tax_rate)->toBe(10.0)
        ->and((float) $drinkItem->tax_amount)->toBe(5.0)
        ->and($drinkItem->tax_rule_id)->toBe($drinkRule->id);

    // 2. Fixed order discount (30 on 200 + 100 = 300 -> shares 20 and 10 -> bases 180 and 90)
    $order2 = SafetyNet::open($shift, $user, 'takeaway');
    $orderService->updateOrderItems($order2->id, [
        ['product_id' => $pastry->id, 'quantity' => 2],
        ['product_id' => $drink->id, 'quantity' => 2],
    ]);
    $order2 = $orderService->applyDiscount($order2->id, 30, 'fixed');

    // Pastry: (200 - 20) * 14% = 25.20; Drink: (100 - 10) * 10% = 9.00 -> tax = 34.20
    expect((float) $order2->tax)->toBe(34.2)
        ->and((float) $order2->total)->toBe(305.0); // ceil(300 + 34.20 - 30 = 304.20)

    // 3. Percent order discount (10% on 200 + 100 -> bases 180 and 90) + rounding test with fractional rate
    $order3 = SafetyNet::open($shift, $user, 'takeaway');
    $orderService->updateOrderItems($order3->id, [
        ['product_id' => $pastry->id, 'quantity' => 2],
        ['product_id' => $drink->id, 'quantity' => 2],
    ]);
    $order3 = $orderService->applyDiscount($order3->id, 10, 'percent');
    expect((float) $order3->tax)->toBe(34.2)
        ->and((float) $order3->total)->toBe(305.0);

    // 4. Line rounding: price 33.33 * 1 * 14% = 4.6662 -> round to 4.67
    $odd = SafetyNet::product(price: 33.33, cost: 10, stock: 10, attributes: ['category_id' => $pastryCat->id]);
    $order4 = SafetyNet::open($shift, $user, 'takeaway');
    $order4 = $orderService->updateOrderItems($order4->id, [
        ['product_id' => $odd->id, 'quantity' => 1],
    ]);
    expect((float) $order4->tax)->toBe(4.67)
        ->and((float) $order4->total)->toBe(38.0); // ceil(33.33 + 4.67 = 38.00)
});

it('does not tax service charge, fees, or equipment, and excludes tax from profit', function () {
    enableTaxRules();
    app(FeatureService::class)->enable(OptionalFeature::CUSTOM_FEES);
    app(FeatureService::class)->enable(OptionalFeature::EQUIPMENT);
    app(SettingsService::class)->set(SettingKey::DINE_IN_SERVICE_CHARGE->value, '0.12');

    ['user' => $user, 'shift' => $shift] = SafetyNet::till();
    $cat = Category::factory()->create(['name' => 'معجنات']);
    $pastry = SafetyNet::product(price: 100, cost: 40, stock: 20, attributes: ['category_id' => $cat->id]);
    makeTaxRule(14.0, ['dine_in'], [$cat->id]);

    $order = SafetyNet::open($shift, $user, 'dine_in', '1');
    $order = app(OrderService::class)->updateOrderItems($order->id, [
        ['product_id' => $pastry->id, 'quantity' => 1],
    ]);

    // Add fee (20) and equipment (price 30, cost 10)
    $order->fees()->create(['name' => 'رسوم', 'name_key' => 'رسوم', 'amount' => 20, 'user_id' => $user->id]);
    $order->forceFill(['fees_total' => 20, 'equipment_total' => 30, 'equipment_cost' => 10])->save();
    $order = app(OrderCalculationService::class)->calculateOrderTotals($order->fresh());

    // Subtotal 100, service 12, tax = 14 (only on item 100, NOT on service/fees/equipment), charges 50 -> total = 176
    expect((float) $order->service)->toBe(12.0)
        ->and((float) $order->tax)->toBe(14.0)
        ->and((float) $order->total)->toBe(176.0)
        // Profit = total (176) - tax (14) - item cost (40) - equipment cost (10) = 112
        ->and((float) $order->profit)->toBe(112.0);

    $completed = app(OrderService::class)->completeOrder($order->id, ['cash' => 176]);
    expect((float) $completed->profit)->toBe(112.0);
});

it('preserves stored website tax on web orders across calculateOrderTotals and applyDiscount', function () {
    enableTaxRules();
    app(FeatureService::class)->enableModule(Module::WEB_ORDERS);
    ['user' => $user, 'shift' => $shift] = SafetyNet::till();

    $cat = Category::factory()->create(['name' => 'معجنات']);
    $pastry = SafetyNet::product(price: 100, cost: 40, stock: 20, attributes: ['category_id' => $cat->id, 'product_ref' => 'PASTRY']);

    // Even if a rule exists for dine_in or all order types, web orders ignore rules and preserve website tax
    makeTaxRule(20.0, ['dine_in', 'web_delivery', 'web_takeaway'], [$cat->id]);

    $placed = app(WebApiService::class)->placeOrder([
        'user' => ['name' => 'Guest', 'phone' => '01012345678', 'area' => 'Cairo', 'address' => '1 St'],
        'order' => [
            'type' => 'web_delivery',
            'shiftId' => $shift->id,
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

    // Calling calculateOrderTotals directly must preserve website tax 14.00 (NOT reset to 0 and NOT apply 20%)
    $recomputed = app(OrderCalculationService::class)->calculateOrderTotals($webOrder);
    expect((float) $recomputed->tax)->toBe(14.0)
        ->and((float) $recomputed->items->first()->tax_amount)->toBe(0.0)
        ->and($recomputed->items->first()->tax_rule_id)->toBeNull();

    // Applying a discount via OrderService still preserves website tax 14.00
    $discounted = app(OrderService::class)->applyDiscount($webOrder->id, 10, 'fixed');
    expect((float) $discounted->tax)->toBe(14.0)
        ->and((float) $discounted->discount)->toBe(10.0)
        ->and((float) $discounted->total)->toBe(114.0) // 100 + 10 service + 14 tax - 10 discount
        ->and((float) $discounted->profit)->toBe(60.0); // 114 - 14 tax - 40 cost
});

it('refunds per-line stored tax_amount on returns and falls back to gross split when item tax_amount is 0', function () {
    enableTaxRules();
    app(FeatureService::class)->enable(OptionalFeature::RETURNS);
    app(SettingsService::class)->set(SettingKey::DINE_IN_SERVICE_CHARGE->value, '0');
    ['user' => $user, 'shift' => $shift] = SafetyNet::till();

    $taxedCat = Category::factory()->create(['name' => 'معجنات']);
    $exemptCat = Category::factory()->create(['name' => 'مياه']);
    $pastry = SafetyNet::product(price: 100, cost: 40, stock: 50, attributes: ['category_id' => $taxedCat->id]);
    $water = SafetyNet::product(price: 100, cost: 20, stock: 50, attributes: ['category_id' => $exemptCat->id]);

    makeTaxRule(14.0, ['takeaway'], [$taxedCat->id]);
    // water has no rule -> 0%

    $order = SafetyNet::open($shift, $user, 'takeaway');
    $order = app(OrderService::class)->updateOrderItems($order->id, [
        ['product_id' => $pastry->id, 'quantity' => 2],
        ['product_id' => $water->id, 'quantity' => 1],
    ]);
    // 200*14% = 28 tax on pastry, 0 on water -> total 328
    $order = app(OrderService::class)->completeOrder($order->id, ['cash' => 328]);

    $pastryItem = $order->items()->where('product_id', $pastry->id)->firstOrFail();
    $waterItem = $order->items()->where('product_id', $water->id)->firstOrFail();

    $calc = app(ReturnRefundCalculator::class);
    $lines = $calc->lines($order);

    expect($lines[$pastryItem->id]['tax'])->toBe(28.0)
        ->and($lines[$pastryItem->id]['refundable'])->toBe(228.0)
        ->and($lines[$pastryItem->id]['unit_refund'])->toBe(114.0)
        ->and(ReturnRefundCalculator::explain($lines[$pastryItem->id]))->toContain('+ نصيبه من الضريبة 28.00')
        ->and($lines[$waterItem->id]['tax'])->toBe(0.0)
        ->and($lines[$waterItem->id]['refundable'])->toBe(100.0);

    // Partial return of 1 pastry refunds 114.00 (100 + 14 tax)
    $returnService = app(OrderReturnService::class);
    $refund = $returnService->itemRefund($order, $pastryItem->id, 1);
    expect($refund)->toBe(114.0);

    $orderReturn = $returnService->processReturn(
        $order,
        [['order_item_id' => $pastryItem->id, 'quantity' => 1]],
        'test',
        [['method' => 'cash', 'amount' => 114.0]],
        $shift->id,
    );
    expect($orderReturn)->toBeInstanceOf(OrderReturn::class)
        ->and((float) $orderReturn->total_refund)->toBe(114.0);

    // Fallback: web/imported order with order.tax > 0 but every item tax_amount == 0 splits by gross value
    $webOrder = Order::factory()->create([
        'user_id' => $user->id,
        'shift_id' => $shift->id,
        'type' => 'web_takeaway',
        'status' => OrderStatus::COMPLETED,
        'sub_total' => 200,
        'tax' => 20,
        'service' => 0,
        'discount' => 0,
        'total' => 220,
    ]);
    $itemA = OrderItem::factory()->create([
        'order_id' => $webOrder->id,
        'product_id' => $pastry->id,
        'quantity' => 1,
        'price' => 150,
        'total' => 150,
        'tax_rate' => 0,
        'tax_amount' => 0,
    ]);
    $itemB = OrderItem::factory()->create([
        'order_id' => $webOrder->id,
        'product_id' => $water->id,
        'quantity' => 1,
        'price' => 50,
        'total' => 50,
        'tax_rate' => 0,
        'tax_amount' => 0,
    ]);

    $webLines = $calc->lines($webOrder->fresh());
    expect($webLines[$itemA->id]['tax'])->toBe(15.0)
        ->and($webLines[$itemA->id]['refundable'])->toBe(165.0)
        ->and($webLines[$itemB->id]['tax'])->toBe(5.0)
        ->and($webLines[$itemB->id]['refundable'])->toBe(55.0);
});

it('keeps completed orders unaffected by later rule edits or feature off while open orders recompute to 0 when feature is off', function () {
    enableTaxRules();
    ['user' => $user, 'shift' => $shift] = SafetyNet::till();

    $cat = Category::factory()->create(['name' => 'معجنات']);
    $pastry = SafetyNet::product(price: 100, cost: 40, stock: 50, attributes: ['category_id' => $cat->id]);
    $rule = makeTaxRule(14.0, ['takeaway'], [$cat->id]);

    $orderService = app(OrderService::class);
    $completedOrder = SafetyNet::open($shift, $user, 'takeaway');
    $completedOrder = $orderService->updateOrderItems($completedOrder->id, [
        ['product_id' => $pastry->id, 'quantity' => 1],
    ]);
    $completedOrder = $orderService->completeOrder($completedOrder->id, ['cash' => 114]);

    $openOrder = SafetyNet::open($shift, $user, 'takeaway');
    $openOrder = $orderService->updateOrderItems($openOrder->id, [
        ['product_id' => $pastry->id, 'quantity' => 1],
    ]);
    expect((float) $openOrder->tax)->toBe(14.0);

    // Edit rule rate to 20% and later disable feature -> completed order keeps stored 14.00
    $rule->update(['rate' => 20.0]);
    expect((float) $completedOrder->fresh()->tax)->toBe(14.0)
        ->and((float) $completedOrder->fresh()->items->first()->tax_amount)->toBe(14.0);

    app(FeatureService::class)->disable(OptionalFeature::TAX_RULES);

    // Completed order still untouched
    expect((float) $completedOrder->fresh()->tax)->toBe(14.0);

    // Open order recomputes to 0 tax when feature is off
    $recomputedOpen = app(OrderCalculationService::class)->calculateOrderTotals($openOrder->fresh());
    expect((float) $recomputedOpen->tax)->toBe(0.0)
        ->and((float) $recomputedOpen->total)->toBe(100.0)
        ->and((float) $recomputedOpen->items->first()->tax_rate)->toBe(0.0)
        ->and((float) $recomputedOpen->items->first()->tax_amount)->toBe(0.0)
        ->and($recomputedOpen->items->first()->tax_rule_id)->toBeNull();
});

it('detects active conflicts on unsaved rules accurately', function () {
    $catA = Category::factory()->create(['name' => 'معجنات']);
    $catB = Category::factory()->create(['name' => 'مشروبات']);
    $childA = Category::factory()->create(['name' => 'كرواسون', 'parent_id' => $catA->id]);

    $dineIn = OrderTypeRow::query()->where('code', 'dine_in')->firstOrFail();
    $takeaway = OrderTypeRow::query()->where('code', 'takeaway')->firstOrFail();

    $resolver = app(TaxRuleResolver::class);

    // Same category + same order type -> conflict
    $sameCatConflict = $resolver->conflicts([
        ['is_active' => true, 'all_categories' => false, 'categories' => [$catA->id, $catB->id], 'order_types' => [$dineIn->id]],
        ['is_active' => true, 'all_categories' => false, 'categories' => [$catA->id], 'order_types' => [$dineIn->id, $takeaway->id]],
    ]);
    expect($sameCatConflict)->toBe([
        ['category' => 'معجنات', 'order_type' => $dineIn->label],
    ]);

    // Both all_categories + same order type -> conflict
    $allCatsConflict = $resolver->conflicts([
        ['is_active' => true, 'all_categories' => true, 'categories' => [], 'order_types' => [$takeaway->id]],
        ['is_active' => true, 'all_categories' => true, 'categories' => [], 'order_types' => [$takeaway->id]],
    ]);
    expect($allCatsConflict)->toBe([
        ['category' => 'كل الفئات', 'order_type' => $takeaway->label],
    ]);

    // No conflict: parent + child on same order type, same category on different order types, inactive duplicate, specific + all_categories
    $noConflicts = $resolver->conflicts([
        ['is_active' => true, 'all_categories' => false, 'categories' => [$catA->id], 'order_types' => [$dineIn->id]],
        ['is_active' => true, 'all_categories' => false, 'categories' => [$childA->id], 'order_types' => [$dineIn->id]],
        ['is_active' => true, 'all_categories' => false, 'categories' => [$catA->id], 'order_types' => [$takeaway->id]],
        ['is_active' => true, 'all_categories' => true, 'categories' => [], 'order_types' => [$dineIn->id]],
        ['is_active' => false, 'all_categories' => false, 'categories' => [$catA->id], 'order_types' => [$dineIn->id]],
    ]);
    expect($noConflicts)->toBe([]);
});

it('resolves N items in constant queries, clears memo on TaxRule save/delete, and skips updates for unchanged items', function () {
    enableTaxRules();
    ['user' => $user, 'shift' => $shift] = SafetyNet::till();

    $cats = Category::factory()->count(3)->create();
    makeTaxRule(14.0, ['takeaway'], [$cats[0]->id]);
    makeTaxRule(10.0, ['takeaway'], [$cats[1]->id]);

    $resolver = app(TaxRuleResolver::class);
    $resolver->clearMemo();

    // Warm settings & order types catalog once
    app(FeatureService::class)->taxRulesEnabled();
    app(OrderTypeCatalog::class)->all();

    // Count queries for resolving 1 item vs 30 items after memo clear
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

    // Model events on TaxRule automatically clear memo
    $newRule = TaxRule::create(['name' => 'جديدة', 'rate' => 5.0, 'all_categories' => false, 'is_active' => true]);
    $newRule->categories()->sync([$cats[2]->id]);
    $newRule->orderTypes()->sync([OrderTypeRow::where('code', 'takeaway')->value('id')]);
    // Saving the rule clears memo automatically
    $newRule->update(['rate' => 7.0]);
    expect($resolver->rateFor($cats[2]->id, 'takeaway')['rate'])->toBe(7.0);

    // Deleting the rule clears memo automatically
    $newRule->delete();
    expect($resolver->rateFor($cats[2]->id, 'takeaway')['rate'])->toBe(0.0);

    // Unchanged order items produce 0 order_items UPDATE queries on recompute
    $products = collect(range(1, 5))->map(fn (int $idx) => SafetyNet::product(
        price: 20 * $idx,
        cost: 10,
        stock: 50,
        attributes: ['category_id' => $cats[$idx % 3]->id],
    ));

    $order = SafetyNet::open($shift, $user, 'takeaway');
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
