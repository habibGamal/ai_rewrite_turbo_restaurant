<?php

namespace App\Models;

use App\Models\Concerns\HasSyncUuid;
use App\Services\Tax\TaxRuleResolver;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property string $uuid
 * @property string|null $name
 * @property string|float $rate
 * @property bool $all_categories
 * @property bool $is_active
 */
class TaxRule extends Model
{
    use HasSyncUuid, SoftDeletes;

    protected $fillable = [
        'uuid',
        'name',
        'rate',
        'all_categories',
        'is_active',
    ];

    protected $casts = [
        'rate' => 'decimal:2',
        'all_categories' => 'boolean',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        $clearResolverMemo = static function (): void {
            if (app()->resolved(TaxRuleResolver::class)) {
                app(TaxRuleResolver::class)->clearMemo();
            }
        };

        static::saved($clearResolverMemo);
        static::deleted($clearResolverMemo);
        static::restored($clearResolverMemo);
    }

    /**
     * @return BelongsToMany<Category, $this>
     */
    public function categories(): BelongsToMany
    {
        return $this->belongsToMany(Category::class, 'tax_rule_category', 'tax_rule_id', 'category_id');
    }

    /**
     * @return BelongsToMany<OrderTypeRow, $this>
     */
    public function orderTypes(): BelongsToMany
    {
        return $this->belongsToMany(OrderTypeRow::class, 'tax_rule_order_type', 'tax_rule_id', 'order_type_id');
    }

    /**
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }
}
