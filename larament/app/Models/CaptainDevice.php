<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A browser marked as a captain station («جهاز كابتن»). The browser holds the
 * token in a cookie; only its SHA-256 hash is stored.
 *
 * @property int $id
 * @property string $name
 * @property string $token_hash
 * @property int|null $created_by
 * @property Carbon|null $last_seen_at
 */
class CaptainDevice extends Model
{
    protected $fillable = [
        'name',
        'token_hash',
        'created_by',
        'last_seen_at',
    ];

    protected $casts = [
        'last_seen_at' => 'datetime',
    ];

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
