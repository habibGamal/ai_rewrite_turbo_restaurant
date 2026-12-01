<?php

use App\Enums\OptionalFeature;
use App\Enums\OrderStatus;
use App\Enums\PaymentStatus;
use App\Enums\SettingKey;
use App\Models\Customer;
use App\Models\ExternalSeller;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Printer;
use App\Models\Product;
use App\Models\Shift;
use App\Models\Terminal;
use App\Models\User;
use App\Modules\ExternalSellers\Services\ExternalOrderService;
use App\Orders\ReceiptPayment;
use App\PrintAgent\PrintAgentQueue;
use App\Services\FeatureService;
use App\Services\Orders\OrderService;
use App\Services\PrintService;
use App\Services\PrintStrategies\PrintStrategyInterface;
use App\Services\SettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;

use function Pest\Laravel\actingAs;

uses(RefreshDatabase::class);

function makeReceiptOrder(Shift $shift, User $user, float $price = 100, string $type = 'takeaway', ?Customer $customer = null): Order
{
    $product = Product::factory()->create(['price' => $price, 'cost' => 40, 'type' => 'manufactured']);

    $order = Order::factory()->create([
        'user_id' => $user->id,
        'shift_id' => $shift->id,
        'customer_id' => $customer?->id,
        'type' => $type,
        'status' => OrderStatus::PROCESSING,
        'payment_status' => PaymentStatus::PENDING,
        'sub_total' => $price,
        'service' => 0,
        'tax' => 0,
        'discount' => 0,
        'temp_discount_percent' => 0,
        'total' => $price,
        'profit' => max(0, $price - 40),
    ]);

    $order->items()->create([
        'product_id' => $product->id,
        'quantity' => 1,
        'price' => $price,
        'cost' => 40,
        'total' => $price,
    ]);

    return $order;
}

