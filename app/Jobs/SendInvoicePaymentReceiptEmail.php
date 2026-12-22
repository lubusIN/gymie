<?php

namespace App\Jobs;

use App\Services\Communication\CommunicationDeliveryTracker;
use App\Services\Email\InvoiceEmailSender;
use App\Support\Invoices\InvoiceDocumentNotRenderable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Send the "payment received" receipt email (queued).
 */
class SendInvoicePaymentReceiptEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Number of times the job may be attempted.
     */
    public int $tries = 3;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    /** @var list<int> */
    public array $backoff = [10, 60, 300];

    /**
     * Create a new job instance.
     */
    public function __construct(
        public readonly int $invoiceId,
        public readonly int $invoiceTransactionId,
        public readonly string $toEmail,
        public readonly ?string $note = null,
        public readonly ?int $actorId = null,
        public readonly ?int $deliveryId = null,
        public readonly ?int $attemptVersion = null,
    ) {}

    /**
     * Execute the job.
     */
    public function handle(InvoiceEmailSender $sender): void
    {
        try {
            $sender->sendPaymentReceiptEmail(
                invoiceId: $this->invoiceId,
                transactionId: $this->invoiceTransactionId,
                toEmail: $this->toEmail,
                note: $this->note,
                deliveryId: $this->deliveryId,
                attemptVersion: $this->attemptVersion,
            );
        } catch (InvoiceDocumentNotRenderable $exception) {
            app(CommunicationDeliveryTracker::class)->failed($this->deliveryId, $exception, $this->attemptVersion);
            Log::warning('Skipping payment receipt email: missing required invoice data.', [
                'invoice_id' => $this->invoiceId,
                'invoice_transaction_id' => $this->invoiceTransactionId,
                'missing' => $exception->missingFields(),
            ]);
        }
    }

    public function failed(?Throwable $exception): void
    {
        app(CommunicationDeliveryTracker::class)->failed($this->deliveryId, $exception, $this->attemptVersion);

        Log::error('Invoice payment receipt email job failed permanently.', [
            'invoice_id' => $this->invoiceId,
            'invoice_transaction_id' => $this->invoiceTransactionId,
            'actor_id' => $this->actorId,
            'exception' => $exception,
        ]);
    }
}
