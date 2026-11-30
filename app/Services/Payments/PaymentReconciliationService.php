<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use App\Models\InvoicePaymentAttempt;
use App\Models\PaymentReconciliationException;
use App\Models\PaymentRefund;
use App\Support\AppConfig;
use App\Support\Payments\Money;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class PaymentReconciliationService
{
    public function __construct(private ProviderPaymentRecorder $payments) {}

    /** Accept a verified provider payment that required a human decision. */
    public function approve(
        InvoicePaymentAttempt $attempt,
        ?string $note,
        ?int $reviewedBy,
    ): void {
        DB::transaction(function () use ($attempt, $note, $reviewedBy): void {
            $lockedAttempt = InvoicePaymentAttempt::query()
                ->lockForUpdate()
                ->findOrFail($attempt->getKey());

            if ($lockedAttempt->status !== InvoicePaymentAttempt::StatusReview) {
                return;
            }

            $receivedAmountMinor = $lockedAttempt->received_amount_minor ?? 0;
            $paymentReference = trim((string) $lockedAttempt->provider_payment_reference);

            if (
                $receivedAmountMinor <= 0
                || $paymentReference === ''
                || strtoupper((string) $lockedAttempt->received_currency) !== strtoupper($lockedAttempt->currency)
            ) {
                throw ValidationException::withMessages([
                    'review_note' => __('app.payments.review_cannot_be_approved'),
                ]);
            }

            $invoice = Invoice::query()
                ->lockForUpdate()
                ->findOrFail($lockedAttempt->invoice_id);
            $invoiceDueMinor = Money::fromDecimal(
                (string) ($invoice->due_amount ?? '0'),
                $lockedAttempt->currency,
            )->minorAmount;

            if ($receivedAmountMinor > $invoiceDueMinor) {
                throw ValidationException::withMessages([
                    'review_note' => __('app.payments.review_cannot_be_approved'),
                ]);
            }

            if (in_array($invoice->status?->value, ['cancelled', 'refund'], true)
                || $this->hasReservedRefund($lockedAttempt)) {
                throw ValidationException::withMessages([
                    'review_note' => __('app.payments.review_cannot_be_approved'),
                ]);
            }

            $occurredAt = $lockedAttempt->provider_event_at ?? now()->timezone(AppConfig::timezone());
            $payment = $this->payments->capture(
                $lockedAttempt,
                $receivedAmountMinor,
                strtoupper($lockedAttempt->received_currency),
                $paymentReference,
                $occurredAt,
            );
            $this->payments->allocateToInvoice(
                $payment,
                $invoice,
                $receivedAmountMinor,
                $note,
                $reviewedBy,
            );

            $lockedAttempt->update([
                'status' => InvoicePaymentAttempt::StatusPaid,
                'completed_at' => now(),
                'failed_at' => null,
                'failure_reason' => null,
                'reviewed_at' => now(),
                'reviewed_by' => $reviewedBy,
                'review_note' => $note,
            ]);

            PaymentReconciliationException::query()
                ->where('invoice_payment_attempt_id', $lockedAttempt->getKey())
                ->where('status', 'open')
                ->where(fn ($query) => $query->whereNull('payment_id')->orWhere('payment_id', $payment->getKey()))
                ->update([
                    'status' => 'resolved',
                    'resolved_at' => now(),
                    'resolved_by' => $reviewedBy,
                    'resolution_note' => $note,
                ]);
        }, 3);
    }

    /** Determine whether captured funds can be safely assigned to the current invoice balance. */
    public function canApprove(InvoicePaymentAttempt $attempt): bool
    {
        if ($attempt->status !== InvoicePaymentAttempt::StatusReview) {
            return false;
        }

        $receivedAmountMinor = $attempt->received_amount_minor ?? 0;
        $receivedCurrency = strtoupper((string) $attempt->received_currency);
        $invoiceDueMinor = Money::fromDecimal(
            (string) ($attempt->invoice?->due_amount ?? '0'),
            $attempt->currency,
        )->minorAmount;

        return $receivedAmountMinor > 0
            && filled($attempt->provider_payment_reference)
            && $receivedCurrency === strtoupper($attempt->currency)
            && $receivedAmountMinor <= $invoiceDueMinor
            && ! in_array($attempt->invoice?->status?->value, ['cancelled', 'refund'], true)
            && ! $this->hasReservedRefund($attempt);
    }

    private function hasReservedRefund(InvoicePaymentAttempt $attempt): bool
    {
        return $attempt->payments()
            ->where('provider_payment_id', $attempt->provider_payment_reference)
            ->whereHas('refunds', fn ($query) => $query->whereNull('payment_allocation_id')
                ->whereIn('status', [PaymentRefund::StatusPending, PaymentRefund::StatusSucceeded]))
            ->exists();
    }

    /** Reject only review records that do not represent captured provider funds. */
    public function canReject(InvoicePaymentAttempt $attempt): bool
    {
        return $attempt->status === InvoicePaymentAttempt::StatusReview
            && ! $attempt->payments()->exists();
    }

    /** Reject a provider payment mismatch without changing the invoice ledger. */
    public function reject(
        InvoicePaymentAttempt $attempt,
        ?string $note,
        ?int $reviewedBy,
    ): void {
        DB::transaction(function () use ($attempt, $note, $reviewedBy): void {
            $lockedAttempt = InvoicePaymentAttempt::query()
                ->lockForUpdate()
                ->findOrFail($attempt->getKey());

            if (! $this->canReject($lockedAttempt)) {
                throw ValidationException::withMessages([
                    'review_note' => __('app.payments.captured_payment_cannot_be_rejected'),
                ]);
            }

            $updated = $lockedAttempt->newQuery()
                ->whereKey($lockedAttempt->getKey())
                ->where('status', InvoicePaymentAttempt::StatusReview)
                ->update([
                    'status' => InvoicePaymentAttempt::StatusFailed,
                    'failed_at' => now(),
                    'failure_reason' => 'review_rejected',
                    'reviewed_at' => now(),
                    'reviewed_by' => $reviewedBy,
                    'review_note' => $note,
                ]);

            if ($updated === 0) {
                return;
            }

            PaymentReconciliationException::query()
                ->where('invoice_payment_attempt_id', $lockedAttempt->getKey())
                ->where('status', 'open')
                ->update([
                    'status' => 'rejected',
                    'resolved_at' => now(),
                    'resolved_by' => $reviewedBy,
                    'resolution_note' => $note,
                ]);
        }, 3);
    }
}
