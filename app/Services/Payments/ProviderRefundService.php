<?php

namespace App\Services\Payments;

use App\Models\Invoice;
use App\Models\InvoicePaymentAttempt;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentReconciliationException;
use App\Models\PaymentRefund;
use App\Services\Invoices\InvoiceTransactionService;
use App\Support\Payments\Money;
use Gymie\PaymentGateways\Contracts\RazorpayClient;
use Gymie\PaymentGateways\Contracts\StripeClient;
use Gymie\PaymentGateways\Exceptions\GatewayRequestException;
use Gymie\PaymentGateways\Exceptions\InvalidWebhookPayloadException;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final readonly class ProviderRefundService
{
    private const string IdempotentSubmission = 'submission_requires_confirmation';

    public function __construct(
        private StripeClient $stripe,
        private RazorpayClient $razorpay,
        private InvoiceTransactionService $transactions,
        private OnlinePaymentConfiguration $configuration,
    ) {}

    /** Submit one partial or full refund against a confirmed provider payment. */
    public function request(
        Payment $payment,
        Invoice $invoice,
        int $amountMinor,
        ?string $reason,
        ?int $requestedBy,
    ): PaymentRefund {
        if (! in_array($payment->provider, ['stripe', 'razorpay'], true)) {
            throw ValidationException::withMessages([
                'payment_id' => __('app.payments.unsupported_refund_provider'),
            ]);
        }

        $refund = DB::transaction(function () use ($payment, $invoice, $amountMinor, $reason, $requestedBy): PaymentRefund {
            $lockedPayment = Payment::query()->lockForUpdate()->findOrFail($payment->getKey());
            $this->ensureMerchantAvailable($lockedPayment);
            $allocation = $lockedPayment->allocations()
                ->where('invoice_id', $invoice->getKey())
                ->lockForUpdate()
                ->firstOrFail();
            $availableMinor = $this->refundableMinorForAllocation($lockedPayment, $allocation);

            if ($amountMinor <= 0 || $amountMinor > $availableMinor) {
                throw ValidationException::withMessages([
                    'amount' => __('validation.between.numeric', [
                        'attribute' => 'amount',
                        'min' => Money::fromMinor(1, $lockedPayment->currency)->toDecimal(),
                        'max' => Money::fromMinor($availableMinor, $lockedPayment->currency)->toDecimal(),
                    ]),
                ]);
            }

            return PaymentRefund::query()->create([
                'payment_id' => $lockedPayment->getKey(),
                'invoice_id' => $invoice->getKey(),
                'payment_allocation_id' => $allocation->getKey(),
                'payment_merchant_connection_id' => $lockedPayment->payment_merchant_connection_id,
                'provider' => $lockedPayment->provider,
                'provider_account_id' => $lockedPayment->provider_account_id,
                'mode' => $lockedPayment->mode,
                'amount_minor' => $amountMinor,
                'currency' => strtoupper($lockedPayment->currency),
                'status' => PaymentRefund::StatusPending,
                'reason' => filled($reason) ? trim((string) $reason) : null,
                'requested_by' => $requestedBy,
            ]);
        }, 3);

        return $this->submitAndApply($refund, $payment);
    }

    /** Refund provider funds that were captured but never assigned to the invoice ledger. */
    public function requestUnallocated(
        PaymentReconciliationException $exception,
        ?string $reason,
        ?int $requestedBy,
    ): PaymentRefund {
        $refund = DB::transaction(function () use ($exception, $reason, $requestedBy): PaymentRefund {
            if ($exception->invoice_payment_attempt_id !== null) {
                InvoicePaymentAttempt::query()->lockForUpdate()->findOrFail($exception->invoice_payment_attempt_id);
            }

            $lockedException = PaymentReconciliationException::query()
                ->lockForUpdate()
                ->findOrFail($exception->getKey());

            if (
                $lockedException->status !== 'open'
                || $lockedException->payment_id === null
                || $lockedException->invoice_id === null
            ) {
                throw ValidationException::withMessages([
                    'note' => __('app.payments.reconciliation_already_resolved'),
                ]);
            }

            $payment = Payment::query()->lockForUpdate()->findOrFail($lockedException->payment_id);
            $this->ensureMerchantAvailable($payment);

            if (! in_array($payment->provider, ['stripe', 'razorpay'], true)) {
                throw ValidationException::withMessages([
                    'payment_id' => __('app.payments.unsupported_refund_provider'),
                ]);
            }

            $allocatedMinor = (int) $payment->allocations()->lockForUpdate()->sum('amount_minor');
            $reservedMinor = (int) $payment->refunds()
                ->whereNull('payment_allocation_id')
                ->whereIn('status', [PaymentRefund::StatusPending, PaymentRefund::StatusSucceeded])
                ->sum('amount_minor');
            $availableMinor = max($payment->amount_minor - $allocatedMinor - $reservedMinor, 0);

            if ($availableMinor <= 0) {
                throw ValidationException::withMessages([
                    'note' => __('app.payments.no_unallocated_amount'),
                ]);
            }

            return PaymentRefund::query()->create([
                'payment_id' => $payment->getKey(),
                'invoice_id' => $lockedException->invoice_id,
                'payment_allocation_id' => null,
                'payment_reconciliation_exception_id' => $lockedException->getKey(),
                'payment_merchant_connection_id' => $payment->payment_merchant_connection_id,
                'provider' => $payment->provider,
                'provider_account_id' => $payment->provider_account_id,
                'mode' => $payment->mode,
                'amount_minor' => $availableMinor,
                'currency' => strtoupper($payment->currency),
                'status' => PaymentRefund::StatusPending,
                'reason' => filled($reason) ? trim((string) $reason) : null,
                'requested_by' => $requestedBy,
            ]);
        }, 3);

        return $this->submitAndApply($refund, $refund->payment);
    }

    /** Return provider funds captured for this payment but not allocated or already reserved for refund. */
    public function unallocatedMinor(Payment $payment): int
    {
        $allocatedMinor = (int) $payment->allocations()->sum('amount_minor');
        $reservedMinor = (int) $payment->refunds()
            ->whereNull('payment_allocation_id')
            ->whereIn('status', [PaymentRefund::StatusPending, PaymentRefund::StatusSucceeded])
            ->sum('amount_minor');

        return max($payment->amount_minor - $allocatedMinor - $reservedMinor, 0);
    }

    private function submitAndApply(PaymentRefund $refund, Payment $payment): PaymentRefund
    {
        $this->ensureMerchantAvailable($refund);
        PaymentRefund::query()->whereKey($refund->getKey())
            ->where('status', PaymentRefund::StatusPending)
            ->whereNull('submitted_at')
            ->update(['submitted_at' => now(), 'failure_code' => self::IdempotentSubmission]);
        $refund->refresh();

        if ($refund->status !== PaymentRefund::StatusPending) {
            return $refund;
        }

        try {
            $response = $this->submit($refund, $payment);
        } catch (GatewayRequestException $exception) {
            report($exception);

            return $refund->refresh();
        }

        return $this->applyProviderState($refund, $response);
    }

    /** Recover pending refund state after a timeout or missed webhook. */
    public function reconcile(PaymentRefund $refund): PaymentRefund
    {
        $refund->refresh();

        if ($refund->status !== PaymentRefund::StatusPending) {
            return $refund;
        }

        $payment = $refund->payment;
        $this->ensureMerchantAvailable($refund);

        if ($refund->provider_refund_id !== null) {
            $response = match ($refund->provider) {
                'stripe' => $this->stripe->retrieveRefund($refund->provider_refund_id),
                'razorpay' => $this->razorpay->retrieveRefund($refund->provider_refund_id),
                default => throw new InvalidWebhookPayloadException('Unsupported refund provider.'),
            };

            return $this->applyProviderState($refund, $response);
        }

        if ($refund->submitted_at === null) {
            return $this->submitAndApply($refund, $payment);
        }

        if ($refund->provider === 'stripe') {
            if ($refund->submitted_at->gt(now()->subHours(23))) {
                return $this->submitAndApply($refund, $payment);
            }

            // Stripe may prune the idempotency key. Recover through a read or leave it for review.
            $collection = $this->stripe->listPaymentRefunds($payment->provider_payment_id);

            return $this->applyMatchingRefund($refund, $collection, 'data', 'metadata') ?? $refund;
        }

        $collection = $this->razorpay->listPaymentRefunds($payment->provider_payment_id);
        $matched = $this->applyMatchingRefund($refund, $collection, 'items', 'notes');
        if ($matched !== null) {
            return $matched;
        }

        return $refund->failure_code === self::IdempotentSubmission
            && $refund->submitted_at->gt(now()->subHours(23))
                ? $this->submitAndApply($refund, $payment)
                : $refund;
    }

    /** @param array<string, mixed> $collection */
    private function applyMatchingRefund(PaymentRefund $refund, array $collection, string $itemsKey, string $metadataKey): ?PaymentRefund
    {
        foreach (Arr::array($collection, $itemsKey, []) as $item) {
            if (is_array($item) && Arr::string($item, $metadataKey.'.payment_refund_id', '') === $refund->public_id) {
                return $this->applyProviderState($refund, $item);
            }
        }

        return null;
    }

    private function ensureMerchantAvailable(PaymentRefund|Payment $refund): void
    {
        if (! $this->configuration->matchesMerchant($refund->provider, $refund->provider_account_id, $refund->mode)) {
            throw ValidationException::withMessages([
                'payment_id' => __('app.payments.refund_merchant_unavailable'),
            ]);
        }
    }

    /** Return the unreserved amount available on a payment for this invoice. */
    public function refundableMinor(Payment $payment, Invoice $invoice): int
    {
        $allocation = $payment->allocations()
            ->where('invoice_id', $invoice->getKey())
            ->first();

        return $allocation instanceof PaymentAllocation
            ? $this->refundableMinorForAllocation($payment, $allocation)
            : 0;
    }

    /** Apply a verified provider refund event without trusting browser state. */
    public function processProviderEvent(string $provider, int $connectionId, array $payload): PaymentRefund
    {
        $providerRefundId = Arr::string($payload, 'id', '');
        $publicId = match ($provider) {
            'stripe' => Arr::string($payload, 'metadata.payment_refund_id', ''),
            'razorpay' => Arr::string($payload, 'notes.payment_refund_id', ''),
            default => '',
        };

        if ($providerRefundId === '' && $publicId === '') {
            throw new InvalidWebhookPayloadException('Provider refund has no usable identity.');
        }

        $refund = PaymentRefund::query()
            ->where('provider', $provider)
            ->where('payment_merchant_connection_id', $connectionId)
            ->where(function ($query) use ($providerRefundId, $publicId): void {
                if ($providerRefundId !== '') {
                    $query->where('provider_refund_id', $providerRefundId);
                }

                if ($publicId !== '') {
                    $providerRefundId !== ''
                        ? $query->orWhere('public_id', $publicId)
                        : $query->where('public_id', $publicId);
                }
            })
            ->first();

        if (! $refund) {
            throw new InvalidWebhookPayloadException('Provider refund could not be mapped to a local refund.');
        }

        return $this->applyProviderState($refund, $payload);
    }

    /** Normalize and persist one canonical provider refund response. */
    public function applyProviderState(PaymentRefund $refund, array $payload): PaymentRefund
    {
        return DB::transaction(function () use ($refund, $payload): PaymentRefund {
            $lockedRefund = PaymentRefund::query()->lockForUpdate()->findOrFail($refund->getKey());
            $providerRefundId = Arr::string($payload, 'id', '');
            $amountMinor = Arr::integer($payload, 'amount', 0);
            $currency = strtoupper(Arr::string($payload, 'currency', ''));
            $providerPaymentId = match ($lockedRefund->provider) {
                'stripe' => Arr::string($payload, 'payment_intent', ''),
                'razorpay' => Arr::string($payload, 'payment_id', ''),
                default => '',
            };

            if (
                $providerRefundId === ''
                || $amountMinor !== $lockedRefund->amount_minor
                || $currency !== $lockedRefund->currency
                || $providerPaymentId !== $lockedRefund->payment->provider_payment_id
            ) {
                throw new InvalidWebhookPayloadException('Provider refund does not match the requested payment, amount, or currency.');
            }

            if (
                $lockedRefund->provider_refund_id !== null
                && $lockedRefund->provider_refund_id !== $providerRefundId
            ) {
                throw new InvalidWebhookPayloadException('Provider refund identity conflicts with the local refund.');
            }

            if (in_array($lockedRefund->status, [
                PaymentRefund::StatusSucceeded,
                PaymentRefund::StatusFailed,
            ], true)) {
                return $lockedRefund;
            }

            $status = $this->normalizeStatus(
                $lockedRefund->provider,
                Arr::string($payload, 'status', ''),
            );
            $occurredAt = $this->providerTimestamp($payload);

            $lockedRefund->update([
                'provider_refund_id' => $providerRefundId,
                'status' => $status,
                'failure_code' => $status === PaymentRefund::StatusFailed
                    ? Arr::string($payload, 'failure_reason', Arr::string($payload, 'error_description', 'provider_refund_failed'))
                    : null,
                'provider_event_at' => $occurredAt,
                'completed_at' => $status === PaymentRefund::StatusSucceeded ? now() : null,
                'failed_at' => $status === PaymentRefund::StatusFailed ? now() : null,
            ]);

            if ($status === PaymentRefund::StatusSucceeded) {
                if ($lockedRefund->payment_allocation_id !== null) {
                    $this->recordConfirmedRefund($lockedRefund, $occurredAt);
                } else {
                    $this->resolveUnallocatedPayment($lockedRefund);
                }
            }

            return $lockedRefund->refresh();
        }, 3);
    }

    private function refundableMinorForAllocation(Payment $payment, PaymentAllocation $allocation): int
    {
        $reservedMinor = (int) $payment->refunds()
            ->where('payment_allocation_id', $allocation->getKey())
            ->whereIn('status', [PaymentRefund::StatusPending, PaymentRefund::StatusSucceeded])
            ->sum('amount_minor');

        return max(min($payment->amount_minor, $allocation->amount_minor) - $reservedMinor, 0);
    }

    /** @return array<string, mixed> */
    private function submit(PaymentRefund $refund, Payment $payment): array
    {
        return match ($refund->provider) {
            'stripe' => $this->stripe->createRefund([
                'payment_intent' => $payment->provider_payment_id,
                'amount' => $refund->amount_minor,
                'reason' => 'requested_by_customer',
                'metadata' => [
                    'payment_refund_id' => $refund->public_id,
                    'invoice_id' => (string) $refund->invoice_id,
                ],
            ], $refund->idempotency_key),
            'razorpay' => $this->razorpay->createRefund($payment->provider_payment_id, [
                'amount' => $refund->amount_minor,
                'notes' => [
                    'payment_refund_id' => $refund->public_id,
                    'invoice_id' => (string) $refund->invoice_id,
                ],
            ], $refund->idempotency_key),
            default => throw new InvalidWebhookPayloadException('Unsupported refund provider.'),
        };
    }

    private function normalizeStatus(string $provider, string $status): string
    {
        $status = strtolower(trim($status));

        return match ($provider) {
            'stripe' => match ($status) {
                'succeeded' => PaymentRefund::StatusSucceeded,
                'failed', 'canceled' => PaymentRefund::StatusFailed,
                default => PaymentRefund::StatusPending,
            },
            'razorpay' => match ($status) {
                'processed' => PaymentRefund::StatusSucceeded,
                'failed' => PaymentRefund::StatusFailed,
                default => PaymentRefund::StatusPending,
            },
            default => PaymentRefund::StatusPending,
        };
    }

    /** @param array<string, mixed> $payload */
    private function providerTimestamp(array $payload): Carbon
    {
        $timestamp = $payload['created'] ?? $payload['created_at'] ?? null;

        return is_numeric($timestamp) ? Carbon::createFromTimestamp((int) $timestamp) : now();
    }

    private function recordConfirmedRefund(PaymentRefund $refund, Carbon $occurredAt): void
    {
        $referenceId = $refund->provider.':refund:'.$refund->provider_refund_id;

        $this->transactions->recordProviderRefund($refund, [
            'type' => 'refund',
            'amount' => Money::fromMinor($refund->amount_minor, $refund->currency)->toDecimal(),
            'occurred_at' => $occurredAt,
            'payment_method' => $refund->provider,
            'reference_id' => $referenceId,
            'note' => $refund->reason,
            'created_by' => $refund->requested_by,
        ]);
    }

    /** Resolve the review only after the provider confirms return of all unapplied funds. */
    private function resolveUnallocatedPayment(PaymentRefund $refund): void
    {
        $exception = $refund->reconciliationException;

        if ($exception === null || $exception->status !== 'open') {
            return;
        }

        $exception->update([
            'status' => 'resolved',
            'resolved_by' => $refund->requested_by,
            'resolved_at' => now(),
            'resolution_note' => $refund->reason,
        ]);

        $attempt = $exception->attempt;

        if ($attempt?->status !== InvoicePaymentAttempt::StatusReview
            || $attempt->provider_payment_reference !== $refund->payment->provider_payment_id) {
            return;
        }

        $attempt->update([
            'status' => InvoicePaymentAttempt::StatusRefunded,
            'completed_at' => now(),
            'reviewed_at' => now(),
            'reviewed_by' => $refund->requested_by,
            'review_note' => $refund->reason,
            'failure_reason' => 'unallocated_payment_refunded',
        ]);
    }
}
