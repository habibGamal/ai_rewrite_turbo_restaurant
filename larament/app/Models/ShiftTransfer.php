<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One «تقسيم وردية» or «نقل طلبات» operation done by the vendor
 * (see App\Services\ShiftTransfer\ShiftTransferService).
 *
 * @property int $id
 * @property string $kind split | move_orders
 * @property int $source_shift_id
 * @property int $target_shift_id
 * @property bool $created_shift the target shift was created by this operation
 * @property Carbon|null $cut_at
 * @property string $reason
 * @property int|null $user_id
 * @property array<string, mixed> $snapshot
 * @property Carbon|null $undone_at
 * @property int|null $undone_by
 * @property Carbon|null $created_at
 */
class ShiftTransfer extends Model
{
    public const KIND_SPLIT = 'split';

    public const KIND_MOVE_ORDERS = 'move_orders';

    protected $fillable = [
        'kind',
        'source_shift_id',
        'target_shift_id',
        'created_shift',
        'cut_at',
        'reason',
        'user_id',
        'snapshot',
        'undone_at',
        'undone_by',
    ];

    protected $casts = [
        'created_shift' => 'boolean',
        'cut_at' => 'datetime',
        'snapshot' => 'array',
        'undone_at' => 'datetime',
    ];

    public function isUndone(): bool
    {
        return $this->undone_at !== null;
    }

    public function kindLabel(): string
    {
        return $this->kind === self::KIND_SPLIT ? 'تقسيم وردية' : 'نقل طلبات';
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<User, $this> */
    public function undoneBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'undone_by');
    }
}
