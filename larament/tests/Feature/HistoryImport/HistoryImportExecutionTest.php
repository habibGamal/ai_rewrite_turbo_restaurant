<?php

use App\Enums\OrderStatus;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Models\Category;
use App\Models\Customer;
use App\Models\InventoryItem;
use App\Models\InventoryItemMovement;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\PlatformConnection;
use App\Models\Product;
use App\Models\Shift;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\HistoryImport\HistoryImportHelper;
use App\Services\ProductsSalesReportService;
use App\Services\ShiftsReportService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

function createHistoryWorkbook(string $dir, array $sheets): string
{
    File::ensureDirectoryExists($dir);
    $path = $dir.DIRECTORY_SEPARATOR.'exec-'.uniqid().'.xlsx';

    $spreadsheet = new Spreadsheet;
    $spreadsheet->removeSheetByIndex(0);

    foreach ($sheets as $title => $rows) {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle((string) $title);
        foreach ($rows as $rIdx => $row) {
            foreach ($row as $cIdx => $val) {
                $colLetter = Coordinate::stringFromColumnIndex($cIdx + 1);
                $sheet->setCellValue($colLetter.($rIdx + 1), $val);
            }
        }
    }

    (new Xlsx($spreadsheet))->save($path);

    return $path;
}

describe('pos:import-history execution, rollback, and push', function () {
    beforeEach(function () {
        PlatformConnection::flushCache();
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'history_import_exec_'.uniqid();
        File::ensureDirectoryExists($this->tempDir);
        $this->runLogDir = HistoryImportHelper::runLogDirectory();
        $this->beforeLogs = is_dir($this->runLogDir) ? glob($this->runLogDir.DIRECTORY_SEPARATOR.'*.json') ?: [] : [];

        $this->admin = User::factory()->admin()->create();
        $this->category = Category::factory()->create(['name' => 'مشويات']);
        $this->productA = Product::factory()->create([
            'category_id' => $this->category->id,
            'name' => 'كباب مشوي',
            'price' => 150,
            'cost' => 70,
            'barcode' => '2000000000011',
        ]);
        $this->productB = Product::factory()->create([
            'category_id' => $this->category->id,
            'name' => 'سلطة خضراء',
            'price' => 30,
            'cost' => 10,
            'barcode' => '2000000000022',
        ]);
    });

    afterEach(function () {
        File::deleteDirectory($this->tempDir);
        if (is_dir($this->runLogDir)) {
            $afterLogs = glob($this->runLogDir.DIRECTORY_SEPARATOR.'*.json') ?: [];
            foreach (array_diff($afterLogs, $this->beforeLogs) as $newLog) {
                @unlink($newLog);
            }
        }
    });

    it('generates a valid template workbook with --template', function () {
        $out = $this->tempDir.DIRECTORY_SEPARATOR.'generated-template.xlsx';

        $this->artisan('pos:import-history', ['--template' => true, '--output' => $out])
            ->assertSuccessful();

        expect(is_file($out))->toBeTrue();

        $spreadsheet = IOFactory::load($out);
        $sheetTitles = array_map(fn ($s) => $s->getTitle(), $spreadsheet->getAllSheets());
        expect($sheetTitles)->toBe(['تعليمات', 'العملاء', 'الطلبات', 'أصناف الطلبات', 'مطابقة الأصناف']);
    });

    it('imports orders with original dates, per-day shifts, payments only for completed, and leaves stock and sync_outbox untouched', function () {
        config(['app.timezone' => 'Africa/Cairo']);
        pairPlatform();
        expect(PlatformConnection::active())->not->toBeNull();
        $outboxCountBefore = DB::table('sync_outbox')->count();

        $warehouse = Warehouse::default();
        $inventoryItem = InventoryItem::factory()->create([
            'product_id' => $this->productA->id,
            'warehouse_id' => $warehouse->id,
            'quantity' => 50,
        ]);
        InventoryItemMovement::factory()->create([
            'product_id' => $this->productA->id,
            'warehouse_id' => $warehouse->id,
            'quantity' => 50,
        ]);
        $invCountBefore = InventoryItem::query()->count();
        $movCountBefore = InventoryItemMovement::query()->count();

        $existingCustomer = Customer::factory()->create([
            'name' => 'عميل حالي أصلي',
            'phone' => '01099998888',
            'address' => 'عنوان أصلي',
        ]);

        $file = createHistoryWorkbook($this->tempDir, [
            HistoryImportHelper::SHEET_CUSTOMERS => [
                ['رقم الهاتف *', 'الاسم *', 'العنوان', 'المنطقة', 'لديه واتساب'],
                ['01099998888', 'اسم مختلف لن يتغير', 'عنوان جديد لن يتغير', 'منطقة جديدة', 'نعم'],
                ['01122334455', 'عميل جديد', 'شارع النيل', 'المعادي', 'نعم'],
            ],
            HistoryImportHelper::SHEET_ORDERS => [
                ['رقم الطلب القديم *', 'تاريخ الطلب *', 'نوع الطلب *', 'الحالة', 'رقم هاتف العميل', 'اسم العميل', 'الخصم', 'الضريبة', 'الخدمة أو رسوم التوصيل', 'الإجمالي *', 'طريقة الدفع', 'ملاحظات'],
                // Day 1: two completed (cash + card) and one cancelled
                ['A102', '2025-02-10 18:00', 'دليفري', 'مكتمل', '01122334455', 'عميل جديد', 10, 5, 15, 310, 'نقدي', 'ملاحظة مهمة'],
                ['A101', '2025-02-10 12:00', 'صالة', 'مكتمل', '01099998888', 'اسم مختلف', 0, 0, 0, 180, 'بطاقة', null],
                ['A103', '2025-02-10 21:00', 'تيك أواي', 'ملغى', null, null, 0, 0, 0, 30, 'نقدي', 'ألغاه العميل'],
                // Day 2: one completed cash
                ['A104', '2025-02-11 14:15', 'صالة', 'مكتمل', '01122334455', 'عميل جديد', 0, 0, 0, 150, 'نقدي', null],
            ],
            HistoryImportHelper::SHEET_ITEMS => [
                ['رقم الطلب القديم *', 'باركود أو كود الصنف', 'اسم الصنف *', 'الكمية *', 'سعر الوحدة *', 'خصم الصنف', 'تكلفة الوحدة', 'ملاحظات'],
                ['A101', null, 'كباب مشوي', 1, 150, 0, null, null],
                ['A101', null, 'سلطة خضراء', 1, 30, 0, null, null],
                ['A102', null, 'كباب مشوي', 2, 150, 0, 65, 'نصف تسوية'],
                ['A103', null, 'سلطة خضراء', 1, 30, 0, null, null],
                ['A104', null, 'كباب مشوي', 1, 150, 0, null, null],
            ],
        ]);

        $this->artisan('pos:import-history', ['file' => $file, '--user' => $this->admin->id])
            ->expectsOutputToContain('تم تنفيذ الاستيراد بنجاح')
            ->assertSuccessful();

        // Shifts per day
        expect(Shift::query()->count())->toBe(2);
        $shiftDay1 = Shift::query()->where('business_date', '2025-02-10')->first();
        $shiftDay2 = Shift::query()->where('business_date', '2025-02-11')->first();

        expect($shiftDay1)->not->toBeNull()
            ->and($shiftDay1->closed)->toBeTrue()
            ->and((float) $shiftDay1->start_cash)->toBe(0.0)
            ->and((float) $shiftDay1->end_cash)->toBe(310.0) // only cash completed A102
            ->and((float) $shiftDay1->real_cash)->toBe(310.0)
            ->and($shiftDay1->has_deficit)->toBeFalse()
            ->and($shiftDay1->user_id)->toBe($this->admin->id)
            ->and($shiftDay1->start_at->format('Y-m-d H:i:s'))->toBe('2025-02-10 00:00:00')
            ->and($shiftDay1->end_at->format('Y-m-d H:i:s'))->toBe('2025-02-10 23:59:00');

        expect($shiftDay2)->not->toBeNull()
            ->and((float) $shiftDay2->end_cash)->toBe(150.0);

        // Orders & chronological order_number 1..n per day
        $order101 = Order::query()->where('uuid', HistoryImportHelper::orderUuid('A101'))->first();
        $order102 = Order::query()->where('uuid', HistoryImportHelper::orderUuid('A102'))->first();
        $order103 = Order::query()->where('uuid', HistoryImportHelper::orderUuid('A103'))->first();
        $order104 = Order::query()->where('uuid', HistoryImportHelper::orderUuid('A104'))->first();

        expect($order101->order_number)->toBe('1')
            ->and($order102->order_number)->toBe('2')
            ->and($order103->order_number)->toBe('3')
            ->and($order104->order_number)->toBe('1');

        expect($order102->created_at->format('Y-m-d H:i:s'))->toBe('2025-02-10 18:00:00')
            ->and($order102->status)->toBe(OrderStatus::COMPLETED)
            ->and($order102->payment_status)->toBe(PaymentStatus::FULL_PAID)
            ->and($order102->terminal_id)->toBeNull()
            ->and($order102->user_id)->toBeNull()
            ->and((float) $order102->profit)->toBe(180.0) // 310 - (2 * 65) = 180
            ->and($order102->order_notes)->toContain('ملاحظة مهمة')
            ->and($order102->order_notes)->toContain('رقم الطلب في النظام السابق: A102');

        // Cancelled order has no payment
        expect($order103->status)->toBe(OrderStatus::CANCELLED)
            ->and($order103->payment_status)->toBe(PaymentStatus::PENDING)
            ->and((float) $order103->profit)->toBe(0.0)
            ->and(Payment::query()->where('order_id', $order103->id)->count())->toBe(0);

        // Payments only for completed orders
        expect(Payment::query()->count())->toBe(3)
            ->and(Payment::query()->where('order_id', $order101->id)->value('method'))->toBe(PaymentMethod::CARD)
            ->and((float) Payment::query()->where('order_id', $order102->id)->value('amount'))->toBe(310.0);

        // Customers: existing untouched, new has created_at = first order date
        $existingCustomer->refresh();
        expect($existingCustomer->name)->toBe('عميل حالي أصلي')
            ->and($existingCustomer->address)->toBe('عنوان أصلي')
            ->and($order101->customer_id)->toBe($existingCustomer->id);

        $newCustomer = Customer::query()->where('phone', '01122334455')->first();
        expect($newCustomer)->not->toBeNull()
            ->and($newCustomer->name)->toBe('عميل جديد')
            ->and($newCustomer->created_at->format('Y-m-d H:i:s'))->toBe('2025-02-10 18:00:00')
            ->and((bool) $newCustomer->has_whatsapp)->toBeTrue();

        // Stock and sync_outbox completely unchanged
        expect(InventoryItem::query()->count())->toBe($invCountBefore)
            ->and((float) $inventoryItem->fresh()->quantity)->toBe(50.0)
            ->and(InventoryItemMovement::query()->count())->toBe($movCountBefore)
            ->and(DB::table('sync_outbox')->count())->toBe($outboxCountBefore);

        // Visible in reports
        $salesRows = app(ProductsSalesReportService::class)
            ->getProductsSalesPerformanceQuery('2025-02-10', '2025-02-11')
            ->get()
            ->keyBy('id');

        expect((float) $salesRows[$this->productA->id]->total_quantity)->toBe(4.0)
            ->and((float) $salesRows[$this->productB->id]->total_quantity)->toBe(1.0); // A103 cancelled excluded

        $shiftStats = app(ShiftsReportService::class)->calculateShiftStats($shiftDay1);
        expect((float) $shiftStats['sales'])->toBe(490.0); // 310 + 180
    });

    it('skips existing orders on re-import, reports skipped count, and produces deterministic UUIDs', function () {
        $file = createHistoryWorkbook($this->tempDir, [
            HistoryImportHelper::SHEET_ORDERS => [
                ['رقم الطلب القديم *', 'تاريخ الطلب *', 'نوع الطلب *', 'الحالة', 'رقم هاتف العميل', 'اسم العميل', 'الخصم', 'الضريبة', 'الخدمة أو رسوم التوصيل', 'الإجمالي *', 'طريقة الدفع', 'ملاحظات'],
                ['D1', '2025-01-05 15:00', 'صالة', 'مكتمل', null, null, 0, 0, 0, 150, 'نقدي', null],
            ],
            HistoryImportHelper::SHEET_ITEMS => [
                ['رقم الطلب القديم *', 'باركود أو كود الصنف', 'اسم الصنف *', 'الكمية *', 'سعر الوحدة *', 'خصم الصنف', 'تكلفة الوحدة', 'ملاحظات'],
                ['D1', null, 'كباب مشوي', 1, 150, 0, null, null],
            ],
        ]);

        $this->artisan('pos:import-history', ['file' => $file, '--user' => $this->admin->id])
            ->assertSuccessful();

        $firstOrderUuid = Order::query()->first()->uuid;
        $firstItemUuid = OrderItem::query()->first()->uuid;
        $firstShiftUuid = Shift::query()->first()->uuid;

        expect($firstOrderUuid)->toBe(HistoryImportHelper::orderUuid('D1'))
            ->and($firstItemUuid)->toBe(HistoryImportHelper::itemUuid('D1', 1))
            ->and($firstShiftUuid)->toBe(HistoryImportHelper::shiftUuid('2025-01-05'));

        // Re-import same file
        $this->artisan('pos:import-history', ['file' => $file, '--user' => $this->admin->id])
            ->expectsOutputToContain('الطلبات المستوردة: 0 | الطلبات المتخطاة (موجودة مسبقًا): 1')
            ->assertSuccessful();

        expect(Order::query()->count())->toBe(1)
            ->and(OrderItem::query()->count())->toBe(1)
            ->and(Payment::query()->count())->toBe(1)
            ->and(Shift::query()->count())->toBe(1);
    });

    it('rolls back imported shifts, orders, items, payments, and created customers while keeping pre-existing customers', function () {
        // Ensure SQLite foreign keys are enabled so cascade works and is verified.
        expect((int) DB::selectOne('PRAGMA foreign_keys')->foreign_keys)->toBe(1);

        $existingCustomer = Customer::factory()->create([
            'name' => 'عميل قديم لا يُحذف',
            'phone' => '01011112222',
        ]);

        $file = createHistoryWorkbook($this->tempDir, [
            HistoryImportHelper::SHEET_CUSTOMERS => [
                ['رقم الهاتف *', 'الاسم *', 'العنوان', 'المنطقة', 'لديه واتساب'],
                ['01011112222', 'عميل قديم', null, null, 'لا'],
                ['01555556666', 'عميل مستورد سيُحذف', null, null, 'لا'],
            ],
            HistoryImportHelper::SHEET_ORDERS => [
                ['رقم الطلب القديم *', 'تاريخ الطلب *', 'نوع الطلب *', 'الحالة', 'رقم هاتف العميل', 'اسم العميل', 'الخصم', 'الضريبة', 'الخدمة أو رسوم التوصيل', 'الإجمالي *', 'طريقة الدفع', 'ملاحظات'],
                ['R1', '2025-01-20 12:00', 'صالة', 'مكتمل', '01011112222', 'عميل قديم', 0, 0, 0, 150, 'نقدي', null],
                ['R2', '2025-01-20 13:00', 'صالة', 'مكتمل', '01555556666', 'عميل مستورد سيُحذف', 0, 0, 0, 30, 'نقدي', null],
            ],
            HistoryImportHelper::SHEET_ITEMS => [
                ['رقم الطلب القديم *', 'باركود أو كود الصنف', 'اسم الصنف *', 'الكمية *', 'سعر الوحدة *', 'خصم الصنف', 'تكلفة الوحدة', 'ملاحظات'],
                ['R1', null, 'كباب مشوي', 1, 150, 0, null, null],
                ['R2', null, 'سلطة خضراء', 1, 30, 0, null, null],
            ],
        ]);

        $this->artisan('pos:import-history', ['file' => $file, '--user' => $this->admin->id])
            ->assertSuccessful();

        $afterLogs = glob($this->runLogDir.DIRECTORY_SEPARATOR.'*.json') ?: [];
        $newLogs = array_values(array_diff($afterLogs, $this->beforeLogs));
        expect($newLogs)->toHaveCount(1);
        $runId = basename($newLogs[0], '.json');

        $this->artisan('pos:import-history', ['--rollback' => $runId])
            ->expectsOutputToContain('تم التراجع عن عملية الاستيراد بنجاح')
            ->assertSuccessful();

        expect(Shift::query()->count())->toBe(0)
            ->and(Order::query()->count())->toBe(0)
            ->and(OrderItem::query()->count())->toBe(0)
            ->and(Payment::query()->count())->toBe(0)
            ->and(Customer::query()->where('id', $existingCustomer->id)->exists())->toBeTrue()
            ->and(Customer::query()->where('phone', '01555556666')->exists())->toBeFalse();
    });

    it('pushes imported range to sync_outbox when paired, warns that it cannot be undone, and refuses rollback afterward', function () {
        $file = createHistoryWorkbook($this->tempDir, [
            HistoryImportHelper::SHEET_ORDERS => [
                ['رقم الطلب القديم *', 'تاريخ الطلب *', 'نوع الطلب *', 'الحالة', 'رقم هاتف العميل', 'اسم العميل', 'الخصم', 'الضريبة', 'الخدمة أو رسوم التوصيل', 'الإجمالي *', 'طريقة الدفع', 'ملاحظات'],
                ['P1', '2025-01-25 14:00', 'صالة', 'مكتمل', null, null, 0, 0, 0, 150, 'نقدي', null],
            ],
            HistoryImportHelper::SHEET_ITEMS => [
                ['رقم الطلب القديم *', 'باركود أو كود الصنف', 'اسم الصنف *', 'الكمية *', 'سعر الوحدة *', 'خصم الصنف', 'تكلفة الوحدة', 'ملاحظات'],
                ['P1', null, 'كباب مشوي', 1, 150, 0, null, null],
            ],
        ]);

        $this->artisan('pos:import-history', ['file' => $file, '--user' => $this->admin->id])
            ->assertSuccessful();

        $afterLogs = glob($this->runLogDir.DIRECTORY_SEPARATOR.'*.json') ?: [];
        $newLogs = array_values(array_diff($afterLogs, $this->beforeLogs));
        $runId = basename($newLogs[0], '.json');

        // Without active PlatformConnection, push refuses.
        $this->artisan('pos:import-history', ['--push' => $runId])
            ->expectsOutputToContain('لا يوجد اتصال نشط')
            ->assertFailed();

        pairPlatform();

        $this->artisan('pos:import-history', ['--push' => $runId])
            ->expectsOutputToContain('لا يمكن التراجع عنه')
            ->expectsOutputToContain('تمت جدولة')
            ->assertSuccessful();

        expect(DB::table('sync_outbox')->where('doc_type', 'shift')->count())->toBe(1)
            ->and(DB::table('sync_outbox')->where('doc_type', 'order')->count())->toBe(1);

        $logData = json_decode((string) file_get_contents($newLogs[0]), true);
        expect($logData['pushed_at'])->not->toBeNull();

        // Rollback must now be refused.
        $this->artisan('pos:import-history', ['--rollback' => $runId])
            ->expectsOutputToContain('لا يمكن التراجع عن عملية استيراد تم إرسالها')
            ->assertFailed();

        expect(Order::query()->count())->toBe(1);
    });

    it('refuses to roll back an earlier run when a later run added orders to the same day shift, until the later run is rolled back first', function () {
        $fileA = createHistoryWorkbook($this->tempDir, [
            HistoryImportHelper::SHEET_ORDERS => [
                ['رقم الطلب القديم *', 'تاريخ الطلب *', 'نوع الطلب *', 'الحالة', 'رقم هاتف العميل', 'اسم العميل', 'الخصم', 'الضريبة', 'الخدمة أو رسوم التوصيل', 'الإجمالي *', 'طريقة الدفع', 'ملاحظات'],
                ['MA1', '2025-03-01 12:00', 'صالة', 'مكتمل', null, null, 0, 0, 0, 150, 'نقدي', null],
            ],
            HistoryImportHelper::SHEET_ITEMS => [
                ['رقم الطلب القديم *', 'باركود أو كود الصنف', 'اسم الصنف *', 'الكمية *', 'سعر الوحدة *', 'خصم الصنف', 'تكلفة الوحدة', 'ملاحظات'],
                ['MA1', null, 'كباب مشوي', 1, 150, 0, null, null],
            ],
        ]);

        $fileB = createHistoryWorkbook($this->tempDir, [
            HistoryImportHelper::SHEET_ORDERS => [
                ['رقم الطلب القديم *', 'تاريخ الطلب *', 'نوع الطلب *', 'الحالة', 'رقم هاتف العميل', 'اسم العميل', 'الخصم', 'الضريبة', 'الخدمة أو رسوم التوصيل', 'الإجمالي *', 'طريقة الدفع', 'ملاحظات'],
                ['MB1', '2025-03-01 15:00', 'صالة', 'مكتمل', null, null, 0, 0, 0, 30, 'نقدي', null],
            ],
            HistoryImportHelper::SHEET_ITEMS => [
                ['رقم الطلب القديم *', 'باركود أو كود الصنف', 'اسم الصنف *', 'الكمية *', 'سعر الوحدة *', 'خصم الصنف', 'تكلفة الوحدة', 'ملاحظات'],
                ['MB1', null, 'سلطة خضراء', 1, 30, 0, null, null],
            ],
        ]);

        $this->artisan('pos:import-history', ['file' => $fileA, '--user' => $this->admin->id])
            ->assertSuccessful();
        $logsAfterA = glob($this->runLogDir.DIRECTORY_SEPARATOR.'*.json') ?: [];
        $runIdA = basename(array_values(array_diff($logsAfterA, $this->beforeLogs))[0], '.json');

        $this->artisan('pos:import-history', ['file' => $fileB, '--user' => $this->admin->id])
            ->assertSuccessful();
        $logsAfterB = glob($this->runLogDir.DIRECTORY_SEPARATOR.'*.json') ?: [];
        $runIdB = basename(array_values(array_diff($logsAfterB, $logsAfterA))[0], '.json');

        // Rolling back A while B's order shares A's shift must be refused.
        $this->artisan('pos:import-history', ['--rollback' => $runIdA])
            ->expectsOutputToContain('من الأحدث إلى الأقدم')
            ->assertFailed();

        expect(Order::query()->count())->toBe(2)
            ->and(Shift::query()->count())->toBe(1);

        // Rollback B first -> succeeds and leaves A's order & shift intact.
        $this->artisan('pos:import-history', ['--rollback' => $runIdB])
            ->assertSuccessful();

        expect(Order::query()->count())->toBe(1)
            ->and(Order::query()->where('uuid', HistoryImportHelper::orderUuid('MA1'))->exists())->toBeTrue()
            ->and((float) Shift::query()->first()->end_cash)->toBe(150.0);

        // Now rollback A succeeds and removes everything.
        $this->artisan('pos:import-history', ['--rollback' => $runIdA])
            ->assertSuccessful();

        expect(Shift::query()->count())->toBe(0)
            ->and(Order::query()->count())->toBe(0)
            ->and(OrderItem::query()->count())->toBe(0)
            ->and(Payment::query()->count())->toBe(0);
    });

    it('converts Africa/Cairo file timestamps to config app.timezone while preserving Cairo business_date', function () {
        config(['app.timezone' => 'UTC']);

        $file = createHistoryWorkbook($this->tempDir, [
            HistoryImportHelper::SHEET_ORDERS => [
                ['رقم الطلب القديم *', 'تاريخ الطلب *', 'نوع الطلب *', 'الحالة', 'رقم هاتف العميل', 'اسم العميل', 'الخصم', 'الضريبة', 'الخدمة أو رسوم التوصيل', 'الإجمالي *', 'طريقة الدفع', 'ملاحظات'],
                ['TZ1', '2025-02-10 12:00', 'صالة', 'مكتمل', '01077778888', 'عميل توقيت', 0, 0, 0, 150, 'نقدي', null],
            ],
            HistoryImportHelper::SHEET_ITEMS => [
                ['رقم الطلب القديم *', 'باركود أو كود الصنف', 'اسم الصنف *', 'الكمية *', 'سعر الوحدة *', 'خصم الصنف', 'تكلفة الوحدة', 'ملاحظات'],
                ['TZ1', null, 'كباب مشوي', 1, 150, 0, null, null],
            ],
        ]);

        $this->artisan('pos:import-history', ['file' => $file, '--user' => $this->admin->id])
            ->assertSuccessful();

        $shift = DB::table('shifts')->first();
        $order = DB::table('orders')->first();
        $item = DB::table('order_items')->first();
        $payment = DB::table('payments')->first();
        $customer = DB::table('customers')->where('phone', '01077778888')->first();

        expect(substr((string) $shift->business_date, 0, 10))->toBe('2025-02-10')
            ->and($shift->start_at)->toBe('2025-02-09 22:00:00')
            ->and($shift->end_at)->toBe('2025-02-10 21:59:00')
            ->and($shift->created_at)->toBe('2025-02-09 22:00:00')
            ->and($shift->updated_at)->toBe('2025-02-10 21:59:00')
            ->and($order->created_at)->toBe('2025-02-10 10:00:00')
            ->and($order->updated_at)->toBe('2025-02-10 10:00:00')
            ->and($item->created_at)->toBe('2025-02-10 10:00:00')
            ->and($payment->created_at)->toBe('2025-02-10 10:00:00')
            ->and($customer->created_at)->toBe('2025-02-10 10:00:00');
    });
});
