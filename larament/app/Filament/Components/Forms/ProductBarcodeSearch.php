<?php

namespace App\Filament\Components\Forms;

use App\Models\Product;
use App\Services\FeatureService;
use Closure;
use Filament\Forms\Components\Select;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;

/**
 * Barcode support for product pickers and product queries while the vendor has
 * switched `product_barcodes` on: a product is found by typing or scanning its
 * primary barcode (products.barcode) or any alternate code (product_barcodes),
 * and the barcode is shown next to the name in the option label.
 *
 * Everything here is a no-op while the feature is off.
 */
final class ProductBarcodeSearch
{
    public const RESULT_LIMIT = 50;

    public static function enabled(): bool
    {
        return app(FeatureService::class)->productBarcodesEnabled();
    }

    /**
     * Narrow a query on the products table to rows whose barcode (primary or
     * alternate) contains $search, and optionally whose name does too.
     *
     * @param  EloquentBuilder<*>|QueryBuilder  $query
     */
    public static function whereMatches(EloquentBuilder|QueryBuilder $query, string $search, bool $includeName = true, string $table = 'products', bool $alternates = true): void
    {
        $like = "%{$search}%";

        $query->where(function ($group) use ($like, $includeName, $table, $alternates): void {
            if ($includeName) {
                $group->where("{$table}.name", 'like', $like);
            }

            $group->orWhere("{$table}.barcode", 'like', $like);

            if ($alternates) {
                $group->orWhereIn("{$table}.id", DB::table('product_barcodes')->select('product_id')->where('barcode', 'like', $like));
            }
        });
    }

    /** « [barcode]» to append to an option label, or '' when off or the product has none. */
    public static function suffix(?string $barcode, bool $html = false): string
    {
        if (! self::enabled() || blank($barcode)) {
            return '';
        }

        return ' ['.($html ? e($barcode) : $barcode).']';
    }

    /**
     * id => label for a product query (name, plus the barcode while enabled).
     *
     * @param  EloquentBuilder<Product>  $query
     * @return array<int|string, string>
     */
    public static function options(EloquentBuilder $query): array
    {
        if (! self::enabled()) {
            return $query->pluck('name', 'id')->all();
        }

        return $query->get(['products.id', 'products.name', 'products.barcode'])
            ->mapWithKeys(fn ($product): array => [$product->id => $product->name.self::suffix($product->barcode)])
            ->all();
    }

    /**
     * Server-side search results for a product query (name, primary or alternate barcode).
     *
     * @param  EloquentBuilder<Product>  $query
     * @param  (Closure(Product): string)|null  $label
     * @return array<int|string, string>
     */
    public static function results(EloquentBuilder $query, string $search, ?Closure $label = null): array
    {
        self::whereMatches($query, trim($search));

        $label ??= fn ($product): string => $product->name.self::suffix($product->barcode);

        return $query->orderBy('products.name')
            ->limit(self::RESULT_LIMIT)
            ->get()
            ->mapWithKeys(fn ($product): array => [$product->id => $label($product)])
            ->all();
    }

    /**
     * Make a product select find products by barcode while enabled. Pass the
     * query the select's options come from (it may take injected `Get $get`).
     * Pair its preloaded options with ProductBarcodeSearch::options().
     */
    public static function apply(Select $select, Closure $query): Select
    {
        if (! self::enabled()) {
            return $select;
        }

        return $select->getSearchResultsUsing(
            fn (string $search) => self::results($select->evaluate($query), $search),
        );
    }
}
