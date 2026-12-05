<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Deleting a product used to cascade to its sales lines (order_items) and its
 * purchase, return, stocktaking, waste and stock-movement history, which left
 * orders with a total but no items. The database now refuses those deletes;
 * App\Services\Products\ProductDeletionGuard explains the refusal in the UI.
 *
 * Only on MySQL/MariaDB (production). SQLite (tests) would rebuild each table
 * and the ai_* views break table rebuilds there; the model guard covers it.
 */
return new class extends Migration
{
    /** @var array<string, string> table => product column */
    private array $columns = [
        'order_items' => 'product_id',
        'purchase_invoice_items' => 'product_id',
        'return_purchase_invoice_items' => 'product_id',
        'stocktaking_items' => 'product_id',
        'wasted_items' => 'product_id',
        'inventory_item_movements' => 'product_id',
        'inventory_item_movement_daily' => 'product_id',
        'product_components' => 'component_id',
    ];

    public function up(): void
    {
        $this->setOnDelete('restrict');
    }

    public function down(): void
    {
        $this->setOnDelete('cascade');
    }

    private function setOnDelete(string $onDelete): void
    {
        if (! in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            return;
        }

        foreach ($this->columns as $table => $column) {
            if (! Schema::hasTable($table)) {
                continue;
            }

            $existing = collect(Schema::getForeignKeys($table))
                ->first(fn (array $fk): bool => $fk['columns'] === [$column] && $fk['foreign_table'] === 'products');

            Schema::table($table, function (Blueprint $blueprint) use ($existing, $column, $onDelete): void {
                if ($existing !== null) {
                    $blueprint->dropForeign($existing['name']);
                }

                $blueprint->foreign($column)->references('id')->on('products')->onDelete($onDelete);
            });
        }
    }
};
