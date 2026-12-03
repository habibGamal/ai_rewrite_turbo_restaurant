<?php

use App\Enums\ProductType;
use App\Models\Category;
use App\Models\InventoryItem;
use App\Models\InventoryItemMovement;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PlatformConnection;
use App\Models\Product;
use App\Models\User;
use App\Services\HistoryImport\HistoryImportHelper;
use App\Sync\BackfillService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

function createMissingWorkbook(string $dir, array $orderRows, array $itemRows): string
{
    File::ensureDirectoryExists($dir);
    $path = $dir.DIRECTORY_SEPARATOR.'missing-'.uniqid().'.xlsx';

    $sheets = [
        HistoryImportHelper::SHEET_ORDERS => array_merge(
            [['رقم الطلب القديم *', 'تاريخ الطلب *', 'نوع الطلب *', 'الحالة', 'رقم هاتف العميل', 'اسم العميل', 'الخصم', 'الضريبة', 'الخدمة أو رسوم التوصيل', 'الإجمالي *', 'طريقة الدفع', 'ملاحظات']],
            $orderRows,
        ),
        HistoryImportHelper::SHEET_ITEMS => array_merge(
            [['رقم الطلب القديم *', 'باركود أو كود الصنف', 'اسم الصنف *', 'الكمية *', 'سعر الوحدة *', 'خصم الصنف', 'تكلفة الوحدة', 'ملاحظات']],
            $itemRows,
        ),
    ];

    $spreadsheet = new Spreadsheet;
    $spreadsheet->removeSheetByIndex(0);
    foreach ($sheets as $title => $rows) {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle((string) $title);
        foreach ($rows as $rIdx => $row) {
            foreach ($row as $cIdx => $val) {
                $sheet->setCellValue(Coordinate::stringFromColumnIndex($cIdx + 1).($rIdx + 1), $val);
            }
        }
    }
    (new Xlsx($spreadsheet))->save($path);

    return $path;
}

/** Order row helper: completed cash dine-in order on the given date. */
function cmOrder(string $no, string $date, float $total): array
{
    return [$no, $date, 'صالة', 'مكتمل', null, null, 0, 0, 0, $total, 'نقدي', null];
}

