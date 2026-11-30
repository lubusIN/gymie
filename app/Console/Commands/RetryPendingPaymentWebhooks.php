<?php

namespace App\Console\Commands;

use App\Jobs\ProcessPaymentWebhookEvent;
use App\Models\PaymentWebhookEvent;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('gymie:payment-webhooks:retry {--event= : Replay a stored failed or quarantined event by internal ID} {--list : List quarantined and exhausted events}')]
#[Description('Retry due and interrupted payment webhook inbox events')]
class RetryPendingPaymentWebhooks extends Command
{
    public function handle(): int
    {
        $retryLimit = max((int) config('payments.automatic_retry_limit', 10), 1);

        if ($this->option('list')) {
            PaymentWebhookEvent::query()
                ->where(fn ($query) => $query->where('processing_status', 'quarantined')
                    ->orWhere(fn ($failed) => $failed->where('processing_status', 'failed')->where('processing_attempts', '>=', $retryLimit)))
                ->orderBy('id')
                ->chunkById(100, function ($events): void {
                    foreach ($events as $event) {
                        $this->line("#{$event->id} {$event->provider} {$event->processing_status} ({$event->processing_attempts} attempts)");
                    }
                });

            return self::SUCCESS;
        }

        if (($eventId = $this->option('event')) !== null) {
            $event = ctype_digit((string) $eventId) ? PaymentWebhookEvent::query()->find($eventId) : null;

            if ($event === null || ! in_array($event->processing_status, ['failed', 'quarantined'], true)) {
                $this->error('Only stored failed or quarantined payment webhooks can be replayed.');

                return self::FAILURE;
            }

            ProcessPaymentWebhookEvent::dispatch($event->getKey(), manualReplay: true);
            $this->info("Webhook #{$event->id} submitted for replay.");

            return self::SUCCESS;
        }

        PaymentWebhookEvent::query()
            ->where('processing_status', 'processing')
            ->where('updated_at', '<=', now()->subMinutes(5))
            ->update([
                'processing_status' => 'failed',
                'next_retry_at' => now(),
                'last_error_code' => 'processing_interrupted',
            ]);

        PaymentWebhookEvent::query()
            ->whereIn('processing_status', ['received', 'failed'])
            ->where('processing_attempts', '<', $retryLimit)
            ->where(function ($query): void {
                $query->whereNull('next_retry_at')
                    ->orWhere('next_retry_at', '<=', now());
            })
            ->orderBy('id')
            ->chunkById(100, function ($events): void {
                foreach ($events as $event) {
                    ProcessPaymentWebhookEvent::dispatch($event->getKey());
                }
            });

        return self::SUCCESS;
    }
}
