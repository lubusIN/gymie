<?php

namespace App\Models;

use App\Enums\EnquiryActivityType;
use App\Enums\Status;
use App\Observers\FollowUpCommunicationObserver;
use App\Support\AppConfig;
use Database\Factories\FollowUpFactory;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int|null $enquiry_id
 * @property int|null $user_id
 * @property Carbon|null $schedule_date
 * @property string|null $method
 * @property string|null $outcome
 * @property Status|null $status
 * @property-read Enquiry|null $enquiry
 * @property-read User|null $user
 */
#[ObservedBy(FollowUpCommunicationObserver::class)]
class FollowUp extends Model
{
    /** @use HasFactory<FollowUpFactory> */
    use HasFactory, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'enquiry_id',
        'user_id',
        'schedule_date',
        'method',
        'outcome',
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
            'schedule_date' => 'date',
            'status' => Status::class,
        ];
    }

    /**
     * Get the enquiry for the follow-up.
     *
     * @return BelongsTo<Enquiry, $this>
     */
    public function enquiry(): BelongsTo
    {
        return $this->belongsTo(Enquiry::class);
    }

    /**
     * Get the user for the follow-up.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Resolve the operational display label and semantic color for the follow-up.
     *
     * @return array{label: string, color: string}
     */
    public function displayStatus(): array
    {
        if ($this->status === Status::Done) {
            return [
                'label' => __('app.follow_up_status.completed'),
                'color' => 'success',
            ];
        }

        if ($this->status === Status::Pending && $this->schedule_date !== null) {
            $today = today(AppConfig::timezone());

            if ($this->schedule_date->isBefore($today)) {
                return [
                    'label' => __('app.follow_up_status.overdue'),
                    'color' => 'danger',
                ];
            }

            if ($this->schedule_date->isSameDay($today)) {
                return [
                    'label' => __('app.follow_up_status.due_today'),
                    'color' => 'warning',
                ];
            }

            return [
                'label' => __('app.follow_up_status.upcoming'),
                'color' => 'info',
            ];
        }

        return [
            'label' => $this->status?->getLabel() ?? '—',
            'color' => $this->status?->getColor() ?? 'gray',
        ];
    }

    /**
     * Scope follow-ups included in the operational tabs.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOperational(Builder $query): Builder
    {
        return $query->whereIn('status', [Status::Pending->value, Status::Done->value]);
    }

    /**
     * Scope pending follow-ups scheduled before the current workspace date.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeOverdue(Builder $query, ?string $today = null): Builder
    {
        $today ??= today(AppConfig::timezone())->toDateString();

        return $query
            ->where('status', Status::Pending->value)
            ->whereDate('schedule_date', '<', $today);
    }

    /**
     * Scope pending follow-ups scheduled on the current workspace date.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeDueToday(Builder $query, ?string $today = null): Builder
    {
        $today ??= today(AppConfig::timezone())->toDateString();

        return $query
            ->where('status', Status::Pending->value)
            ->whereDate('schedule_date', $today);
    }

    /**
     * Scope pending follow-ups scheduled after the current workspace date.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeUpcoming(Builder $query, ?string $today = null): Builder
    {
        $today ??= today(AppConfig::timezone())->toDateString();

        return $query
            ->where('status', Status::Pending->value)
            ->whereDate('schedule_date', '>', $today);
    }

    /**
     * Scope completed follow-ups.
     *
     * @param  Builder<self>  $query
     * @return Builder<self>
     */
    public function scopeCompleted(Builder $query): Builder
    {
        return $query->where('status', Status::Done->value);
    }

    /**
     * Synchronize the owning enquiry whenever its follow-up queue changes.
     */
    protected static function booted(): void
    {
        static::created(function (self $followUp): void {
            $followUp->enquiry?->recordActivity(EnquiryActivityType::FollowUpScheduled, [
                'follow_up_id' => $followUp->getKey(),
                'method' => $followUp->method,
                'schedule_date' => $followUp->schedule_date?->toDateString(),
            ]);
        });

        static::updated(function (self $followUp): void {
            if (! $followUp->wasChanged('status') || $followUp->status !== Status::Done) {
                return;
            }

            $followUp->enquiry?->recordActivity(EnquiryActivityType::FollowUpCompleted, [
                'follow_up_id' => $followUp->getKey(),
                'outcome' => $followUp->outcome,
            ]);
        });

        $synchronizeEnquiry = static function (self $followUp): void {
            $followUp->enquiry?->synchronizePipelineStatus();
        };

        static::saved($synchronizeEnquiry);
        static::deleted($synchronizeEnquiry);
        static::restored($synchronizeEnquiry);
    }
}
