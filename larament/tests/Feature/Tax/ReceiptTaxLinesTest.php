<?php

use App\Enums\OptionalFeature;
use App\Enums\SettingKey;
use App\Models\Category;
use App\Models\OrderTypeRow;
use App\Models\TaxRule;
use App\Modules\Module;
use App\Modules\WebOrders\Services\WebApiService;
use App\Orders\ReceiptView;
use App\Services\FeatureService;
use App\Services\Orders\OrderCalculationService;
use App\Services\Orders\OrderService;
use App\Services\SettingsService;
use App\Services\Tax\TaxRuleResolver;
use Tests\Support\SafetyNet;

function createReceiptTaxRule(float $rate, array $orderTypeCodes, array $categoryIds): TaxRule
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

function normalizedReceiptText(string $html): string
{
    $plain = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');

    return trim((string) preg_replace('/\s+/u', ' ', $plain));
}

beforeEach(function () {
    app(FeatureService::class)->enable(OptionalFeature::TAX_RULES);
    app(SettingsService::class)->set(SettingKey::DINE_IN_SERVICE_CHARGE->value, '0');
    ['user' => $this->user, 'shift' => $this->shift] = SafetyNet::till();
});

it('groups per-rate tax lines, formats rates without trailing zeros, and excludes 0% lines', function () {
    $pastryCat = Category::factory()->create(['name' => 'معجنات']);
    $drinkCat = Category::factory()->create(['name' => 'مشروبات']);
    $exemptCat = Category::factory()->create(['name' => 'إعفاء']);

    createReceiptTaxRule(14.0, ['takeaway'], [$pastryCat->id]);
    createReceiptTaxRule(12.5, ['takeaway'], [$drinkCat->id]);
    createReceiptTaxRule(0.0, ['takeaway'], [$exemptCat->id]);

    $pastry = SafetyNet::product(price: 100, cost: 40, stock: 50, attributes: ['category_id' => $pastryCat->id]);
    $pastryTwo = SafetyNet::product(price: 50, cost: 20, stock: 50, attributes: ['category_id' => $pastryCat->id]);
    $drink = SafetyNet::product(price: 40, cost: 15, stock: 50, attributes: ['category_id' => $drinkCat->id]);
    $exempt = SafetyNet::product(price: 30, cost: 10, stock: 50, attributes: ['category_id' => $exemptCat->id]);

    $order = SafetyNet::open($this->shift, $this->user, 'takeaway');
    $order = app(OrderService::class)->updateOrderItems($order->id, [
        ['product_id' => $pastry->id, 'quantity' => 1],
        ['product_id' => $pastryTwo->id, 'quantity' => 2],
        ['product_id' => $drink->id, 'quantity' => 1],
        ['product_id' => $exempt->id, 'quantity' => 1],
    ]);

    $receiptView = ReceiptView::forOrder($order->fresh(['items.product']));

    // Pastry: (100 + 100) * 14% = 28.00; Drink: 40 * 12.5% = 5.00; Exempt excluded.
    expect($receiptView['tax_lines'])->toBe([
        ['label' => 'ضريبة 14%', 'amount' => 28.0],
        ['label' => 'ضريبة 12.5%', 'amount' => 5.0],
    ]);

    foreach (['print.receipt-template', 'print.receipt-footer'] as $view) {
        $text = normalizedReceiptText(view($view, [
            'order' => $order->fresh(['items.product', 'payments', 'user']),
            'receiptView' => $receiptView,
        ])->render());

        expect($text)->toContain('ضريبة 14% 28.00')
            ->and($text)->toContain('ضريبة 12.5% 5.00')
            ->and($text)->not->toContain('14.00%')
            ->and($text)->not->toContain('ضريبة 0%');
    }
});

