<?php

namespace App\Filament\Actions\Forms;

use App\Enums\ProductType;
use App\Filament\Components\Forms\StocktakingProductSelector;
use App\Models\Category;
use App\Models\Product;
use App\Models\Warehouse;
use App\Support\StocktakingVisibility;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;

class StocktakingProductImporterAction extends Action
{
    protected $products;

    public static function getDefaultName(): ?string
    {
        return 'stocktakingProductImporter';
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->products = collect();
        $this->label('استيراد المنتجات')
            ->icon('heroicon-m-plus-circle')
            ->color('success')
            ->form([
                Select::make('selected_collection')
                    ->label('المنتجات المختارة')
                    ->options(function () {
                        return Product::whereIn('type', [
                            ProductType::RawMaterial,
                            ProductType::Consumable,
                        ])->get()->pluck('name', 'id');
                    })
                    ->multiple(),

                Select::make('category_filter')
                    ->label('فلترة حسب الفئة')
                    ->placeholder('جميع الفئات')
                    ->options(Category::all()->pluck('name', 'id'))
                    ->reactive()
                    ->afterStateUpdated(fn ($state, callable $set) => $set('selected_products', [])),

                CheckboxList::make('selected_products')
                    ->label('اختر المنتجات للاستيراد')
                    ->options(function (Get $get) {
                        $query = Product::query()->whereIn('type', [
                            ProductType::RawMaterial,
                            ProductType::Consumable,
                        ])->with(['category', 'inventoryItem']);

                        // Filter by category if selected
                        if ($categoryId = $get('category_filter')) {
                            $query->where('category_id', $categoryId);
                        }

                        // Filter by search term if provided
                        if ($search = $get('search_filter')) {
                            $query->where('name', 'like', '%'.$search.'%');
                        }

                        $this->products = $query->get();

                        $showStock = StocktakingVisibility::canViewStockQuantity();

                        return $this->products->mapWithKeys(function ($product) use ($showStock) {
                            $price = $product->cost ?? $product->price;
                            $categoryName = $product->category ? $product->category->name : 'بدون فئة';
                            $label = $product->name.' - '.$price.' ج.م'.' ('.$categoryName.')';

                            if ($showStock) {
                                $label .= ' - المخزون: '.($product->inventoryItem ? $product->inventoryItem->quantity : 0);
                            }

                            return [$product->id => $label];
                        });
                    })
                    ->searchable()
                    ->bulkToggleable()
                    ->columns(1)
                    ->reactive()
                    ->afterStateUpdated(function (Set $set, Get $get, $state) {
                        // When selected_products is updated, also update selected_collection to match
                        $set('selected_collection', collect([...$get('selected_collection'), ...$state])->unique()->values());
                    })
                    ->descriptions(function (Get $get) {
                        $showStock = StocktakingVisibility::canViewStockQuantity();

                        return $this->products->mapWithKeys(function ($product) use ($showStock) {
                            $cost = $product->cost ?? 0;
                            $price = $product->price ?? 0;
                            $description = "سعر التكلفة: {$cost} ج.م | سعر البيع: {$price} ج.م";
                            if ($showStock) {
                                $currentStock = $product->inventoryItem ? $product->inventoryItem->quantity : 0;
                                $description .= " | المخزون الحالي: {$currentStock}";
                            }
                            if ($product->unit) {
                                $description .= " | الوحدة: {$product->unit}";
                            }

                            return [$product->id => $description];
                        });
                    }),
            ])
            ->action(function (array $data, Set $set, Get $get, $livewire) {
                $selectedProducts = $data['selected_collection'] ?? [];
                $products = Product::query()->whereIn('id', $selectedProducts)->get();
                $currentItems = $get('items') ?? [];
                $warehouseId = (int) ($get('warehouse_id') ?: ($get('../warehouse_id') ?: (($livewire->data['warehouse_id'] ?? null) ?: (($livewire->record->warehouse_id ?? null) ?: Warehouse::default()->id))));

                // Get existing product IDs to avoid duplicates
                $existingProductIds = collect($currentItems)->pluck('product_id')->filter()->toArray();

                $addedCount = 0;
                $skippedCount = 0;

                foreach ($selectedProducts as $productId) {
                    // Skip if product already exists in the list
                    if (in_array($productId, $existingProductIds)) {
                        $skippedCount++;

                        continue;
                    }

                    $product = $products->where('id', $productId)->first();
                    if ($product) {
                        $currentItems[] = StocktakingProductSelector::newItem($product, 0.0, $warehouseId);
                        $addedCount++;
                    }
                }
                $set('items', $currentItems);

                // Recalculate stocktaking total
                // $stocktakingTotal = 0;
                // foreach ($currentItems as $item) {
                //     $stockQty = (float) ($item['stock_quantity'] ?? 0);
                //     $realQty = (float) ($item['real_quantity'] ?? 0);
                //     $price = (float) ($item['price'] ?? 0);
                //     $stocktakingTotal += ($realQty - $stockQty) * $price;
                // }
                // $set('total', $stocktakingTotal);

                // Show notification
                $message = "تم إضافة {$addedCount} منتج بنجاح";
                if ($skippedCount > 0) {
                    $message .= " وتم تجاهل {$skippedCount} منتج موجود مسبقاً";
                }

                Notification::make()
                    ->title('تم استيراد المنتجات')
                    ->body($message)
                    ->success()
                    ->send();
            })
            ->modalHeading('استيراد المنتجات للجرد')
            ->modalSubheading(fn (): string => StocktakingVisibility::canViewStockQuantity()
                ? 'اختر المنتجات التي تريد إضافتها إلى الجرد. سيتم استيراد الكميات الحالية من المخزون.'
                : 'اختر المنتجات التي تريد إضافتها إلى الجرد.')
            ->modalWidth('2xl')
            ->slideOver();
    }
}
