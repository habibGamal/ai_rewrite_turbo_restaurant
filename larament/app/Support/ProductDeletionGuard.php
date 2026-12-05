<?php

namespace App\Support;

use App\Exceptions\ProductInUseException;
use App\Models\Product;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Decides whether a product may be deleted. A product that appears in any
 * sale, purchase, return, stocktaking, waste, stock movement, transfer,
 * issue, manufacturing record or another product's recipe is history and
 * must be deactivated («غير نشط») instead. Before this guard, deleting such a
 * product cascaded to order_items and silently wiped its past sales lines,
 * leaving orders with a total but no items.
 */
class ProductDeletionGuard
{
    /**
     * Table => [product column, Arabic label].
     *
     * @var array<string, array{0: string, 1: string}>
     */
    public const HISTORY = [
        'order_items' => ['product_id', 'طلبات البيع'],
        'purchase_invoice_items' => ['product_id', 'فواتير الشراء'],
        'return_purchase_invoice_items' => ['product_id', 'مرتجعات الشراء'],
        'stocktaking_items' => ['product_id', 'الجرد'],
        'wasted_items' => ['product_id', 'الهالك'],
        'inventory_item_movements' => ['product_id', 'حركات المخزون'],
        'inventory_item_movement_daily' => ['product_id', 'حركات المخزون'],
        'stock_transfer_items' => ['product_id', 'التحويلات المخزنية'],
        'stock_issue_items' => ['product_id', 'أذون الصرف'],
        'manufacturing_order_inputs' => ['product_id', 'أوامر التصنيع'],
        'manufacturing_order_outputs' => ['product_id', 'أوامر التصنيع'],
        'manufacturing_recipe_inputs' => ['product_id', 'وصفات التصنيع'],
        'manufacturing_recipe_outputs' => ['product_id', 'وصفات التصنيع'],
        'product_components' => ['component_id', 'مكونات منتجات أخرى'],
    ];

    /**
     * Where the product is used, as distinct Arabic labels (empty = deletable).
     *
     * @return list<string>
     */
    public function usages(Product $product): array
    {
        $labels = [];

        foreach (self::HISTORY as $table => [$column, $label]) {
            if (in_array($label, $labels, true) || ! Schema::hasTable($table)) {
                continue;
            }

            if (DB::table($table)->where($column, $product->getKey())->exists()) {
                $labels[] = $label;
            }
        }

        return $labels;
    }

    public function canDelete(Product $product): bool
    {
        return $this->usages($product) === [];
    }

    /**
     * @throws ProductInUseException
     */
    public function ensureDeletable(Product $product): void
    {
        $usages = $this->usages($product);

        if ($usages !== []) {
            throw new ProductInUseException($this->message($product, $usages));
        }
    }

    /**
     * @param  list<string>  $usages
     */
    public function message(Product $product, array $usages): string
    {
        return 'لا يمكن حذف المنتج «'.$product->name.'» لأنه مستخدم في: '.implode('، ', $usages)
            .'. حذفه يمسح سجله من التقارير، لذا أوقِفه بجعله غير نشط بدلاً من حذفه.';
    }
}
