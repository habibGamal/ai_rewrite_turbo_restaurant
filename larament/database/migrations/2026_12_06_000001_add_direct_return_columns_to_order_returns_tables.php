<?php

use App\Mcp\Support\AiViews;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $orderFks = $this->foreignKeysFor('order_returns', 'order_id');
        $this->dropForeignKeys('order_returns', 'order_id', $orderFks);

        $hasOrderType = Schema::hasColumn('order_returns', 'order_type');
        $hasClientUuid = Schema::hasColumn('order_returns', 'client_uuid');

        Schema::table('order_returns', function (Blueprint $table) use ($orderFks, $hasOrderType, $hasClientUuid): void {
            $table->unsignedBigInteger('order_id')->nullable()->change();

            if (! $hasOrderType) {
                $table->string('order_type', 50)->nullable()->after('order_id');
            }

            if (! $hasClientUuid) {
                $table->uuid('client_uuid')->nullable()->unique()->after('uuid');
            }

            if ($orderFks !== []) {
                $this->recreateForeignKey($table, 'order_id', $orderFks[0]);
            }
        });

        $hasProductId = Schema::hasColumn('order_return_items', 'product_id');
        $hasDefaultPrice = Schema::hasColumn('order_return_items', 'default_unit_price');
        $hasUnitPrice = Schema::hasColumn('order_return_items', 'unit_price');
        $hasUnitCost = Schema::hasColumn('order_return_items', 'unit_cost');

        if (! $hasProductId || ! $hasDefaultPrice || ! $hasUnitPrice || ! $hasUnitCost) {
            Schema::table('order_return_items', function (Blueprint $table) use ($hasProductId, $hasDefaultPrice, $hasUnitPrice, $hasUnitCost): void {
                if (! $hasProductId) {
                    $table->foreignId('product_id')->nullable()->after('order_item_id')->constrained()->nullOnDelete();
                }

                if (! $hasDefaultPrice) {
                    $table->decimal('default_unit_price', 10, 2)->nullable()->after('refund_amount');
                }

                if (! $hasUnitPrice) {
                    $table->decimal('unit_price', 10, 2)->nullable()->after('default_unit_price');
                }

                if (! $hasUnitCost) {
                    $table->decimal('unit_cost', 10, 4)->nullable()->after('unit_price');
                }
            });
        }

        if (DB::connection()->getDriverName() !== 'sqlite') {
            AiViews::installAvailable();
        }
    }

    public function down(): void
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            AiViews::drop();
        }

        $productFks = $this->foreignKeysFor('order_return_items', 'product_id');
        $this->dropForeignKeys('order_return_items', 'product_id', $productFks);

        $dropItemColumns = array_values(array_filter(
            ['product_id', 'default_unit_price', 'unit_price', 'unit_cost'],
            fn (string $column): bool => Schema::hasColumn('order_return_items', $column),
        ));
        if ($dropItemColumns !== []) {
            Schema::table('order_return_items', function (Blueprint $table) use ($dropItemColumns): void {
                $table->dropColumn($dropItemColumns);
            });
        }

        $orderFks = $this->foreignKeysFor('order_returns', 'order_id');
        $this->dropForeignKeys('order_returns', 'order_id', $orderFks);

        $hasClientUuidUnique = Schema::hasIndex('order_returns', ['client_uuid'], 'unique');
        $dropReturnColumns = array_values(array_filter(
            ['order_type', 'client_uuid'],
            fn (string $column): bool => Schema::hasColumn('order_returns', $column),
        ));
        if ($hasClientUuidUnique || $dropReturnColumns !== []) {
            Schema::table('order_returns', function (Blueprint $table) use ($hasClientUuidUnique, $dropReturnColumns): void {
                if ($hasClientUuidUnique) {
                    $table->dropUnique(['client_uuid']);
                }
                if ($dropReturnColumns !== []) {
                    $table->dropColumn($dropReturnColumns);
                }
            });
        }

        DB::table('order_returns')->whereNull('order_id')->delete();

        Schema::table('order_returns', function (Blueprint $table) use ($orderFks): void {
            $table->unsignedBigInteger('order_id')->nullable(false)->change();

            if ($orderFks !== []) {
                $this->recreateForeignKey($table, 'order_id', $orderFks[0]);
            }
        });

        if (DB::connection()->getDriverName() !== 'sqlite') {
            AiViews::installAvailable();
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function foreignKeysFor(string $table, string $column): array
    {
        return array_values(array_filter(
            Schema::getForeignKeys($table),
            fn (array $fk): bool => ($fk['columns'] ?? []) === [$column],
        ));
    }

    /**
     * @param  list<array<string, mixed>>  $foreignKeys
     */
    private function dropForeignKeys(string $table, string $column, array $foreignKeys): void
    {
        if ($foreignKeys === []) {
            return;
        }

        $isSqlite = DB::connection()->getDriverName() === 'sqlite';

        Schema::table($table, function (Blueprint $blueprint) use ($column, $foreignKeys, $isSqlite): void {
            if ($isSqlite) {
                $blueprint->dropForeign([$column]);

                return;
            }

            foreach ($foreignKeys as $fk) {
                if (isset($fk['name']) && $fk['name'] !== '') {
                    $blueprint->dropForeign((string) $fk['name']);
                }
            }
        });
    }

    /**
     * @param  array<string, mixed>  $foreignKey
     */
    private function recreateForeignKey(Blueprint $table, string $column, array $foreignKey): void
    {
        $foreignTable = (string) ($foreignKey['foreign_table'] ?? 'orders');
        $foreignColumns = $foreignKey['foreign_columns'] ?? ['id'];
        $onDelete = strtolower((string) ($foreignKey['on_delete'] ?? 'cascade'));

        $definition = $table->foreign($column)->references($foreignColumns)->on($foreignTable);

        if ($onDelete !== '' && $onDelete !== 'no action') {
            $definition->onDelete($onDelete);
        }
    }
};
