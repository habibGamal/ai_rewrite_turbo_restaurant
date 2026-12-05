<?php

namespace App\Filament\Components\Tables;

use App\Modules\Module;
use App\Services\FeatureService;
use Closure;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;

/**
 * Shared global search attributes and optional display columns (table number,
 * order notes, kitchen notes) for tables displaying orders.
 */
final class OrderTableSearch
{
    /**
     * Extra searchable attributes for an Order-based (or Order-related) table.
     *
     * @return list<string>
     */
    public static function searchableColumns(
        ?string $orderRelation = null,
        bool $includeOrderNumber = false,
        bool $includeItemNotes = true,
    ): array {
        $prefix = $orderRelation !== null ? $orderRelation.'.' : '';

        return array_values(array_filter([
            $includeOrderNumber ? "{$prefix}order_number" : null,
            "{$prefix}customer.name",
            "{$prefix}dine_table_number",
            "{$prefix}order_notes",
            "{$prefix}kitchen_notes",
            $includeItemNotes ? "{$prefix}items.notes" : null,
        ]));
    }

    /**
     * Extra searchable constraints for tables querying order lines joined to `orders`.
     *
     * @return list<string|Closure>
     */
    public static function joinedOrderSearchableColumns(
        string $ordersTable = 'orders',
        ?string $itemNotesColumn = null,
        bool $includeOrderNumber = true,
    ): array {
        return [
            'order.customer.name',
            function (Builder $query, string $search) use ($ordersTable, $itemNotesColumn, $includeOrderNumber): Builder {
                $like = "%{$search}%";
                $columns = array_values(array_filter([
                    $includeOrderNumber ? "{$ordersTable}.order_number" : null,
                    "{$ordersTable}.dine_table_number",
                    "{$ordersTable}.order_notes",
                    "{$ordersTable}.kitchen_notes",
                    $itemNotesColumn,
                ]));

                foreach ($columns as $index => $column) {
                    $method = $index === 0 ? 'where' : 'orWhere';
                    $query->{$method}($column, 'like', $like);
                }

                return $query;
            },
        ];
    }

    public static function searchPlaceholder(): string
    {
        return 'بحث برقم الطلب، العميل، الطاولة، الملاحظات...';
    }

    public static function tableNumberColumn(string $name = 'dine_table_number', bool $hiddenByDefault = false): TextColumn
    {
        return TextColumn::make($name)
            ->label('رقم الطاولة')
            ->placeholder('—')
            ->visible(fn (): bool => self::restaurantEnabled())
            ->toggleable(isToggledHiddenByDefault: $hiddenByDefault);
    }

    /**
     * @return list<TextColumn>
     */
    public static function notesColumns(
        string $orderNotesName = 'order_notes',
        string $kitchenNotesName = 'kitchen_notes',
    ): array {
        return [
            TextColumn::make($orderNotesName)
                ->label('ملاحظات الطلب')
                ->limit(30)
                ->tooltip(fn (mixed $state): ?string => filled($state) ? (string) $state : null)
                ->placeholder('—')
                ->toggleable(isToggledHiddenByDefault: true),

            TextColumn::make($kitchenNotesName)
                ->label('ملاحظات المطبخ')
                ->limit(30)
                ->tooltip(fn (mixed $state): ?string => filled($state) ? (string) $state : null)
                ->placeholder('—')
                ->visible(fn (): bool => self::restaurantEnabled())
                ->toggleable(isToggledHiddenByDefault: true),
        ];
    }

    private static function restaurantEnabled(): bool
    {
        return app(FeatureService::class)->moduleEnabled(Module::RESTAURANT);
    }
}
