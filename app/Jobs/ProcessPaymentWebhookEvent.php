<?php

namespace App\Jobs;

use App\Models\PaymentWebhookEvent;
use App\Services\Payments\InvoiceWebhookService;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ProcessPaymentWebhookEvent implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 30;

    public bool $manualReplay = false;

    public function __construct(public int $webhookEventId, bool $manualReplay = false)
    {
        $this->manualReplay = $manualReplay;
    }

    public function tries(): int
    {
        return $this->manualReplay ? 1 : $this->tries;
    }

    public function uniqueId(): string
    {
        return (string) $this->webhookEventId;
    }

    /** @return list<int> */
    public function backoff(): array
    {
        return [10, 60, 300, 900];
    }

    public function handle(InvoiceWebhookService $webhooks): void
    {
        $event = PaymentWebhookEvent::query()->find($this->webhookEventId);

        if ($event !== null) {
            $webhooks->process($event, $this->manualReplay);
        }
    }
}
