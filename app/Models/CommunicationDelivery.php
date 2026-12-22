<?php

namespace App\Models;

use App\Enums\CommunicationDeliveryStatus;
use Carbon\CarbonInterface;
use Database\Factories\CommunicationDeliveryFactory;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class CommunicationDelivery extends Model
{
    /** @use HasFactory<CommunicationDeliveryFactory> */
    use HasFactory;

    /** @var int */
    public const STALE_QUEUED_MINUTES = 60;

    /** @var list<string> */
    protected $fillable = [
        'communication_template_id',
        'actor_id',
        'related_type',
        'related_id',
        'channel',
        'recipient',
        'subject',
        'status',
        'attempt_version',
        'is_test',
        'queued_at',
        'sent_at',
        'failed_at',
        'failure_reason',
        'retry_payload',
    ];

    /** @var list<string> */
    protected $hidden = [
        'retry_payload',
    ];

    /** Determine whether this failed delivery contains enough context to retry safely. */
    public function canBeRetried(): bool
    {
        return $this->status === CommunicationDeliveryStatus::Failed
            && is_array($this->retry_payload)
            && filled($this->retry_payload['handler'] ?? null);
    }

    /** Determine whether this delivery has remained queued beyond the stale threshold. */
    public function isStaleQueued(?CarbonInterface $now = null): bool
    {
        if ($this->status !== CommunicationDeliveryStatus::Queued || $this->queued_at === null) {
            return false;
        }

        $reference = ($now?->copy() ?? now())->utc()->startOfSecond();

        return $this->queued_at->copy()->utc()->startOfSecond()->lt(
            $reference->subMinutes(self::STALE_QUEUED_MINUTES),
        );
    }

    /** Determine whether this delivery is a completed/terminal test delivery eligible for deletion. */
    public function canBeDeleted(): bool
    {
        return $this->is_test === true
            && in_array($this->status, [
                CommunicationDeliveryStatus::Sent,
                CommunicationDeliveryStatus::Failed,
                CommunicationDeliveryStatus::Skipped,
            ], true);
    }

    protected static function booted(): void
    {
        static::deleting(function (CommunicationDelivery $delivery): void {
            if (! $delivery->canBeDeleted()) {
                throw new AuthorizationException(__('app.communication.validation.delivery_not_deletable'));
            }
        });
    }

    /** @return BelongsTo<CommunicationTemplate, $this> */
    public function template(): BelongsTo
    {
        return $this->belongsTo(CommunicationTemplate::class, 'communication_template_id')->withTrashed();
    }

    /** @return BelongsTo<User, $this> */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** @return MorphTo<Model, $this> */
    public function related(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => CommunicationDeliveryStatus::class,
            'attempt_version' => 'integer',
            'is_test' => 'boolean',
            'queued_at' => 'datetime',
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',
            'retry_payload' => 'encrypted:array',
        ];
    }
}
