<?php

namespace App\Services\HistoryImport;

use DateInterval;
use DateTimeInterface;
use OpenSpout\Common\Entity\Cell;
use OpenSpout\Common\Entity\Cell\ErrorCell;
use OpenSpout\Common\Entity\Cell\FormulaCell;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Reader\XLSX\Options;
use OpenSpout\Reader\XLSX\Reader as XlsxReader;
use PhpOffice\PhpSpreadsheet\Shared\Date as ExcelDate;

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
        // The file is streamed row by row with OpenSpout instead of loading every
        // cell into memory. This first pass only reads each sheet's header row;
        // the rows themselves are read lazily when the validator iterates them.
        $columnMaps = [];
        $structureErrors = [];

        $reader = self::open($filePath);
        try {
            foreach ($reader->getSheetIterator() as $sheet) {
                $sheetName = $sheet->getName();
                if (! isset(self::SHEET_SCHEMAS[$sheetName]) || array_key_exists($sheetName, $columnMaps)) {
                    continue;
                }

                $columnMaps[$sheetName] = self::readHeader($sheet->getRowIterator(), $sheetName, $structureErrors);
            }
        } finally {
            $reader->close();
        }

        foreach ([HistoryImportHelper::SHEET_ORDERS, HistoryImportHelper::SHEET_ITEMS] as $requiredSheet) {
            if (! array_key_exists($requiredSheet, $columnMaps)) {
                $structureErrors[] = new ImportError(
                    $requiredSheet,
                    1,
                    '-',
                    "الورقة المطلوبة «{$requiredSheet}» غير موجودة في الملف.",
                );
            }
        }

        $stream = fn (string $sheetName): iterable => self::stream($filePath, $sheetName, $columnMaps[$sheetName] ?? null);

        /** @var iterable<int, array{row: int, phone: mixed, name: mixed, address: mixed, region: mixed, has_whatsapp: mixed}> $customers */
        $customers = $stream(HistoryImportHelper::SHEET_CUSTOMERS);
        /** @var iterable<int, array{row: int, old_number: mixed, date: mixed, type_label: mixed, status_label: mixed, customer_phone: mixed, customer_name: mixed, discount: mixed, tax: mixed, service: mixed, total: mixed, payment_method: mixed, notes: mixed}> $orders */
        $orders = $stream(HistoryImportHelper::SHEET_ORDERS);
        /** @var iterable<int, array{row: int, old_order_number: mixed, barcode: mixed, product_name: mixed, quantity: mixed, price: mixed, item_discount: mixed, cost: mixed, notes: mixed}> $items */
        $items = $stream(HistoryImportHelper::SHEET_ITEMS);
        /** @var iterable<int, array{row: int, old_name: mixed, system_target: mixed}> $mappings */
        $mappings = $stream(HistoryImportHelper::SHEET_MAPPING);

        return new WorkbookData(
            customers: $customers,
            orders: $orders,
            items: $items,
            mappings: $mappings,
            structureErrors: $structureErrors,
        );
    }

    private static function open(string $filePath): XlsxReader
    {
        $options = new Options;
        // Keeps the iterator key equal to the real sheet row number, so errors
        // point at the right row even when the sheet has blank rows.
        $options->SHOULD_PRESERVE_EMPTY_ROWS = true;
        $reader = new XlsxReader($options);
        $reader->open($filePath);

        return $reader;
    }

    /**
     * Re-iterable stream of a sheet's data rows. Each iteration reopens the file,
     * so only one row is held in memory at a time.
     *
     * @param  array<int, string>|null  $columnMap  null when the sheet is missing or unreadable
     * @return iterable<int, array<string, mixed>>
     */
    private static function stream(string $filePath, string $sheetName, ?array $columnMap): iterable
    {
        if ($columnMap === null) {
            return [];
        }

        return new class($filePath, $sheetName, $columnMap) implements \IteratorAggregate
        {
            /**
             * @param  array<int, string>  $columnMap
             */
            public function __construct(
                private readonly string $filePath,
                private readonly string $sheetName,
                private readonly array $columnMap,
            ) {}

            /**
             * @return \Generator<int, array<string, mixed>>
             */
            public function getIterator(): \Generator
            {
                $reader = Reader::openForStreaming($this->filePath);
                try {
                    foreach ($reader->getSheetIterator() as $sheet) {
                        if ($sheet->getName() === $this->sheetName) {
                            yield from Reader::dataRows($sheet->getRowIterator(), $this->sheetName, $this->columnMap);

                            return;
                        }
                    }
                } finally {
                    $reader->close();
                }
            }
        };
    }

    /**
     * @internal used by the sheet stream
     */
    public static function openForStreaming(string $filePath): XlsxReader
    {
        return self::open($filePath);
    }

    /**
     * Reads row 1 and returns the column index => field key map, or null when the
     * sheet's rows must not be read (empty header row, or no recognised column
     * while required ones are missing).
     *
     * @param  iterable<int, Row>  $rowIterator  keyed by the 1-based sheet row number
     * @param  list<ImportError>  $structureErrors
     * @return array<int, string>|null
     */
    private static function readHeader(iterable $rowIterator, string $sheetName, array &$structureErrors): ?array
    {
        $schema = self::SHEET_SCHEMAS[$sheetName];
        $columnMap = [];
        $hasHeaderRow = false;

        foreach ($rowIterator as $rowIndex => $row) {
            if ($rowIndex === 1) {
                foreach ($row->getCells() as $colIndex => $cell) {
                    $headerStr = HistoryImportHelper::scalarToString(self::cellValue($cell));
                    if ($headerStr === null) {
                        continue;
                    }

                    $hasHeaderRow = true;
                    $normalized = HistoryImportHelper::normalizeHeader($headerStr);
                    if (isset($schema['columns'][$normalized])) {
                        $columnMap[$colIndex] = $schema['columns'][$normalized];
                    }
                }
            }

            break;
        }

        if (! $hasHeaderRow) {
            $isOptionalSheet = in_array($sheetName, [HistoryImportHelper::SHEET_CUSTOMERS, HistoryImportHelper::SHEET_MAPPING], true);
            if (! $isOptionalSheet) {
                $structureErrors[] = new ImportError(
                    $sheetName,
                    1,
                    '-',
                    "صف العناوين في ورقة «{$sheetName}» فارغ.",
                );
            }

            return null;
        }

        return self::checkRequiredColumns($schema, $columnMap, $sheetName, $structureErrors) ? $columnMap : null;
    }

    /**
     * Yields one record per non-empty data row (row 2 onwards).
     *
     * @internal used by the sheet stream
     *
     * @param  iterable<int, Row>  $rowIterator  keyed by the 1-based sheet row number
     * @param  array<int, string>  $columnMap
     * @return \Generator<int, array<string, mixed>>
     */
    public static function dataRows(iterable $rowIterator, string $sheetName, array $columnMap): \Generator
    {
        $defaultRow = ['row' => 0];
        foreach (self::SHEET_SCHEMAS[$sheetName]['columns'] as $fieldKey) {
            $defaultRow[$fieldKey] = null;
        }

        foreach ($rowIterator as $rowIndex => $row) {
            if ($rowIndex < 2) {
                continue;
            }

            $record = $defaultRow;
            $record['row'] = (int) $rowIndex;
            $hasAnyValue = false;

            foreach ($columnMap as $colIndex => $fieldKey) {
                $cell = $row->getCellAtIndex($colIndex);
                if ($cell === null) {
                    continue;
                }

                $val = self::cellValue($cell);
                if ($val !== null && trim((string) (is_scalar($val) ? $val : '')) !== '') {
                    $hasAnyValue = true;
                }

                $record[$fieldKey] = $val;
            }

            if ($hasAnyValue) {
                yield $record;
            }
        }
    }

    /**
     * Adds an error per missing required column. Returns false when the sheet has
     * no recognised column at all, so its rows are not read.
     *
     * @param  array{required: list<string>, columns: array<string, string>}  $schema
     * @param  array<int, string>  $columnMap
     * @param  list<ImportError>  $structureErrors
     */
    private static function checkRequiredColumns(array $schema, array $columnMap, string $sheetName, array &$structureErrors): bool
    {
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

        return ! ($missingRequired && $columnMap === []);
    }

    /**
     * Returns the cell value the way PhpSpreadsheet did: dates and times as Excel
     * serial numbers, formulas as their cached result, empty cells as null.
     */
    private static function cellValue(Cell $cell): mixed
    {
        $val = $cell instanceof FormulaCell ? $cell->getComputedValue() : $cell->getValue();

        if ($cell instanceof ErrorCell) {
            return null;
        }

        if ($val instanceof DateTimeInterface) {
            return ExcelDate::PHPToExcel($val);
        }

        if ($val instanceof DateInterval) {
            $seconds = ($val->days !== false ? $val->days : $val->d) * 86400 + $val->h * 3600 + $val->i * 60 + $val->s + $val->f;

            return ($val->invert === 1 ? -1 : 1) * $seconds / 86400;
        }

        if ($val === '') {
            return null;
        }

        return $val;
    }
}
