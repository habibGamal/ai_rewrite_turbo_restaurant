<?php

namespace App\Services\HistoryImport;

use Maatwebsite\Excel\Concerns\SkipsUnknownSheets;
use Maatwebsite\Excel\Concerns\WithEvents;
use Maatwebsite\Excel\Concerns\WithMultipleSheets;
use Maatwebsite\Excel\Events\BeforeSheet;
use Maatwebsite\Excel\Facades\Excel;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

final class Reader
{
    /**
     * @var array<string, array{required: list<string>, columns: array<string, string>}>
     */
    private const SHEET_SCHEMAS = [
        HistoryImportHelper::SHEET_CUSTOMERS => [
            'required' => ['رقم الهاتف', 'الاسم'],
            'columns' => [
                'رقم الهاتف' => 'phone',
                'الاسم' => 'name',
                'العنوان' => 'address',
                'المنطقة' => 'region',
                'لديه واتساب' => 'has_whatsapp',
            ],
        ],
        HistoryImportHelper::SHEET_ORDERS => [
            'required' => ['رقم الطلب القديم', 'تاريخ الطلب', 'نوع الطلب', 'الإجمالي'],
            'columns' => [
                'رقم الطلب القديم' => 'old_number',
                'تاريخ الطلب' => 'date',
                'نوع الطلب' => 'type_label',
                'الحالة' => 'status_label',
                'رقم هاتف العميل' => 'customer_phone',
                'اسم العميل' => 'customer_name',
                'الخصم' => 'discount',
                'الضريبة' => 'tax',
                'الخدمة أو رسوم التوصيل' => 'service',
                'الإجمالي' => 'total',
                'طريقة الدفع' => 'payment_method',
                'ملاحظات' => 'notes',
            ],
        ],
        HistoryImportHelper::SHEET_ITEMS => [
            'required' => ['رقم الطلب القديم', 'اسم الصنف', 'الكمية', 'سعر الوحدة'],
            'columns' => [
                'رقم الطلب القديم' => 'old_order_number',
                'باركود أو كود الصنف' => 'barcode',
                'اسم الصنف' => 'product_name',
                'الكمية' => 'quantity',
                'سعر الوحدة' => 'price',
                'خصم الصنف' => 'item_discount',
                'تكلفة الوحدة' => 'cost',
                'ملاحظات' => 'notes',
            ],
        ],
        HistoryImportHelper::SHEET_MAPPING => [
            'required' => ['الاسم في النظام السابق', 'اسم الصنف أو باركوده في النظام'],
            'columns' => [
                'الاسم في النظام السابق' => 'old_name',
                'اسم الصنف أو باركوده في النظام' => 'system_target',
            ],
        ],
    ];

    public function read(string $filePath): WorkbookData
    {
        $import = new class implements SkipsUnknownSheets, WithMultipleSheets
        {
            /** @var array<string, list<array<string, mixed>>> */
            public array $parsed = [
                HistoryImportHelper::SHEET_CUSTOMERS => [],
                HistoryImportHelper::SHEET_ORDERS => [],
                HistoryImportHelper::SHEET_ITEMS => [],
                HistoryImportHelper::SHEET_MAPPING => [],
            ];

            /** @var array<string, bool> */
            public array $foundSheets = [];

            /** @var list<ImportError> */
            public array $structureErrors = [];

            /**
             * @return array<string, object>
             */
            public function sheets(): array
            {
                $sheets = [];
                foreach ([
                    HistoryImportHelper::SHEET_CUSTOMERS,
                    HistoryImportHelper::SHEET_ORDERS,
                    HistoryImportHelper::SHEET_ITEMS,
                    HistoryImportHelper::SHEET_MAPPING,
                ] as $sheetName) {
                    $sheets[$sheetName] = $this->makeSheetReader($sheetName);
                }

                return $sheets;
            }

            public function onUnknownSheet($sheetName): void
            {
                // Handled after import completes so required vs optional sheets are checked consistently.
            }

            private function makeSheetReader(string $sheetName): object
            {
                $onLoaded = function (Worksheet $worksheet) use ($sheetName): void {
                    $this->foundSheets[$sheetName] = true;
                    $this->parsed[$sheetName] = Reader::extractSheet(
                        $worksheet,
                        $sheetName,
                        $this->structureErrors,
                    );
                };

                return new class($onLoaded) implements WithEvents
                {
                    /**
                     * @param  \Closure(Worksheet): void  $onLoaded
                     */
                    public function __construct(
                        private readonly \Closure $onLoaded,
                    ) {}

                    /**
                     * @return array<class-string, callable>
                     */
                    public function registerEvents(): array
                    {
                        return [
                            BeforeSheet::class => function (BeforeSheet $event): void {
                                ($this->onLoaded)($event->sheet->getDelegate());
                            },
                        ];
                    }
                };
            }
        };

        Excel::import($import, $filePath);

        $structureErrors = $import->structureErrors;

        foreach ([HistoryImportHelper::SHEET_ORDERS, HistoryImportHelper::SHEET_ITEMS] as $requiredSheet) {
            if (! isset($import->foundSheets[$requiredSheet])) {
                $structureErrors[] = new ImportError(
                    $requiredSheet,
                    1,
                    '-',
                    "الورقة المطلوبة «{$requiredSheet}» غير موجودة في الملف.",
                );
            }
        }

        /** @var list<array{row: int, phone: mixed, name: mixed, address: mixed, region: mixed, has_whatsapp: mixed}> $customers */
        $customers = $import->parsed[HistoryImportHelper::SHEET_CUSTOMERS];
        /** @var list<array{row: int, old_number: mixed, date: mixed, type_label: mixed, status_label: mixed, customer_phone: mixed, customer_name: mixed, discount: mixed, tax: mixed, service: mixed, total: mixed, payment_method: mixed, notes: mixed}> $orders */
        $orders = $import->parsed[HistoryImportHelper::SHEET_ORDERS];
        /** @var list<array{row: int, old_order_number: mixed, barcode: mixed, product_name: mixed, quantity: mixed, price: mixed, item_discount: mixed, cost: mixed, notes: mixed}> $items */
        $items = $import->parsed[HistoryImportHelper::SHEET_ITEMS];
        /** @var list<array{row: int, old_name: mixed, system_target: mixed}> $mappings */
        $mappings = $import->parsed[HistoryImportHelper::SHEET_MAPPING];

        return new WorkbookData(
            customers: $customers,
            orders: $orders,
            items: $items,
            mappings: $mappings,
            structureErrors: $structureErrors,
        );
    }

