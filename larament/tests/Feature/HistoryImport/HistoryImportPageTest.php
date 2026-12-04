<?php

use App\Enums\HistoryImportAction;
use App\Enums\HistoryImportStatus;
use App\Filament\Pages\HistoryImport;
use App\Jobs\RunHistoryImport;
use App\Models\Category;
use App\Models\HistoryImportRun;
use App\Models\Order;
use App\Models\Product;
use App\Models\Shift;
use App\Models\User;
use App\Services\HistoryImport\HistoryImportHelper;
use Filament\Actions\Testing\TestAction;
use Illuminate\Http\UploadedFile;
use Illuminate\Queue\MaxAttemptsExceededException;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

use function Pest\Laravel\actingAs;
use function Pest\Laravel\get;
use function Pest\Livewire\livewire;

/**
 * @param  list<array<int, mixed>>  $orderRows
 * @param  list<array<int, mixed>>  $itemRows
 */
function historyPageWorkbook(array $orderRows, array $itemRows): string
{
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

    $path = sys_get_temp_dir().DIRECTORY_SEPARATOR.'history-page-'.uniqid().'.xlsx';
    (new Xlsx($spreadsheet))->save($path);

    return $path;
}

function storedHistoryUpload(string $source): string
{
    $relative = 'history-import/uploads/'.uniqid().'.xlsx';
    Storage::disk('local')->put($relative, (string) file_get_contents($source));
    @unlink($source);

    return $relative;
}

beforeEach(function () {
    Storage::fake('local');
    $this->runLogDir = HistoryImportHelper::runLogDirectory();
    $this->beforeLogs = glob($this->runLogDir.DIRECTORY_SEPARATOR.'*.json') ?: [];

    $this->admin = User::factory()->admin()->create();
    $category = Category::factory()->create(['name' => 'مشويات']);
    Product::factory()->create(['category_id' => $category->id, 'name' => 'كباب مشوي', 'price' => 150, 'cost' => 70, 'barcode' => '2000000000011']);
});

afterEach(function () {
    $afterLogs = glob($this->runLogDir.DIRECTORY_SEPARATOR.'*.json') ?: [];
    foreach (array_diff($afterLogs, $this->beforeLogs) as $newLog) {
        @unlink($newLog);
    }
});

it('is forbidden and hidden for the customer admin', function () {
    actingAs($this->admin);

    get(HistoryImport::getUrl())->assertForbidden();
    expect(HistoryImport::shouldRegisterNavigation())->toBeFalse();
});

it('opens for the vendor', function () {
    actingAs(User::factory()->vendor()->create());

    get(HistoryImport::getUrl())->assertSuccessful()->assertSee('استيراد سجل الطلبات القديم');
    expect(HistoryImport::shouldRegisterNavigation())->toBeTrue();
});

it('queues a dry run from an uploaded file with the chosen options', function () {
    Queue::fake();
    actingAs(User::factory()->vendor()->create());

    $upload = UploadedFile::fake()->createWithContent('old.xlsx', (string) file_get_contents(historyPageWorkbook(
        [['A1', '2025-02-10 12:00', 'صالة', 'مكتمل', null, null, 0, 0, 0, 150, 'نقدي', null]],
        [['A1', '2000000000011', 'كباب مشوي', 1, 150, 0, 70, null]],
    )));

    livewire(HistoryImport::class)
        ->fillForm(['file' => $upload, 'create_missing' => true, 'user_id' => $this->admin->id])
        ->callAction('dryRun')
        ->assertNotified();

    $run = HistoryImportRun::query()->sole();
    expect($run->action)->toBe(HistoryImportAction::DRY_RUN)
        ->and($run->status)->toBe(HistoryImportStatus::QUEUED)
        ->and($run->original_name)->toBe('old.xlsx')
        ->and($run->options)->toBe(['create_missing' => true, 'user_id' => $this->admin->id])
        ->and(Storage::disk('local')->exists((string) $run->file_path))->toBeTrue();

    Queue::assertPushed(RunHistoryImport::class, fn (RunHistoryImport $job): bool => $job->runId === $run->id);
});

