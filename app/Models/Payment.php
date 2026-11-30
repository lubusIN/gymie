<?php

namespace App\Models;

use Database\Factories\PaymentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Immutable mirror of one provider-confirmed collection.
 *
 * @property int $id
 * @property int $invoice_payment_attempt_id
 * @property int $payment_merchant_connection_id
 * @property string $provider
 * @property string $provider_account_id
 * @property string $mode
 * @property string $provider_payment_id
 * @property int $amount_minor
 * @property string $currency
 * @property string $status
 * @property Carbon $captured_at
 */
class Payment extends Model
{
    /** @use HasFactory<PaymentFactory> */
    use HasFactory;

    /** @var list<string> */
    protected $fillable = [
        'public_id',
        'invoice_payment_attempt_id',
        'payment_merchant_connection_id',
        'provider',
        'provider_account_id',
        'mode',
        'provider_payment_id',
        'amount_minor',
        'currency',
        'status',
        'payment_method_category',
        'provider_reference',
        'captured_at',
    ];

    /** @return BelongsTo<InvoicePaymentAttempt, $this> */
    public function attempt(): BelongsTo
    {
        return $this->belongsTo(InvoicePaymentAttempt::class, 'invoice_payment_attempt_id');
    }

    /** @return BelongsTo<PaymentMerchantConnection, $this> */
    public function merchantConnection(): BelongsTo
    {
        return $this->belongsTo(PaymentMerchantConnection::class, 'payment_merchant_connection_id');
    }

    /** @return HasMany<PaymentAllocation, $this> */
    public function allocations(): HasMany
    {
        return $this->hasMany(PaymentAllocation::class);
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
            'amount_minor' => 'integer',
            'captured_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $payment): void {
            $payment->public_id = $payment->public_id ?: (string) Str::uuid();
        });
    }
}
