<?php

namespace App\Models;

use BackedEnum;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Refund extends Model
{
    use HasFactory;

    protected $fillable = [
        'order_return_id',
        'amount',
        'method',
    ];

    protected $casts = [
        'amount' => 'decimal:2',
        'method' => 'string',
    ];

    protected function setMethodAttribute(BackedEnum|string $value): void
    {
        $this->attributes['method'] = $value instanceof BackedEnum ? (string) $value->value : $value;
    }

    public function orderReturn(): BelongsTo
    {
        return $this->belongsTo(OrderReturn::class);
    }
}
