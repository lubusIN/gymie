<?php

namespace App\Console\Commands;

use App\Jobs\ProcessPaymentOutboxEvent;
use App\Models\PaymentOutboxEvent;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('gymie:payment-outbox:retry')]
#[Description('Retry due and interrupted payment outbox events')]
class RetryPendingPaymentOutboxEvents extends Command
{
    public function handle(): int
    {
        $retryLimit = max((int) config('payments.automatic_retry_limit', 10), 1);

        PaymentOutboxEvent::query()
            ->where('state', 'processing')
            ->where('updated_at', '<=', now()->subMinutes(5))
            ->update([
                'state' => 'failed',
                'available_at' => now(),
                'last_error_code' => 'processing_interrupted',
            ]);

        PaymentOutboxEvent::query()
            ->whereIn('state', ['pending', 'failed'])
            ->where('attempts', '<', $retryLimit)
            ->where(function ($query): void {
                $query->whereNull('available_at')
                    ->orWhere('available_at', '<=', now());
            })
            ->orderBy('id')
            ->chunkById(100, function ($events): void {
                foreach ($events as $event) {
                    ProcessPaymentOutboxEvent::dispatch($event->getKey());
                }
            });

        return self::SUCCESS;
    }
}
