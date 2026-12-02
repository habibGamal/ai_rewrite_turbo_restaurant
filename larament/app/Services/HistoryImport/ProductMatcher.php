<?php

namespace App\Services\HistoryImport;

use Illuminate\Support\Facades\DB;

final class ProductMatcher
{
    /** @var array<string, array{id: int, name: string, cost: float}> */
    private array $byBarcode = [];

    /** @var array<string, array{id: int, name: string, cost: float}> */
    private array $bySkuLower = [];

    /** @var array<string, array{id: int, name: string, cost: float}> */
    private array $byNormalizedName = [];

    /** @var list<array{id: int, name: string, normalized: string, cost: float}> */
    private array $catalog = [];

    /** @var array<string, array{id: int, name: string, cost: float}> */
    private array $mappingExact = [];

    /** @var array<string, array{id: int, name: string, cost: float}> */
    private array $mappingNormalized = [];

    /** @var array<string, array{old_name: string, line_count: int, sales_sum: float}> */
    private array $unmatched = [];

    private bool $loaded = false;

    public function loadCatalog(): void
    {
        if ($this->loaded) {
            return;
        }

        $products = DB::table('products')
            ->orderBy('id')
            ->get(['id', 'name', 'barcode', 'sku', 'cost']);

        $productsById = [];

        foreach ($products as $row) {
            $product = [
                'id' => (int) $row->id,
                'name' => (string) $row->name,
                'cost' => (float) $row->cost,
            ];
            $productsById[$product['id']] = $product;

            $normalized = HistoryImportHelper::normalizeArabic($product['name']);
            if ($normalized !== '' && ! isset($this->byNormalizedName[$normalized])) {
                $this->byNormalizedName[$normalized] = $product;
            }

            $this->catalog[] = [
                'id' => $product['id'],
                'name' => $product['name'],
                'normalized' => $normalized,
                'cost' => $product['cost'],
            ];

            $barcode = HistoryImportHelper::scalarToString($row->barcode);
            if ($barcode !== null && ! isset($this->byBarcode[$barcode])) {
                $this->byBarcode[$barcode] = $product;
            }

            $sku = HistoryImportHelper::scalarToString($row->sku);
            if ($sku !== null) {
                if (! isset($this->byBarcode[$sku])) {
                    $this->byBarcode[$sku] = $product;
                }
                $skuLower = mb_strtolower($sku, 'UTF-8');
                if (! isset($this->bySkuLower[$skuLower])) {
                    $this->bySkuLower[$skuLower] = $product;
                }
            }
        }

        $extraBarcodes = DB::table('product_barcodes')
            ->orderBy('id')
            ->get(['product_id', 'barcode']);

        foreach ($extraBarcodes as $row) {
            $productId = (int) $row->product_id;
            $barcode = HistoryImportHelper::scalarToString($row->barcode);
            if ($barcode !== null && isset($productsById[$productId])) {
                $this->byBarcode[$barcode] = $productsById[$productId];
            }
        }

        $this->loaded = true;
    }

    /**
     * Load and validate rows from «مطابقة الأصناف».
     *
     * @param  iterable<int, array{row: int, old_name: mixed, system_target: mixed}>  $mappingRows
     * @return list<ImportError>
     */
    public function loadMappings(iterable $mappingRows): array
    {
        $this->loadCatalog();
        $this->mappingExact = [];
        $this->mappingNormalized = [];
        $errors = [];

        foreach ($mappingRows as $row) {
            $rowNum = $row['row'];
            $oldName = HistoryImportHelper::scalarToString($row['old_name']);
            $target = HistoryImportHelper::scalarToString($row['system_target']);

            if ($oldName === null) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_MAPPING,
                    $rowNum,
                    'الاسم في النظام السابق',
                    'حقل «الاسم في النظام السابق» مطلوب.',
                );
            }