it('hides tax rows on receipts when order tax is zero', function () {
    $cat = Category::factory()->create(['name' => 'بدون ضريبة']);
    $product = SafetyNet::product(price: 100, cost: 40, stock: 50, attributes: ['category_id' => $cat->id]);

    $order = SafetyNet::open($this->shift, $this->user, 'takeaway');
    $order = app(OrderService::class)->updateOrderItems($order->id, [
        ['product_id' => $product->id, 'quantity' => 1],
    ]);

    $receiptView = ReceiptView::forOrder($order->fresh(['items.product']));
    expect($receiptView['tax_lines'])->toBe([]);

    foreach (['print.receipt-template', 'print.receipt-footer'] as $view) {
        $text = normalizedReceiptText(view($view, [
            'order' => $order->fresh(['items.product', 'payments', 'user']),
            'receiptView' => $receiptView,
        ])->render());

        expect($text)->not->toContain('الضريبة')
            ->and($text)->not->toContain('ضريبة ');
    }
});

it('shows a single الضريبة row for web orders carrying website tax', function () {
    app(FeatureService::class)->enableModule(Module::WEB_ORDERS);
    $cat = Category::factory()->create(['name' => 'معجنات']);
    SafetyNet::product(price: 100, cost: 40, stock: 50, attributes: ['category_id' => $cat->id, 'product_ref' => 'WEB-TAX-PROD']);

    $placed = app(WebApiService::class)->placeOrder([
        'user' => ['name' => 'Guest', 'phone' => '01012345678', 'area' => 'Cairo', 'address' => '1 St'],
        'order' => [
            'type' => 'web_delivery',
            'shiftId' => $this->shift->id,
            'orderNumber' => 'WEB-RCPT-1',
            'subTotal' => 100,
            'tax' => 14.00,
            'service' => 10,
            'discount' => 0,
            'total' => 124.00,
            'webPreferences' => ['payment_method' => 'cash'],
            'items' => [
                ['quantity' => 1, 'notes' => '', 'posRefObj' => [['productRef' => 'WEB-TAX-PROD', 'quantity' => 1]]],
            ],
        ],
    ]);

    $webOrder = $placed->order->fresh(['items.product', 'payments', 'user']);
    $receiptView = ReceiptView::forOrder($webOrder);

    expect($receiptView['tax_lines'])->toBe([
        ['label' => 'الضريبة', 'amount' => 14.0],
    ]);

    foreach (['print.receipt-template', 'print.receipt-footer'] as $view) {
        $text = normalizedReceiptText(view($view, [
            'order' => $webOrder,
            'receiptView' => $receiptView,
        ])->render());

        expect($text)->toContain('الضريبة 14.00');
    }
});

it('hides receipt tax lines for open orders when feature is off while retaining stored tax lines on completed orders', function () {
    $cat = Category::factory()->create(['name' => 'معجنات']);
    createReceiptTaxRule(14.0, ['takeaway'], [$cat->id]);
    $product = SafetyNet::product(price: 100, cost: 40, stock: 50, attributes: ['category_id' => $cat->id]);

    $orderService = app(OrderService::class);
    $completed = SafetyNet::open($this->shift, $this->user, 'takeaway');
    $completed = $orderService->updateOrderItems($completed->id, [
        ['product_id' => $product->id, 'quantity' => 1],
    ]);
    $completed = $orderService->completeOrder($completed->id, ['cash' => 114]);

    $open = SafetyNet::open($this->shift, $this->user, 'takeaway');
    $open = $orderService->updateOrderItems($open->id, [
        ['product_id' => $product->id, 'quantity' => 1],
    ]);

    app(FeatureService::class)->disable(OptionalFeature::TAX_RULES);

    // Completed order retains its stored tax lines even when feature is off.
    $completedView = ReceiptView::forOrder($completed->fresh(['items.product']));
    expect($completedView['tax_lines'])->toBe([
        ['label' => 'ضريبة 14%', 'amount' => 14.0],
    ]);

    // Open order hides tax lines even before recompute, and recomputes to 0.
    expect(ReceiptView::forOrder($open->fresh(['items.product']))['tax_lines'])->toBe([]);
    $recomputedOpen = app(OrderCalculationService::class)->calculateOrderTotals($open->fresh());
    expect((float) $recomputedOpen->tax)->toBe(0.0)
        ->and(ReceiptView::forOrder($recomputedOpen->fresh(['items.product']))['tax_lines'])->toBe([]);
});