describe('ReceiptPayment data model', function () {
    beforeEach(function () {
        $this->user = User::factory()->admin()->create();
        $this->shift = Shift::factory()->active()->create(['user_id' => $this->user->id]);
        actingAs($this->user);
    });

    it('builds single and split multi-method breakdown ordered by sort_order and sums duplicate method payments', function () {
        PaymentMethod::query()->create([
            'code' => 'instapay',
            'label' => 'إنستاباي',
            'sort_order' => 0,
            'is_active' => true,
        ]);

        $order = makeReceiptOrder($this->shift, $this->user, 150);
        $order->update(['status' => OrderStatus::COMPLETED, 'payment_status' => PaymentStatus::FULL_PAID]);

        $order->payments()->create(['shift_id' => $this->shift->id, 'amount' => 50, 'method' => 'card']);
        $order->payments()->create(['shift_id' => $this->shift->id, 'amount' => 30, 'method' => 'cash']);
        $order->payments()->create(['shift_id' => $this->shift->id, 'amount' => 45, 'method' => 'instapay']);
        $order->payments()->create(['shift_id' => $this->shift->id, 'amount' => 25, 'method' => 'cash']);

        $rp = ReceiptPayment::forOrder($order->fresh());

        expect($rp->showPaymentMethods)->toBeTrue()
            ->and($rp->unpaid)->toBeFalse()
            ->and($rp->partial)->toBeFalse()
            ->and($rp->paid)->toBe(150.0)
            ->and($rp->remaining)->toBe(0.0)
            ->and($rp->methods)->toBe([
                ['code' => 'instapay', 'label' => 'إنستاباي', 'amount' => 45.0],
                ['code' => 'cash', 'label' => 'كاش', 'amount' => 55.0],
                ['code' => 'card', 'label' => 'فيزا', 'amount' => 50.0],
            ]);
    });

    it('combines restaurant payments and non-cancelled external seller collections per method', function () {
        app(FeatureService::class)->enable(OptionalFeature::OUTSOURCED_ORDERS);

        $order = makeReceiptOrder($this->shift, $this->user, 100);
        $seller = ExternalSeller::create(['name' => 'عربة الصوص', 'is_active' => true]);
        $extProduct = $seller->products()->create(['name' => 'صوص', 'price' => 40]);
        $external = app(ExternalOrderService::class)->save($order->id, $seller->id, [
            ['product_id' => $extProduct->id, 'quantity' => 1],
        ]);

        // Guest pays 60 cash + 80 card for 140 guest total:
        // GuestBill allocates 40 cash to external seller, leaving 20 cash + 80 card for restaurant.
        $completed = app(OrderService::class)->completeOrder($order->id, ['cash' => 60, 'card' => 80]);

        // Add a cancelled external order from another seller with a stray collection that must be ignored.
        $cancelledSeller = ExternalSeller::create(['name' => 'بائع ملغي', 'is_active' => true]);
        $cancelledExternal = $cancelledSeller->orders()->create([
            'host_order_id' => $completed->id,
            'seller_name' => 'ملغي',
            'status' => 'cancelled',
            'total' => 20,
        ]);
        $cancelledExternal->collections()->create([
            'shift_id' => $this->shift->id,
            'user_id' => $this->user->id,
            'method' => 'card',
            'amount' => 20,
        ]);

        $rp = ReceiptPayment::forOrder($completed->fresh());

        expect($rp->unpaid)->toBeFalse()
            ->and($rp->methods)->toBe([
                ['code' => 'cash', 'label' => 'كاش', 'amount' => 60.0],
                ['code' => 'card', 'label' => 'فيزا', 'amount' => 80.0],
            ]);
    });

    it('marks pending orders with zero payments as unpaid and resolves archived method labels', function () {
        $archived = PaymentMethod::query()->create([
            'code' => 'vodafone_cash',
            'label' => 'فودافون كاش',
            'sort_order' => 5,
            'is_active' => true,
        ]);

        $pending = makeReceiptOrder($this->shift, $this->user, 80);
        $pendingRp = ReceiptPayment::forOrder($pending);

        expect($pendingRp->unpaid)->toBeTrue()
            ->and($pendingRp->partial)->toBeFalse()
            ->and($pendingRp->methods)->toBe([]);

        $paid = makeReceiptOrder($this->shift, $this->user, 80);
        $paid->update(['status' => OrderStatus::COMPLETED, 'payment_status' => PaymentStatus::FULL_PAID]);
        $paid->payments()->create(['shift_id' => $this->shift->id, 'amount' => 80, 'method' => 'vodafone_cash']);

        $archived->update(['is_active' => false]);

        $paidRp = ReceiptPayment::forOrder($paid->fresh());

        expect($paidRp->unpaid)->toBeFalse()
            ->and($paidRp->methods)->toBe([
                ['code' => 'vodafone_cash', 'label' => 'فودافون كاش', 'amount' => 80.0],
            ]);
    });

    it('keeps paid, remaining, and partial breakdown and reflects visibility toggle', function () {
        app(FeatureService::class)->enable(OptionalFeature::DEFERRED_PAYMENT);

        $customer = Customer::factory()->create();
        $order = makeReceiptOrder($this->shift, $this->user, 100, 'companies', $customer);
        $completed = app(OrderService::class)->completeOrder($order->id, ['cash' => 40, 'card' => 20]);

        app(SettingsService::class)->set(SettingKey::SHOW_PAYMENT_METHODS_ON_RECEIPT->value, false);

        $rp = ReceiptPayment::forOrder($completed->fresh());

        expect($rp->showPaymentMethods)->toBeFalse()
            ->and($rp->partial)->toBeTrue()
            ->and($rp->paid)->toBe(60.0)
            ->and($rp->remaining)->toBe(40.0)
            ->and($rp->methods)->toBe([
                ['code' => 'cash', 'label' => 'كاش', 'amount' => 40.0],
                ['code' => 'card', 'label' => 'فيزا', 'amount' => 20.0],
            ]);
    });
});

