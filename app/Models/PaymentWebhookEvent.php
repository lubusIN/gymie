<?php

namespace App\Models;

use Database\Factories\PaymentWebhookEventFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentWebhookEvent extends Model
{
    /** @use HasFactory<PaymentWebhookEventFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'payment_merchant_connection_id',
        'provider',
        'provider_account_id',
        'mode',
        'provider_event_id',
        'event_type',
        'payload_hash',
        'payload',
        'payload_reference',
        'processing_status',
        'processing_attempts',
        'received_at',
        'next_retry_at',
        'processed_at',
        'last_error_code',
    ];

    /** @return BelongsTo<PaymentMerchantConnection, $this> */
    public function merchantConnection(): BelongsTo
    {
        return $this->belongsTo(PaymentMerchantConnection::class, 'payment_merchant_connection_id');
    }

    /** @return HasMany<PaymentReconciliationException, $this> */
    public function reconciliationExceptions(): HasMany
    {
        return $this->hasMany(PaymentReconciliationException::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'processing_attempts' => 'integer',
            'payload' => 'encrypted:array',
            'received_at' => 'datetime',
            'next_retry_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }
}