describe('pos:import-history --create-missing', function () {
    beforeEach(function () {
        PlatformConnection::flushCache();
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'history_import_cm_'.uniqid();
        File::ensureDirectoryExists($this->tempDir);
        $this->runLogDir = HistoryImportHelper::runLogDirectory();
        $this->beforeLogs = is_dir($this->runLogDir) ? glob($this->runLogDir.DIRECTORY_SEPARATOR.'*.json') ?: [] : [];

        $this->seenLogs = [];
        $this->admin = User::factory()->admin()->create();
        $this->category = Category::factory()->create(['name' => 'مشويات']);
        $this->known = Product::factory()->create([
            'category_id' => $this->category->id,
            'name' => 'كباب مشوي',
            'price' => 150,
            'cost' => 70,
        ]);
    });

    afterEach(function () {
        File::deleteDirectory($this->tempDir);
        foreach (array_diff(glob($this->runLogDir.DIRECTORY_SEPARATOR.'*.json') ?: [], $this->beforeLogs) as $log) {
            @unlink($log);
        }
    });

    /** The run id of the log written since the previous call (run ids sort randomly within one second). */
    function cmNewRunId(object $test): string
    {
        $logs = array_diff(glob($test->runLogDir.DIRECTORY_SEPARATOR.'*.json') ?: [], $test->beforeLogs, $test->seenLogs);
        expect($logs)->toHaveCount(1);
        $path = array_values($logs)[0];
        $test->seenLogs[] = $path;

        return basename($path, '.json');
    }

    function cmBasicFile(object $test): string
    {
        return createMissingWorkbook($test->tempDir, [
            cmOrder('M1', '2025-04-01 12:00', 65),
            cmOrder('M2', '2025-04-02 12:00', 40),
            cmOrder('M3', '2025-04-03 12:00', 25),
        ], [
            ['M1', null, 'حلوى قديمة', 1, 20, 0, 5, null],
            ['M1', null, 'عصير قديم', 1, 45, 0, null, null],
            ['M2', null, 'حلوى قديمة', 2, 20, 0, null, null],
            ['M3', null, 'حلوى قديمة', 1, 25, 0, null, null],
        ]);
    }

    it('treats unmatched names as warnings in a dry run and writes nothing', function () {
        $file = cmBasicFile($this);
        $products = Product::query()->count();

        $this->artisan('pos:import-history', ['file' => $file, '--dry-run' => true, '--create-missing' => true])
            ->expectsOutputToContain('أصناف ستُنشأ غير مفعّلة')
            ->assertSuccessful();

        expect(Product::query()->count())->toBe($products)
            ->and(Category::query()->where('name', HistoryImportHelper::LEGACY_CATEGORY)->exists())->toBeFalse()
            ->and(Order::query()->count())->toBe(0)
            ->and(is_file($this->tempDir.DIRECTORY_SEPARATOR.'unmatched-products.xlsx'))->toBeTrue();
    });

    it('still blocks unmatched names without the flag', function () {
        $file = cmBasicFile($this);

        $this->artisan('pos:import-history', ['file' => $file, '--user' => $this->admin->id])
            ->assertFailed();

        expect(Product::query()->count())->toBe(1)
            ->and(Order::query()->count())->toBe(0);
    });

    it('creates one inactive legacy consumable product per name with the most frequent price', function () {
        $movementsBefore = InventoryItemMovement::query()->count();
        $file = cmBasicFile($this);

        $this->artisan('pos:import-history', ['file' => $file, '--user' => $this->admin->id, '--create-missing' => true])
            ->expectsOutputToContain('تم تنفيذ الاستيراد بنجاح')
            ->assertSuccessful();
        $run1 = cmNewRunId($this);

        $category = Category::query()->where('name', HistoryImportHelper::LEGACY_CATEGORY)->first();
        expect($category)->not->toBeNull()
            ->and(Product::query()->where('is_active', false)->count())->toBe(2);

        $sweet = Product::query()->where('name', 'حلوى قديمة')->first();
        $juice = Product::query()->where('name', 'عصير قديم')->first();

        expect($sweet->is_active)->toBeFalse()
            ->and((bool) $sweet->legacy)->toBeTrue()
            ->and($sweet->type)->toBe(ProductType::Consumable)
            ->and($sweet->category_id)->toBe($category->id)
            ->and((float) $sweet->price)->toBe(20.0)
            ->and((float) $sweet->cost)->toBe(5.0)
            ->and((float) $juice->price)->toBe(45.0)
            ->and((float) $juice->cost)->toBe(0.0)
            ->and($sweet->product_ref)->not->toBeEmpty()
            ->and((float) InventoryItem::query()->where('product_id', $sweet->id)->value('quantity'))->toBe(0.0)
            ->and(InventoryItemMovement::query()->count())->toBe($movementsBefore)
            ->and(OrderItem::query()->where('product_id', $sweet->id)->count())->toBe(3)
            ->and(OrderItem::query()->where('product_id', $juice->id)->count())->toBe(1);

        // Lines without their own cost use the average file cost of the new product.
        $line = OrderItem::query()->whereHas('order', fn ($q) => $q->where('uuid', HistoryImportHelper::orderUuid('M3')))->first();
        expect((float) $line->cost)->toBe(5.0)
            ->and((float) Order::query()->where('uuid', HistoryImportHelper::orderUuid('M3'))->value('profit'))->toBe(20.0);

        $log = json_decode((string) file_get_contents($this->runLogDir.DIRECTORY_SEPARATOR.$run1.'.json'), true);
        expect($log['created_product_ids'])->toEqualCanonicalizing([$sweet->id, $juice->id])
            ->and($log['created_category_id'])->toBe($category->id);
    });

    it('creates a single product for spellings that normalise the same', function () {
        $file = createMissingWorkbook($this->tempDir, [
            cmOrder('S1', '2025-04-01 12:00', 30),
            cmOrder('S2', '2025-04-02 12:00', 30),
        ], [
            ['S1', null, 'أرز بالكبدة', 1, 30, 0, null, null],
            ['S2', null, 'ارز بالكبده', 1, 30, 0, null, null],
        ]);

        $this->artisan('pos:import-history', ['file' => $file, '--user' => $this->admin->id, '--create-missing' => true])
            ->assertSuccessful();

        $created = Product::query()->where('is_active', false)->get();
        expect($created)->toHaveCount(1)
            ->and($created->first()->name)->toBe('أرز بالكبدة')
            ->and(OrderItem::query()->where('product_id', $created->first()->id)->count())->toBe(2);
    });

    it('does not duplicate products on a later import', function () {
        $this->artisan('pos:import-history', ['file' => cmBasicFile($this), '--user' => $this->admin->id, '--create-missing' => true])
            ->assertSuccessful();
        cmNewRunId($this);
        $afterFirst = Product::query()->count();

        $second = createMissingWorkbook($this->tempDir, [cmOrder('N1', '2025-04-10 12:00', 20)], [
            ['N1', null, 'حلوى قديمة', 1, 20, 0, null, null],
        ]);

        $this->artisan('pos:import-history', ['file' => $second, '--user' => $this->admin->id, '--create-missing' => true])
            ->assertSuccessful();
        $run2 = cmNewRunId($this);

        expect(Product::query()->count())->toBe($afterFirst)
            ->and(Category::query()->where('name', HistoryImportHelper::LEGACY_CATEGORY)->count())->toBe(1);

        $log = json_decode((string) file_get_contents($this->runLogDir.DIRECTORY_SEPARATOR.$run2.'.json'), true);
        expect($log['created_product_ids'])->toBe([])
            ->and($log['created_category_id'])->toBeNull();
    });

    it('rolls back created products and the created category', function () {
        $this->artisan('pos:import-history', ['file' => cmBasicFile($this), '--user' => $this->admin->id, '--create-missing' => true])
            ->assertSuccessful();
        $runId = cmNewRunId($this);

        $this->artisan('pos:import-history', ['--rollback' => $runId])->assertSuccessful();

        expect(Product::query()->where('is_active', false)->count())->toBe(0)
            ->and(Product::query()->count())->toBe(1)
            ->and(Category::query()->where('name', HistoryImportHelper::LEGACY_CATEGORY)->exists())->toBeFalse()
            ->and(InventoryItem::query()->whereNotIn('product_id', [$this->known->id])->count())->toBe(0)
            ->and(Order::query()->count())->toBe(0);
    });

    it('keeps a created product still used by another run until that run is rolled back', function () {
        $this->artisan('pos:import-history', ['file' => cmBasicFile($this), '--user' => $this->admin->id, '--create-missing' => true])
            ->assertSuccessful();
        $run1 = cmNewRunId($this);

        $second = createMissingWorkbook($this->tempDir, [cmOrder('N1', '2025-04-10 12:00', 20)], [
            ['N1', null, 'حلوى قديمة', 1, 20, 0, null, null],
        ]);
        $this->artisan('pos:import-history', ['file' => $second, '--user' => $this->admin->id])
            ->assertSuccessful();
        $run2 = cmNewRunId($this);
        $sweet = Product::query()->where('name', 'حلوى قديمة')->first();

        // Rolling back run 1 is refused while run 2 is newer only when shifts are shared; here dates differ,
        // so roll back run 1 first: the product is still used by run 2's order and must survive.
        $this->artisan('pos:import-history', ['--rollback' => $run1])->assertSuccessful();

        expect(Product::query()->whereKey($sweet->id)->exists())->toBeTrue()
            ->and(OrderItem::query()->where('product_id', $sweet->id)->count())->toBe(1)
            ->and(Product::query()->where('name', 'عصير قديم')->exists())->toBeFalse()
            ->and(Category::query()->where('name', HistoryImportHelper::LEGACY_CATEGORY)->exists())->toBeTrue();

        // Rolling back run 2 never created the product, so it stays; run 1 was already rolled back.
        $this->artisan('pos:import-history', ['--rollback' => $run2])->assertSuccessful();
        expect(Product::query()->whereKey($sweet->id)->exists())->toBeTrue();
    });

    it('removes a product used by two runs when run 2 is rolled back before run 1', function () {
        $this->artisan('pos:import-history', ['file' => cmBasicFile($this), '--user' => $this->admin->id, '--create-missing' => true])
            ->assertSuccessful();
        $run1 = cmNewRunId($this);

        $second = createMissingWorkbook($this->tempDir, [cmOrder('N1', '2025-04-10 12:00', 20)], [
            ['N1', null, 'حلوى قديمة', 1, 20, 0, null, null],
        ]);
        $this->artisan('pos:import-history', ['file' => $second, '--user' => $this->admin->id])
            ->assertSuccessful();
        $run2 = cmNewRunId($this);

        $this->artisan('pos:import-history', ['--rollback' => $run2])->assertSuccessful();
        expect(Product::query()->where('name', 'حلوى قديمة')->exists())->toBeTrue();

        $this->artisan('pos:import-history', ['--rollback' => $run1])->assertSuccessful();
        expect(Product::query()->where('is_active', false)->count())->toBe(0)
            ->and(Category::query()->where('name', HistoryImportHelper::LEGACY_CATEGORY)->exists())->toBeFalse()
            ->and(Order::query()->count())->toBe(0);
    });

    it('queues only catalog documents (products, category) to sync_outbox on import with an active platform connection', function () {
        pairPlatform();
        $before = (int) DB::table('sync_outbox')->max('id');

        $this->artisan('pos:import-history', ['file' => cmBasicFile($this), '--user' => $this->admin->id, '--create-missing' => true])
            ->assertSuccessful();

        $docTypes = DB::table('sync_outbox')->where('id', '>', $before)->pluck('doc_type')->unique()->all();
        expect(array_diff($docTypes, ['product', 'category']))->toBe([]);
    });

    it('queues the catalog before the order range when pushing', function () {
        $this->artisan('pos:import-history', ['file' => cmBasicFile($this), '--user' => $this->admin->id, '--create-missing' => true])
            ->assertSuccessful();
        $runId = cmNewRunId($this);
        pairPlatform();

        $backfill = Mockery::mock(BackfillService::class);
        $backfill->shouldReceive('queueCatalog')->once()->ordered()->andReturn(2);
        $backfill->shouldReceive('queueRange')->once()->ordered()->andReturn(5);
        app()->instance(BackfillService::class, $backfill);

        $this->artisan('pos:import-history', ['--push' => $runId])->assertSuccessful();
    });
});
