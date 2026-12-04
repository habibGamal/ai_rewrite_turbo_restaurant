<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;

/**
 * Blind stocktaking: without this permission a user creating or editing a stocktaking
 * never receives the system quantity (or any difference derived from it).
 */
final class StocktakingVisibility
{
    public const STOCK_QUANTITY_PERMISSION = 'stocktaking.view_stock_quantity';

    public static function canViewStockQuantity(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user instanceof User && $user->can(self::STOCK_QUANTITY_PERMISSION);
    }
}
