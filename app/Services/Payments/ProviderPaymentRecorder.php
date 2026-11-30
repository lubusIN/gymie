<?php

namespace App\Services\Payments;

use App\Jobs\ProcessPaymentOutboxEvent;
use App\Models\Invoice;
use App\Models\InvoicePaymentAttempt;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentOutboxEvent;
use App\Services\Invoices\InvoiceTransactionService;
use App\Support\Payments\Money;
use Carbon\CarbonInterface;
use LogicException;

final readonly class ProviderPaymentRecorder
{
    public function __construct(
        private InvoiceTransactionService $transactions,
    ) {}

    /** Persist one provider-confirmed collection independently of invoice allocation. */
    public function capture(
        InvoicePaymentAttempt $attempt,
        int $amountMinor,
        string $currency,
        string $providerPaymentId,
        CarbonInterface $capturedAt,
    ): Payment {
        $payment = Payment::query()->firstOrCreate(
            [
                'provider' => $attempt->provider,
                'provider_account_id' => $attempt->provider_account_id,
                'mode' => $attempt->mode,
                'provider_payment_id' => $providerPaymentId,
            ],
            [
                'invoice_payment_attempt_id' => $attempt->getKey(),
                'payment_merchant_connection_id' => $attempt->payment_merchant_connection_id,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'status' => 'captured',
                'provider_reference' => $attempt->provider_reference,
                'captured_at' => $capturedAt,
            ],
        );

        if (
            $payment->invoice_payment_attempt_id !== $attempt->getKey()
            || $payment->amount_minor !== $amountMinor
            || $payment->currency !== $currency
        ) {
            throw new LogicException('Provider payment identity conflicts with an existing payment.');
        }

        return $payment;
    }

    /** Allocate confirmed funds once and mirror the allocation into the legacy invoice ledger. */
    public function allocateToInvoice(
        Payment $payment,
        Invoice $invoice,
        int $amountMinor,
        ?string $note = null,
        ?int $allocatedBy = null,
    ): PaymentAllocation {
        if ($amountMinor <= 0 || $amountMinor > $payment->amount_minor) {
            throw new LogicException('The payment allocation amount is invalid.');
        }

        $allocation = PaymentAllocation::query()->firstOrCreate(
            [
                'payment_id' => $payment->getKey(),
                'invoice_id' => $invoice->getKey(),
            ],
            [
                'amount_minor' => $amountMinor,
                'allocated_by' => $allocatedBy,
            ],
        );

        if ($allocation->amount_minor !== $amountMinor) {
            throw new LogicException('The provider payment has a conflicting invoice allocation.');
        }

        if ($allocation->wasRecentlyCreated) {
            $this->transactions->recordProviderPayment($invoice, [
                'amount' => Money::fromMinor($amountMinor, $payment->currency)->toDecimal(),
                'occurred_at' => $payment->captured_at,
                'payment_method' => $payment->provider,
                'reference_id' => $payment->provider.':'.$payment->provider_payment_id,
                'note' => $note,
            ]);

        }

        $outbox = PaymentOutboxEvent::query()->firstOrCreate(
            ['idempotency_key' => 'payment-allocation:'.$allocation->getKey()],
            [
                'event_type' => 'payment.allocated',
                'aggregate_type' => 'payment_allocation',
                'aggregate_id' => $allocation->getKey(),
                'payload' => ['payment_allocation_id' => $allocation->getKey()],
                'state' => 'pending',
                'attempts' => 0,
                'available_at' => now(),
            ],
        );

        if ($outbox->state !== 'processed') {
            ProcessPaymentOutboxEvent::dispatch($outbox->getKey())->afterCommit();
        }

        return $allocation;
    }
}
