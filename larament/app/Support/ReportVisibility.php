<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;

final class ReportVisibility
{
    public const PROFIT_PERMISSION = 'view_profit';

    public static function canViewProfit(?User $user = null): bool
    {
        $user ??= auth()->user();

        return $user instanceof User && $user->can(self::PROFIT_PERMISSION);
    }
}
