<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Support\AdminUi;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * User-menu switch between the old and the new admin UI. Only users inside
 * the vendor's audience can use it; the choice is kept on the user.
 */
class ToggleAdminUiController extends Controller
{
    public function __invoke(Request $request): RedirectResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User && AdminUi::inAudience($user), 403);

        AdminUi::setPrefersOld($user, AdminUi::usesNewUi($user));

        return redirect('/admin');
    }
}
