<?php

use App\Filament\Widgets\CashierRemovedItemsSummaryTableWidget;
use App\Models\Category;
use App\Models\Order;
use App\Models\OrderItemChange;
use App\Models\Product;
use App\Models\Shift;
use App\Models\User;
use App\Services\Reports\RemovedItemsSummaryPdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;

use function Pest\Livewire\livewire;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->user1 = User::factory()->create(['name' => 'Cashier One']);
    $this->user2 = User::factory()->create(['name' => 'Cashier Two']);

    $this->shift = Shift::factory()->create([
        'user_id' => $this->user1->id,
        'start_at' => now()->subDay(),
        'closed' => false,
    ]);

    $this->category = Category::factory()->create(['name' => 'Food']);
    $this->burger = Product::factory()->create([
        'name' => 'Burger',
        'category_id' => $this->category->id,
        'price' => 100.00,
        'cost' => 50.00,
    ]);
    $this->fries = Product::factory()->create([
        'name' => 'Fries',
        'category_id' => $this->category->id,
        'price' => 40.00,
        'cost' => 20.00,
    ]);
});

test('exportPdf action downloads a valid PDF file', function () {
    $order = Order::factory()->create([
        'user_id' => $this->user1->id,
        'shift_id' => $this->shift->id,
        'total' => 200,
    ]);

    OrderItemChange::create([
        'order_id' => $order->id,
        'user_id' => $this->user1->id,
        'product_id' => $this->burger->id,
        'product_name' => 'برجر لحم',
        'change_type' => 'removed',
        'old_quantity' => 2,
        'new_quantity' => 0,
        'delta' => -2,
        'unit_price' => 100,
        'total_price' => 200,
    ]);

    $component = livewire(CashierRemovedItemsSummaryTableWidget::class, [
        'pageFilters' => [
            'filterType' => 'shifts',
            'shifts' => [$this->shift->id],
        ],
    ])
        ->assertOk()
        ->assertTableActionExists('export')
        ->assertTableActionVisible('exportPdf')
        ->assertTableActionHasLabel('exportPdf', 'تصدير PDF')
        ->callTableAction('exportPdf')
        ->assertFileDownloaded();

    $filename = (string) data_get($component->effects, 'download.name');
    $content = base64_decode((string) data_get($component->effects, 'download.content'));
    $contentType = data_get($component->effects, 'download.contentType');

    expect($filename)->toMatch('/^cashier-removed-items-summary-\d{4}-\d{2}-\d{2}-\d{2}-\d{2}-\d{2}\.pdf$/')
        ->and($contentType)->toBe('application/pdf')
        ->and($content)->toStartWith('%PDF');
});

test('view renders rows, total, formatted numbers, and escaped HTML', function () {
    $rows = collect([
        (object) [
            'user_name' => 'أحمد',
            'item_name' => '<script>alert("xss")</script>',
            'removed_quantity' => 120.000,
            'removed_value' => 1250.00,
        ],
        (object) [
            'user_name' => null,
            'item_name' => null,
            'removed_quantity' => 12.500,
            'removed_value' => 12.50,
        ],
    ]);

    $html = app(RemovedItemsSummaryPdf::class)->renderHtml($rows);

    expect($html)
        ->toContain('<thead>')
        ->toContain('المستخدم')
        ->toContain('اسم الصنف')
        ->toContain('الكمية المحذوفة')
        ->toContain('قيمة المحذوف (ج.م)')
        ->toContain('أحمد')
        ->toContain('غير محدد')
        ->toContain('—')
        ->toContain('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;')
        ->not->toContain('<script>alert("xss")</script>')
        ->toContain('120')
        ->toContain('1,250')
        ->toContain('12.5')
        ->not->toContain('12.50')
        ->not->toContain('120.000')
        ->toContain('الإجمالي')
        ->toContain('1,262.5')
        ->toContain('#F8CBAD')
        ->toContain('#87CEEB')
        ->toContain('#B5E6A2');
});

