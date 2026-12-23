<?php

namespace App\Models;

use App\Enums\Status;
use App\Enums\SubscriptionActivityType;
use App\Helpers\Helpers;
use App\Observers\InvoiceObserver;
use App\Support\AppConfig;
use App\Support\Billing\Currency;
use App\Support\Billing\InvoiceCalculator;
use App\Support\Billing\TaxRate;
use Carbon\Carbon;
use Database\Factories\InvoiceFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * @property int $id
 * @property string|null $number
 * @property int|null $subscription_id
 * @property Carbon|null $date
 * @property Carbon|null $due_date
 * @property string|null $payment_method
 * @property Status|null $status
 * @property string|null $tax
 * @property string|null $tax_rate
 * @property string|null $currency
 * @property string|null $discount
 * @property string|null $discount_amount
 * @property string|null $discount_note
 * @property string|null $paid_amount
 * @property string|null $total_amount
 * @property string|null $due_amount
 * @property string|null $subscription_fee
 * @property-read Subscription|null $subscription
 * @property-read Collection<int, InvoiceTransaction> $transactions
 */
#[ObservedBy(InvoiceObserver::class)]
class Invoice extends Model
{
    /** @use HasFactory<InvoiceFactory> */
    use HasFactory, SoftDeletes;

    /** @var list<string> */
    protected $observables = ['becameOverdue'];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'number',
        'subscription_id',
        'date',
        'due_date',
        'payment_method',
        'status',
        'tax',
        'discount',
        'discount_amount',
        'discount_note',
        'paid_amount',
        'total_amount',
        'due_amount',
        'subscription_fee',
        'configured_admission_fee',
        'admission_fee',
        'admission_fee_adjusted_by',
        'admission_fee_adjusted_at',
        'admission_fee_adjustment_reason',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'due_date' => 'date',
            'discount' => 'decimal:2',
            'tax' => 'decimal:4',
            'tax_rate' => 'decimal:6',
            'discount_amount' => 'decimal:4',
            'paid_amount' => 'decimal:4',
            'total_amount' => 'decimal:4',
            'due_amount' => 'decimal:4',
            'subscription_fee' => 'decimal:4',
            'configured_admission_fee' => 'decimal:4',
            'admission_fee' => 'decimal:4',
            'admission_fee_adjusted_at' => 'datetime',
            'calculation_version' => 'integer',
            'status' => Status::class,
        ];
    }

    /**
     * The subscription this invoice is for.
     *
     * @return BelongsTo<Subscription, $this>
     */
    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /**
     * Get a human-friendly label for the invoice status.
     *
     * This is useful for tables and UI elements where you want a consistent
     * display label regardless of whether the attribute is currently cast.
     */
    public function getDisplayStatusLabel(): string
    {
        return $this->status?->getLabel() ?? '';
    }

    public function currencyCode(): string
    {
        return $this->currency ?? Helpers::getCurrencyCode();
    }

    /** Legacy invoices were stored with two decimal places, regardless of the current currency. */
    public function moneyPrecision(): int
    {
        return $this->currency === null && $this->exists ? 2 : Currency::precision($this->currencyCode());
    }

    public function formatAmount(float|string|null $amount): string
    {
        return Currency::format((float) $amount, $this->currencyCode());
    }

    public function taxLabel(): string
    {
        return TaxRate::label($this->tax_rate);
    }

    public function calculationVersion(): int
    {
        if ($this->calculation_version !== null) {
            return (int) $this->calculation_version;
        }

        return $this->exists
            ? InvoiceCalculator::CALCULATION_VERSION_LEGACY
            : InvoiceCalculator::CALCULATION_VERSION_TAX_AFTER_DISCOUNT;
    }

    /**
     * Calculate a preview using the same stored or current tax inputs as persistence.
     *
     * @return array{fee: float, admission_fee: float, tax: float, discount_amount: float, total: float, paid: float, due: float}
     */
    public function priceSummary(float $fee, float $discount, float $paid, ?float $admissionFee = null): array
    {
        $keepRecordedTax = $this->exists && (
            $this->tax_rate === null
            || (
                $this->calculationVersion() === InvoiceCalculator::CALCULATION_VERSION_LEGACY
                && $fee === (float) $this->getRawOriginal('subscription_fee')
            )
        );

        return InvoiceCalculator::summary(
            fee: $fee,
            taxRatePercent: (float) ($this->tax_rate ?? ($this->exists ? 0 : Helpers::getTaxRate())),
            discountAmount: $discount,
            paidAmount: $paid,
            precision: $this->moneyPrecision(),
            historicalTax: $keepRecordedTax ? (float) $this->tax : null,
            admissionFee: $admissionFee ?? (float) ($this->admission_fee ?? 0),
            calculationVersion: $this->calculationVersion(),
        );
    }

    public function hasRecordedFinancialActivity(): bool
    {
        return (float) ($this->paid_amount ?? 0) > 0
            || $this->transactions()->exists();
    }

    public function belongsToSubscription(): bool
    {
        return $this->subscription_id !== null
            || $this->subscription()->withTrashed()->exists();
    }

    /**
     * Get the transactions for the invoice.
     *
     * @return HasMany<InvoiceTransaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(InvoiceTransaction::class);
    }

    /**
     * Sync the invoice's paid_amount, due_amount, and status based on its transactions.
     */
    public function syncFromTransactions(): void
    {
        $previousStatus = $this->status?->value;
        $paymentsTotal = (float) $this->transactions()
            ->where('type', 'payment')
            ->sum('amount');

        $refundsTotal = (float) $this->transactions()
            ->where('type', 'refund')
            ->sum('amount');
        $ledger = InvoiceCalculator::ledger(
            totalAmount: (float) ($this->total_amount ?? 0),
            paymentsTotal: $paymentsTotal,
            refundsTotal: $refundsTotal,
            currentStatus: $previousStatus,
            isPastDue: $this->due_date !== null
                && $this->due_date->lt(Carbon::today(AppConfig::timezone())),
        );

        $this->newQuery()
            ->whereKey($this->getKey())
            ->update([
                'paid_amount' => $ledger['paid'],
                'due_amount' => $ledger['due'],
                'status' => $ledger['status'],
            ]);

        $this->refresh();

        $currentStatus = $this->status?->value;

        if ($previousStatus !== null && $previousStatus !== $currentStatus) {
            $this->recordSubscriptionActivity(SubscriptionActivityType::InvoiceStatusChanged, [
                'old' => $previousStatus,
                'new' => $currentStatus,
            ]);

            if ($currentStatus === Status::Overdue->value) {
                $this->fireModelEvent('becameOverdue', false);
            }
        }
    }

    /**
     * Register invoice calculations and transaction synchronization hooks.
     */
    protected static function booted(): void
    {
        static::saving(fn (self $invoice) => $invoice->prepareForSaving());
        static::created(fn (self $invoice) => $invoice->recordCreation());
        static::updated(fn (self $invoice) => $invoice->recordUpdate());
        static::deleting(function (self $invoice): void {
            $lockedInvoice = self::query()
                ->withTrashed()
                ->lockForUpdate()
                ->find($invoice->getKey());

            $target = $lockedInvoice ?? $invoice;

            if ($target->hasRecordedFinancialActivity()) {
                throw ValidationException::withMessages([
                    'invoice' => __('app.validation.invoice_has_financial_history'),
                ]);
            }

            if ($target->belongsToSubscription()) {
                throw ValidationException::withMessages([
                    'invoice' => __('app.validation.invoice_belongs_to_subscription'),
                ]);
            }
        });
    }

    /**
     * Serialize invoice persistence against concurrent subscription deletion or updates.
     *
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        return DB::transaction(fn (): bool => parent::save($options), 3);
    }

    /**
     * Serialize invoice soft-delete and force-delete against concurrent payment writes.
     */
    public function delete(): ?bool
    {
        try {
            return DB::transaction(fn (): ?bool => parent::delete(), 3);
        } finally {
            $this->forceDeleting = false;
        }
    }

    /** Normalize generated identifiers and financial totals before persistence. */
    private function prepareForSaving(): void
    {
        if (! $this->exists && $this->subscription_id !== null) {
            $lockedSubscription = Subscription::query()
                ->withTrashed()
                ->lockForUpdate()
                ->find($this->subscription_id);

            if (! $lockedSubscription instanceof Subscription || $lockedSubscription->trashed()) {
                throw ValidationException::withMessages([
                    'subscription_id' => __('validation.exists', ['attribute' => 'subscription']),
                ]);
            }
        }

        if (! $this->number) {
            $this->number = Helpers::generateLastNumber('invoice', self::class, $this->date);
        }

        Helpers::updateLastNumber('invoice', $this->number, $this->date);

        if ($this->exists) {
            $originalSubscriptionId = $this->getRawOriginal('subscription_id');
            if ($this->isDirty('subscription_id')
                && $originalSubscriptionId !== null
                && (int) $this->getAttribute('subscription_id') !== (int) $originalSubscriptionId) {
                throw ValidationException::withMessages([
                    'subscription_id' => __('app.validation.invoice_subscription_immutable'),
                ]);
            }

            foreach ([
                'tax',
                'tax_rate',
                'currency',
                'calculation_version',
                'configured_admission_fee',
                'admission_fee',
                'admission_fee_adjusted_by',
                'admission_fee_adjusted_at',
                'admission_fee_adjustment_reason',
                'total_amount',
                'paid_amount',
                'due_amount',
            ] as $field) {
                $this->setAttribute($field, $this->getRawOriginal($field));
            }

            $amountsChanged = array_any(['subscription_fee', 'discount_amount', 'discount'], fn (string $field): bool => (float) $this->getAttribute($field) !== (float) $this->getOriginal($field));
            if (! $amountsChanged) {
                return;
            }
        } else {
            $this->tax_rate = Helpers::getTaxRate();
            $this->currency = Helpers::getCurrencyCode();
            $this->calculation_version = InvoiceCalculator::CALCULATION_VERSION_TAX_AFTER_DISCOUNT;
            $this->configured_admission_fee ??= 0;
            $this->admission_fee ??= 0;
        }

        $attributes = $this->getAttributes();
        $fee = (float) ($attributes['subscription_fee'] ?? 0);
        $admissionFee = (float) ($attributes['admission_fee'] ?? 0);
        $discount = (float) ($attributes['discount_amount'] ?? 0);

        if ($fee < 0 || $admissionFee < 0 || $discount < 0) {
            throw ValidationException::withMessages([
                'subscription_fee' => __('app.validation.payment_amount_precision'),
            ]);
        }

        if ((! $this->exists && $this->discount_amount === null) || ($this->exists && $this->isDirty('discount') && ! $this->isDirty('discount_amount'))) {
            $discount = InvoiceCalculator::percentageDiscount($fee, (float) $this->discount, $this->moneyPrecision());
        }

        $summary = $this->priceSummary($fee, $discount, (float) ($attributes['paid_amount'] ?? 0), $admissionFee);

        $this->subscription_fee = $summary['fee'];
        $this->admission_fee = $summary['admission_fee'];
        $this->discount_amount = $summary['discount_amount'];
        if ($this->tax_rate !== null) {
            $this->tax = $summary['tax'];
        }
        $this->total_amount = $summary['total'];
        if (! $this->exists) {
            $this->paid_amount = $summary['paid'];
        }
    }

    /** Record the invoice and convert an initial paid amount into a ledger entry. */
    private function recordCreation(): void
    {
        $this->recordSubscriptionActivity(SubscriptionActivityType::InvoiceCreated, [
            'amount' => (float) ($this->total_amount ?? 0),
            'status' => $this->status?->value,
        ]);

        $this->recordInitialPayment();
        $this->syncFromTransactions();
    }

    /** Record a status transition before reconciling the ledger again. */
    private function recordUpdate(): void
    {
        if ($this->wasChanged('status')) {
            $this->recordSubscriptionActivity(SubscriptionActivityType::InvoiceStatusChanged, [
                'old' => $this->getRawOriginal('status'),
                'new' => $this->status?->value,
            ]);

            if ($this->status === Status::Overdue) {
                $this->fireModelEvent('becameOverdue', false);
            }
        }

        if (
            $this->wasChanged('total_amount')
            || ($this->status === Status::Cancelled && $this->wasChanged('status'))
            || ($this->tax_rate !== null && $this->wasChanged(['due_date', 'status']))
        ) {
            $this->syncFromTransactions();
        }
    }

    /** Persist the initial payment supplied with a newly created invoice. */
    private function recordInitialPayment(): void
    {
        $paidAmount = min(
            max((float) ($this->paid_amount ?? 0), 0),
            (float) ($this->total_amount ?? 0),
        );

        if ($paidAmount <= 0) {
            return;
        }

        $transaction = new InvoiceTransaction([
            'type' => 'payment',
            'amount' => $paidAmount,
            'occurred_at' => now()->timezone(AppConfig::timezone()),
            'payment_method' => $this->payment_method,
            'note' => 'Initial payment',
            'created_by' => auth()->id(),
        ]);
        $gymId = $this->getAttribute('gym_id');

        if (filled($gymId)) {
            $transaction->setAttribute('gym_id', $gymId);
        }

        $transaction->invoice()->associate($this);
        $transaction->saveQuietly();
        $transaction->recordSubscriptionActivity();
    }

    /**
     * Append an invoice event to the related subscription timeline.
     *
     * @param  array<string, mixed>  $properties
     */
    private function recordSubscriptionActivity(SubscriptionActivityType $event, array $properties): void
    {
        $this->loadMissing('subscription');

        $this->subscription?->recordActivity($event, [
            'invoice' => $this->number,
            ...$properties,
        ]);
    }
}
