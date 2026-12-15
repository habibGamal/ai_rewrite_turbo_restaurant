<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Models\Order;
use App\Models\Shift;
use App\Models\User;
use App\Orders\ReceiptView;
use Illuminate\Foundation\Testing\RefreshDatabase;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

it('shows captain for the order creator and cashier for the printing user on receipts', function () {
    $captain = User::factory()->create(['email' => 'captain@example.com']);
    $cashier = User::factory()->create(['email' => 'cashier@example.com']);
    $shift = Shift::factory()->active()->create(['user_id' => $cashier->id]);

    $order = Order::factory()->create([
        'user_id' => $captain->id,
        'shift_id' => $shift->id,
        'type' => 'takeaway',
        'status' => OrderStatus::PROCESSING,
        'payment_status' => PaymentStatus::PENDING,
    ])->fresh(['items', 'payments', 'user']);

    actingAs($cashier);

    $receipt = view('print.receipt-template', ['order' => $order])->render();
    $header = view('print.receipt-header', [
        'order' => $order,
        'items' => collect(),
        'receiptView' => ReceiptView::forOrder($order),
    ])->render();

    foreach ([$receipt, $header] as $html) {
        expect($html)
            ->toContain('الكابتن : captain@example.com')
            ->toContain('الكاشير : cashier@example.com')
            ->not->toContain('تمت الطباعة بواسطة');
    }
});

it('falls back to the order creator for the cashier line when no user is authenticated', function () {
    $captain = User::factory()->create(['email' => 'captain@example.com']);
    $shift = Shift::factory()->active()->create(['user_id' => $captain->id]);

    $order = Order::factory()->create([
        'user_id' => $captain->id,
        'shift_id' => $shift->id,
        'type' => 'takeaway',
        'status' => OrderStatus::PROCESSING,
        'payment_status' => PaymentStatus::PENDING,
    ])->fresh(['items', 'payments', 'user']);

    $receipt = view('print.receipt-template', ['order' => $order])->render();
    $header = view('print.receipt-header', [
        'order' => $order,
        'items' => collect(),
        'receiptView' => ReceiptView::forOrder($order),
    ])->render();

    foreach ([$receipt, $header] as $html) {
        expect($html)
            ->toContain('الكابتن : captain@example.com')
            ->toContain('الكاشير : captain@example.com')
            ->not->toContain('تمت الطباعة بواسطة');
    }
});
