<?php

namespace App\Support;

use App\Enums\SettingKey;
use App\Models\FeatureFlagAudit;
use App\Models\User;
use App\Services\SettingsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Decides which admin panel UI a user sees: today's panel or the new one
 * (simpler navigation, search, home and reports).
 *
 * The vendor owns the audience (vendor console): off, vendor, users or
 * everyone. A user inside the audience can still go back to the old UI from
 * the user menu; that opt-out always wins. Only navigation and presentation
 * depend on this. Permissions, module and feature gating never do.
 */
final class AdminUi
{
    public const AUDIENCE_OFF = 'off';

    public const AUDIENCE_VENDOR = 'vendor';

    public const AUDIENCE_USERS = 'users';

    public const AUDIENCE_EVERYONE = 'everyone';

    public const AUDIT_AUDIENCE_KEY = 'admin_ui_audience';

    public const AUDIT_USERS_KEY = 'admin_ui_users';

    /** @var array<string, bool> */
    private static array $memo = [];

    /**
     * @return array<string, string>
     */
    public static function audienceOptions(): array
    {
        return [
            self::AUDIENCE_OFF => 'إيقاف (الواجهة الحالية للجميع)',
            self::AUDIENCE_VENDOR => 'الدعم الفني فقط',
            self::AUDIENCE_USERS => 'مستخدمون محددون',
            self::AUDIENCE_EVERYONE => 'الجميع',
        ];
    }

    public static function audience(): string
    {
        $value = (string) app(SettingsService::class)->get(
            SettingKey::ADMIN_UI_AUDIENCE->value,
            SettingKey::ADMIN_UI_AUDIENCE->defaultValue(),
        );

        return array_key_exists($value, self::audienceOptions()) ? $value : self::AUDIENCE_OFF;
    }

    /**
     * @return list<int>
     */
    public static function userIds(): array
    {
        $decoded = json_decode((string) app(SettingsService::class)->get(
            SettingKey::ADMIN_UI_USER_IDS->value,
            SettingKey::ADMIN_UI_USER_IDS->defaultValue(),
        ), true);

        return is_array($decoded) ? self::normalizeIds($decoded) : [];
    }

    /**
     * Whether the user sees the new UI right now (audience, then opt-out).
     * Without a user, the signed-in one is used. Memoised per request: the
     * result is keyed by everything it depends on, so it never goes stale.
     */
    public static function usesNewUi(?User $user = null): bool
    {
        $user ??= auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        $audience = self::audience();
        $ids = self::userIds();
        $memoKey = implode('|', [
            $user->getKey(),
            $user->isVendor() ? 'v' : 'u',
            $user->prefers_old_admin_ui ? 'old' : 'new',
            $audience,
            implode(',', $ids),
        ]);

        return self::$memo[$memoKey] ??= self::decide($user, $audience, $ids);
    }

    /**
     * Whether the user is inside the audience, ignoring their own opt-out.
     * Only these users are offered the switch in the user menu.
     */
    public static function inAudience(?User $user = null): bool
    {
        $user ??= auth()->user();

        if (! $user instanceof User) {
            return false;
        }

        return self::audienceIncludes($user, self::audience(), self::userIds());
    }

    /**
     * Save the audience and its user list (vendor console). Writes one row to
     * the vendor change log per value that changed.
     *
     * @param  array<int|string>  $userIds
     * @return array<string, array{old: string, new: string}>
     */
    public static function configure(string $audience, array $userIds, ?int $actorId = null): array
    {
        if (! array_key_exists($audience, self::audienceOptions())) {
            throw new InvalidArgumentException('Unknown admin UI audience: '.$audience);
        }

        $ids = $audience === self::AUDIENCE_USERS ? self::normalizeIds($userIds) : [];
        $oldAudience = self::audience();
        $oldIds = self::userIds();
        $settings = app(SettingsService::class);
        $changes = [];

        DB::transaction(function () use ($audience, $ids, $oldAudience, $oldIds, $settings, $actorId, &$changes): void {
            if ($audience !== $oldAudience) {
                $settings->set(SettingKey::ADMIN_UI_AUDIENCE->value, $audience);
                self::audit(self::AUDIT_AUDIENCE_KEY, $oldAudience, $audience, $actorId);
                $changes[self::AUDIT_AUDIENCE_KEY] = ['old' => $oldAudience, 'new' => $audience];
            }

            if ($ids !== $oldIds) {
                $settings->set(SettingKey::ADMIN_UI_USER_IDS->value, $ids);
                self::audit(self::AUDIT_USERS_KEY, implode(',', $oldIds), implode(',', $ids), $actorId);
                $changes[self::AUDIT_USERS_KEY] = ['old' => implode(',', $oldIds), 'new' => implode(',', $ids)];
            }
        });

        self::flush();

        return $changes;
    }

    /**
     * Remember the user's own choice. Redirects are the caller's job.
     */
    public static function setPrefersOld(User $user, bool $prefersOld): void
    {
        $user->forceFill(['prefers_old_admin_ui' => $prefersOld])->saveQuietly();
        self::flush();
    }

    public static function flush(): void
    {
        self::$memo = [];
    }

    /**
     * @param  list<int>  $ids
     */
    private static function decide(User $user, string $audience, array $ids): bool
    {
        if (! self::audienceIncludes($user, $audience, $ids)) {
            return false;
        }

        return ! $user->prefers_old_admin_ui;
    }

    /**
     * @param  list<int>  $ids
     */
    private static function audienceIncludes(User $user, string $audience, array $ids): bool
    {
        return match ($audience) {
            self::AUDIENCE_VENDOR => $user->isVendor(),
            self::AUDIENCE_USERS => $user->isVendor() || in_array((int) $user->getKey(), $ids, true),
            self::AUDIENCE_EVERYONE => true,
            default => false,
        };
    }

    /**
     * @param  array<mixed>  $values
     * @return list<int>
     */
    private static function normalizeIds(array $values): array
    {
        $ids = array_values(array_unique(array_filter(
            array_map(fn (mixed $value): int => is_numeric($value) ? (int) $value : 0, $values),
            fn (int $id): bool => $id > 0,
        )));
        sort($ids);

        return $ids;
    }

    private static function audit(string $key, string $old, string $new, ?int $actorId): void
    {
        $actorId ??= auth()->id();
        $now = now();

        FeatureFlagAudit::create([
            'feature_key' => $key,
            'old_value' => null,
            'new_value' => null,
            // feature_flag_audits.old_text / new_text are 255-character strings.
            'old_text' => Str::limit($old, 250, '…'),
            'new_text' => Str::limit($new, 250, '…'),
            'user_id' => $actorId,
            'changed_at' => $now,
        ]);

        Log::info('Vendor setting changed', [
            'key' => $key,
            'old' => $old,
            'new' => $new,
            'user_id' => $actorId,
            'changed_at' => $now->toIso8601String(),
        ]);
    }
}
