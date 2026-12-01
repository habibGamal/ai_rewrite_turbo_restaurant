<?php

namespace App\Services\ImportStrategies;

use App\Services\OutsourceProductImportService;
use Exception;
use Illuminate\Http\UploadedFile;

class OutsourceProductImportStrategy extends AbstractImportStrategy
{
    public const KEY = 'outsource_products';

    protected OutsourceProductImportService $service;

    protected ?int $sellerId = null;

    public function __construct(?OutsourceProductImportService $service = null)
    {
        $this->service = $service ?? new OutsourceProductImportService;
    }

    public function setSellerId(?int $sellerId): static
    {
        $this->sellerId = $sellerId;

        return $this;
    }

    public function getKey(): string
    {
        return self::KEY;
    }

    public function getLabel(): string
    {
        return 'أصناف البائعين الخارجيين (Outsource)';
    }

    public function getDescription(): string
    {
        return 'استيراد وتحديث أصناف البائعين الخارجيين (Outsource) مع ربطها ببائع محدد أو اكتشافه من الملف.';
    }

    public function supports(UploadedFile|string $file): bool
    {
        try {
            $filePath = $this->resolveFilePath($file);

            if ($this->isJsonFile($filePath)) {
                $data = $this->readJson($filePath);
                if (! is_array($data)) {
                    return false;
                }

                if (($data['import_type'] ?? null) === $this->getKey()) {
                    return true;
                }

                return isset($data['products'])
                    && is_array($data['products'])
                    && (isset($data['seller']) || isset($data['seller_name']));
            }

            $spreadsheet = $this->loadSpreadsheet($filePath);
            $sheet = $spreadsheet->getActiveSheet();
            $extracted = $this->extractWorksheetData($sheet);
            $headers = $extracted['headers'];

            $sellerAliases = ['seller', 'seller_name', 'البائع', 'اسم البائع'];
            $nameAliases = ['name', 'product_name', 'أسم المنتج', 'اسم المنتج', 'الصنف', 'اسم الصنف', 'title', 'name_ar'];

            return ! empty(array_intersect($headers, $sellerAliases))
                && ! empty(array_intersect($headers, $nameAliases));
        } catch (Exception) {
            return false;
        }
    }

    public function analyzeStructure(UploadedFile|string $file, ?int $sellerId = null): array
    {
        $result = $this->service->analyzeStructure($file, $sellerId ?? $this->sellerId);
        $result['strategy'] = $this->getKey();

        return $result;
    }

    public function import(UploadedFile|string $file, ?int $sellerId = null): array
    {
        $result = $this->service->importData($file, $sellerId ?? $this->sellerId);
        $result['strategy'] = $this->getKey();

        return $result;
    }
}
