<?php

namespace App\Models;

use Database\Factories\PaymentRefundFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A provider refund request and its confirmed lifecycle state.
 *
 * @property int $id
 * @property string $public_id
 * @property int $payment_id
 * @property int $invoice_id
 * @property int|null $payment_allocation_id
 * @property int|null $payment_reconciliation_exception_id
 * @property int $payment_merchant_connection_id
 * @property string $provider
 * @property string $provider_account_id
 * @property string $mode
 * @property string|null $provider_refund_id
 * @property int $amount_minor
 * @property string $currency
 * @property string $status
 * @property string $idempotency_key
 * @property string|null $reason
 * @property int|null $requested_by
 * @property string|null $failure_code
 * @property Carbon|null $provider_event_at
 * @property Carbon|null $submitted_at
 * @property Carbon|null $completed_at
 * @property Carbon|null $failed_at
 */
class PaymentRefund extends Model
{
    /** @use HasFactory<PaymentRefundFactory> */
    use HasFactory;

    public const StatusPending = 'pending';

    public const StatusSucceeded = 'succeeded';

    public const StatusFailed = 'failed';

    /** @var list<string> */
    protected $fillable = [
        'public_id',
        'payment_id',
        'invoice_id',
        'payment_allocation_id',
        'payment_reconciliation_exception_id',
        'payment_merchant_connection_id',
        'provider',
        'provider_account_id',
        'mode',
        'provider_refund_id',
        'amount_minor',
        'currency',
        'status',
        'idempotency_key',
        'reason',
        'requested_by',
        'failure_code',
        'provider_event_at',
        'submitted_at',
        'completed_at',
        'failed_at',
    ];

    /** @return BelongsTo<Payment, $this> */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    /** @return BelongsTo<Invoice, $this> */
    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    /** @return BelongsTo<PaymentAllocation, $this> */
    public function allocation(): BelongsTo
    {
        return $this->belongsTo(PaymentAllocation::class, 'payment_allocation_id');
    }

    /** @return BelongsTo<PaymentReconciliationException, $this> */
    public function reconciliationException(): BelongsTo
    {
        return $this->belongsTo(
            PaymentReconciliationException::class,
            'payment_reconciliation_exception_id',
        );
    }

    /** @return BelongsTo<PaymentMerchantConnection, $this> */
    public function merchantConnection(): BelongsTo
    {
        return $this->belongsTo(PaymentMerchantConnection::class, 'payment_merchant_connection_id');
    }

    /** @return BelongsTo<User, $this> */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'provider_event_at' => 'datetime',
            'submitted_at' => 'datetime',
            'completed_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $refund): void {
            $refund->public_id = $refund->public_id ?: (string) Str::uuid();
            $refund->idempotency_key = $refund->idempotency_key ?: (string) Str::uuid();
        });
    }
}