            if ($target === null) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_MAPPING,
                    $rowNum,
                    'اسم الصنف أو باركوده في النظام',
                    'حقل «اسم الصنف أو باركوده في النظام» مطلوب.',
                );
            }

            if ($oldName === null || $target === null) {
                continue;
            }

            $product = $this->resolveByCode($target) ?? $this->resolveByName($target);

            if ($product === null) {
                $errors[] = new ImportError(
                    HistoryImportHelper::SHEET_MAPPING,
                    $rowNum,
                    'اسم الصنف أو باركوده في النظام',
                    "الصنف أو الباركود «{$target}» غير موجود في النظام.",
                );

                continue;
            }

            if (! isset($this->mappingExact[$oldName])) {
                $this->mappingExact[$oldName] = $product;
            }

            $normOld = HistoryImportHelper::normalizeArabic($oldName);
            if ($normOld !== '' && ! isset($this->mappingNormalized[$normOld])) {
                $this->mappingNormalized[$normOld] = $product;
            }
        }

        return $errors;
    }

    public function resetUnmatched(): void
    {
        $this->unmatched = [];
    }

    /**
     * Resolve item row: barcode/code -> mapping sheet -> normalized product name.
     *
     * @return array{id: int, name: string, cost: float}|null
     */
    public function matchItem(?string $barcode, ?string $productName, float $lineTotal = 0.0): ?array
    {
        $this->loadCatalog();

        if ($barcode !== null) {
            $found = $this->resolveByCode($barcode);
            if ($found !== null) {
                return $found;
            }
        }

        if ($productName !== null) {
            if (isset($this->mappingExact[$productName])) {
                return $this->mappingExact[$productName];
            }

            $normName = HistoryImportHelper::normalizeArabic($productName);
            if ($normName !== '' && isset($this->mappingNormalized[$normName])) {
                return $this->mappingNormalized[$normName];
            }

            $foundByName = $this->resolveByName($productName);
            if ($foundByName !== null) {
                return $foundByName;
            }

            $key = $normName !== '' ? $normName : $productName;
            if (! isset($this->unmatched[$key])) {
                $this->unmatched[$key] = [
                    'old_name' => $productName,
                    'line_count' => 0,
                    'sales_sum' => 0.0,
                ];
            }

            $this->unmatched[$key]['line_count']++;
            $this->unmatched[$key]['sales_sum'] += $lineTotal;
        }

        return null;
    }

    /**
     * @return list<array{old_name: string, line_count: int, sales_sum: float, suggestions: list<string>}>
     */
    public function unmatchedReport(): array
    {
        $report = [];

        foreach ($this->unmatched as $entry) {
            $report[] = [
                'old_name' => $entry['old_name'],
                'line_count' => $entry['line_count'],
                'sales_sum' => round($entry['sales_sum'], 2),
                'suggestions' => $this->closestNames($entry['old_name'], 3),
            ];
        }

        usort($report, fn (array $a, array $b): int => $b['line_count'] <=> $a['line_count']);

        return $report;
    }

    /**
     * @return list<string>
     */
    public function closestNames(string $name, int $limit = 3): array
    {
        $this->loadCatalog();
        $target = HistoryImportHelper::normalizeArabic($name);

        if ($target === '' || $this->catalog === []) {
            return [];
        }

        $scored = [];
        foreach ($this->catalog as $item) {
            similar_text($target, $item['normalized'], $percent);
            $scored[] = [
                'name' => $item['name'],
                'score' => $percent,
            ];
        }

        usort($scored, fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return array_map(
            fn (array $item): string => $item['name'],
            array_slice($scored, 0, $limit),
        );
    }

    /**
     * @return array{id: int, name: string, cost: float}|null
     */
    private function resolveByCode(string $code): ?array
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }

        if (isset($this->byBarcode[$code])) {
            return $this->byBarcode[$code];
        }

        $lower = mb_strtolower($code, 'UTF-8');

        return $this->bySkuLower[$lower] ?? null;
    }

    /**
     * @return array{id: int, name: string, cost: float}|null
     */
    private function resolveByName(string $name): ?array
    {
        $norm = HistoryImportHelper::normalizeArabic($name);
        if ($norm === '') {
            return null;
        }

        return $this->byNormalizedName[$norm] ?? null;
    }
}
