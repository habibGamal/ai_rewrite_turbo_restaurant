<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shift;
use App\Models\User;
use App\Orders\ReceiptView;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

/**
 * @param  list<array{0: string, 1: float, 2: float, 3?: float}>  $lines  name, quantity, price, line discount
 */
function receiptTableOrder(array $lines, float $service = 0): Order
{
    $user = User::factory()->admin()->create();
    $shift = Shift::factory()->active()->create(['user_id' => $user->id]);
    actingAs($user);

    $subTotal = array_sum(array_map(fn (array $line) => $line[1] * $line[2], $lines));
    $discount = array_sum(array_map(fn (array $line) => $line[3] ?? 0, $lines));

    $order = Order::factory()->create([
        'user_id' => $user->id,
        'shift_id' => $shift->id,
        'type' => 'takeaway',
        'status' => OrderStatus::PROCESSING,
        'payment_status' => PaymentStatus::PENDING,
        'sub_total' => $subTotal,
        'service' => $service,
        'tax' => 0,
        'discount' => 0,
        'temp_discount_percent' => 0,
        'total' => $subTotal - $discount + $service,
        'profit' => 0,
    ]);

    foreach ($lines as $line) {
        $product = Product::factory()->create(['name' => $line[0], 'price' => $line[2], 'cost' => 1, 'type' => 'manufactured']);
        $order->items()->create([
            'product_id' => $product->id,
            'quantity' => $line[1],
            'price' => $line[2],
            'cost' => 1,
            'total' => $line[1] * $line[2] - ($line[3] ?? 0),
            'item_discount' => $line[3] ?? 0,
        ]);
    }

    return $order->fresh(['items.product']);
}

function receiptTableText(string $html): string
{
    return trim((string) preg_replace('/\s+/u', ' ', strip_tags($html)));
}

it('formats receipt numbers without a .00 tail but keeps real fractions', function () {
    expect(receipt_number(20))->toBe('20')
        ->and(receipt_number('140.00'))->toBe('140')
        ->and(receipt_number(49.2))->toBe('49.20')
        ->and(receipt_number(1130.5))->toBe('1,130.50')
        ->and(receipt_number(-0.001))->toBe('0')
        ->and(receipt_number(null))->toBe('0');
});

it('prints whole amounts without zeros and hides a zero service row', function () {
    $order = receiptTableOrder([['بيستاشيو فرابيه', 2, 140], ['ستروبيري كريم فرابيه', 1, 130]]);

    $text = receiptTableText(view('print.receipt-template', ['order' => $order])->render());

    expect($text)->toContain('المنتج الكمية السعر الإجمالي')
        ->and($text)->toContain('بيستاشيو فرابيه 2 140 280')
        ->and($text)->toContain('اجمالي الطلب 410')
        ->and($text)->not->toContain('الخدمة')
        ->and($text)->not->toContain('الصافي')
        ->and($text)->not->toContain('.00');
});

it('shows the service row with its fraction when it is not zero', function () {
    $order = receiptTableOrder([['قهوة', 2, 140], ['شاي', 1, 130]], service: 49.2);

    $text = receiptTableText(view('print.receipt-template', ['order' => $order])->render());

    expect($text)->toContain('الخدمة 49.20')
        ->and($text)->toContain('الاجمالي النهائي 459.20');
});

it('adds discount and net columns only when a line has a discount, on every receipt part', function () {
    $order = receiptTableOrder([['قهوة', 2, 140, 28], ['شاي', 1, 130]]);
    $receiptView = ReceiptView::forOrder($order);

    $single = receiptTableText(view('print.receipt-template', ['order' => $order])->render());
    $header = receiptTableText(view('print.receipt-header', ['order' => $order, 'items' => $order->items, 'receiptView' => $receiptView])->render());
    $items = receiptTableText(view('print.receipt-items', ['items' => $order->items, 'receiptView' => $receiptView])->render());

    foreach ([$single, $header, $items] as $text) {
        expect($text)->toContain('المنتج الكمية السعر الخصم الصافي')
            ->and($text)->toContain('قهوة 2 140 28 252')
            ->and($text)->toContain('شاي 1 130 0 130');
    }
});
