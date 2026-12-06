<?php

namespace App\Http\Controllers;

use App\Auth\BadgeService;
use App\Captain\CaptainStationService;
use App\Enums\OptionalFeature;
use App\Models\User;
use App\Services\FeatureService;
use App\Services\ShiftLoggingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * «وضع الكابتن»: marking a device as a captain station, and the login and
 * logout of a station. Every route answers 404 while the vendor flag is off.
 */
class CaptainController extends Controller
{
    public function __construct(
        private readonly FeatureService $features,
        private readonly CaptainStationService $stations,
        private readonly BadgeService $badges,
    ) {}

    /** «جعل هذا الجهاز جهاز كابتن». Needs an e-mail login, never a badge one. */
    public function markDevice(Request $request): RedirectResponse
    {
        $this->features->abortUnlessEnabled(OptionalFeature::CAPTAIN_MODE, 404);
        $this->refuseBadgeSession($request);

        $user = $request->user();
        abort_unless($user instanceof User, 403);

        $cookie = $this->stations->mark($request, $user);

        app(ShiftLoggingService::class)->logAction('تحديد جهاز كابتن', ['by' => $user->name]);

        return redirect()->route('orders.index')
            ->with('success', 'أصبح هذا الجهاز جهاز كابتن')
            ->withCookie($cookie);
    }

    public function unmarkDevice(Request $request): RedirectResponse
    {
        $this->features->abortUnlessEnabled(OptionalFeature::CAPTAIN_MODE, 404);
        $this->refuseBadgeSession($request);

        $cookie = $this->stations->unmark($request);

        app(ShiftLoggingService::class)->logAction('إلغاء جهاز كابتن', ['by' => $request->user()?->name]);

        return redirect()->route('orders.index')
            ->with('success', 'لم يعد هذا الجهاز جهاز كابتن')
            ->withCookie($cookie);
    }

    /**
     * Badge login on a captain station. kind=captain comes from the modal of
     * an action (the session ends on return to the cashier screen); kind=full
     * from the «دخول» button. Answers JSON so the page that asked can carry on
     * with its pending action.
     */
    public function login(Request $request): JsonResponse
    {
        $this->features->abortUnlessEnabled(OptionalFeature::CAPTAIN_MODE, 404);
        abort_unless($this->stations->isStation($request), 404);

        if ($request->user() !== null) {
            return response()->json(['message' => 'يوجد مستخدم مسجل دخوله بالفعل على هذا الجهاز.'], 409);
        }

        $data = $request->validate([
            'badge' => ['required', 'string', 'max:64'],
            'kind' => ['nullable', 'in:captain,full'],
        ]);

        $user = $this->badges->authenticate($data['badge']);
        $this->badges->login($request, $user);

        $kind = ($data['kind'] ?? 'captain') === 'full' ? 'full' : 'captain';

        if ($kind === 'captain') {
            $request->session()->put(CaptainStationService::SESSION_CAPTAIN_LOGIN, true);
        } else {
            $request->session()->forget(CaptainStationService::SESSION_CAPTAIN_LOGIN);
        }

        return response()->json(['ok' => true, 'kind' => $kind, 'name' => $user->name]);
    }

    /** «خروج»: back to the locked screen. The station cookie stays. */
    public function logout(Request $request): RedirectResponse
    {
        $this->features->abortUnlessEnabled(OptionalFeature::CAPTAIN_MODE, 404);
        abort_unless($this->stations->isStation($request), 404);

        $this->stations->endSession($request);

        return redirect()->route('orders.index');
    }

    private function refuseBadgeSession(Request $request): void
    {
        abort_if(
            $request->hasSession() && $request->session()->get(BadgeService::SESSION_KEY) === true,
            403,
            'تحديد أجهزة الكابتن يتطلب الدخول بالبريد الإلكتروني وكلمة المرور.',
        );
    }
}
