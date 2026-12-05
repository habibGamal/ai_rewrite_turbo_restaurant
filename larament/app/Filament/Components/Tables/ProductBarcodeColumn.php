<?php

namespace App\Filament\Components\Tables;

use App\Filament\Components\Forms\ProductBarcodeSearch;
use App\Services\FeatureService;
use Filament\Actions\Exports\ExportColumn;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\Eloquent\Builder;

/**
 * Shared «الباركود» column for product report tables and their exporters.
 * Hidden everywhere (including the column manager and exports) when the
 * vendor-owned `product_barcodes` feature is off.
 */
final class ProductBarcodeColumn
{
    public static function enabled(): bool
    {
        return app(FeatureService::class)->productBarcodesEnabled();
    }

    /**
     * @param  string  $name  A column of the table's own model (`barcode`) or a dotted
     *                        relation path (`product.barcode`, `inventoryItem.product.barcode`).
     * @param  bool|null  $searchable  Search the primary barcode and the alternate codes. Defaults
     *                                 to on for relation paths; plain `barcode` columns of report
     *                                 widgets keep their own search closure.
     */
    public static function make(string $name = 'barcode', ?bool $searchable = null): TextColumn
    {
        $column = TextColumn::make($name)
            ->label('الباركود')
            ->placeholder('—')
            ->copyable()
            ->extraAttributes(['dir' => 'ltr'])
            ->visible(fn (): bool => self::enabled());

        if ($searchable ?? str_contains($name, '.')) {
            $column->searchable(query: fn (Builder $query, string $search): Builder => self::search($query, $search, $name));
        }

        return $column;
    }

    /**
     * Narrow an Eloquent table query to rows whose product (reached through the relation
     * path in $name) has a primary or alternate barcode containing $search.
     *
     * @param  Builder<*>  $query
     * @return Builder<*>
     */
    public static function search(Builder $query, string $search, string $name = 'barcode'): Builder
    {
        $relation = str_contains($name, '.') ? substr($name, 0, (int) strrpos($name, '.')) : null;

        if ($relation === null) {
            ProductBarcodeSearch::whereMatches($query, $search, includeName: false, table: $query->getModel()->getTable(), alternates: self::enabled());

            return $query;
        }

        return $query->whereHas($relation, function (Builder $product) use ($search): void {
            ProductBarcodeSearch::whereMatches($product, $search, includeName: false, table: $product->getModel()->getTable(), alternates: self::enabled());
        });
    }

    /**
     * Narrow an Eloquent table query to rows matching any of the given barcode relation paths.
     *
     * @param  Builder<*>  $query
     * @param  list<string>  $names
     * @return Builder<*>
     */
    public static function searchAny(Builder $query, string $search, array $names): Builder
    {
        return $query->where(function (Builder $inner) use ($search, $names): void {
            foreach ($names as $index => $name) {
                $clause = fn (Builder $branch) => self::search($branch, $search, $name);
                if ($index === 0) {
                    $clause($inner);
                } else {
                    $inner->orWhere($clause);
                }
            }
        });
    }

    /**
     * @return list<ExportColumn>
     */
    public static function exportWhenEnabled(string $name = 'barcode'): array
    {
        if (! self::enabled()) {
            return [];
        }

        return [
            ExportColumn::make($name)
                ->label('الباركود')
                ->formatStateUsing(fn ($state): string => filled($state) ? (string) $state : '—'),
        ];
    }
}
