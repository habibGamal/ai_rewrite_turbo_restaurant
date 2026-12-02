<?php

use App\Models\Category;
use App\Models\Product;
use App\Services\HistoryImport\HistoryImportHelper;
use App\Services\HistoryImport\Reader;
use Illuminate\Support\Facades\File;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer as SpoutWriter;
use PhpOffice\PhpSpreadsheet\IOFactory;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;

const STREAM_ORDER_HEADERS = ['رقم الطلب القديم *', 'تاريخ الطلب *', 'نوع الطلب *', 'الحالة', 'رقم هاتف العميل', 'اسم العميل', 'الخصم', 'الضريبة', 'الخدمة أو رسوم التوصيل', 'الإجمالي *', 'طريقة الدفع', 'ملاحظات'];
const STREAM_ITEM_HEADERS = ['رقم الطلب القديم *', 'باركود أو كود الصنف', 'اسم الصنف *', 'الكمية *', 'سعر الوحدة *', 'خصم الصنف', 'تكلفة الوحدة', 'ملاحظات'];

describe('pos:import-history streaming reader', function () {
    beforeEach(function () {
        $this->tempDir = sys_get_temp_dir().DIRECTORY_SEPARATOR.'history_import_stream_'.uniqid();
        File::ensureDirectoryExists($this->tempDir);

        Product::factory()->create([
            'category_id' => Category::factory()->create()->id,
            'name' => 'بيتزا مارجريتا',
            'price' => 100,
            'cost' => 40,
            'is_active' => true,
        ]);
    });

    afterEach(function () {
        File::deleteDirectory($this->tempDir);
    });

    it('keeps real sheet row numbers across blank rows and reads date-formatted cells as Excel serials', function () {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->removeSheetByIndex(0);

        $orders = $spreadsheet->createSheet();
        $orders->setTitle(HistoryImportHelper::SHEET_ORDERS);
        $orders->fromArray(STREAM_ORDER_HEADERS, null, 'A1');
        $serial = ExcelDate::PHPToExcel(new DateTime('2025-03-14 19:30:00'));
        $orders->fromArray(['1001', $serial, 'صالة', 'مكتمل', null, null, 0, 0, 0, 200, 'نقدي', null], null, 'A2');
        $orders->getStyle('B2')->getNumberFormat()->setFormatCode('yyyy-mm-dd hh:mm');
        // Row 3 left blank on purpose; row 4 has a bad date.
        $orders->fromArray(['1002', 'not-a-date', 'صالة', 'مكتمل', null, null, 0, 0, 0, 100, 'نقدي', null], null, 'A4');
        $orders->setCellValue('C2', '="صا"&"لة"');

        $items = $spreadsheet->createSheet();
        $items->setTitle(HistoryImportHelper::SHEET_ITEMS);
        $items->fromArray(STREAM_ITEM_HEADERS, null, 'A1');
        $items->fromArray(['1001', null, 'بيتزا مارجريتا', 2, 100, 0, 40, null], null, 'A2');
        $items->fromArray(['1002', null, 'بيتزا مارجريتا', 1, 100, 0, 40, null], null, 'A3');

        $path = $this->tempDir.DIRECTORY_SEPARATOR.'dates.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        $data = app(Reader::class)->read($path);
        $orderRows = iterator_to_array($data->orders, false);
        $itemRows = iterator_to_array($data->items, false);

        expect($data->structureErrors)->toBe([])
            ->and($orderRows)->toHaveCount(2)
            ->and($orderRows[0]['row'])->toBe(2)
            ->and($orderRows[0]['date'])->toEqualWithDelta($serial, 0.00001)
            ->and($orderRows[0]['type_label'])->toBe('صالة')
            ->and($orderRows[1]['row'])->toBe(4)
            ->and($itemRows[1]['row'])->toBe(3);

        $this->artisan('pos:import-history', ['file' => $path, '--dry-run' => true])->assertFailed();

        $errorRows = IOFactory::load($this->tempDir.DIRECTORY_SEPARATOR.'errors.xlsx')->getActiveSheet()->toArray();
        expect($errorRows)->toHaveCount(2)
            ->and((int) $errorRows[1][1])->toBe(4)
            ->and($errorRows[1][2])->toBe('تاريخ الطلب');
    });

    it('reports a missing header row and missing required columns', function () {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->removeSheetByIndex(0);
        $orders = $spreadsheet->createSheet();
        $orders->setTitle(HistoryImportHelper::SHEET_ORDERS);
        $orders->setCellValue('A2', 'بيانات بدون عناوين');
        $items = $spreadsheet->createSheet();
        $items->setTitle(HistoryImportHelper::SHEET_ITEMS);
        $items->fromArray(['رقم الطلب القديم', 'اسم الصنف'], null, 'A1');

        $path = $this->tempDir.DIRECTORY_SEPARATOR.'headers.xlsx';
        (new Xlsx($spreadsheet))->save($path);

        $messages = array_map(fn ($e) => $e->message, app(Reader::class)->read($path)->structureErrors);

        expect($messages)->toContain('صف العناوين في ورقة «الطلبات» فارغ.')
            ->and($messages)->toContain('العمود الإلزامي «الكمية» غير موجود في ورقة «أصناف الطلبات».')
            ->and($messages)->toContain('العمود الإلزامي «سعر الوحدة» غير موجود في ورقة «أصناف الطلبات».');
    });

    it('dry-runs a file written by a streaming writer with long item notes', function () {
        $path = $this->tempDir.DIRECTORY_SEPARATOR.'large.xlsx';
        $writer = new SpoutWriter;
        $writer->openToFile($path);
        $writer->getCurrentSheet()->setName(HistoryImportHelper::SHEET_ORDERS);
        $writer->addRow(Row::fromValues(STREAM_ORDER_HEADERS));
        $orderCount = 3000;
        for ($i = 1; $i <= $orderCount; $i++) {
            $writer->addRow(Row::fromValues([(string) $i, '2025-03-14 19:30', 'صالة', 'مكتمل', '', '', 0, 0, 0, 200, 'نقدي', '']));
        }
        $writer->addNewSheetAndMakeItCurrent()->setName(HistoryImportHelper::SHEET_ITEMS);
        $writer->addRow(Row::fromValues(STREAM_ITEM_HEADERS));
        $padding = str_repeat('ملاحظة طويلة ', 60);
        for ($i = 1; $i <= $orderCount; $i++) {
            $writer->addRow(Row::fromValues([(string) $i, '', 'بيتزا مارجريتا', 2, 100, 0, 40, $padding]));
        }
        $writer->close();

        $this->artisan('pos:import-history', ['file' => $path, '--dry-run' => true])
            ->assertSuccessful();
    });
});
