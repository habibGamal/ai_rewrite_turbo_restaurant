<?php

namespace App\Modules\WebOrders\Models;

use App\Models\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One update the POS owes the website (ADR 0002).
 *
 * @property int $id
 * @property int|null $order_id
 * @property string $kind
 * @property array<string, mixed> $payload
 * @property string $state
 * @property int $attempts
 * @property Carbon|null $next_attempt_at
 * @property Carbon|null $sent_at
 * @property string|null $last_error
 * @property Carbon $created_at
 */
class WebsiteSyncItem extends Model
{
    public const KIND_STATUS = 'status';

    /** A return processed on the POS (full or partial). */
    public const KIND_RETURN = 'return';

    /** The cashier changed an accepted cash order's lines or totals (ADR 0001). */
    public const KIND_UPDATE = 'update';

    /** Price or on/off of a POS item, from the products-source POS (ADR 0003). */
    public const KIND_CATALOG = 'catalog';

    /** Website path each kind is sent to. */
    public const PATHS = [
        self::KIND_STATUS => '/api/order-status',
        self::KIND_RETURN => '/api/order-return',
        self::KIND_UPDATE => '/api/order-update',
        self::KIND_CATALOG => '/api/pos-catalog',
    ];

    public const STATE_PENDING = 'pending';

    public const STATE_SENT = 'sent';

    public const STATE_FAILED = 'failed';

    protected $fillable = [
        'order_id',
        'kind',
        'payload',
        'state',
        'attempts',
        'next_attempt_at',
        'sent_at',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'attempts' => 'integer',
            'next_attempt_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }
}
