<?php

namespace App\Auth;

use App\Enums\SettingKey;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Badge (barcode card) quick login to the POS.
 *
 * A badge is a random numeric code printed as a Code 128 barcode. Its length
 * comes from the «badge_code_length» setting (16 by default) and applies to
 * newly issued badges only: badges printed earlier keep working, because a
 * scan is matched by hash whatever its length. Only the SHA-256 hash is
 * stored, so a lost card is replaced by printing a new one.
 * The badge code is also the PIN: it can be typed by hand (4 digits or more),
 * and there is no second PIN and no limit on wrong codes (ADR 0006).
 * A badge session never opens the admin panel.
 */
class BadgeService
{
    /** Session key marking a login made with a badge. */
    public const SESSION_KEY = 'auth_via_badge';

    public function __construct(private readonly SettingsService $settings) {}

    /**
     * Give the user a new badge, replacing any earlier one. Returns the plain
     * code, which is shown once for printing and never stored.
     */
    public function issue(User $user): string
    {
        $length = $this->codeLength();

        do {
            $code = '';
            for ($i = 0; $i < $length; $i++) {
                $code .= (string) random_int(0, 9);
            }
            $hash = self::hash($code);
        } while (User::withTrashed()->where('badge_hash', $hash)->exists());

        $user->forceFill([
            'badge_hash' => $hash,
            'badge_issued_at' => now(),
        ])->save();

        return $code;
    }

    /** Digits in a newly issued badge, kept inside the allowed range. */
    public function codeLength(): int
    {
        $length = (int) $this->settings->get(
            SettingKey::BADGE_CODE_LENGTH->value,
            SettingKey::BADGE_CODE_LENGTH->defaultValue(),
        );

        return min(SettingKey::BADGE_CODE_MAX_LENGTH, max(SettingKey::BADGE_CODE_MIN_LENGTH, $length));
    }

    public function revoke(User $user): void
    {
        $user->forceFill(['badge_hash' => null, 'badge_issued_at' => null])->save();
    }

    public function find(string $code): ?User
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';

        if ($code === '') {
            return null;
        }

        return User::query()->where('badge_hash', self::hash($code))->first();
    }

    /**
     * The user a scanned or typed code opens the POS for. Deliberately no
     * attempt limit, delay or second PIN: see ADR 0006. Do not add a rate
     * limiter without a new decision.
     *
     * @throws ValidationException
     */
    public function authenticate(string $code): User
    {
        $user = $this->find($code);

        if ($user === null || ! $user->can('user.badge_login') || ! $user->can('pos.access')) {
            throw ValidationException::withMessages(['badge' => 'هذا البادج غير مفعل.']);
        }

        return $user;
    }

    /** Log the user in as a badge session (POS only). */
    public function login(Request $request, User $user): void
    {
        Auth::guard('web')->login($user);
        $request->session()->regenerate();
        $request->session()->put(self::SESSION_KEY, true);
    }

    public static function hash(string $code): string
    {
        return hash('sha256', $code);
    }
}
