<?php

namespace App\Services\Payments;

use App\Jobs\ProcessPaymentOutboxEvent;
use App\Models\PaymentOutboxEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class PaymentRecoveryService
{
    /** Retry one failed, idempotent membership-fulfillment event. */
    public function retryFulfillment(PaymentOutboxEvent $event, ?int $retriedBy): void
    {
        $eventId = DB::transaction(function () use ($event, $retriedBy): int {
            $lockedEvent = PaymentOutboxEvent::query()
                ->lockForUpdate()
                ->findOrFail($event->getKey());

            if (
                $lockedEvent->state !== 'failed'
                || $lockedEvent->event_type !== 'payment.allocated'
                || $lockedEvent->aggregate_type !== 'payment_allocation'
            ) {
                throw ValidationException::withMessages([
                    'payment_recovery' => __('app.payments.fulfillment_not_retryable'),
                ]);
            }

            $lockedEvent->update([
                'state' => 'pending',
                'available_at' => now(),
                'last_error_code' => null,
                'last_retried_by' => $retriedBy,
                'last_retried_at' => now(),
            ]);

            return $lockedEvent->getKey();
        }, 3);

        ProcessPaymentOutboxEvent::dispatch($eventId, manualRetry: true)->afterCommit();
    }
}
