<?php

namespace App\Services\HistoryImport;

use App\Enums\OrderBehavior;
use App\Orders\OrderTypeCatalog;
use Illuminate\Support\Facades\File;
use OpenSpout\Common\Entity\Cell\NumericCell;
use OpenSpout\Common\Entity\Cell\StringCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Common\Entity\Style\CellAlignment;
use OpenSpout\Common\Entity\Style\CellVerticalAlignment;
use OpenSpout\Common\Entity\Style\Color;
use OpenSpout\Common\Entity\Style\Style;
use OpenSpout\Writer\XLSX\Entity\SheetView;
use OpenSpout\Writer\XLSX\Writer as SpoutWriter;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DataValidation;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Alignment;
use PhpOffice\PhpSpreadsheet\Style\Fill;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Throwable;

final class ReportWriter
{
    public function __construct(
        private readonly OrderTypeCatalog $orderTypes,
    ) {}

    /**
     * @param  list<ImportError>  $errors
     */
    public function writeErrors(string $path, array $errors): void
    {
        // Streamed with OpenSpout: a large file can produce tens of thousands of
        // error rows, which PhpSpreadsheet would hold in memory cell by cell.
        File::ensureDirectoryExists(dirname($path));

        $writer = new SpoutWriter;
        $writer->openToFile($path);

        try {
            $sheet = $writer->getCurrentSheet();
            $sheet->setName('الأخطاء');
            $sheet->setSheetView((new SheetView)->setRightToLeft(true)->setFreezeRow(2));
            foreach ([20, 10, 26, 65] as $idx => $width) {
                $sheet->setColumnWidth($width, $idx + 1);
            }

            $headerStyle = (new Style)
                ->setFontBold()
                ->setFontSize(12)
                ->setFontColor(Color::WHITE)
                ->setBackgroundColor('C00000')
                ->setCellAlignment(CellAlignment::CENTER)
                ->setCellVerticalAlignment(CellVerticalAlignment::CENTER)
                ->setShouldWrapText();
            $writer->addRow(Row::fromValues(['الورقة', 'الصف', 'العمود', 'الرسالة'], $headerStyle)->setHeight(34));

            foreach ($errors as $error) {
                $writer->addRow(new Row([
                    new StringCell($error->sheet, null),
                    new NumericCell($error->row, null),
                    new StringCell($error->column, null),
                    new StringCell($error->message, null),
                ]));
            }
        } finally {
            $writer->close();
        }
    }

