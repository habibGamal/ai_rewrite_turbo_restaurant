<?php

namespace App\Filament\Products;

use App\Enums\ProductType;
use App\Filament\Resources\ConsumableProducts\ConsumableProductResource;
use App\Models\Product;
use App\Modules\ModuleScreens;
use Filament\Resources\Resource;

/**
 * The three product screens («كل المنتجات» lists them together): which resource
 * owns each product type, and which of them the signed-in user may open.
 *
 * Manufactured and raw material products belong to the manufacturing module, so
 * they are named by string: core code never imports module classes (ArchTest).
 * A test checks every name is a real resource.
 */
final class ProductTypeScreens
{
    /**
     * @return array<string, class-string<resource>> product type value => resource
     */
    public static function all(): array
    {
        /** @var array<string, class-string<resource>> */
        return [
            ProductType::Manufactured->value => 'App\\Modules\\Manufacturing\\Filament\\Resources\\ManufacturedProducts\\ManufacturedProductResource',
            ProductType::RawMaterial->value => 'App\\Modules\\Manufacturing\\Filament\\Resources\\RawMaterialProducts\\RawMaterialProductResource',
            ProductType::Consumable->value => ConsumableProductResource::class,
        ];
    }

    /**
     * Types whose screen the user can open (module and feature gating, then the
     * resource's own access check).
     *
     * @return array<string, class-string<resource>>
     */
    public static function open(): array
    {
        return array_filter(self::all(), fn (string $resource): bool => self::canOpen($resource));
    }

    /**
     * Types the user may also create.
     *
     * @return array<string, class-string<resource>>
     */
    public static function creatable(): array
    {
        return array_filter(self::open(), fn (string $resource): bool => $resource::hasPage('create') && $resource::canCreate());
    }

    /**
     * Where a row opens: the type's edit page, else its view page, else nowhere.
     *
     * @param  array<string, class-string<resource>>|null  $open  the result of open(), when the caller already has it
     */
    public static function recordUrl(Product $product, ?array $open = null): ?string
    {
        $resource = ($open ?? self::open())[$product->raw_type] ?? null;

        if ($resource === null) {
            return null;
        }

        foreach (['edit' => 'canEdit', 'view' => 'canView'] as $page => $can) {
            if ($resource::hasPage($page) && $resource::$can($product)) {
                return $resource::getUrl($page, ['record' => $product]);
            }
        }

        return null;
    }

    /**
     * @param  class-string<resource>  $resource
     */
    private static function canOpen(string $resource): bool
    {
        return class_exists($resource) && ModuleScreens::allows($resource) && $resource::canAccess();
    }
}
