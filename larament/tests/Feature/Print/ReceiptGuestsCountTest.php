<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Shift;
use App\Models\User;
use App\Orders\ReceiptView;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function guestsReceiptHtml(?int $guests): array
{
    $user = User::factory()->create();
    $shift = Shift::factory()->active()->create(['user_id' => $user->id]);

    $order = Order::factory()->create([
        'user_id' => $user->id,
        'shift_id' => $shift->id,
        'type' => 'dine_in',
        'dine_table_number' => '5',
        'guests_count' => $guests,
        'status' => OrderStatus::PROCESSING,
        'payment_status' => PaymentStatus::PENDING,
    ])->fresh(['items', 'payments', 'user']);

    return [
        view('print.receipt-template', ['order' => $order])->render(),
        view('print.receipt-header', [
            'order' => $order,
            'items' => collect(),
            'receiptView' => ReceiptView::forOrder($order),
        ])->render(),
    ];
}

it('prints the guest count on the receipt when the order has one', function () {
    foreach (guestsReceiptHtml(4) as $html) {
        expect($html)->toContain('عدد الأفراد : 4');
    }
});

it('hides the guest count line when the order has no count', function () {
    foreach (guestsReceiptHtml(null) as $html) {
        expect($html)->not->toContain('عدد الأفراد');
    }
});
