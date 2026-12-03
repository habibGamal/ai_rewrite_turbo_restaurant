<?php

use App\Enums\OptionalFeature;
use App\Enums\SettingKey;
use App\Models\Category;
use App\Models\OrderTypeRow;
use App\Models\TaxRule;
use App\Services\FeatureService;
use App\Services\Orders\OrderCalculationService;
use App\Services\Orders\OrderService;
use App\Services\SettingsService;
use App\Services\Tax\TaxRuleResolver;
use Tests\Support\SafetyNet;

it('matches every tax calculation parity fixture case on the server', function () {
    app(FeatureService::class)->enable(OptionalFeature::TAX_RULES);
    app(SettingsService::class)->set(SettingKey::DINE_IN_SERVICE_CHARGE->value, '0');

    ['user' => $user, 'shift' => $shift] = SafetyNet::till();
    $orderService = app(OrderService::class);
    $calculator = app(OrderCalculationService::class);

    $fixturePath = base_path('tests/fixtures/tax-calculation-cases.json');
    $fixture = json_decode((string) file_get_contents($fixturePath), true, flags: JSON_THROW_ON_ERROR);

    foreach ($fixture['cases'] as $case) {
        TaxRule::query()->forceDelete();
        app(TaxRuleResolver::class)->clearMemo();

        $typeCode = (string) $case['order']['type'];
        $orderTypeId = OrderTypeRow::query()->where('code', $typeCode)->value('id');
        expect($orderTypeId)->not->toBeNull("Missing order type {$typeCode} for case {$case['name']}");

        $categoriesByKey = [];
        foreach ($case['tax_rates'] as $key => $rate) {
            $category = Category::factory()->create(['name' => "{$case['name']}-{$key}"]);
            $categoriesByKey[$key] = $category;

            $rule = TaxRule::create([
                'name' => "{$case['name']}-{$key}",
                'rate' => $rate,
                'all_categories' => false,
                'is_active' => true,
            ]);
            $rule->categories()->sync([$category->id]);
            $rule->orderTypes()->sync([$orderTypeId]);
        }

        // Unmatched category referenced by an item without a rule.
        $unmatchedCategory = Category::factory()->create(['name' => "{$case['name']}-unmatched"]);
        app(TaxRuleResolver::class)->clearMemo();

        $order = SafetyNet::open($shift, $user, $typeCode);
        if (($case['order']['discount'] ?? 0) > 0) {
            $order->forceFill(['discount' => (float) $case['order']['discount']])->save();
        }
        if (($case['order']['temp_discount_percent'] ?? 0) > 0) {
            $order->forceFill(['temp_discount_percent' => (float) $case['order']['temp_discount_percent']])->save();
        }

        $payloadLines = [];
        $productsInOrder = [];
        foreach ($case['items'] as $index => $line) {
            $categoryKey = $line['category'];
            $categoryId = match (true) {
                $categoryKey === null => null,
                isset($categoriesByKey[$categoryKey]) => $categoriesByKey[$categoryKey]->id,
                default => $unmatchedCategory->id,
            };

            $product = SafetyNet::product(
                price: (float) $line['price'],
                cost: 10,
                stock: 50,
                attributes: [
                    'name' => "{$case['name']}-item-{$index}",
                    'category_id' => $categoryId,
                ],
            );
            $productsInOrder[] = $product;

            $payload = [
                'product_id' => $product->id,
                'quantity' => (float) $line['quantity'],
            ];

            if (($line['item_discount_type'] ?? null) === 'percent' && ($line['item_discount_percent'] ?? null) !== null) {
                $payload['item_discount_type'] = 'percent';
                $payload['item_discount_percent'] = (float) $line['item_discount_percent'];
            } elseif (($line['item_discount'] ?? 0) > 0) {
                $payload['item_discount'] = (float) $line['item_discount'];
                $payload['item_discount_type'] = $line['item_discount_type'] ?? 'value';
            }

            $payloadLines[] = $payload;
        }

        $order = $orderService->updateOrderItems($order->id, $payloadLines);

        // updateOrderItems clears order-level discount only when item discounts are present;
        // re-evaluate when an order-level discount was pre-seeded or explicitly applied.
        if (! collect($payloadLines)->some(fn (array $l): bool => ($l['item_discount'] ?? 0) > 0 || ($l['item_discount_percent'] ?? 0) > 0)) {
            if (($case['order']['temp_discount_percent'] ?? 0) > 0) {
                $order = $orderService->applyDiscount($order->id, (float) $case['order']['temp_discount_percent'], 'percent');
            } elseif (($case['order']['discount'] ?? 0) > 0) {
                $order = $orderService->applyDiscount($order->id, (float) $case['order']['discount'], 'fixed');
            } else {
                $order = $calculator->calculateOrderTotals($order->fresh());
            }
        }

        $expected = $case['expected'];
        $itemsByProduct = $order->items()->get()->keyBy('product_id');
        $actualLineTaxes = array_map(
            fn ($product): float => (float) $itemsByProduct->get($product->id)->tax_amount,
            $productsInOrder,
        );

        expect((float) $order->sub_total)->toBe((float) $expected['sub_total'], "{$case['name']}: sub_total")
            ->and((float) $order->discount)->toBe((float) $expected['discount'], "{$case['name']}: discount")
            ->and($actualLineTaxes)->toBe(array_map('floatval', $expected['line_taxes']), "{$case['name']}: line_taxes")
            ->and((float) $order->tax)->toBe((float) $expected['tax'], "{$case['name']}: tax")
            ->and((float) $order->total)->toBe((float) $expected['total'], "{$case['name']}: total");
    }
});
