<?php

use App\Enums\OptionalFeature;
use App\Enums\OrderStatus;
use App\Enums\SettingKey;
use App\Models\Category;
use App\Models\Customer;
use App\Models\Equipment;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderReturnItem;
use App\Models\OrderTypeRow;
use App\Models\TaxRule;
use App\Services\CustomersPerformanceReportService;
use App\Services\FeatureService;
use App\Services\Orders\Instant\InstantReturnService;
use App\Services\Orders\OrderReturnService;
use App\Services\Orders\OrderService;
use App\Services\Orders\ReturnRefundCalculator;
use App\Services\Reports\ReturnsAggregates;
use App\Services\SettingsService;
use App\Services\ShiftsReportService;
use App\Services\Tax\TaxRuleResolver;
use Tests\Support\SafetyNet;

function createReturnTaxRule(float $rate, string $orderTypeCode, int $categoryId): TaxRule
{
    $rule = TaxRule::create([
        'name' => "ضريبة {$rate}%",
        'rate' => $rate,
        'all_categories' => false,
        'is_active' => true,
    ]);
    $rule->categories()->sync([$categoryId]);
    $rule->orderTypes()->sync([OrderTypeRow::where('code', $orderTypeCode)->value('id')]);
    app(TaxRuleResolver::class)->clearMemo();

    return $rule;
}

beforeEach(function () {
    app(FeatureService::class)->enable(OptionalFeature::TAX_RULES);
    app(FeatureService::class)->enable(OptionalFeature::RETURNS);
    app(SettingsService::class)->set(SettingKey::DINE_IN_SERVICE_CHARGE->value, '0');
    ['user' => $this->user, 'shift' => $this->shift] = SafetyNet::till();

    $this->taxedCat = Category::factory()->create(['name' => 'معجنات']);
    $this->exemptCat = Category::factory()->create(['name' => 'مياه']);
    $this->pastry = SafetyNet::product(price: 100, cost: 40, stock: 50, attributes: ['category_id' => $this->taxedCat->id]);
    $this->water = SafetyNet::product(price: 100, cost: 20, stock: 50, attributes: ['category_id' => $this->exemptCat->id]);
});

it('uses stored per-line tax_amount in ReturnRefundCalculator and leaves untaxed lines at 0', function () {
    createReturnTaxRule(14.0, 'takeaway', $this->taxedCat->id);

    $order = SafetyNet::open($this->shift, $this->user, 'takeaway');
    $order = app(OrderService::class)->updateOrderItems($order->id, [
        ['product_id' => $this->pastry->id, 'quantity' => 2],
        ['product_id' => $this->water->id, 'quantity' => 1],
    ]);
    $order = app(OrderService::class)->completeOrder($order->id, ['cash' => 328]);

    $pastryItem = $order->items()->where('product_id', $this->pastry->id)->firstOrFail();
    $waterItem = $order->items()->where('product_id', $this->water->id)->firstOrFail();

    $lines = app(ReturnRefundCalculator::class)->lines($order);

    expect($lines[$pastryItem->id]['tax'])->toBe(28.0)
        ->and($lines[$pastryItem->id]['refundable'])->toBe(228.0)
        ->and($lines[$pastryItem->id]['unit_refund'])->toBe(114.0)
        ->and(ReturnRefundCalculator::explain($lines[$pastryItem->id]))->toContain('+ نصيبه من الضريبة 28.00')
        ->and($lines[$waterItem->id]['tax'])->toBe(0.0)
        ->and($lines[$waterItem->id]['refundable'])->toBe(100.0);
});

it('records tax_amount on returned item lines so full restocked return profit impact equals order profit net of tax', function () {
    createReturnTaxRule(14.0, 'takeaway', $this->taxedCat->id);

    $order = SafetyNet::open($this->shift, $this->user, 'takeaway');
    $order = app(OrderService::class)->updateOrderItems($order->id, [
        ['product_id' => $this->pastry->id, 'quantity' => 2],
    ]);
    // Sub total 200, tax 28, total 228, cost 80 -> profit = 120
    $order = app(OrderService::class)->completeOrder($order->id, ['cash' => 228]);
    expect((float) $order->profit)->toBe(120.0);

    $pastryItem = $order->items()->firstOrFail();
    $return = app(OrderReturnService::class)->processReturn(
        $order,
        [['order_item_id' => $pastryItem->id, 'quantity' => 2]],
        'full return',
        [['method' => 'cash', 'amount' => 228.0]],
        $this->shift->id,
    );

    $returnItem = $return->items()->sole();
    expect((float) $returnItem->refund_amount)->toBe(228.0)
        ->and((float) $returnItem->tax_amount)->toBe(28.0);

    $aggregates = app(ReturnsAggregates::class)->forShifts([$this->shift->id]);
    expect($aggregates['returnsProfitImpact'])->toBe(120.0);

    $shiftStats = app(ShiftsReportService::class)->calculateShiftStats($this->shift->fresh());
    expect($shiftStats['netProfit'])->toBe(0.0);
});