    /**
     * @param  list<ImportError>  $structureErrors
     * @return list<array<string, mixed>>
     */
    public static function extractSheet(Worksheet $worksheet, string $sheetName, array &$structureErrors): array
    {
        $schema = self::SHEET_SCHEMAS[$sheetName];
        $columnMap = [];
        $hasHeaderRow = false;

        foreach ($worksheet->getRowIterator(1, 1) as $headerRow) {
            $cellIterator = $headerRow->getCellIterator();
            $cellIterator->setIterateOnlyExistingCells(true);

            foreach ($cellIterator as $colLetter => $cell) {
                $rawHeader = self::cellValue($cell);
                $headerStr = HistoryImportHelper::scalarToString($rawHeader);
                if ($headerStr === null) {
                    continue;
                }

                $hasHeaderRow = true;
                $normalized = HistoryImportHelper::normalizeHeader($headerStr);
                if (isset($schema['columns'][$normalized])) {
                    $columnMap[$colLetter] = $schema['columns'][$normalized];
                }
            }
        }

        $isOptionalSheet = in_array($sheetName, [HistoryImportHelper::SHEET_CUSTOMERS, HistoryImportHelper::SHEET_MAPPING], true);

        if (! $hasHeaderRow) {
            if (! $isOptionalSheet) {
                $structureErrors[] = new ImportError(
                    $sheetName,
                    1,
                    '-',
                    "صف العناوين في ورقة «{$sheetName}» فارغ.",
                );
            }

            return [];
        }

        $presentFields = array_flip($columnMap);
        $missingRequired = false;
        foreach ($schema['required'] as $requiredHeader) {
            $fieldKey = $schema['columns'][$requiredHeader];
            if (! isset($presentFields[$fieldKey])) {
                $missingRequired = true;
                $structureErrors[] = new ImportError(
                    $sheetName,
                    1,
                    $requiredHeader,
                    "العمود الإلزامي «{$requiredHeader}» غير موجود في ورقة «{$sheetName}».",
                );
            }
        }

        if ($missingRequired && $columnMap === []) {
            return [];
        }

        $rows = [];
        $defaultRow = ['row' => 0];
        foreach ($schema['columns'] as $fieldKey) {
            $defaultRow[$fieldKey] = null;
        }

        if ($worksheet->getHighestRow() >= 2) {
            foreach ($worksheet->getRowIterator(2) as $row) {
                $rowIndex = $row->getRowIndex();
                $cellIterator = $row->getCellIterator();
                $cellIterator->setIterateOnlyExistingCells(true);

                $record = $defaultRow;
                $record['row'] = $rowIndex;
                $hasAnyValue = false;

                foreach ($cellIterator as $colLetter => $cell) {
                    if (! isset($columnMap[$colLetter])) {
                        continue;
                    }

                    $val = self::cellValue($cell);
                    if ($val !== null && trim((string) (is_scalar($val) ? $val : '')) !== '') {
                        $hasAnyValue = true;
                    }

                    $record[$columnMap[$colLetter]] = $val;
                }

                if ($hasAnyValue) {
                    $rows[] = $record;
                }
            }
        }

        return $rows;
    }

    private static function cellValue(Cell $cell): mixed
    {
        $val = $cell->getDataType() === DataType::TYPE_FORMULA
            ? $cell->getCalculatedValue()
            : $cell->getValue();

        if ($val instanceof RichText) {
            return $val->getPlainText();
        }

        return $val;
    }
}