it('refuses a new run while one is queued', function () {
    Queue::fake();
    $vendor = User::factory()->vendor()->create();
    actingAs($vendor);
    HistoryImportRun::query()->create(['action' => HistoryImportAction::DRY_RUN, 'status' => HistoryImportStatus::QUEUED, 'created_by' => $vendor->id]);

    livewire(HistoryImport::class)->call('startForRun', HistoryImportAction::ROLLBACK, 'whatever');

    expect(HistoryImportRun::query()->count())->toBe(1);
    Queue::assertNothingPushed();
});

it('runs a dry run job, records the summary and writes no data', function () {
    $file = storedHistoryUpload(historyPageWorkbook(
        [
            ['A1', '2025-02-10 12:00', 'صالة', 'مكتمل', null, null, 0, 0, 0, 150, 'نقدي', null],
            ['A2', '2025-02-10 13:00', 'صالة', 'مكتمل', null, null, 0, 0, 0, 20, 'نقدي', null],
        ],
        [
            ['A1', '2000000000011', 'كباب مشوي', 1, 150, 0, 70, null],
            ['A2', null, 'صنف قديم غير موجود', 1, 20, 0, 5, null],
        ],
    ));
    $run = HistoryImportRun::query()->create(['action' => HistoryImportAction::DRY_RUN, 'status' => HistoryImportStatus::QUEUED, 'file_path' => $file, 'original_name' => 'old.xlsx', 'options' => ['create_missing' => false]]);

    RunHistoryImport::dispatchSync($run->id);

    $run->refresh();
    expect($run->status)->toBe(HistoryImportStatus::SUCCEEDED)
        ->and($run->summary['total_orders'])->toBe(2)
        ->and($run->summary['unmatched_count'])->toBe(1)
        ->and($run->summary['blocking'])->toBeTrue()
        ->and($run->unmatched_report_path)->not->toBeNull()
        ->and(Storage::disk('local')->exists((string) $run->unmatched_report_path))->toBeTrue()
        ->and($run->finished_at)->not->toBeNull()
        ->and(Order::query()->count())->toBe(0);
});

it('imports, then rolls back through queued runs', function () {
    $vendor = User::factory()->vendor()->create();
    actingAs($vendor);

    $file = storedHistoryUpload(historyPageWorkbook(
        [
            ['A1', '2025-02-10 12:00', 'صالة', 'مكتمل', null, null, 0, 0, 0, 150, 'نقدي', null],
            ['A2', '2025-02-11 12:00', 'صالة', 'مكتمل', null, null, 0, 0, 0, 300, 'نقدي', null],
        ],
        [
            ['A1', '2000000000011', 'كباب مشوي', 1, 150, 0, 70, null],
            ['A2', '2000000000011', 'كباب مشوي', 2, 150, 0, 70, null],
        ],
    ));
    $dryRun = HistoryImportRun::query()->create(['action' => HistoryImportAction::DRY_RUN, 'status' => HistoryImportStatus::QUEUED, 'file_path' => $file, 'original_name' => 'old.xlsx', 'options' => ['create_missing' => false, 'user_id' => $this->admin->id]]);
    RunHistoryImport::dispatchSync($dryRun->id);
    expect($dryRun->refresh()->summary['blocking'])->toBeFalse();

    // Queue runs synchronously in tests.
    livewire(HistoryImport::class)
        ->callTableAction('importChecked', $dryRun)
        ->assertNotified();

    $import = HistoryImportRun::query()->where('action', HistoryImportAction::IMPORT->value)->sole();
    expect($import->status)->toBe(HistoryImportStatus::SUCCEEDED)
        ->and($import->progress_total)->toBe(2)
        ->and($import->progress_current)->toBe(2)
        ->and($import->result['counts']['orders'])->toBe(2)
        ->and($import->import_run_id)->not->toBeNull()
        ->and(Order::query()->count())->toBe(2)
        ->and(Shift::query()->where('user_id', $this->admin->id)->count())->toBe(2)
        ->and(Storage::disk('local')->exists($file))->toBeFalse();

    $page = livewire(HistoryImport::class);
    expect($page->instance()->runLogOptions(forPush: false))->toHaveKey($import->import_run_id);

    $page->callAction('rollbackRun', ['run' => $import->import_run_id])->assertNotified();

    $rollback = HistoryImportRun::query()->where('action', HistoryImportAction::ROLLBACK->value)->sole();
    expect($rollback->status)->toBe(HistoryImportStatus::SUCCEEDED)
        ->and($rollback->result['deleted_orders'])->toBe(2)
        ->and(Order::query()->count())->toBe(0)
        ->and($page->instance()->runLogOptions(forPush: false))->not->toHaveKey($import->import_run_id);
});