it('excludes tax from damaged return profit impact', function () {
    createReturnTaxRule(14.0, 'takeaway', $this->taxedCat->id);

    $order = SafetyNet::open($this->shift, $this->user, 'takeaway');
    $order = app(OrderService::class)->updateOrderItems($order->id, [
        ['product_id' => $this->pastry->id, 'quantity' => 1],
    ]);
    $order = app(OrderService::class)->completeOrder($order->id, ['cash' => 114]);

    $pastryItem = $order->items()->firstOrFail();
    app(OrderReturnService::class)->processReturn(
        $order,
        [['order_item_id' => $pastryItem->id, 'quantity' => 1, 'restocked' => false]],
        'damaged',
        [['method' => 'cash', 'amount' => 114.0]],
        $this->shift->id,
    );

    // Refund 114 minus tax 14 (no cost back) = 100 profit impact
    $aggregates = app(ReturnsAggregates::class)->forShifts([$this->shift->id]);
    expect($aggregates['returnsProfitImpact'])->toBe(100.0);
});

it('splits tax across partial returns and gives the last units the remainder', function () {
    // 10% on 100 * 3 -> wait: use price 100/3? Simpler: 3 units at price 100 with 10%... wait 10.00 / 3:
    // Price 33.33? No, price 100 * 3 = 300 with rate 3.33%? Or rate 10% on price 100/3?
    // Price 33.33 * 3 = 99.99; at 10% -> line tax = 10.00! Let's use 10.00 total tax across 3 units:
    // Actually product price 100/3? Let's use price 33.33, qty 3 -> sub_total 99.99 * 10% = round(9.999, 2) = 10.00!
    createReturnTaxRule(10.0, 'takeaway', $this->taxedCat->id);
    $itemProduct = SafetyNet::product(price: 33.33, cost: 10, stock: 50, attributes: ['category_id' => $this->taxedCat->id]);

    $order = SafetyNet::open($this->shift, $this->user, 'takeaway');
    $order = app(OrderService::class)->updateOrderItems($order->id, [
        ['product_id' => $itemProduct->id, 'quantity' => 3],
    ]);
    // 99.99 + 10.00 tax = 109.99 -> ceil = 110.00
    $order = app(OrderService::class)->completeOrder($order->id, ['cash' => 110]);
    $item = $order->items()->firstOrFail();
    expect((float) $item->tax_amount)->toBe(10.0);

    $returnService = app(OrderReturnService::class);
    $taxes = [];
    for ($i = 0; $i < 3; $i++) {
        $refund = $returnService->itemRefund($order->fresh(), $item->id, 1);
        $return = $returnService->processReturn(
            $order->fresh(),
            [['order_item_id' => $item->id, 'quantity' => 1]],
            "part {$i}",
            [['method' => 'cash', 'amount' => $refund]],
            $this->shift->id,
        );
        $taxes[] = (float) $return->items()->sole()->tax_amount;
    }

    expect($taxes)->toBe([3.33, 3.33, 3.34])
        ->and(round(array_sum($taxes), 2))->toBe(10.0);
});

it('caps return line tax_amount at refund_amount for reduced goodwill refunds', function () {
    createReturnTaxRule(14.0, 'takeaway', $this->taxedCat->id);

    $order = SafetyNet::open($this->shift, $this->user, 'takeaway');
    $order = app(OrderService::class)->updateOrderItems($order->id, [
        ['product_id' => $this->pastry->id, 'quantity' => 1],
    ]);
    $order = app(OrderService::class)->completeOrder($order->id, ['cash' => 114]);

    $item = $order->items()->firstOrFail();
    $return = app(OrderReturnService::class)->processReturn(
        $order,
        [['order_item_id' => $item->id, 'quantity' => 1, 'refund_amount' => 10.0]],
        'goodwill',
        [['method' => 'cash', 'amount' => 10.0]],
        $this->shift->id,
    );

    expect((float) $return->items()->sole()->tax_amount)->toBe(10.0);
});

it('stores tax_amount = 0 on fee and equipment return lines', function () {
    app(FeatureService::class)->enable(OptionalFeature::CUSTOM_FEES);
    app(FeatureService::class)->enable(OptionalFeature::EQUIPMENT);

    $equipment = Equipment::create([
        'name' => 'أرجيلة',
        'usage_price' => 50,
        'usage_cost' => 10,
        'is_active' => true,
    ]);
    $takeaway = OrderTypeRow::where('code', 'takeaway')->firstOrFail();
    $takeaway->equipment()->sync([$equipment->id]);

    $order = SafetyNet::open($this->shift, $this->user, 'takeaway');
    $order = app(OrderService::class)->updateOrderItems($order->id, [
        ['product_id' => $this->water->id, 'quantity' => 1],
    ]);
    $fee = $order->fees()->create(['name' => 'تغليف', 'name_key' => 'تغليف', 'amount' => 20, 'user_id' => $this->user->id]);
    $eqLine = $order->equipmentLines()->create([
        'equipment_id' => $equipment->id,
        'name' => $equipment->name,
        'quantity' => 1,
        'unit_price' => 50,
        'unit_cost' => 10,
        'total' => 50,
        'cost_total' => 10,
        'user_id' => $this->user->id,
    ]);
    $order->forceFill(['fees_total' => 20, 'equipment_total' => 50, 'equipment_cost' => 10, 'total' => 170])->save();
    $order = app(OrderService::class)->completeOrder($order->id, ['cash' => 170]);

    $return = app(OrderReturnService::class)->processReturn(
        $order,
        [
            ['order_fee_id' => $fee->id, 'refund_amount' => 20],
            ['order_equipment_id' => $eqLine->id, 'quantity' => 1, 'refund_amount' => 50],
        ],
        'charges refund',
        [['method' => 'cash', 'amount' => 70]],
        $this->shift->id,
    );

    expect($return->items)->toHaveCount(2)
        ->and((float) $return->items[0]->tax_amount)->toBe(0.0)
        ->and((float) $return->items[1]->tax_amount)->toBe(0.0);
});

