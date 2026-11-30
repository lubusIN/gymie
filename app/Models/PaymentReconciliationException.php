<?php

namespace App\Models;

use Database\Factories\PaymentReconciliationExceptionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PaymentReconciliationException extends Model
{
    /** @use HasFactory<PaymentReconciliationExceptionFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'payment_merchant_connection_id',
        'payment_id',
        'invoice_payment_attempt_id',
        'payment_webhook_event_id',
        'invoice_id',
        'reason_code',
        'status',
        'evidence',
        'resolved_by',
        'resolved_at',
        'resolution_note',
    ];

    /** @return BelongsTo<PaymentMerchantConnection, $this> */
    public function merchantConnection(): BelongsTo
    {
        return $this->belongsTo(PaymentMerchantConnection::class, 'payment_merchant_connection_id');
    }

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /** @return BelongsTo<InvoicePaymentAttempt, $this> */
    public function attempt(): BelongsTo
    {
        return $this->belongsTo(InvoicePaymentAttempt::class, 'invoice_payment_attempt_id');
    }

    /** @return BelongsTo<PaymentWebhookEvent, $this> */
    public function webhookEvent(): BelongsTo
    {
        return $this->belongsTo(PaymentWebhookEvent::class, 'payment_webhook_event_id');
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<User, $this> */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    /** @return HasMany<PaymentRefund, $this> */
    public function refunds(): HasMany
    {
        return $this->hasMany(PaymentRefund::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'evidence' => 'array',
            'resolved_at' => 'datetime',
        ];
    }
}