it('fails an import with blocking issues without writing', function () {
    $file = storedHistoryUpload(historyPageWorkbook(
        [['A1', '2025-02-10 12:00', 'صالة', 'مكتمل', null, null, 0, 0, 0, 20, 'نقدي', null]],
        [['A1', null, 'صنف قديم غير موجود', 1, 20, 0, 5, null]],
    ));
    $run = HistoryImportRun::query()->create(['action' => HistoryImportAction::IMPORT, 'status' => HistoryImportStatus::QUEUED, 'file_path' => $file, 'options' => ['create_missing' => false]]);

    RunHistoryImport::dispatchSync($run->id);

    expect($run->refresh()->status)->toBe(HistoryImportStatus::FAILED)
        ->and($run->message)->toContain('رُفض الاستيراد')
        ->and(Order::query()->count())->toBe(0);
});

it('skips a cancelled run and cancels a queued one from the table', function () {
    $vendor = User::factory()->vendor()->create();
    actingAs($vendor);
    $run = HistoryImportRun::query()->create(['action' => HistoryImportAction::DRY_RUN, 'status' => HistoryImportStatus::QUEUED, 'file_path' => 'missing.xlsx']);

    livewire(HistoryImport::class)->callTableAction('cancel', $run);
    expect($run->refresh()->status)->toBe(HistoryImportStatus::CANCELLED);

    RunHistoryImport::dispatchSync($run->id);
    expect($run->refresh()->status)->toBe(HistoryImportStatus::CANCELLED);
});

it('leaves a still running row alone when a second pick-up fails on max attempts', function () {
    $run = HistoryImportRun::query()->create(['action' => HistoryImportAction::IMPORT, 'status' => HistoryImportStatus::RUNNING, 'heartbeat_at' => now()]);

    (new RunHistoryImport($run->id))->failed(new MaxAttemptsExceededException('again'));
    expect($run->refresh()->status)->toBe(HistoryImportStatus::RUNNING);

    $run->forceFill(['heartbeat_at' => now()->subHour()])->save();
    (new RunHistoryImport($run->id))->failed(new MaxAttemptsExceededException('again'));
    expect($run->refresh()->status)->toBe(HistoryImportStatus::FAILED);
});

it('shows a run summary in the details modal and downloads the template', function () {
    actingAs(User::factory()->vendor()->create());
    $run = HistoryImportRun::query()->create([
        'action' => HistoryImportAction::DRY_RUN,
        'status' => HistoryImportStatus::SUCCEEDED,
        'original_name' => 'old.xlsx',
        'message' => 'الفحص التجريبي ناجح',
        'summary' => [
            'total_orders' => 7, 'skipped_orders' => 0, 'total_items' => 9, 'new_customers' => 0, 'matched_customers' => 0,
            'date_from' => '2025-01-01', 'date_to' => '2025-01-02', 'sales_per_month' => ['2025-01' => ['orders' => 7, 'sales' => 700]],
            'live_shift_dates' => [], 'errors_count' => 1, 'errors' => [['sheet' => 'الطلبات', 'row' => 3, 'column' => 'الإجمالي', 'message' => 'قيمة غير صالحة']],
            'unmatched_count' => 0, 'unmatched' => [], 'create_missing' => false, 'blocking' => true,
        ],
    ]);

    livewire(HistoryImport::class)
        ->mountAction(TestAction::make('details')->table($run))
        ->assertActionMounted(TestAction::make('details')->table($run));

    $html = view('filament.pages.partials.history-import-run', ['run' => $run])->render();
    expect($html)->toContain('إجمالي الطلبات في الملف: 7')
        ->toContain('قيمة غير صالحة')
        ->toContain('2025-01');

    livewire(HistoryImport::class)
        ->callAction('downloadTemplate')
        ->assertFileDownloaded('history-import-template.xlsx');
});