it('falls back to gross-split order tax and stores tax_amount when returning an order without per-item tax_amount', function () {
    $webOrder = Order::factory()->create([
        'user_id' => $this->user->id,
        'shift_id' => $this->shift->id,
        'type' => 'web_takeaway',
        'status' => OrderStatus::COMPLETED,
        'sub_total' => 200,
        'tax' => 20,
        'service' => 0,
        'discount' => 0,
        'total' => 220,
        'profit' => 140,
    ]);
    $webOrder->payments()->create(['shift_id' => $this->shift->id, 'method' => 'cash', 'amount' => 220]);

    $itemA = OrderItem::factory()->create([
        'order_id' => $webOrder->id,
        'product_id' => $this->pastry->id,
        'quantity' => 1,
        'price' => 150,
        'cost' => 40,
        'total' => 150,
        'tax_rate' => 0,
        'tax_amount' => 0,
    ]);
    $itemB = OrderItem::factory()->create([
        'order_id' => $webOrder->id,
        'product_id' => $this->water->id,
        'quantity' => 1,
        'price' => 50,
        'cost' => 20,
        'total' => 50,
        'tax_rate' => 0,
        'tax_amount' => 0,
    ]);

    $lines = app(ReturnRefundCalculator::class)->lines($webOrder->fresh());
    expect($lines[$itemA->id]['tax'])->toBe(15.0)
        ->and($lines[$itemA->id]['refundable'])->toBe(165.0)
        ->and($lines[$itemB->id]['tax'])->toBe(5.0)
        ->and($lines[$itemB->id]['refundable'])->toBe(55.0);

    $return = app(OrderReturnService::class)->processReturn(
        $webOrder->fresh(),
        [['order_item_id' => $itemA->id, 'quantity' => 1]],
        'web return',
        [['method' => 'cash', 'amount' => 165.0]],
        $this->shift->id,
    );

    expect((float) $return->items()->sole()->tax_amount)->toBe(15.0);
});

it('records tax_amount on instant returns', function () {
    OrderTypeRow::query()->where('code', 'instant_sale')->update(['is_active' => true]);
    createReturnTaxRule(14.0, 'instant_sale', $this->taxedCat->id);

    $order = SafetyNet::open($this->shift, $this->user, 'instant_sale');
    $order = app(OrderService::class)->updateOrderItems($order->id, [
        ['product_id' => $this->pastry->id, 'quantity' => 1],
    ]);
    $order = app(OrderService::class)->completeOrder($order->id, ['cash' => 114]);
    $item = $order->items()->firstOrFail();

    $result = app(InstantReturnService::class)->process(
        $order->fresh(),
        [['order_item_id' => $item->id, 'quantity' => 1, 'restocked' => true]],
        'instant return',
        $this->shift->id,
        $this->user->id,
    );

    /** @var OrderReturnItem $returnItem */
    $returnItem = $result['return']->items()->sole();
    expect((float) $returnItem->tax_amount)->toBe(14.0);
});

it('excludes returned tax from CustomersPerformanceReportService net_profit', function () {
    createReturnTaxRule(14.0, 'takeaway', $this->taxedCat->id);

    $customer = Customer::factory()->create();
    $order = SafetyNet::open($this->shift, $this->user, 'takeaway');
    $order->forceFill(['customer_id' => $customer->id])->save();
    $order = app(OrderService::class)->updateOrderItems($order->id, [
        ['product_id' => $this->pastry->id, 'quantity' => 2],
    ]);
    // 200 + 28 tax = 228; cost = 80 -> profit = 120
    $order = app(OrderService::class)->completeOrder($order->id, ['cash' => 228]);
    $item = $order->items()->firstOrFail();

    // Partial return of 1 unit (refund 114, tax 14, cost back 40 -> impact 60 -> net profit 60)
    app(OrderReturnService::class)->processReturn(
        $order->fresh(),
        [['order_item_id' => $item->id, 'quantity' => 1, 'restocked' => true]],
        'partial return',
        [['method' => 'cash', 'amount' => 114.0]],
        $this->shift->id,
    );

    $row = app(CustomersPerformanceReportService::class)
        ->getCustomersPerformanceQuery()
        ->where('customers.id', $customer->id)
        ->firstOrFail();

    expect((float) $row->total_profit)->toBe(60.0);
});
