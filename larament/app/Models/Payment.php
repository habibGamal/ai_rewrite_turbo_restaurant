<?php

namespace App\Models;

use App\Models\Concerns\BelongsToTerminalSession;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Payment extends Model
{
    use BelongsToTerminalSession, HasFactory;

    protected $fillable = [
        'order_id',
        'amount',
        'method',
        'shift_id',
    ];

    protected $casts = [
        'method' => 'string',
        'amount' => 'decimal:2',
    ];

    protected function setMethodAttribute(string $value): void
    {
        $this->attributes['method'] = $value;
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function shift(): BelongsTo
    {
        return $this->belongsTo(Shift::class);
    }
}
