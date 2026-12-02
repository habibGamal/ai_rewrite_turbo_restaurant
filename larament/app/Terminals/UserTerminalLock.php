<?php

namespace App\Terminals;

use App\Models\Order;
use App\Models\Terminal;
use App\Models\User;
use App\Services\FeatureService;
use Illuminate\Support\Facades\Auth;

/**
 * The sales point a user is locked to (null = unlocked).
 *
 * Only active while multiple terminals are on. Vendor accounts are never
 * locked; admins with an assigned terminal are locked like any other user.
 */
final class UserTerminalLock
{
    /** @var array<string, bool> */
    private static array $existsCache = [];

    public static function resetCache(): void
    {
        self::$existsCache = [];
    }

    public static function forUser(?User $user = null): ?int
    {
        if (! app(FeatureService::class)->multiTerminalEnabled()) {
            return null;
        }

        $user ??= Auth::user();
        if (! $user instanceof User || $user->isVendor() || $user->terminal_id === null) {
            return null;
        }

        $terminalId = (int) $user->terminal_id;
        $cacheKey = $user->getKey().':'.$terminalId;
        $exists = self::$existsCache[$cacheKey] ??= Terminal::query()->whereKey($terminalId)->exists();

        return $exists ? $terminalId : null;
    }

    public static function terminalFor(?User $user = null): ?Terminal
    {
        $terminalId = self::forUser($user);

        return $terminalId === null ? null : Terminal::query()->find($terminalId);
    }

    public static function allowsTerminal(?User $user, int $terminalId): bool
    {
        $lockedId = self::forUser($user);

        return $lockedId === null || $lockedId === $terminalId;
    }

    public static function allowsOrder(?User $user, Order $order): bool
    {
        $lockedId = self::forUser($user);

        return $lockedId === null || (int) $order->terminal_id === $lockedId;
    }

    public static function denialMessage(?User $user = null): string
    {
        $terminal = self::terminalFor($user);
        $name = $terminal !== null ? $terminal->name : '—';

        return "هذا المستخدم مخصص لمنفذ البيع «{$name}» ولا يمكنه العمل على منفذ بيع آخر.";
    }
}
