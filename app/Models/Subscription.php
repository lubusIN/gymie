<?php

namespace App\Models;

use App\Enums\MemberActivityType;
use App\Enums\Status;
use App\Enums\SubscriptionActivityType;
use App\Helpers\Helpers;
use App\Observers\SubscriptionCommunicationObserver;
use App\Support\AppConfig;
use Carbon\CarbonInterface;
use Database\Factories\SubscriptionFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Spatie\Activitylog\Models\Activity;

/**
 * @property int $id
 * @property int|null $renewed_from_subscription_id
 * @property int|null $member_id
 * @property int|null $plan_id
 * @property Carbon|null $start_date
 * @property Carbon|null $end_date
 * @property Status|null $status
 * @property-read Member|null $member
 * @property-read Plan|null $plan
 * @property-read Subscription|null $renewedFrom
 * @property-read Collection<int, Subscription> $renewals
 * @property-read int $renewals_count
 * @property-read Collection<int, Invoice> $invoices
 * @property-read Invoice|null $invoice
 * @property-read Collection<int, Activity> $activitiesAsSubject
 */
#[ObservedBy(SubscriptionCommunicationObserver::class)]
class Subscription extends Model
{
    /** @use HasFactory<SubscriptionFactory> */
    use HasFactory, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'renewed_from_subscription_id',
        'member_id',
        'plan_id',
        'start_date',
        'end_date',
        'status',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'status' => Status::class,
        ];
    }

    /** Constrain subscriptions that grant access on the given business date. */
    #[Scope]
    protected function currentAt(Builder $query, CarbonInterface $date): Builder
    {
        return $query
            ->whereDate('start_date', '<=', $date->toDateString())
            ->whereDate('end_date', '>=', $date->toDateString())
            ->whereIn('status', [Status::Ongoing->value, Status::Expiring->value]);
    }

    /** Exclude discarded enrolments (manually expired without payment after invoice cancellation). */
    #[Scope]
    protected function notDiscarded(Builder $query): Builder
    {
        return $query->whereNot(function (Builder $discarded): void {
            $discarded
                ->where('status', Status::Expired->value)
                ->whereDoesntHave('renewals')
                ->whereHas('invoices', function (Builder $invoices): void {
                    $invoices->withTrashed()
                        ->where('status', Status::Cancelled->value)
                        ->where('paid_amount', '<=', 0)
                        ->whereDoesntHave('transactions');
                });
        });
    }

    /**
     * Record subscription lifecycle changes on both relevant timelines.
     */
    protected static function booted(): void
    {
        static::creating(function (self $subscription): void {
            if ($subscription->status === null && $subscription->start_date !== null) {
                $subscription->status = self::resolveInitialStatus(
                    $subscription->start_date,
                    $subscription->end_date,
                );
            }
        });

        static::created(function (self $subscription): void {
            $subscriptionEvent = $subscription->renewed_from_subscription_id
                ? SubscriptionActivityType::SubscriptionRenewed
                : SubscriptionActivityType::SubscriptionCreated;
            $memberEvent = $subscription->renewed_from_subscription_id
                ? MemberActivityType::SubscriptionRenewed
                : MemberActivityType::SubscriptionCreated;
            $properties = [
                'plan' => $subscription->plan?->name,
                'start_date' => $subscription->start_date?->toDateString(),
                'end_date' => $subscription->end_date?->toDateString(),
                'status' => $subscription->status?->value,
            ];

            $subscription->recordActivity($subscriptionEvent, $properties);
            $subscription->member?->recordActivity($memberEvent, $properties);
        });

        static::updated(function (self $subscription): void {
            if (! $subscription->wasChanged('status')) {
                return;
            }

            $properties = [
                'plan' => $subscription->plan?->name,
                'old' => $subscription->getRawOriginal('status'),
                'new' => $subscription->status?->value,
            ];

            $subscription->recordActivity(SubscriptionActivityType::SubscriptionStatusChanged, $properties);
            $subscription->member?->recordActivity(MemberActivityType::SubscriptionStatusChanged, $properties);
        });

        static::updating(function (self $subscription): void {
            if ($subscription->isDirty('status')
                && $subscription->status === Status::Expired
                && $subscription->getRawOriginal('status') === Status::Upcoming->value) {
                $lockedSubscription = self::query()
                    ->withTrashed()
                    ->lockForUpdate()
                    ->find($subscription->getKey());

                $target = $lockedSubscription ?? $subscription;

                if ($target->renewals()->exists() || ! $target->hasCancelledInvoiceWithoutFinancialActivity()) {
                    throw ValidationException::withMessages([
                        'status' => __('app.validation.upcoming_subscription_cannot_expire'),
                    ]);
                }
            }

            $memberChanged = $subscription->isDirty('member_id')
                && (int) $subscription->getRawOriginal('member_id') !== (int) $subscription->member_id;
            $planChanged = $subscription->isDirty('plan_id')
                && (int) $subscription->getRawOriginal('plan_id') !== (int) $subscription->plan_id;

            if (! $memberChanged && ! $planChanged) {
                return;
            }

            $lockedSubscription = self::query()
                ->withTrashed()
                ->lockForUpdate()
                ->find($subscription->getKey());

            if (! ($lockedSubscription?->hasAssociatedInvoice() ?? $subscription->hasAssociatedInvoice())) {
                return;
            }

            $errors = [];
            if ($memberChanged) {
                $errors['member_id'] = __('app.validation.subscription_member_locked_after_invoice');
            }
            if ($planChanged) {
                $errors['plan_id'] = __('app.validation.subscription_plan_locked_after_invoice');
            }

            throw ValidationException::withMessages($errors);
        });

        static::deleting(function (self $subscription): void {
            $lockedSubscription = self::query()
                ->withTrashed()
                ->lockForUpdate()
                ->find($subscription->getKey());

            if ($lockedSubscription?->hasAssociatedInvoice() ?? $subscription->hasAssociatedInvoice()) {
                throw ValidationException::withMessages([
                    'subscription' => __('app.validation.subscription_has_invoice'),
                ]);
            }
        });
    }

    /**
     * Serialize subscription updates against concurrent invoice creation.
     *
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        if (! $this->exists) {
            return parent::save($options);
        }

        return DB::transaction(fn (): bool => parent::save($options), 3);
    }

    /**
     * Serialize subscription deletion against concurrent invoice creation.
     */
    public function delete(): ?bool
    {
        try {
            return DB::transaction(fn (): ?bool => parent::delete(), 3);
        } finally {
            $this->forceDeleting = false;
        }
    }

    /**
     * Determine the initial lifecycle status for a newly created subscription.
     */
    public static function resolveInitialStatus(CarbonInterface|string $startDate, CarbonInterface|string|null $endDate = null): Status
    {
        $timezone = AppConfig::timezone();
        $today = Carbon::today($timezone)->toDateString();
        $start = self::normalizeBusinessDate($startDate, $timezone);

        if ($start !== null && $start > $today) {
            return Status::Upcoming;
        }

        if ($endDate !== null) {
            $end = self::normalizeBusinessDate($endDate, $timezone);

            if ($end !== null) {
                if ($end < $today) {
                    return Status::Expired;
                }

                $expiringThreshold = Carbon::today($timezone)
                    ->addDays(Helpers::getSubscriptionExpiringDays())
                    ->toDateString();

                if ($end <= $expiringThreshold) {
                    return Status::Expiring;
                }
            }
        }

        return Status::Ongoing;
    }

    private static function normalizeBusinessDate(CarbonInterface|string $date, string $timezone): ?string
    {
        if ($date instanceof CarbonInterface) {
            return $date->toDateString();
        }

        $trimmed = trim($date);
        if ($trimmed === '') {
            return null;
        }

        return Carbon::parse($trimmed, $timezone)->toDateString();
    }

    /**
     * Determine whether any invoice (including soft-deleted) exists for this subscription.
     */
    public function hasAssociatedInvoice(): bool
    {
        return $this->invoices()->withTrashed()->exists();
    }

    /**
     * Determine whether this subscription's invoice is cancelled with no recorded financial activity.
     */
    public function hasCancelledInvoiceWithoutFinancialActivity(): bool
    {
        $invoice = $this->invoices()->withTrashed()->first();

        return $invoice instanceof Invoice
            && $invoice->status === Status::Cancelled
            && ! $invoice->hasRecordedFinancialActivity();
    }

    /**
     * Determine whether this subscription is a discarded enrolment (expired after invoice cancellation without payment).
     */
    public function isDiscardedEnrolment(): bool
    {
        return $this->status === Status::Expired
            && ! $this->renewals()->exists()
            && $this->hasCancelledInvoiceWithoutFinancialActivity();
    }

    /**
     * Determine whether this subscription can be manually marked expired.
     */
    public function canBeManuallyExpired(): bool
    {
        if (in_array($this->status, [Status::Ongoing, Status::Expiring], true)) {
            return true;
        }

        return $this->status === Status::Upcoming
            && ! $this->renewals()->exists()
            && $this->hasCancelledInvoiceWithoutFinancialActivity();
    }

    /**
     * Get the activity recorded for this subscription.
     *
     * @return MorphMany<Activity, $this>
     */
    public function activitiesAsSubject(): MorphMany
    {
        return $this->morphMany(Activity::class, 'subject');
    }

    /**
     * Append a business event to the subscription timeline.
     *
     * @param  array<string, mixed>  $properties
     */
    public function recordActivity(SubscriptionActivityType $event, array $properties = []): void
    {
        activity(SubscriptionActivityType::LogName)
            ->performedOn($this)
            ->event($event->value)
            ->withProperties($properties)
            ->log($event->value);
    }

    /**
     * Get the invoices for the subscription.
     *
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * Get the invoice generated for this subscription.
     *
     * @return HasOne<Invoice, $this>
     */
    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }

    /**
     * Get the number of days remaining for a current subscription.
     */
    public function daysRemaining(): ?int
    {
        if (
            $this->start_date === null
            || $this->end_date === null
            || in_array($this->status, [Status::Expired, Status::Renewed], true)
        ) {
            return null;
        }

        $timezone = AppConfig::timezone();
        $today = Carbon::today($timezone);
        $startDate = Carbon::parse($this->start_date->toDateString(), $timezone)->startOfDay();
        $endDate = Carbon::parse($this->end_date->toDateString(), $timezone)->startOfDay();

        if ($startDate->isAfter($today) || $endDate->isBefore($today)) {
            return null;
        }

        $days = (int) $today->diffInDays($endDate, false);

        return max($days, 0);
    }

    /**
     * Get the subscription that this subscription was renewed from, if any.
     *
     * @return BelongsTo<Subscription, $this>
     */
    public function renewedFrom(): BelongsTo
    {
        return $this->belongsTo(self::class, 'renewed_from_subscription_id');
    }

    /**
     * Get the subscriptions that were renewed from this subscription.
     *
     * @return HasMany<Subscription, $this>
     */
    public function renewals(): HasMany
    {
        return $this->hasMany(self::class, 'renewed_from_subscription_id');
    }

    /**
     * The member who owns this subscription.
     *
     * @return BelongsTo<Member, $this>
     */
    public function member(): BelongsTo
    {
        return $this->belongsTo(Member::class);
    }

    /**
     * The plan this subscription is for.
     *
     * @return BelongsTo<Plan, $this>
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}
