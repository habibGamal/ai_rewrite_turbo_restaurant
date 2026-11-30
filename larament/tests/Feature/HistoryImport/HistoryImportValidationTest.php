<?php

use App\Enums\OrderBehavior;
use App\Models\Category;
use App\Models\OrderTypeRow;
use App\Models\Product;
use App\Models\ProductBarcode;
use App\Models\Shift;
use App\Models\User;
use App\Services\HistoryImport\HistoryImportHelper;
use Carbon\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

function buildImportWorkbook(string $dir, array $sheets): string
{
    File::ensureDirectoryExists($dir);
    $path = $dir.DIRECTORY_SEPARATOR.'import-'.uniqid().'.xlsx';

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

function validBaseSheets(): array
{
    return [
        HistoryImportHelper::SHEET_CUSTOMERS => [
            ['رقم الهاتف *', 'الاسم *', 'العنوان', 'المنطقة', 'لديه واتساب'],
            ['01001234567', 'أحمد محمود', '15 شارع التحرير', 'الدقي', 'نعم'],
        ],
        HistoryImportHelper::SHEET_ORDERS => [
            ['رقم الطلب القديم *', 'تاريخ الطلب *', 'نوع الطلب *', 'الحالة', 'رقم هاتف العميل', 'اسم العميل', 'الخصم', 'الضريبة', 'الخدمة أو رسوم التوصيل', 'الإجمالي *', 'طريقة الدفع', 'ملاحظات'],
            ['1001', '2025-03-14 19:30', 'دليفري', 'مكتمل', '01001234567', 'أحمد محمود', 0, 0, 20, 220, 'نقدي', 'طلب قديم'],
        ],
        HistoryImportHelper::SHEET_ITEMS => [
            ['رقم الطلب القديم *', 'باركود أو كود الصنف', 'اسم الصنف *', 'الكمية *', 'سعر الوحدة *', 'خصم الصنف', 'تكلفة الوحدة', 'ملاحظات'],
            ['1001', null, 'بيتزا مارجريتا', 2, 100, 0, 40, 'بدون زيتون'],
        ],
        HistoryImportHelper::SHEET_MAPPING => [
            ['الاسم في النظام السابق *', 'اسم الصنف أو باركوده في النظام *'],
        ],
    ];
}

describe('pos:import-history validation and matching', function () {
    beforeEach(function () {
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'history_import_val_'.uniqid();
        File::ensureDirectoryExists($this->tempDir);

        $this->admin = User::factory()->admin()->create();
        $this->category = Category::factory()->create(['name' => 'مأكولات']);
        $this->pizza = Product::factory()->create([
            'category_id' => $this->category->id,
            'name' => 'بيتزا مارجريتا',
            'price' => 100,
            'cost' => 40,
            'barcode' => '1111111111111',
            'sku' => 'PIZ-MARG',
            'is_active' => true,
        ]);
    });

    afterEach(function () {
        File::deleteDirectory($this->tempDir);
    });

    it('rejects duplicate old order numbers in the orders sheet', function () {
        $sheets = validBaseSheets();
        $sheets[HistoryImportHelper::SHEET_ORDERS][] = [
            '1001', '2025-03-14 20:00', 'صالة', 'مكتمل', null, null, 0, 0, 0, 100, 'نقدي', null,
        ];

        $file = buildImportWorkbook($this->tempDir, $sheets);

        $this->artisan('pos:import-history', ['file' => $file, '--dry-run' => true])
            ->expectsOutputToContain('مكرر')
            ->assertFailed();

        $errorsPath = $this->tempDir.DIRECTORY_SEPARATOR.'errors.xlsx';
        expect(is_file($errorsPath))->toBeTrue()
            ->and(DB::table('orders')->count())->toBe(0)
            ->and(DB::table('shifts')->count())->toBe(0)
            ->and(DB::table('customers')->count())->toBe(0);

        $errorRows = IOFactory::load($errorsPath)->getActiveSheet()->toArray();
        expect($errorRows[0])->toBe(['الورقة', 'الصف', 'العمود', 'الرسالة'])
            ->and($errorRows[1][0])->toBe(HistoryImportHelper::SHEET_ORDERS)
            ->and((int) $errorRows[1][1])->toBe(3)
            ->and($errorRows[1][2])->toBe('رقم الطلب القديم')
            ->and($errorRows[1][3])->toContain('مكرر');

        // Normal import (without --dry-run) must also refuse on validation errors and write nothing.
        $this->artisan('pos:import-history', ['file' => $file, '--user' => $this->admin->id])
            ->assertFailed();

        expect(DB::table('orders')->count())->toBe(0)
            ->and(DB::table('shifts')->count())->toBe(0)
            ->and(DB::table('order_items')->count())->toBe(0)
            ->and(DB::table('payments')->count())->toBe(0)
            ->and(DB::table('customers')->count())->toBe(0);
    });

    it('rejects invalid order date format', function () {
        $sheets = validBaseSheets();
        $sheets[HistoryImportHelper::SHEET_ORDERS][1][1] = '14/03/2025';

        $file = buildImportWorkbook($this->tempDir, $sheets);

        $this->artisan('pos:import-history', ['file' => $file, '--dry-run' => true])
            ->expectsOutputToContain('تاريخ الطلب غير صالح')
            ->assertFailed();
    });

    it('rejects today and future order dates', function () {
        $today = Carbon::today('Africa/Cairo')->format('Y-m-d').' 10:00';
        $tomorrow = Carbon::tomorrow('Africa/Cairo')->format('Y-m-d').' 10:00';

        $sheets = validBaseSheets();
        $sheets[HistoryImportHelper::SHEET_ORDERS][1][1] = $today;
        $sheets[HistoryImportHelper::SHEET_ORDERS][] = [
            '1002', $tomorrow, 'صالة', 'مكتمل', null, null, 0, 0, 0, 100, 'نقدي', null,
        ];
        $sheets[HistoryImportHelper::SHEET_ITEMS][] = [
            '1002', null, 'بيتزا مارجريتا', 1, 100, 0, null, null,
        ];

        $file = buildImportWorkbook($this->tempDir, $sheets);

        $this->artisan('pos:import-history', ['file' => $file, '--dry-run' => true])
            ->expectsOutputToContain('تاريخ الطلب يجب أن يكون قبل اليوم')
            ->assertFailed();
    });

    it('accepts Excel serial dates before today', function () {
        $sheets = validBaseSheets();
        $sheets[HistoryImportHelper::SHEET_ORDERS][1][1] = ExcelDate::PHPToExcel(new DateTime('2025-03-14 19:30:00'));

        $file = buildImportWorkbook($this->tempDir, $sheets);

        $this->artisan('pos:import-history', ['file' => $file, '--dry-run' => true])
            ->expectsOutputToContain('2025-03-14')
            ->assertSuccessful();
    });

    it('rejects unknown order types and web order types', function () {
        $sheets = validBaseSheets();
        $sheets[HistoryImportHelper::SHEET_ORDERS][1][2] = 'نوع وهمي';
        $sheets[HistoryImportHelper::SHEET_ORDERS][] = [
            '1002', '2025-03-14 20:00', 'اونلاين دليفري', 'مكتمل', null, null, 0, 0, 0, 100, 'نقدي', null,
        ];
        $sheets[HistoryImportHelper::SHEET_ORDERS][] = [
            '1003', '2025-03-14 20:05', 'اونلاين تيك أواي', 'مكتمل', null, null, 0, 0, 0, 100, 'نقدي', null,
        ];
        $sheets[HistoryImportHelper::SHEET_ITEMS][] = ['1002', null, 'بيتزا مارجريتا', 1, 100, 0, null, null];
        $sheets[HistoryImportHelper::SHEET_ITEMS][] = ['1003', null, 'بيتزا مارجريتا', 1, 100, 0, null, null];

        // Also test a custom web behavior order type.
        OrderTypeRow::query()->create([
            'code' => 'custom_web',
            'label' => 'متجر إلكتروني',
            'color' => 'info',
            'icon' => 'heroicon-o-globe-alt',
            'is_active' => true,
            'is_system' => false,
            'behavior' => OrderBehavior::WEB_DELIVERY,
        ]);
        $sheets[HistoryImportHelper::SHEET_ORDERS][] = [
            '1004', '2025-03-14 20:10', 'متجر إلكتروني', 'مكتمل', null, null, 0, 0, 0, 100, 'نقدي', null,
        ];
        $sheets[HistoryImportHelper::SHEET_ITEMS][] = ['1004', null, 'بيتزا مارجريتا', 1, 100, 0, null, null];

        $file = buildImportWorkbook($this->tempDir, $sheets);

        $this->artisan('pos:import-history', ['file' => $file, '--dry-run' => true])
            ->expectsOutputToContain('نوع الطلب «نوع وهمي» غير موجود')
            ->expectsOutputToContain('لا يُسمح باستيراد طلبات الموقع الإلكتروني')
            ->assertFailed();
    });

    it('rejects invalid order status and invalid payment method', function () {
        $sheets = validBaseSheets();
        $sheets[HistoryImportHelper::SHEET_ORDERS][1][3] = 'قيد التحضير';
        $sheets[HistoryImportHelper::SHEET_ORDERS][1][10] = 'شيك';

        $file = buildImportWorkbook($this->tempDir, $sheets);

        $this->artisan('pos:import-history', ['file' => $file, '--dry-run' => true])
            ->expectsOutputToContain('حالة الطلب يجب أن تكون «مكتمل» أو «ملغى»')
            ->expectsOutputToContain('طريقة الدفع يجب أن تكون «نقدي» أو «بطاقة»')
            ->assertFailed();
    });

    it('rejects negative order discount, tax, service, or mismatched total beyond 1 EGP', function () {
        $sheets = validBaseSheets();
        $sheets[HistoryImportHelper::SHEET_ORDERS][1][6] = -5; // discount
        $sheets[HistoryImportHelper::SHEET_ORDERS][1][7] = -1; // tax
        $sheets[HistoryImportHelper::SHEET_ORDERS][1][8] = -2; // service
        $sheets[HistoryImportHelper::SHEET_ORDERS][] = [
            '1002', '2025-03-14 20:00', 'صالة', 'مكتمل', null, null, 0, 0, 0, 105, 'نقدي', null, // 105 vs 100 -> diff 5 > 1
        ];
        $sheets[HistoryImportHelper::SHEET_ITEMS][] = ['1002', null, 'بيتزا مارجريتا', 1, 100, 0, null, null];

        $file = buildImportWorkbook($this->tempDir, $sheets);

        $exitCode = Artisan::call('pos:import-history', ['file' => $file, '--dry-run' => true]);
        $output = Artisan::output();

        expect($exitCode)->not->toBe(0)
            ->and($output)->toContain('الخصم')
            ->and($output)->toContain('الضريبة')
            ->and($output)->toContain('الخدمة أو رسوم التوصيل')
            ->and($output)->toContain('ضمن هامش جنيه واحد');
    });

    it('accepts order total within 1 EGP rounding tolerance', function () {
        $sheets = validBaseSheets();
        $sheets[HistoryImportHelper::SHEET_ORDERS][1][9] = 220.75; // 200 + 20 = 220, diff 0.75 <= 1

        $file = buildImportWorkbook($this->tempDir, $sheets);

        $this->artisan('pos:import-history', ['file' => $file, '--dry-run' => true])
            ->assertSuccessful();
    });

    it('rejects orders without any item lines', function () {
        $sheets = validBaseSheets();
        $sheets[HistoryImportHelper::SHEET_ORDERS][] = [
            '1002', '2025-03-14 20:00', 'صالة', 'مكتمل', null, null, 0, 0, 0, 100, 'نقدي', null,
        ];

        $file = buildImportWorkbook($this->tempDir, $sheets);

        $this->artisan('pos:import-history', ['file' => $file, '--dry-run' => true])
            ->expectsOutputToContain('لا يحتوي على أي أصناف')
            ->assertFailed();
    });

    it('rejects item rows referencing a missing order number', function () {
        $sheets = validBaseSheets();
        $sheets[HistoryImportHelper::SHEET_ITEMS][] = [
            '9999', null, 'بيتزا مارجريتا', 1, 100, 0, null, null,
        ];

        $file = buildImportWorkbook($this->tempDir, $sheets);

        $this->artisan('pos:import-history', ['file' => $file, '--dry-run' => true])
            ->expectsOutputToContain('رقم الطلب القديم «9999» غير موجود')
            ->assertFailed();
    });

    it('rejects non-positive quantity and negative item price, discount, or cost', function () {
        $sheets = validBaseSheets();
        $sheets[HistoryImportHelper::SHEET_ITEMS][1][3] = 0;   // qty <= 0
        $sheets[HistoryImportHelper::SHEET_ITEMS][1][4] = -10; // price < 0
        $sheets[HistoryImportHelper::SHEET_ITEMS][1][5] = -5;  // item_discount < 0
        $sheets[HistoryImportHelper::SHEET_ITEMS][1][6] = -1;  // cost < 0

        $file = buildImportWorkbook($this->tempDir, $sheets);

        $this->artisan('pos:import-history', ['file' => $file, '--dry-run' => true])
            ->expectsOutputToContain('الكمية يجب أن تكون رقمًا أكبر من صفر')
            ->expectsOutputToContain('سعر الوحدة يجب أن يكون رقمًا أكبر من أو يساوي صفر')
            ->expectsOutputToContain('خصم الصنف')
            ->expectsOutputToContain('تكلفة الوحدة')
            ->assertFailed();
    });

    it('rejects invalid customer phone length, long name, and invalid whatsapp value', function () {
        $sheets = validBaseSheets();
        $sheets[HistoryImportHelper::SHEET_CUSTOMERS][1][0] = '12345'; // < 7 digits
        $sheets[HistoryImportHelper::SHEET_CUSTOMERS][1][1] = str_repeat('أ', 256);
        $sheets[HistoryImportHelper::SHEET_CUSTOMERS][1][4] = 'ربما';
        $sheets[HistoryImportHelper::SHEET_ORDERS][1][4] = '999'; // invalid phone on order

        $file = buildImportWorkbook($this->tempDir, $sheets);

        $this->artisan('pos:import-history', ['file' => $file, '--dry-run' => true])
            ->expectsOutputToContain('رقم الهاتف غير صالح')
            ->expectsOutputToContain('255')
            ->expectsOutputToContain('لديه واتساب')
            ->expectsOutputToContain('رقم هاتف العميل غير صالح')
            ->assertFailed();
    });

    it('requires customer name when order phone belongs to a new customer missing from customers sheet', function () {
        $sheets = validBaseSheets();
        $sheets[HistoryImportHelper::SHEET_CUSTOMERS] = [
            ['رقم الهاتف *', 'الاسم *', 'العنوان', 'المنطقة', 'لديه واتساب'],
        ];
        $sheets[HistoryImportHelper::SHEET_ORDERS][1][4] = '01234567890';
        $sheets[HistoryImportHelper::SHEET_ORDERS][1][5] = null;

        $file = buildImportWorkbook($this->tempDir, $sheets);

        $this->artisan('pos:import-history', ['file' => $file, '--dry-run' => true])
            ->expectsOutputToContain('اسم العميل مطلوب للعميل الجديد')
            ->assertFailed();
    });

    it('blocks import on unmatched products, suggests 3 closest names, and writes unmatched-products.xlsx', function () {
        Product::factory()->create(['category_id' => $this->category->id, 'name' => 'بيتزا بيبروني']);
        Product::factory()->create(['category_id' => $this->category->id, 'name' => 'بيتزا سوبريم']);
        Product::factory()->create(['category_id' => $this->category->id, 'name' => 'عصير برتقال']);

        $sheets = validBaseSheets();
        $sheets[HistoryImportHelper::SHEET_ITEMS][1][2] = 'بيتزا مارجريتا قديمة';

        $file = buildImportWorkbook($this->tempDir, $sheets);

        $exitCode = Artisan::call('pos:import-history', ['file' => $file, '--dry-run' => true]);
        $output = Artisan::output();

        expect($exitCode)->not->toBe(0)
            ->and($output)->toContain('بيتزا مارجريتا قديمة')
            ->and($output)->toContain('أقرب الأصناف: بيتزا مارجريتا');

        $unmatchedPath = $this->tempDir.DIRECTORY_SEPARATOR.'unmatched-products.xlsx';
        expect(is_file($unmatchedPath))->toBeTrue();

        $spreadsheet = IOFactory::load($unmatchedPath);
        $rows = $spreadsheet->getActiveSheet()->toArray();
        expect($rows[0])->toBe(['الاسم في الملف', 'عدد السطور', 'إجمالي المبيعات', 'أقرب الأصناف في النظام', 'الصنف المطابق'])
            ->and($rows[1][0])->toBe('بيتزا مارجريتا قديمة')
            ->and((int) $rows[1][1])->toBe(1)
            ->and((float) $rows[1][2])->toBe(200.0)
            ->and($rows[1][3])->toContain('بيتزا مارجريتا');

        // Refuses actual import as well.
        $this->artisan('pos:import-history', ['file' => $file, '--user' => $this->admin->id])
            ->assertFailed();

        expect(DB::table('orders')->count())->toBe(0);
    });

    it('resolves products by barcode, extra product_barcodes, sku, mapping sheet, Arabic normalization, and inactive products', function () {
        $inactive = Product::factory()->create([
            'category_id' => $this->category->id,
            'name' => 'مشروب قديم أبيض',
            'price' => 25,
            'cost' => 10,
            'is_active' => false,
        ]);

        $extraBarcodeProduct = Product::factory()->create([
            'category_id' => $this->category->id,
            'name' => 'مياه معدنية',
            'price' => 15,
            'cost' => 5,
        ]);
        ProductBarcode::query()->create([
            'product_id' => $extraBarcodeProduct->id,
            'barcode' => '6220000000999',
            'pack_quantity' => 1,
            'is_primary' => false,
        ]);

        $sheets = validBaseSheets();
        // Order 1001 items:
        // 1. barcode from products.barcode (1111111111111) with mismatched name
        // 2. extra barcode from product_barcodes (6220000000999)
        // 3. SKU (PIZ-MARG)
        // 4. Mapping sheet target
        // 5. Arabic normalized inactive product (ا instead of أ, ه instead of ة, tatweel/tashkeel)
        $sheets[HistoryImportHelper::SHEET_ITEMS] = [
            ['رقم الطلب القديم *', 'باركود أو كود الصنف', 'اسم الصنف *', 'الكمية *', 'سعر الوحدة *', 'خصم الصنف', 'تكلفة الوحدة', 'ملاحظات'],
            ['1001', '1111111111111', 'اسم غير مهم', 1, 100, 0, null, null],
            ['1001', '6220000000999', 'مياه اسم قديم', 1, 15, 0, null, null],
            ['1001', 'PIZ-MARG', 'بيتزا كود', 1, 100, 0, null, null],
            ['1001', null, 'بيتزا M قديمة', 1, 100, 0, null, null],
            ['1001', null, 'مَشْرُوب قـديم ابيض', 1, 25, 0, null, null],
        ];
        $sheets[HistoryImportHelper::SHEET_MAPPING] = [
            ['الاسم في النظام السابق *', 'اسم الصنف أو باركوده في النظام *'],
            ['بيتزا M قديمة', 'بيتزا مارجريتا'],
        ];
        $sheets[HistoryImportHelper::SHEET_ORDERS][1][8] = 0; // service = 0
        $sheets[HistoryImportHelper::SHEET_ORDERS][1][9] = 340; // 100 + 15 + 100 + 100 + 25 = 340

        $file = buildImportWorkbook($this->tempDir, $sheets);

        $this->artisan('pos:import-history', ['file' => $file, '--dry-run' => true])
            ->assertSuccessful();
    });

    it('rejects mapping rows whose target product does not exist', function () {
        $sheets = validBaseSheets();
        $sheets[HistoryImportHelper::SHEET_MAPPING][] = ['قديم', 'غير موجود بالمرة'];

        $file = buildImportWorkbook($this->tempDir, $sheets);

        $this->artisan('pos:import-history', ['file' => $file, '--dry-run' => true])
            ->expectsOutputToContain('غير موجود في النظام')
            ->assertFailed();
    });

    it('ignores trailing star and whitespace on headers, skips empty rows, converts Arabic digits, and warns on live shifts', function () {
        Shift::factory()->create([
            'user_id' => $this->admin->id,
            'start_at' => '2025-03-14 08:00:00',
            'end_at' => '2025-03-14 16:00:00',
            'business_date' => '2025-03-14',
            'closed' => true,
        ]);

        $sheets = [
            HistoryImportHelper::SHEET_ORDERS => [
                ['  رقم الطلب القديم  ', 'تاريخ الطلب * ', 'نوع الطلب*', 'الحالة', 'رقم هاتف العميل', 'اسم العميل', 'الخصم', 'الضريبة', 'الخدمة أو رسوم التوصيل', 'الإجمالي *', 'طريقة الدفع', 'ملاحظات'],
                ['١٠٠١', '٢٠٢٥-٠٣-١٤ ١٩:٣٠', 'دليفري', 'مكتمل', '٠١٠٠١٢٣٤٥٦٧', 'أحمد محمود', '٠', '٠', '٢٠', '٢٢٠', 'نقدي', null],
                [null, null, null, null, null, null, null, null, null, null, null, null],
            ],
            HistoryImportHelper::SHEET_ITEMS => [
                ['رقم الطلب القديم', 'باركود أو كود الصنف', 'اسم الصنف ', 'الكمية *', 'سعر الوحدة *', 'خصم الصنف', 'تكلفة الوحدة', 'ملاحظات'],
                [null, null, null, null, null, null, null, null],
                ['١٠٠١', null, 'بيتزا مارجريتا', '٢', '١٠٠', '٠', '٤٠', null],
            ],
        ];

        $file = buildImportWorkbook($this->tempDir, $sheets);

        // Pre-seed stale reports next to the file to verify clean runs delete them.
        $errorsPath = $this->tempDir.DIRECTORY_SEPARATOR.'errors.xlsx';
        $unmatchedPath = $this->tempDir.DIRECTORY_SEPARATOR.'unmatched-products.xlsx';
        file_put_contents($errorsPath, 'stale');
        file_put_contents($unmatchedPath, 'stale');

        $this->artisan('pos:import-history', ['file' => $file, '--dry-run' => true])
            ->expectsOutputToContain('ورديات حية')
            ->expectsOutputToContain('2025-03-14')
            ->expectsOutputToContain('2025-03')
            ->assertSuccessful();

        expect(is_file($errorsPath))->toBeFalse()
            ->and(is_file($unmatchedPath))->toBeFalse();
    });
});
