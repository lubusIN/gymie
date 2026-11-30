<?php

namespace App\Models;

use App\Support\Payments\Money;
use Database\Factories\InvoicePaymentAttemptFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $public_id
 * @property int $payment_intent_id
 * @property int $payment_merchant_connection_id
 * @property int $invoice_id
 * @property string $provider
 * @property string $provider_account_id
 * @property string $mode
 * @property string $status
 * @property int $amount_minor
 * @property-read string $amount
 * @property string $currency
 * @property int $attempt_number
 * @property string $provider_request_key
 * @property string|null $provider_reference
 * @property string|null $provider_payment_reference
 * @property int|null $received_amount_minor
 * @property-read string|null $received_amount
 * @property string|null $received_currency
 * @property string|null $checkout_url
 * @property Carbon|null $expires_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $failed_at
 * @property Carbon|null $provider_event_at
 * @property Carbon|null $reviewed_at
 * @property int|null $reviewed_by
 * @property string|null $review_note
 * @property string|null $failure_reason
 * @property-read Invoice $invoice
 * @property-read PaymentIntent $paymentIntent
 * @property-read PaymentMerchantConnection $merchantConnection
 */
class InvoicePaymentAttempt extends Model
{
    /** @use HasFactory<InvoicePaymentAttemptFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'currency' => 'INR',
    ];

    public const string StatusPending = 'pending';

    public const string StatusProcessing = 'processing';

    public const string StatusPaid = 'paid';

    public const string StatusFailed = 'failed';

    public const string StatusReview = 'review';

    public const string StatusRefunded = 'refunded';

    public const string StatusCancelled = 'cancelled';

    public const string StatusExpired = 'expired';

    /** @var list<string> */
    protected $fillable = [
        'public_id',
        'payment_intent_id',
        'payment_merchant_connection_id',
        'invoice_id',
        'provider',
        'provider_account_id',
        'mode',
        'status',
        'amount',
        'amount_minor',
        'currency',
        'attempt_number',
        'provider_request_key',
        'provider_reference',
        'provider_payment_reference',
        'received_amount',
        'received_amount_minor',
        'received_currency',
        'checkout_url',
        'expires_at',
        'completed_at',
        'failed_at',
        'provider_event_at',
        'reviewed_at',
        'reviewed_by',
        'review_note',
        'failure_reason',
        'error_code',
        'error_category',
    ];

    /** @return BelongsTo<PaymentIntent, $this> */
    public function paymentIntent(): BelongsTo
    {
        return $this->belongsTo(PaymentIntent::class);
    }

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

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /** @return HasMany<PaymentReconciliationException, $this> */
    public function reconciliationExceptions(): HasMany
    {
        return $this->hasMany(PaymentReconciliationException::class);
    }

    /** Scope attempts that can still receive a successful provider event. */
    public function scopeUnsettled(Builder $query): Builder
    {
        return $query->whereNull('completed_at');
    }

    /** Use the unguessable public identifier in member-facing URLs. */
    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function razorpayReceipt(): string
    {
        return 'invoice-'.$this->invoice_id.'-'.$this->getKey();
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'received_amount_minor' => 'integer',
            'attempt_number' => 'integer',
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
            'failed_at' => 'datetime',
            'provider_event_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $attempt): void {
            $attempt->public_id = $attempt->public_id ?: (string) Str::uuid();
            $attempt->provider_request_key = $attempt->provider_request_key ?: (string) Str::uuid();
        });
    }

    /** Preserve the existing display API while storing only exact minor units. */
    protected function amount(): Attribute
    {
        return Attribute::make(
            get: fn (): string => Money::fromMinor($this->amount_minor, $this->currency)->toDecimal(),
            set: fn (int|string $value): array => [
                'amount_minor' => Money::fromDecimal($value, $this->currency)->minorAmount,
            ],
        );
    }

    /** Preserve the existing review API while storing only exact minor units. */
    protected function receivedAmount(): Attribute
    {
        return Attribute::make(
            get: fn (): ?string => $this->received_amount_minor === null
                ? null
                : Money::fromMinor(
                    $this->received_amount_minor,
                    $this->received_currency ?? $this->currency,
                )->toDecimal(),
            set: fn (int|string|null $value): array => [
                'received_amount_minor' => $value === null
                    ? null
                    : Money::fromDecimal($value, $this->received_currency ?? $this->currency)->minorAmount,
            ],
        );
    }
}
