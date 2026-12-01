<?php

namespace App\Models;

use App\Observers\PaymentMethodObserver;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use LogicException;

/**
 * Configurable payment method (طريقة دفع) referenced across payments, refunds,
 * and external seller collections by its immutable string `code`.
 *
 * @property int $id
 * @property string $code
 * @property string $label
 * @property int $sort_order
 * @property bool $is_active
 * @property bool $is_protected
 */
#[ObservedBy(PaymentMethodObserver::class)]
class PaymentMethod extends Model
{
    public const CODE_CASH = 'cash';

    public const CODE_CARD = 'card';

    public const CODE_TALABAT_CARD = 'talabat_card';

    public const CODE_REGEX = '/^[a-z][a-z0-9_]*$/';

    protected $table = 'payment_methods';

    protected $fillable = [
        'code',
        'label',
        'sort_order',
        'is_active',
        'is_protected',
    ];

    protected $casts = [
        'sort_order' => 'integer',
        'is_active' => 'boolean',
        'is_protected' => 'boolean',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $method): void {
            $rawCode = $method->getAttribute('code');
            if (! is_string($rawCode) || trim($rawCode) === '') {
                $method->code = self::generateUniqueCode($method->label);
            }

            if ($method->getAttribute('sort_order') === null) {
                $method->sort_order = ((int) (self::query()->max('sort_order') ?? 0)) + 1;
            }

            if ($method->getAttribute('is_active') === null) {
                $method->is_active = true;
            }

            if ($method->getAttribute('is_protected') === null) {
                $method->is_protected = false;
            }

            if ($method->is_protected) {
                $method->is_active = true;
            }
        });

        static::updating(function (self $method): void {
            if ($method->isDirty('code')) {
                throw new LogicException('لا يمكن تعديل كود طريقة الدفع بعد الإنشاء.');
            }

            $wasProtected = (bool) $method->getOriginal('is_protected');

            if ($wasProtected && ! $method->is_active) {
                throw new LogicException('لا يمكن تعطيل طريقة دفع محمية.');
            }

            if ($wasProtected) {
                $method->is_protected = true;
            }
        });

        static::deleting(function (self $method): bool {
            return $method->canBeDeleted();
        });
    }

    /**
     * Order types this payment method is restricted to. Empty means available
     * for every order type.
     *
     * @return BelongsToMany<OrderTypeRow, $this>
     */
    public function orderTypes(): BelongsToMany
    {
        return $this->belongsToMany(OrderTypeRow::class, 'order_type_payment_method', 'payment_method_id', 'order_type_id');
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeActive(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * @param  Builder<self>  $query
     */
    public function scopeOrdered(Builder $query): void
    {
        $query->orderBy('sort_order')->orderBy('id');
    }

    public function isCash(): bool
    {
        return $this->code === self::CODE_CASH;
    }

    public function isAvailableForOrderType(string $orderTypeCode): bool
    {
        $restricted = $this->relationLoaded('orderTypes')
            ? $this->orderTypes
            : $this->orderTypes()->get();

        if ($restricted->isEmpty()) {
            return true;
        }

        return $restricted->contains('code', $orderTypeCode);
    }

    public function hasHistoricalUsage(): bool
    {
        return self::codeHasHistoricalUsage($this->code);
    }

    public static function codeHasHistoricalUsage(string $code): bool
    {
        foreach (['payments', 'refunds', 'external_order_collections'] as $table) {
            if (Schema::hasTable($table) && DB::table($table)->where('method', $code)->exists()) {
                return true;
            }
        }

        return false;
    }

    public function canBeDeleted(): bool
    {
        return ! $this->is_protected && ! $this->hasHistoricalUsage();
    }

    public function canBeDeactivated(): bool
    {
        return ! $this->is_protected;
    }

    public static function generateUniqueCode(?string $label = null, ?string $preferred = null): string
    {
        $raw = is_string($preferred) && trim($preferred) !== ''
            ? trim($preferred)
            : Str::slug((string) $label, '_');

        $normalized = strtolower(preg_replace('/[^a-z0-9_]+/i', '_', $raw) ?? '');
        $normalized = trim($normalized, '_');

        $useNumberedPrefix = $normalized === '' || preg_match('/^[a-z]/', $normalized) !== 1;
        $base = $useNumberedPrefix ? 'method' : substr($normalized, 0, 42);

        if (! $useNumberedPrefix && ! self::query()->where('code', $base)->exists()) {
            return $base;
        }

        $suffix = $useNumberedPrefix ? 1 : 2;

        while (true) {
            $candidate = substr($base, 0, 50 - strlen('_'.$suffix)).'_'.$suffix;

            if (! self::query()->where('code', $candidate)->exists()) {
                return $candidate;
            }

            $suffix++;
        }
    }
}
