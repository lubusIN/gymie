<?php

namespace App\Models;

use Database\Factories\PaymentFulfillmentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PaymentFulfillment extends Model
{
    /** @use HasFactory<PaymentFulfillmentFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'payment_allocation_id',
        'subscription_id',
        'type',
        'idempotency_key',
        'status',
        'attempts',
        'available_at',
        'completed_at',
        'last_error_code',
    ];

    /** @return BelongsTo<PaymentAllocation, $this> */
    public function allocation(): BelongsTo
    {
        return $this->belongsTo(PaymentAllocation::class, 'payment_allocation_id');
    }

    /** @return BelongsTo<Subscription, $this> */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'available_at' => 'datetime',
            'completed_at' => 'datetime',
        ];
    }
}