    /**
     * @param  list<array{old_name: string, line_count: int, sales_sum: float, suggestions: list<string>}>  $unmatched
     */
    public function writeUnmatchedProducts(string $path, array $unmatched): void
    {
        $spreadsheet = new Spreadsheet;
        $sheet = $spreadsheet->getActiveSheet();
        $sheet->setTitle('الأصناف غير المطابقة');
        $sheet->setRightToLeft(true);
        $sheet->freezePane('A2');

        $headers = ['الاسم في الملف', 'عدد السطور', 'إجمالي المبيعات', 'أقرب الأصناف في النظام', 'الصنف المطابق'];
        $colors = ['FFC00000', 'FF1F4E79', 'FF1F4E79', 'FF1F4E79', 'FFC00000'];
        $widths = [34, 14, 18, 48, 34];
        $this->writeHeaderRow($sheet, $headers, $colors, $widths);

        $rowIdx = 2;
        foreach ($unmatched as $entry) {
            $sheet->setCellValueExplicit("A{$rowIdx}", $entry['old_name'], DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("B{$rowIdx}", $entry['line_count'], DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit("C{$rowIdx}", $entry['sales_sum'], DataType::TYPE_NUMERIC);
            $sheet->setCellValueExplicit("D{$rowIdx}", implode(' | ', $entry['suggestions']), DataType::TYPE_STRING);
            $sheet->setCellValueExplicit("E{$rowIdx}", '', DataType::TYPE_STRING);
            $rowIdx++;
        }

        $this->saveSpreadsheet($spreadsheet, $path);
    }

    public function writeTemplate(string $path): void
    {
        $spreadsheet = new Spreadsheet;
        $spreadsheet->removeSheetByIndex(0);

        $this->buildInstructionsSheet($spreadsheet);
        $this->buildCustomersSheet($spreadsheet);
        $this->buildOrdersSheet($spreadsheet);
        $this->buildItemsSheet($spreadsheet);
        $this->buildMappingSheet($spreadsheet);

        $spreadsheet->setActiveSheetIndex(0);
        $this->saveSpreadsheet($spreadsheet, $path);
    }

    private function buildInstructionsSheet(Spreadsheet $spreadsheet): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle(HistoryImportHelper::SHEET_INSTRUCTIONS);
        $sheet->setRightToLeft(true);
        $sheet->getColumnDimension('A')->setWidth(110);

        $lines = [
            1 => ['text' => 'نموذج استيراد سجل النظام السابق', 'size' => 14, 'bold' => true, 'color' => 'FF1F4E79'],
            3 => ['text' => 'يحتوي هذا الملف على أربع أوراق: «العملاء» و«الطلبات» و«أصناف الطلبات» و«مطابقة الأصناف».'],
            4 => ['text' => 'الأعمدة ذات العنوان الأحمر والمعلّمة بنجمة (*) إلزامية، والأعمدة ذات العنوان الأزرق اختيارية.'],
            5 => ['text' => 'الصفوف الرمادية أمثلة توضيحية، يُرجى حذفها قبل إرسال الملف.'],
            7 => ['text' => 'القواعد العامة', 'size' => 12, 'bold' => true, 'color' => 'FF1F4E79'],
            8 => ['text' => '1. «رقم الطلب القديم» هو ما يربط الأوراق ببعضها، ويجب ألا يتكرر في ورقة «الطلبات».'],
            9 => ['text' => '2. لكل طلب صنف واحد على الأقل في ورقة «أصناف الطلبات».'],
            10 => ['text' => '3. التاريخ بصيغة سنة-شهر-يوم ساعة:دقيقة، مثل 2025-03-14 19:30، بتوقيت القاهرة، ويجب أن يكون قبل اليوم.'],
            11 => ['text' => '4. «الإجمالي» يساوي مجموع أسطر الأصناف − الخصم + الضريبة + الخدمة أو رسوم التوصيل، ويُقبل فرق لا يتجاوز جنيهًا واحدًا.'],
            12 => ['text' => '5. إجمالي السطر يُحسب تلقائيًا (الكمية × سعر الوحدة − خصم الصنف)، فلا داعي لكتابته.'],
            13 => ['text' => '6. المبالغ بالجنيه المصري، ويمكن كتابة الأرقام بالعربية أو الإنجليزية.'],
            14 => ['text' => '7. «نوع الطلب» يُكتب كما يظهر في نظامنا (صالة، تيك أواي، دليفري، ...). لا تُقبل طلبات الموقع الإلكتروني.'],
            15 => ['text' => '8. الطلبات الملغاة تُكتب حالتها «ملغى» وتُستورد دون مدفوعات.'],
            17 => ['text' => 'الأصناف', 'size' => 12, 'bold' => true, 'color' => 'FF1F4E79'],
            18 => ['text' => 'يجب أن يطابق كل صنف صنفًا موجودًا في نظامنا، بالباركود أو بالاسم.'],
            19 => ['text' => 'إذا اختلف اسم الصنف في النظام السابق عن اسمه عندنا، أضِف سطرًا في ورقة «مطابقة الأصناف» بدلًا من تعديل آلاف الأسطر.'],
            20 => ['text' => 'سنرسل إليكم بعد الفحص الأولي قائمة بالأسماء غير المطابقة مع أقرب الأسماء المقترحة.'],
            22 => ['text' => 'العملاء', 'size' => 12, 'bold' => true, 'color' => 'FF1F4E79'],
            23 => ['text' => 'رقم الهاتف هو مفتاح المطابقة؛ إذا كان العميل موجودًا عندنا بنفس الرقم فلن تُغيَّر بياناته.'],
            24 => ['text' => 'ورقة «العملاء» اختيارية، ويكفي كتابة هاتف العميل واسمه في ورقة «الطلبات».'],
        ];

        foreach ($lines as $row => $spec) {
            $sheet->setCellValue("A{$row}", $spec['text']);
            $font = $sheet->getStyle("A{$row}")->getFont();
            $font->setSize($spec['size'] ?? 11);
            $font->setBold($spec['bold'] ?? false);
            $font->getColor()->setARGB($spec['color'] ?? 'FF000000');
        }
    }

    private function buildCustomersSheet(Spreadsheet $spreadsheet): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle(HistoryImportHelper::SHEET_CUSTOMERS);
        $sheet->setRightToLeft(true);
        $sheet->freezePane('A2');

        $headers = ['رقم الهاتف *', 'الاسم *', 'العنوان', 'المنطقة', 'لديه واتساب'];
        $colors = ['FFC00000', 'FFC00000', 'FF1F4E79', 'FF1F4E79', 'FF1F4E79'];
        $widths = [18, 26, 40, 18, 14];
        $this->writeHeaderRow($sheet, $headers, $colors, $widths);

        $examples = [
            ['01001234567', 'أحمد محمود', '15 شارع التحرير', 'الدقي', 'نعم'],
            ['01112223334', 'سارة علي', null, 'مدينة نصر', 'لا'],
        ];
        $this->writeExampleRows($sheet, $examples, 5, ['A']);

        $sheet->getStyle('A2:A20000')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);
        $this->applyListValidation($sheet, 'E2:E20000', ['نعم', 'لا']);
    }

    private function buildOrdersSheet(Spreadsheet $spreadsheet): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle(HistoryImportHelper::SHEET_ORDERS);
        $sheet->setRightToLeft(true);
        $sheet->freezePane('A2');

        $headers = [
            'رقم الطلب القديم *',
            'تاريخ الطلب *',
            'نوع الطلب *',
            'الحالة',
            'رقم هاتف العميل',
            'اسم العميل',
            'الخصم',
            'الضريبة',
            'الخدمة أو رسوم التوصيل',
            'الإجمالي *',
            'طريقة الدفع',
            'ملاحظات',
        ];
        $colors = [
            'FFC00000', 'FFC00000', 'FFC00000', 'FF1F4E79',
            'FF1F4E79', 'FF1F4E79', 'FF1F4E79', 'FF1F4E79',
            'FF1F4E79', 'FFC00000', 'FF1F4E79', 'FF1F4E79',
        ];
        $widths = [16, 20, 14, 12, 18, 22, 10, 10, 16, 12, 14, 30];
        $this->writeHeaderRow($sheet, $headers, $colors, $widths);

        $examples = [
            [1001, '2025-03-14 19:30', 'دليفري', 'مكتمل', '01001234567', 'أحمد محمود', 0, 0, 20, 270, 'نقدي', null],
            [1002, '2025-03-14 20:05', 'صالة', 'ملغى', null, null, 0, 0, 0, 90, null, 'ألغاه العميل'],
        ];
        $this->writeExampleRows($sheet, $examples, 12, ['E']);

        $sheet->getStyle('B2:B20000')->getNumberFormat()->setFormatCode('yyyy-mm-dd hh:mm');
        $sheet->getStyle('E2:E20000')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);

        $orderTypeLabels = $this->nonWebOrderTypeLabels();
        $this->applyListValidation($sheet, 'C2:C20000', $orderTypeLabels);
        $this->applyListValidation($sheet, 'D2:D20000', ['مكتمل', 'ملغى']);
        $this->applyListValidation($sheet, 'K2:K20000', ['نقدي', 'بطاقة']);

        foreach (['G2:G20000', 'H2:H20000', 'I2:I20000', 'J2:J20000'] as $range) {
            $this->applyDecimalValidation($sheet, $range, DataValidation::OPERATOR_GREATERTHANOREQUAL);
        }
    }

    private function buildItemsSheet(Spreadsheet $spreadsheet): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle(HistoryImportHelper::SHEET_ITEMS);
        $sheet->setRightToLeft(true);
        $sheet->freezePane('A2');

        $headers = [
            'رقم الطلب القديم *',
            'باركود أو كود الصنف',
            'اسم الصنف *',
            'الكمية *',
            'سعر الوحدة *',
            'خصم الصنف',
            'تكلفة الوحدة',
            'ملاحظات',
        ];
        $colors = [
            'FFC00000', 'FF1F4E79', 'FFC00000', 'FFC00000',
            'FFC00000', 'FF1F4E79', 'FF1F4E79', 'FF1F4E79',
        ];
        $widths = [16, 20, 30, 10, 12, 12, 12, 30];
        $this->writeHeaderRow($sheet, $headers, $colors, $widths);

        $examples = [
            [1001, null, 'بيتزا مارجريتا وسط', 2, 100, 0, 45, 'بدون زيتون'],
            [1001, '6221234567890', 'مياه معدنية', 1, 50, 0, null, null],
            [1002, null, 'شاورما فراخ', 1, 90, 0, null, null],
        ];
        $this->writeExampleRows($sheet, $examples, 8, ['B']);

        $sheet->getStyle('B2:B20000')->getNumberFormat()->setFormatCode(NumberFormat::FORMAT_TEXT);

        $this->applyDecimalValidation($sheet, 'D2:D20000', DataValidation::OPERATOR_GREATERTHAN);
        foreach (['E2:E20000', 'F2:F20000', 'G2:G20000'] as $range) {
            $this->applyDecimalValidation($sheet, $range, DataValidation::OPERATOR_GREATERTHANOREQUAL);
        }
    }

    private function buildMappingSheet(Spreadsheet $spreadsheet): void
    {
        $sheet = $spreadsheet->createSheet();
        $sheet->setTitle(HistoryImportHelper::SHEET_MAPPING);
        $sheet->setRightToLeft(true);
        $sheet->freezePane('A2');

        $headers = ['الاسم في النظام السابق *', 'اسم الصنف أو باركوده في النظام *'];
        $colors = ['FFC00000', 'FFC00000'];
        $widths = [34, 34];
        $this->writeHeaderRow($sheet, $headers, $colors, $widths);

        $examples = [
            ['بيتزا مارجريتا M', 'بيتزا مارجريتا وسط'],
        ];
        $this->writeExampleRows($sheet, $examples, 2, []);
    }

    /**
     * @param  list<string>  $headers
     * @param  list<string>  $argbColors
     * @param  list<int|float>  $widths
     */
    private function writeHeaderRow(Worksheet $sheet, array $headers, array $argbColors, array $widths): void
    {
        $sheet->getRowDimension(1)->setRowHeight(34);

        foreach ($headers as $idx => $title) {
            $col = Coordinate::stringFromColumnIndex($idx + 1);
            $cell = "{$col}1";
            $sheet->setCellValue($cell, $title);
            $sheet->getColumnDimension($col)->setWidth($widths[$idx]);

            $style = $sheet->getStyle($cell);
            $style->getFill()->setFillType(Fill::FILL_SOLID)->getStartColor()->setARGB($argbColors[$idx]);
            $style->getFont()->setBold(true)->setSize(12)->getColor()->setARGB('FFFFFFFF');
            $style->getAlignment()
                ->setHorizontal(Alignment::HORIZONTAL_CENTER)
                ->setVertical(Alignment::VERTICAL_CENTER)
                ->setWrapText(true);
        }
    }

    /**
     * @param  list<list<mixed>>  $rows
     * @param  list<string>  $textCols
     */
    private function writeExampleRows(Worksheet $sheet, array $rows, int $colCount, array $textCols): void
    {
        $lastCol = Coordinate::stringFromColumnIndex($colCount);

        foreach ($rows as $offset => $rowValues) {
            $rowNum = 2 + $offset;
            foreach ($rowValues as $idx => $value) {
                if ($value === null) {
                    continue;
                }
                $col = Coordinate::stringFromColumnIndex($idx + 1);
                if (in_array($col, $textCols, true)) {
                    $sheet->setCellValueExplicit("{$col}{$rowNum}", (string) $value, DataType::TYPE_STRING);
                } else {
                    $sheet->setCellValue("{$col}{$rowNum}", $value);
                }
            }

            $sheet->getStyle("A{$rowNum}:{$lastCol}{$rowNum}")
                ->getFill()
                ->setFillType(Fill::FILL_SOLID)
                ->getStartColor()
                ->setARGB('FFF2F2F2');
        }
    }

    /**
     * @param  list<string>  $options
     */
    private function applyListValidation(Worksheet $sheet, string $sqref, array $options): void
    {
        if ($options === []) {
            return;
        }

        $firstCell = explode(':', $sqref)[0];
        $dv = $sheet->getCell($firstCell)->getDataValidation();
        $dv->setType(DataValidation::TYPE_LIST);
        $dv->setErrorStyle(DataValidation::STYLE_STOP);
        $dv->setAllowBlank(true);
        $dv->setShowInputMessage(false);
        $dv->setShowErrorMessage(true);
        $dv->setShowDropDown(true);
        $dv->setErrorTitle('قيمة غير صحيحة');
        $dv->setError('اختر قيمة من القائمة.');
        $dv->setFormula1('"'.implode(',', $options).'"');
        $dv->setSqref($sqref);
    }

    private function applyDecimalValidation(Worksheet $sheet, string $sqref, string $operator): void
    {
        $firstCell = explode(':', $sqref)[0];
        $dv = $sheet->getCell($firstCell)->getDataValidation();
        $dv->setType(DataValidation::TYPE_DECIMAL);
        $dv->setOperator($operator);
        $dv->setErrorStyle(DataValidation::STYLE_STOP);
        $dv->setAllowBlank(true);
        $dv->setShowInputMessage(false);
        $dv->setShowErrorMessage(true);
        $dv->setErrorTitle('رقم غير صحيح');
        $dv->setError('أدخل رقمًا موجبًا.');
        $dv->setFormula1('0');
        $dv->setSqref($sqref);
    }

    /**
     * @return list<string>
     */
    private function nonWebOrderTypeLabels(): array
    {
        try {
            $this->orderTypes->flush();
            $webCodes = array_flip($this->orderTypes->codesWithBehavior([
                OrderBehavior::WEB_DELIVERY,
                OrderBehavior::WEB_TAKEAWAY,
            ]));

            $labels = [];
            foreach ($this->orderTypes->all() as $row) {
                if (! isset($webCodes[$row->code]) && $row->behavior !== OrderBehavior::INSTANT) {
                    $labels[] = $row->label;
                }
            }

            if ($labels !== []) {
                return array_values(array_unique($labels));
            }
        } catch (Throwable) {
            // Fall back to default non-web labels when DB is not bootstrapped.
        }

        return ['صالة', 'تيك أواي', 'دليفري', 'شركات', 'طلبات'];
    }

    private function saveSpreadsheet(Spreadsheet $spreadsheet, string $path): void
    {
        File::ensureDirectoryExists(dirname($path));
        $writer = new Xlsx($spreadsheet);
        $writer->save($path);
    }
}