function captureReceiptHtml(Order $order): array
{
    config(['print_agent.wait_seconds' => 0]);
    $terminal = Terminal::default();
    $terminal->update(['print_via' => Terminal::PRINT_VIA_AGENT, 'agent_printer' => 'XP-80C']);
    app(PrintAgentQueue::class)->pair($terminal->fresh());
    app(PrintAgentQueue::class)->seen($terminal->fresh());

    $captured = [];
    $strategy = new class($captured) implements PrintStrategyInterface
    {
        /** @param list<string> $captured */
        public function __construct(public array &$captured) {}

        public function generateImageFromHtml(string $html, int $width = 572, int $height = 1200): string
        {
            $this->captured[] = $html;
            $path = tempnam(sys_get_temp_dir(), 'receipt_test_').'.png';
            $image = imagecreatetruecolor(8, 8);
            $white = imagecolorallocate($image, 255, 255, 255);
            imagefill($image, 0, 0, $white);
            imagepng($image, $path);
            imagedestroy($image);

            return $path;
        }

        public function isAvailable(): bool
        {
            return true;
        }

        public function getName(): string
        {
            return 'test-capture';
        }
    };

    $printService = app(PrintService::class);
    $printService->setPrintStrategy($strategy);
    $printService->printOrderReceipt($order->fresh());

    return $captured;
}

function normalizedText(string $html): string
{
    return (string) preg_replace('/\s+/u', ' ', strip_tags($html));
}

