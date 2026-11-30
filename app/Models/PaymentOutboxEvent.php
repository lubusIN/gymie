<?php

namespace App\Models;

use Database\Factories\PaymentOutboxEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentOutboxEvent extends Model
{
    /** @use HasFactory<PaymentOutboxEventFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'event_type',
        'aggregate_type',
        'aggregate_id',
        'idempotency_key',
        'payload',
        'state',
        'attempts',
        'available_at',
        'processed_at',
        'last_error_code',
        'last_retried_by',
        'last_retried_at',
    ];

    /** @return BelongsTo<User, $this> */
    public function lastRetriedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'last_retried_by');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'aggregate_id' => 'integer',
            'payload' => 'array',
            'attempts' => 'integer',
            'available_at' => 'datetime',
            'processed_at' => 'datetime',
            'last_retried_at' => 'datetime',
        ];
    }
}
