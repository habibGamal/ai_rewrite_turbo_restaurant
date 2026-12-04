<?php

namespace App\Http\Middleware;

use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Sends a user who can't use the admin panel back to the cashier screen,
 * where the layout shows the error as a notification.
 */
final class AdminAccessDenied
{
    public const MESSAGE = 'ليس لديك صلاحية الوصول إلى لوحة الإدارة.';

    /**
     * Only plain page visits are redirected, and only for users who can open
     * the cashier screen. Livewire and other requests keep the 403.
     */
    public static function canRedirect(Request $request, Authenticatable $user): bool
    {
        return $request->isMethod('GET')
            && ! $request->expectsJson()
            && ! $request->hasHeader('X-Livewire')
            && method_exists($user, 'can')
            && $user->can('pos.access');
    }

    /**
     * Back to the POS page the user came from, or the orders screen. Never
     * back into the panel, which would bring the user here again.
     */
    public static function response(): RedirectResponse
    {
        $previous = url()->previous();
        $panelUrl = rtrim(url(Filament::getCurrentOrDefaultPanel()->getPath()), '/');
        $fromPos = str_starts_with($previous, rtrim(url('/'), '/').'/')
            && $previous !== $panelUrl
            && ! str_starts_with($previous, $panelUrl.'/');

        return redirect()->to($fromPos ? $previous : route('orders.index'))
            ->withErrors(['error' => self::MESSAGE]);
    }
}
