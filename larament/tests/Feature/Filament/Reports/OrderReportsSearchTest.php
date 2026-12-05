<?php

use App\Enums\KitchenItemStatus;
use App\Enums\KitchenTicketStatus;
use App\Enums\OptionalFeature;
use App\Enums\OrderBehavior;
use App\Enums\OrderStatus;
use App\Filament\Widgets\CashierOrdersTableWidget;
use App\Filament\Widgets\CurrentShiftCreditCollectionsTable;
use App\Filament\Widgets\CurrentShiftOrdersTable;
use App\Filament\Widgets\PeriodShiftOrdersTable;
use App\Filament\Widgets\ProductOrdersTableWidget;
use App\Models\Customer;
use App\Models\KitchenTicket;
use App\Models\KitchenTicketItem;
use App\Models\KitchenTicketRound;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Shift;
use App\Models\User;
use App\Modules\Restaurant\Filament\Widgets\KitchenPerformanceSlowestOrdersWidget;
use App\Modules\WebOrders\Filament\Widgets\WebOrdersTable;
use App\Orders\OrderTypeCatalog;
use App\Services\FeatureService;

use function Pest\Laravel\actingAs;
use function Pest\Livewire\livewire;

beforeEach(function () {
    $this->admin = User::factory()->admin()->create();
    actingAs($this->admin);
});

/**
 * Create a matching and non-matching order pair with deterministic null fields
 * on the non-matching record so faker defaults never collide.
 *
 * @param  array<string, mixed>  $sharedAttributes
 * @return array{matching: Order, other: Order, matchingItem: OrderItem, otherItem: OrderItem}
 */
function createOrderSearchPair(array $sharedAttributes = [], ?Product $product = null): array
{
    $product ??= Product::factory()->create();
    $matchingCustomer = Customer::factory()->create(['name' => 'عميل البحث المميز']);
    $otherCustomer = Customer::factory()->create(['name' => 'عميل مختلف تماما']);

    $matching = Order::factory()->create([
        'customer_id' => $matchingCustomer->id,
        'dine_table_number' => 'TBL-42',
        'order_notes' => 'تغليف خاص للطلب',
        'kitchen_notes' => 'تسوية زيادة في المطبخ',
        'order_number' => 'ORD-MATCH-9001',
        ...$sharedAttributes,
    ]);

    $matchingItem = OrderItem::factory()->create([
        'order_id' => $matching->id,
        'product_id' => $product->id,
        'notes' => 'إضافة صوص جانبي',
    ]);

    $other = Order::factory()->create([
        'customer_id' => $otherCustomer->id,
        'dine_table_number' => null,
        'order_notes' => null,
        'kitchen_notes' => null,
        'order_number' => 'ORD-OTHER-1002',
        ...$sharedAttributes,
    ]);

    $otherItem = OrderItem::factory()->create([
        'order_id' => $other->id,
        'product_id' => $product->id,
        'notes' => null,
    ]);

    return [
        'matching' => $matching,
        'other' => $other,
        'matchingItem' => $matchingItem,
        'otherItem' => $otherItem,
    ];
}

it('searches current shift orders table by customer name, table number, and notes', function () {
    $shift = Shift::factory()->active()->create();
    ['matching' => $matching, 'other' => $other] = createOrderSearchPair(['shift_id' => $shift->id]);

    foreach (['عميل البحث المميز', 'TBL-42', 'تغليف خاص للطلب', 'تسوية زيادة في المطبخ', 'إضافة صوص جانبي'] as $term) {
        livewire(CurrentShiftOrdersTable::class)
            ->searchTable($term)
            ->assertCanSeeTableRecords([$matching])
            ->assertCanNotSeeTableRecords([$other]);
    }
});

it('searches period shift orders table by customer name, table number, and notes', function () {
    $shift = Shift::factory()->closed()->create();
    ['matching' => $matching, 'other' => $other] = createOrderSearchPair(['shift_id' => $shift->id]);

    foreach (['عميل البحث المميز', 'TBL-42', 'تغليف خاص للطلب', 'تسوية زيادة في المطبخ', 'إضافة صوص جانبي'] as $term) {
        livewire(PeriodShiftOrdersTable::class, [
            'pageFilters' => [
                'filterType' => 'shifts',
                'shifts' => [$shift->id],
            ],
        ])
            ->searchTable($term)
            ->assertCanSeeTableRecords([$matching])
            ->assertCanNotSeeTableRecords([$other]);
    }
});

it('searches cashier orders table by customer name, table number, and notes', function () {
    $shift = Shift::factory()->closed()->create();
    $cashier = User::factory()->cashier()->create();
    ['matching' => $matching, 'other' => $other] = createOrderSearchPair([
        'shift_id' => $shift->id,
        'user_id' => $cashier->id,
    ]);

    foreach (['عميل البحث المميز', 'TBL-42', 'تغليف خاص للطلب', 'تسوية زيادة في المطبخ', 'إضافة صوص جانبي'] as $term) {
        livewire(CashierOrdersTableWidget::class, [
            'userId' => $cashier->id,
            'shiftIds' => [$shift->id],
            'hasFilter' => true,
        ])
            ->searchTable($term)
            ->assertCanSeeTableRecords([$matching])
            ->assertCanNotSeeTableRecords([$other]);
    }
});

