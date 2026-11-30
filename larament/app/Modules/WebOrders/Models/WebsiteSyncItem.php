<?php

namespace App\Modules\WebOrders\Models;

use App\Models\Order;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One update the POS owes the website (ADR 0002).
 *
 * @property int $id
 * @property int|null $order_id
 * @property string $kind
 * @property array<string, mixed> $payload
 * @property string $state
 * @property int $attempts
 * @property \Illuminate\Support\Carbon|null $next_attempt_at
 * @property \Illuminate\Support\Carbon|null $sent_at
 * @property string|null $last_error
 * @property \Illuminate\Support\Carbon $created_at
 */
class WebsiteSyncItem extends Model
{
    public const KIND_STATUS = 'status';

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
