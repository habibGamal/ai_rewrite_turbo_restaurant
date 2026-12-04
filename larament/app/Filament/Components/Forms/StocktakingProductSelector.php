<?php

namespace App\Filament\Components\Forms;

use App\Enums\ProductType;
use App\Models\Product;
use App\Models\Warehouse;
use App\Services\StockService;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Builder;

class StocktakingProductSelector extends Select
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->label('إضافة منتج للجرد')
            ->placeholder('اختر منتج لإضافته...')
            ->searchable()
            ->allowHtml()
            ->options(fn () => self::productQuery()->get()->mapWithKeys(fn ($product) => [$product->id => self::optionLabel($product)]))
            ->when(ProductBarcodeSearch::enabled(), fn (Select $select) => $select->getSearchResultsUsing(
                fn (string $search): array => ProductBarcodeSearch::results(self::productQuery(), $search, fn ($product) => self::optionLabel($product)),
            ))
            ->live()
            ->afterStateUpdated(function ($state, Set $set, Get $get) {
                if (! $state) {
                    return;
                }

                $product = Product::with('inventoryItem')->find($state);
                if (! $product) {
                    return;
                }

                $currentItems = $get('items') ?? [];

                // Check if product already exists in the list
                $existingProductIds = collect($currentItems)->pluck('product_id')->filter()->toArray();

                if (in_array($product->id, $existingProductIds)) {
                    Notification::make()
                        ->title('تحذير')
                        ->body('هذا المنتج موجود بالفعل في قائمة الجرد')
                        ->warning()
                        ->send();

                    // Reset the select
                    $set('stocktaking_product_selector', null);

                    return;
                }

                // Prepare new item data for stocktaking
                $warehouseId = (int) ($get('warehouse_id') ?: Warehouse::default()->id);
                $price = $product->cost ?? $product->price ?? 0;
                $stockQuantity = app(StockService::class)->getCurrentStock($product->id, $warehouseId);
                $realQuantity = 0; // Default to zero
                $total = ($realQuantity - $stockQuantity) * $price; // Will be 0 initially

                $newItem = [
                    'product_id' => $product->id,
                    'product_name' => $product->name,
                    'barcode' => $product->barcode,
                    'unit' => Product::formatUnit($product->unit),
                    'stock_quantity' => $stockQuantity,
                    'real_quantity' => $realQuantity,
                    'price' => $price,
                    'total' => $total,
                ];

                // Add the new item
                $currentItems[] = $newItem;
                $set('items', $currentItems);

                // Recalculate stocktaking total
                $stocktakingTotal = 0;
                foreach ($currentItems as $item) {
                    $stockQty = (float) ($item['stock_quantity'] ?? 0);
                    $realQty = (float) ($item['real_quantity'] ?? 0);
                    $price = (float) ($item['price'] ?? 0);
                    $stocktakingTotal += ($realQty - $stockQty) * $price;
                }
                $set('total', $stocktakingTotal);

                // Reset the select
                $set('stocktaking_product_selector', null);

                // Show success notification
                Notification::make()
                    ->title('تم إضافة المنتج للجرد')
                    ->body("تم إضافة {$product->name} بنجاح - المخزون الحالي: {$stockQuantity}")
                    ->success()
                    ->send();
            })
            ->dehydrated(false); // Don't save this field's value
    }

    /** @return Builder<Product> */
    protected static function productQuery()
    {
        return Product::whereIn('type', [
            ProductType::RawMaterial,
            ProductType::Consumable,
        ])->with(['category', 'inventoryItem']);
    }

    protected static function optionLabel(Product $product): string
    {
        $price = $product->cost ?? $product->price;
        $categoryName = $product->category ? $product->category->name : 'بدون فئة';
        $unit = $product->unit ? ' ('.Product::formatUnit($product->unit).')' : '';

        return $product->name.ProductBarcodeSearch::suffix($product->barcode, html: true).$unit.' - '.$price.' ج.م'.' ('.$categoryName.')';
    }

    /**
     * Count a scanned product: adds the scanned quantity to its counted (real) quantity,
     * adding the product to the list first if it is not there yet.
     */
    public static function addScannedProduct(Product $product, float $quantity, Set $set, Get $get): void
    {
        $items = $get('items') ?? [];
        $found = false;

        foreach ($items as $key => $item) {
            if ((int) ($item['product_id'] ?? 0) === $product->id) {
                $real = (float) ($item['real_quantity'] ?? 0) + $quantity;
                $items[$key]['real_quantity'] = $real;
                $items[$key]['total'] = ($real - (float) ($item['stock_quantity'] ?? 0)) * (float) ($item['price'] ?? 0);
                $found = true;
                break;
            }
        }

        if (! $found) {
            $warehouseId = (int) ($get('warehouse_id') ?: Warehouse::default()->id);
            $price = (float) ($product->cost ?? $product->price ?? 0);
            $stockQuantity = app(StockService::class)->getCurrentStock($product->id, $warehouseId);
            $items[] = [
                'product_id' => $product->id,
                'product_name' => $product->name,
                'barcode' => $product->barcode,
                'unit' => Product::formatUnit($product->unit),
                'stock_quantity' => $stockQuantity,
                'real_quantity' => $quantity,
                'price' => $price,
                'total' => ($quantity - $stockQuantity) * $price,
            ];
        }

        $set('items', $items);
        $set('total', collect($items)->sum(fn ($item) => ((float) ($item['real_quantity'] ?? 0) - (float) ($item['stock_quantity'] ?? 0)) * (float) ($item['price'] ?? 0)));
    }

    public static function make(?string $name = 'stocktaking_product_selector'): static
    {
        return parent::make($name);
    }
}