test('user filter narrows the exported PDF rows and total across all pages', function () {
    $order = Order::factory()->create([
        'user_id' => $this->user1->id,
        'shift_id' => $this->shift->id,
        'total' => 500,
    ]);

    // 11 distinct items for user1 (exceeds default 10-per-page pagination)
    foreach (range(1, 11) as $i) {
        OrderItemChange::create([
            'order_id' => $order->id,
            'user_id' => $this->user1->id,
            'product_id' => $this->burger->id,
            'product_name' => "Item {$i}",
            'change_type' => 'removed',
            'old_quantity' => 1,
            'new_quantity' => 0,
            'delta' => -1,
            'unit_price' => 100,
            'total_price' => 100,
        ]);
    }

    // 1 item for user2 that must be excluded after filtering to user1
    OrderItemChange::create([
        'order_id' => $order->id,
        'user_id' => $this->user2->id,
        'product_id' => $this->fries->id,
        'product_name' => 'Fries',
        'change_type' => 'removed',
        'old_quantity' => 1,
        'new_quantity' => 0,
        'delta' => -1,
        'unit_price' => 40,
        'total_price' => 40,
    ]);

    $capturedRows = null;
    $realService = new RemovedItemsSummaryPdf;

    app()->instance(RemovedItemsSummaryPdf::class, new class($capturedRows, $realService) extends RemovedItemsSummaryPdf
    {
        public function __construct(
            private mixed &$capturedRows,
            private RemovedItemsSummaryPdf $inner,
        ) {}

        public function render(Collection $rows): string
        {
            $this->capturedRows = $rows;

            return $this->inner->render($rows);
        }
    });

    $component = livewire(CashierRemovedItemsSummaryTableWidget::class, [
        'pageFilters' => [
            'filterType' => 'shifts',
            'shifts' => [$this->shift->id],
        ],
    ])
        ->filterTable('user_id', $this->user1->id)
        ->callTableAction('exportPdf')
        ->assertFileDownloaded();

    $content = base64_decode((string) data_get($component->effects, 'download.content'));

    expect($content)->toStartWith('%PDF')
        ->and($capturedRows)->toHaveCount(11)
        ->and($capturedRows->pluck('user_name')->unique()->all())->toBe(['Cashier One'])
        ->and($capturedRows->pluck('item_name')->all())->not->toContain('Fries')
        ->and($realService->prepareData($capturedRows)['total'])->toBe('1,100');
});

test('exportPdf button is hidden when the table is empty', function () {
    // No shifts selected
    livewire(CashierRemovedItemsSummaryTableWidget::class, [
        'pageFilters' => [
            'filterType' => 'shifts',
            'shifts' => [],
        ],
    ])
        ->assertOk()
        ->assertTableActionHidden('exportPdf');

    // Shift with no removed items
    livewire(CashierRemovedItemsSummaryTableWidget::class, [
        'pageFilters' => [
            'filterType' => 'shifts',
            'shifts' => [$this->shift->id],
        ],
    ])
        ->assertOk()
        ->assertTableActionHidden('exportPdf');

    // Table has rows for user1, but filtered to user2 who has none
    $order = Order::factory()->create([
        'user_id' => $this->user1->id,
        'shift_id' => $this->shift->id,
    ]);

    OrderItemChange::create([
        'order_id' => $order->id,
        'user_id' => $this->user1->id,
        'product_id' => $this->burger->id,
        'product_name' => 'Burger',
        'change_type' => 'removed',
        'old_quantity' => 1,
        'new_quantity' => 0,
        'delta' => -1,
        'unit_price' => 100,
        'total_price' => 100,
    ]);

    livewire(CashierRemovedItemsSummaryTableWidget::class, [
        'pageFilters' => [
            'filterType' => 'shifts',
            'shifts' => [$this->shift->id],
        ],
    ])
        ->assertTableActionVisible('exportPdf')
        ->filterTable('user_id', $this->user2->id)
        ->assertTableActionHidden('exportPdf');
});
