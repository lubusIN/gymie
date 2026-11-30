<?php

namespace App\Models;

use Database\Factories\PaymentIntentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $public_id
 * @property int $payment_merchant_connection_id
 * @property int $invoice_id
 * @property int $amount_minor
 * @property string $currency
 * @property string $invoice_snapshot_hash
 * @property string $idempotency_key
 * @property string $checkout_scope
 * @property string $status
 * @property Carbon|null $expires_at
 * @property Carbon|null $last_status_checked_at
 */
class PaymentIntent extends Model
{
    /** @use HasFactory<PaymentIntentFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'public_id',
        'payment_merchant_connection_id',
        'invoice_id',
        'amount_minor',
        'currency',
        'invoice_snapshot_hash',
        'idempotency_key',
        'checkout_scope',
        'status',
        'expires_at',
        'last_status_checked_at',
    ];

    /** @return BelongsTo<PaymentMerchantConnection, $this> */
    public function merchantConnection(): BelongsTo
    {
        return $this->belongsTo(PaymentMerchantConnection::class, 'payment_merchant_connection_id');
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return HasMany<InvoicePaymentAttempt, $this> */
    public function attempts(): HasMany
    {
        return $this->hasMany(InvoicePaymentAttempt::class);
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'expires_at' => 'datetime',
            'last_status_checked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $intent): void {
            $intent->public_id = $intent->public_id ?: (string) Str::uuid();
        });
    }
}
