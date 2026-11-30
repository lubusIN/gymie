<?php

namespace App\Jobs;

use App\Models\PaymentAllocation;
use App\Models\PaymentOutboxEvent;
use App\Services\Payments\SubscriptionPaymentFulfillmentService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class ProcessPaymentOutboxEvent implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 30;

    public bool $manualRetry = false;

    public function __construct(public int $outboxEventId, bool $manualRetry = false)
    {
        $this->manualRetry = $manualRetry;
    }

    public function tries(): int
    {
        return $this->manualRetry ? 1 : $this->tries;
    }

    public function uniqueId(): string
    {
        return (string) $this->outboxEventId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function handle(SubscriptionPaymentFulfillmentService $fulfillments): void
    {
        $retryLimit = max((int) config('payments.automatic_retry_limit', 10), 1);

        $claimed = PaymentOutboxEvent::query()
            ->whereKey($this->outboxEventId)
            ->whereIn('state', ['pending', 'failed'])
            ->when(! $this->manualRetry, fn ($query) => $query->where('attempts', '<', $retryLimit))
            ->update([
                'state' => 'processing',
                'attempts' => DB::raw('attempts + 1'),
                'last_error_code' => null,
            ]);

        if ($claimed === 0) {
            return;
        }

        $event = PaymentOutboxEvent::query()->findOrFail($this->outboxEventId);

        try {
            match ($event->event_type) {
                'payment.allocated' => $fulfillments->fulfill(
                    PaymentAllocation::query()->findOrFail($event->aggregate_id),
                ),
                default => null,
            };

            $event->update([
                'state' => 'processed',
                'processed_at' => now(),
                'last_error_code' => null,
            ]);
        } catch (Throwable $exception) {
            $event->update([
                'state' => 'failed',
                'available_at' => now()->addMinutes(5),
                'last_error_code' => class_basename($exception),
            ]);

            if ($event->attempts === $retryLimit) {
                Log::warning('Payment fulfillment exhausted automatic retries', ['outbox_id' => $event->getKey()]);
            }

            throw $exception;
        }
    }
}
