<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTerminalSession;
use App\Models\Concerns\HasSyncUuid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrderReturn extends Model
{
    use BelongsToTerminalSession, HasFactory, HasSyncUuid;

    protected $fillable = [
        'uuid',
        'client_uuid',
        'order_id',
        'order_type',
        'user_id',
        'shift_id',
        'total_refund',
        'reason',
        'reverse_stock',
        'exchange_order_id',
    ];

    protected $casts = [
        'total_refund' => 'decimal:2',
        'reverse_stock' => 'boolean',
    ];

    public function isDirect(): bool
    {
        return $this->order_id === null;
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }

    /** The sale made in the same step when this return was an exchange. */
    public function exchangeOrder(): BelongsTo
    {
        return $this->belongsTo(Order::class, 'exchange_order_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderReturnItem::class);
    }

    public function refunds(): HasMany
    {
        return $this->hasMany(Refund::class);
    }
}
