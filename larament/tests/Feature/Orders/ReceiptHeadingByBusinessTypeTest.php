<?php

use App\Models\Order;
use App\Models\Shift;
use App\Models\User;
use App\Modules\BusinessType;
use App\Orders\ReceiptView;
use App\Services\FeatureService;

it('shows Order #x on receipts when the business type is restaurant', function () {
    app(FeatureService::class)->setBusinessType(BusinessType::RESTAURANT);

    $user = User::factory()->create();
    $shift = Shift::factory()->active()->create(['user_id' => $user->id]);
    $order = Order::factory()->create([
        'user_id' => $user->id,
        'shift_id' => $shift->id,
        'order_number' => 42,
    ]);

    $receipt = view('print.receipt-template', ['order' => $order->fresh(['items', 'payments', 'user'])])->render();
    $header = view('print.receipt-header', [
        'order' => $order->fresh(['items', 'payments', 'user']),
        'items' => collect(),
        'receiptView' => ReceiptView::forOrder($order),
    ])->render();

    expect($receipt)->toContain('Order #42')->not->toContain('فاتورة #42')
        ->and($header)->toContain('Order #42')->not->toContain('فاتورة #42');
});

it('shows فاتورة #x on receipts for every business type other than restaurant', function (BusinessType $type) {
    app(FeatureService::class)->setBusinessType($type);

    $user = User::factory()->create();
    $shift = Shift::factory()->active()->create(['user_id' => $user->id]);
    $order = Order::factory()->create([
        'user_id' => $user->id,
        'shift_id' => $shift->id,
        'order_number' => 42,
    ]);

    $receipt = view('print.receipt-template', ['order' => $order->fresh(['items', 'payments', 'user'])])->render();
    $header = view('print.receipt-header', [
        'order' => $order->fresh(['items', 'payments', 'user']),
        'items' => collect(),
        'receiptView' => ReceiptView::forOrder($order),
    ])->render();

    expect($receipt)->toContain('فاتورة #42')->not->toContain('Order #42')
        ->and($header)->toContain('فاتورة #42')->not->toContain('Order #42');
})->with([
    'cafe' => BusinessType::CAFE,
    'bakery' => BusinessType::BAKERY,
    'fashion' => BusinessType::FASHION,
    'grocery' => BusinessType::GROCERY,
    'general_retail' => BusinessType::GENERAL_RETAIL,
]);