it('searches product orders detail table by order number, customer name, table number, and notes', function () {
    $shift = Shift::factory()->closed()->create();
    $product = Product::factory()->create();
    ['matchingItem' => $matchingItem, 'otherItem' => $otherItem] = createOrderSearchPair([
        'shift_id' => $shift->id,
        'status' => OrderStatus::COMPLETED,
    ], $product);

    foreach (['ORD-MATCH-9001', 'عميل البحث المميز', 'TBL-42', 'تغليف خاص للطلب', 'تسوية زيادة في المطبخ', 'إضافة صوص جانبي'] as $term) {
        livewire(ProductOrdersTableWidget::class, [
            'productId' => $product->id,
            'filterType' => 'shifts',
            'shiftIds' => [$shift->id],
        ])
            ->searchTable($term)
            ->assertCanSeeTableRecords([$matchingItem])
            ->assertCanNotSeeTableRecords([$otherItem]);
    }
});

it('searches web orders table by customer name, table number, and notes', function () {
    $webType = app(OrderTypeCatalog::class)->codesWithBehavior([OrderBehavior::WEB_DELIVERY])[0] ?? 'web_delivery';
    ['matching' => $matching, 'other' => $other] = createOrderSearchPair([
        'type' => $webType,
        'status' => OrderStatus::PENDING,
    ]);

    foreach (['عميل البحث المميز', 'TBL-42', 'تغليف خاص للطلب', 'تسوية زيادة في المطبخ', 'إضافة صوص جانبي'] as $term) {
        livewire(WebOrdersTable::class)
            ->searchTable($term)
            ->assertCanSeeTableRecords([$matching])
            ->assertCanNotSeeTableRecords([$other]);
    }
});

it('searches kitchen slowest orders table by customer name, table number, and notes', function () {
    $shift = Shift::factory()->closed()->create();
    ['matching' => $matching, 'other' => $other] = createOrderSearchPair([
        'shift_id' => $shift->id,
        'type' => 'dine_in',
    ]);

    $base = now()->subMinutes(20);

    foreach ([$matching, $other] as $order) {
        $ticket = KitchenTicket::factory()->create([
            'order_id' => $order->id,
            'status' => KitchenTicketStatus::DONE,
            'first_sent_at' => $base,
            'done_at' => $base->copy()->addMinutes(12),
        ]);

        $round = KitchenTicketRound::factory()->create([
            'kitchen_ticket_id' => $ticket->id,
            'number' => 1,
            'started_at' => $base,
            'ended_at' => $base->copy()->addMinutes(12),
        ]);

        KitchenTicketItem::factory()->create([
            'kitchen_ticket_id' => $ticket->id,
            'kitchen_ticket_round_id' => $round->id,
            'status' => KitchenItemStatus::DONE,
            'sent_at' => $base,
            'done_at' => $base->copy()->addMinutes(12),
        ]);
    }

    foreach (['عميل البحث المميز', 'TBL-42', 'تغليف خاص للطلب', 'تسوية زيادة في المطبخ', 'إضافة صوص جانبي'] as $term) {
        livewire(KitchenPerformanceSlowestOrdersWidget::class, [
            'pageFilters' => [
                'startDate' => now()->subDay()->toDateString(),
                'endDate' => now()->toDateString(),
            ],
        ])
            ->searchTable($term)
            ->assertCountTableRecords(1)
            ->assertSee($matching->order_number)
            ->assertDontSee($other->order_number);
    }
});

it('searches credit collections table by order number, customer name, table number, and notes', function () {
    app(FeatureService::class)->enable(OptionalFeature::DEFERRED_PAYMENT);

    $previousShift = Shift::factory()->closed()->create();
    $activeShift = Shift::factory()->active()->create();

    ['matching' => $matching, 'other' => $other] = createOrderSearchPair([
        'shift_id' => $previousShift->id,
        'status' => OrderStatus::COMPLETED,
    ]);

    $matchingPayment = Payment::factory()->create([
        'order_id' => $matching->id,
        'shift_id' => $activeShift->id,
        'amount' => 50,
    ]);

    $otherPayment = Payment::factory()->create([
        'order_id' => $other->id,
        'shift_id' => $activeShift->id,
        'amount' => 40,
    ]);

    foreach (['ORD-MATCH-9001', 'عميل البحث المميز', 'TBL-42', 'تغليف خاص للطلب', 'تسوية زيادة في المطبخ', 'إضافة صوص جانبي'] as $term) {
        livewire(CurrentShiftCreditCollectionsTable::class)
            ->searchTable($term)
            ->assertCanSeeTableRecords([$matchingPayment])
            ->assertCanNotSeeTableRecords([$otherPayment]);
    }
});