describe('Customer receipt templates and PrintService', function () {
    beforeEach(function () {
        $this->user = User::factory()->admin()->create();
        $this->shift = Shift::factory()->active()->create(['user_id' => $this->user->id]);
        actingAs($this->user);
    });

    it('renders single and split payment methods on both single-page and multi-page footer customer receipts', function () {
        PaymentMethod::query()->create([
            'code' => 'instapay',
            'label' => 'إنستاباي',
            'sort_order' => 4,
            'is_active' => true,
        ]);

        // Single-page receipt (<= 5 items) with single payment method
        $singleOrder = makeReceiptOrder($this->shift, $this->user, 120);
        $singleOrder->update(['status' => OrderStatus::COMPLETED, 'payment_status' => PaymentStatus::FULL_PAID]);
        $singleOrder->payments()->create(['shift_id' => $this->shift->id, 'amount' => 120, 'method' => 'cash']);

        $singlePages = captureReceiptHtml($singleOrder);
        expect($singlePages)->toHaveCount(1);
        expect(normalizedText($singlePages[0]))->toContain('كاش 120.00');

        // Multi-page receipt (> 5 items) with split multi-method payments
        $multiOrder = makeReceiptOrder($this->shift, $this->user, 50);
        for ($i = 0; $i < 6; $i++) {
            $product = Product::factory()->create(['price' => 25, 'cost' => 10, 'type' => 'manufactured']);
            $multiOrder->items()->create([
                'product_id' => $product->id,
                'quantity' => 1,
                'price' => 25,
                'cost' => 10,
                'total' => 25,
            ]);
        }
        $multiOrder->update([
            'total' => 200,
            'sub_total' => 200,
            'status' => OrderStatus::COMPLETED,
            'payment_status' => PaymentStatus::FULL_PAID,
        ]);
        $multiOrder->payments()->create(['shift_id' => $this->shift->id, 'amount' => 50, 'method' => 'cash']);
        $multiOrder->payments()->create(['shift_id' => $this->shift->id, 'amount' => 75, 'method' => 'card']);
        $multiOrder->payments()->create(['shift_id' => $this->shift->id, 'amount' => 75, 'method' => 'instapay']);

        $multiPages = captureReceiptHtml($multiOrder);
        expect(count($multiPages))->toBeGreaterThanOrEqual(3);

        // Header and middle items chunks must not contain payment methods; footer must contain all split methods.
        expect(normalizedText($multiPages[0]))->not->toContain('إنستاباي');
        $footerText = normalizedText(end($multiPages));
        expect($footerText)->toContain('كاش 50.00')
            ->and($footerText)->toContain('فيزا 75.00')
            ->and($footerText)->toContain('إنستاباي 75.00');
    });

    it('renders combined restaurant and external seller payment breakdown on customer receipts', function () {
        app(FeatureService::class)->enable(OptionalFeature::OUTSOURCED_ORDERS);

        $order = makeReceiptOrder($this->shift, $this->user, 100);
        $seller = ExternalSeller::create(['name' => 'عربة الصوص', 'is_active' => true]);
        $extProduct = $seller->products()->create(['name' => 'صوص', 'price' => 40]);
        app(ExternalOrderService::class)->save($order->id, $seller->id, [
            ['product_id' => $extProduct->id, 'quantity' => 1],
        ]);
        $completed = app(OrderService::class)->completeOrder($order->id, ['cash' => 60, 'card' => 80]);

        foreach (['print.receipt-template', 'print.receipt-footer'] as $view) {
            $text = normalizedText(view($view, ['order' => $completed->fresh()])->render());
            expect($text)->toContain('المطلوب من العميل 140.00')
                ->and($text)->toContain('كاش 60.00')
                ->and($text)->toContain('فيزا 80.00')
                ->and(mb_strpos($text, 'كاش 60.00'))->toBeGreaterThan(mb_strpos($text, 'المطلوب من العميل 140.00'))
                ->and(mb_strpos($text, 'الرقم المرجعي'))->toBeGreaterThan(mb_strpos($text, 'فيزا 80.00'));
        }
    });

    it('displays غير مدفوع for unpaid pending orders and paid breakdown alongside المدفوع/المتبقي for partial orders', function () {
        app(FeatureService::class)->enable(OptionalFeature::DEFERRED_PAYMENT);

        $customer = Customer::factory()->create(['name' => 'عميل آجل']);
        $unpaidOrder = makeReceiptOrder($this->shift, $this->user, 90, 'companies', $customer);

        foreach (['print.receipt-template', 'print.receipt-footer'] as $view) {
            $text = normalizedText(view($view, ['order' => $unpaidOrder->fresh()])->render());
            expect($text)->toContain('غير مدفوع');
        }

        $partialOrder = makeReceiptOrder($this->shift, $this->user, 100, 'companies', $customer);
        $partialCompleted = app(OrderService::class)->completeOrder($partialOrder->id, ['cash' => 35, 'card' => 25]);

        foreach (['print.receipt-template', 'print.receipt-footer'] as $view) {
            $text = normalizedText(view($view, ['order' => $partialCompleted->fresh()])->render());
            expect($text)->toContain('المدفوع 60.00')
                ->and($text)->toContain('المتبقي 40.00')
                ->and($text)->toContain('كاش 35.00')
                ->and($text)->toContain('فيزا 25.00')
                ->and($text)->not->toContain('غير مدفوع');
        }
    });

    it('resolves preserved Arabic labels for archived methods on historical reprints', function () {
        $custom = PaymentMethod::query()->create([
            'code' => 'meezah',
            'label' => 'بطاقة ميزة',
            'sort_order' => 8,
            'is_active' => true,
        ]);

        $order = makeReceiptOrder($this->shift, $this->user, 75);
        $order->update(['status' => OrderStatus::COMPLETED, 'payment_status' => PaymentStatus::FULL_PAID]);
        $order->payments()->create(['shift_id' => $this->shift->id, 'amount' => 75, 'method' => 'meezah']);

        $custom->update(['is_active' => false]);

        foreach (['print.receipt-template', 'print.receipt-footer'] as $view) {
            $text = normalizedText(view($view, ['order' => $order->fresh()])->render());
            expect($text)->toContain('بطاقة ميزة 75.00');
        }
    });

    it('omits payment method rows and غير مدفوع when toggle is disabled while keeping partial المدفوع and المتبقي intact', function () {
        app(FeatureService::class)->enable(OptionalFeature::DEFERRED_PAYMENT);

        $customer = Customer::factory()->create(['name' => 'عميل آجل']);
        $paidOrder = makeReceiptOrder($this->shift, $this->user, 100);
        $paidOrder->update(['status' => OrderStatus::COMPLETED, 'payment_status' => PaymentStatus::FULL_PAID]);
        $paidOrder->payments()->create(['shift_id' => $this->shift->id, 'amount' => 100, 'method' => 'cash']);

        $unpaidOrder = makeReceiptOrder($this->shift, $this->user, 80, 'companies', $customer);

        $partialOrder = makeReceiptOrder($this->shift, $this->user, 100, 'companies', $customer);
        $partialCompleted = app(OrderService::class)->completeOrder($partialOrder->id, ['cash' => 40, 'card' => 20]);

        app(SettingsService::class)->set(SettingKey::SHOW_PAYMENT_METHODS_ON_RECEIPT->value, false);

        foreach (['print.receipt-template', 'print.receipt-footer'] as $view) {
            $paidText = normalizedText(view($view, ['order' => $paidOrder->fresh()])->render());
            expect($paidText)->not->toContain('كاش 100.00');

            $unpaidText = normalizedText(view($view, ['order' => $unpaidOrder->fresh()])->render());
            expect($unpaidText)->not->toContain('غير مدفوع');

            $partialText = normalizedText(view($view, ['order' => $partialCompleted->fresh()])->render());
            expect($partialText)->toContain('المدفوع 60.00')
                ->and($partialText)->toContain('المتبقي 40.00')
                ->and($partialText)->not->toContain('كاش 40.00')
                ->and($partialText)->not->toContain('فيزا 20.00');
        }
    });

    it('never prints payment method details on kitchen tickets or kitchen change tickets', function () {
        config(['print_agent.wait_seconds' => 0]);
        $printer = Printer::factory()->create([
            'name' => 'طابعة المطبخ',
            'ip_address' => null,
            'print_via' => Printer::PRINT_VIA_AGENT,
            'agent_printer' => 'Kitchen-XP80',
        ]);
        app(PrintAgentQueue::class)->pair($printer);
        app(PrintAgentQueue::class)->seen($printer);

        $product = Product::factory()->create(['name' => 'شاورما لحم']);
        $product->printers()->attach($printer->id);

        $order = makeReceiptOrder($this->shift, $this->user, 100, 'dine_in');
        $order->update(['status' => OrderStatus::COMPLETED, 'payment_status' => PaymentStatus::FULL_PAID]);
        $order->payments()->create(['shift_id' => $this->shift->id, 'amount' => 100, 'method' => 'cash']);

        $captured = [];
        $strategy = new class($captured) implements PrintStrategyInterface
        {
            public function __construct(public array &$captured) {}

            public function generateImageFromHtml(string $html, int $width = 572, int $height = 1200): string
            {
                $this->captured[] = $html;
                $path = tempnam(sys_get_temp_dir(), 'kitchen_test_').'.png';
                $image = imagecreatetruecolor(8, 8);
                $white = imagecolorallocate($image, 255, 255, 255);
                imagefill($image, 0, 0, $white);
                imagepng($image, $path);
                imagedestroy($image);

                return $path;
            }

            public function isAvailable(): bool
            {
                return true;
            }

            public function getName(): string
            {
                return 'test-kitchen-capture';
            }
        };

        $printService = app(PrintService::class);
        $printService->setPrintStrategy($strategy);

        $printService->printKitchenReceipt($order->id, [
            ['product_id' => $product->id, 'name' => 'شاورما لحم', 'quantity' => 1],
        ]);
        $printService->printKitchenChangesReceipt($order->id, [
            ['product_id' => $product->id, 'name' => 'شاورما لحم', 'old_quantity' => 1, 'new_quantity' => 2, 'delta' => 1],
        ]);

        expect($captured)->toHaveCount(2);
        foreach ($captured as $kitchenHtml) {
            $text = normalizedText($kitchenHtml);
            expect($text)->not->toContain('كاش')
                ->and($text)->not->toContain('فيزا')
                ->and($text)->not->toContain('غير مدفوع')
                ->and($text)->not->toContain('المدفوع');
        }
    });

    it('includes receiptPayment breakdown and showPaymentMethodsOnReceipt in manage order inertia props', function () {
        $order = makeReceiptOrder($this->shift, $this->user, 100);
        $order->update(['status' => OrderStatus::COMPLETED, 'payment_status' => PaymentStatus::FULL_PAID]);
        $order->payments()->create(['shift_id' => $this->shift->id, 'amount' => 40, 'method' => 'cash']);
        $order->payments()->create(['shift_id' => $this->shift->id, 'amount' => 60, 'method' => 'card']);

        $this->get(route('orders.manage', $order))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('showPaymentMethodsOnReceipt', true)
                ->where('order.receiptPayment.showPaymentMethods', true)
                ->where('order.receiptPayment.unpaid', false)
                ->where('order.receiptPayment.methods', [
                    ['code' => 'cash', 'label' => 'كاش', 'amount' => 40],
                    ['code' => 'card', 'label' => 'فيزا', 'amount' => 60],
                ]));
    });
});
