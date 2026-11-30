<?php

namespace App\Services\Payments;

use App\Exceptions\UnmatchedPaymentEventException;
use App\Jobs\ProcessPaymentWebhookEvent;
use App\Models\Invoice;
use App\Models\InvoicePaymentAttempt;
use App\Models\PaymentMerchantConnection;
use App\Models\PaymentReconciliationException;
use App\Models\PaymentWebhookEvent;
use App\Support\AppConfig;
use App\Support\Payments\Money;
use Gymie\PaymentGateways\Contracts\RazorpayClient;
use Gymie\PaymentGateways\Contracts\StripeClient;
use Gymie\PaymentGateways\Contracts\Webhooks\RazorpayWebhookParser;
use Gymie\PaymentGateways\Contracts\Webhooks\StripeWebhookParser;
use Gymie\PaymentGateways\Enums\GatewayEventType;
use Gymie\PaymentGateways\Exceptions\InvalidWebhookPayloadException;
use Gymie\PaymentGateways\Support\Webhooks\GatewayEvent;
use Gymie\PaymentGateways\Support\Webhooks\WebhookEnvelope;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\UnauthorizedHttpException;
use Throwable;

final readonly class InvoiceWebhookService
{
    public function __construct(
        private OnlinePaymentConfiguration $configuration,
        private StripeClient $stripe,
        private RazorpayClient $razorpay,
        private StripeWebhookParser $stripeParser,
        private RazorpayWebhookParser $razorpayParser,
        private ProviderPaymentRecorder $payments,
        private ProviderRefundService $refunds,
        private MerchantConnectionResolver $connections,
    ) {}

    /** Verify and durably accept a Stripe webhook before acknowledging it. */
    public function receiveStripe(Request $request): PaymentWebhookEvent
    {
        abort_unless($this->configuration->isStripeConfigured(), 404);

        $payload = (string) $request->getContent();
        $signature = (string) $request->header('Stripe-Signature', '');

        if (! $this->stripe->verifyWebhookSignature($payload, $signature)) {
            throw new UnauthorizedHttpException('Stripe', 'Invalid webhook signature.');
        }

        $webhook = $this->stripeParser->parse($payload);

        return $this->storeWebhook($webhook, $payload);
    }

    /** Verify and durably accept a Razorpay webhook before acknowledging it. */
    public function receiveRazorpay(Request $request): PaymentWebhookEvent
    {
        abort_unless($this->configuration->isRazorpayConfigured(), 404);

        $payload = (string) $request->getContent();
        $signature = (string) $request->header('X-Razorpay-Signature', '');

        if (! $this->razorpay->verifyWebhookSignature($payload, $signature)) {
            throw new UnauthorizedHttpException('Razorpay', 'Invalid webhook signature.');
        }

        $webhook = $this->razorpayParser->parse(
            $payload,
            $request->header('X-Razorpay-Event-Id'),
        );

        return $this->storeWebhook($webhook, $payload);
    }

    /** Reconcile a Stripe checkout whose creation result was uncertain. */
    public function reconcileStripeAttempt(InvoicePaymentAttempt $attempt): void
    {
        if (
            $attempt->provider !== 'stripe'
            || ! in_array($attempt->status, [
                InvoicePaymentAttempt::StatusPending,
                InvoicePaymentAttempt::StatusProcessing,
                InvoicePaymentAttempt::StatusFailed,
                InvoicePaymentAttempt::StatusExpired,
            ], true)
            || $attempt->completed_at !== null
            || $attempt->provider_reference === null
        ) {
            return;
        }

        $connection = $this->connections->resolve('stripe');

        if ($attempt->payment_merchant_connection_id !== $connection->getKey()) {
            return;
        }

        try {
            $checkout = $this->stripe->retrieveCheckoutSession($attempt->provider_reference);
            $attempt->paymentIntent()->update(['last_status_checked_at' => now()]);

            if (Arr::string($checkout, 'payment_status', '') === 'paid') {
                $this->settle(
                    attempt: $attempt,
                    amountMinor: Arr::integer($checkout, 'amount_total', 0),
                    currency: Arr::string($checkout, 'currency', ''),
                    paymentReference: $this->stripeParser->reference($checkout['payment_intent'] ?? null),
                    occurredAt: $this->timestamp($checkout['created'] ?? null),
                );

                return;
            }

            if (Arr::string($checkout, 'status', '') === 'expired') {
                $this->recordExpiredCheckout($checkout, $connection->getKey());
            }
        } catch (Throwable $exception) {
            $attempt->newQuery()
                ->whereKey($attempt->getKey())
                ->whereIn('status', [
                    InvoicePaymentAttempt::StatusPending,
                    InvoicePaymentAttempt::StatusProcessing,
                ])
                ->whereNull('completed_at')
                ->update([
                    'error_code' => class_basename($exception),
                    'error_category' => 'provider_uncertain',
                ]);

            throw $exception;
        }
    }

    /** Reconcile a Razorpay order or payment when its webhook was delayed or missed. */
    public function reconcileRazorpayAttempt(InvoicePaymentAttempt $attempt): void
    {
        if (
            $attempt->provider !== 'razorpay'
            || ! in_array($attempt->status, [
                InvoicePaymentAttempt::StatusPending,
                InvoicePaymentAttempt::StatusProcessing,
                InvoicePaymentAttempt::StatusExpired,
                InvoicePaymentAttempt::StatusFailed,
            ], true)
            || $attempt->completed_at !== null
        ) {
            return;
        }

        $connection = $this->connections->resolve('razorpay');

        if ($attempt->payment_merchant_connection_id !== $connection->getKey()) {
            return;
        }

        try {
            if ($attempt->provider_reference === null && $attempt->provider_payment_reference === null) {
                $this->recoverRazorpayOrderReference($attempt);
                $attempt->refresh();
            }

            if ($attempt->provider_payment_reference !== null) {
                $this->reconcileRazorpayPayment(
                    $attempt,
                    $this->razorpay->retrievePayment($attempt->provider_payment_reference),
                );
            }

            if ($attempt->provider_reference !== null && $attempt->fresh()->completed_at === null) {
                $order = $this->razorpay->retrieveOrder($attempt->provider_reference);

                if (Arr::string($order, 'status', '') === 'paid') {
                    $payments = $this->razorpay->listOrderPayments($attempt->provider_reference);
                    $payment = $this->capturedRazorpayPayment($payments, $attempt->provider_reference);

                    if ($payment === null) {
                        throw new InvalidWebhookPayloadException('Razorpay paid order has no captured payment.');
                    }

                    $this->reconcileRazorpayPayment($attempt, $payment);
                }
            }

            $attempt->paymentIntent()->update(['last_status_checked_at' => now()]);
        } catch (Throwable $exception) {
            $attempt->newQuery()
                ->whereKey($attempt->getKey())
                ->whereNull('completed_at')
                ->update([
                    'error_code' => class_basename($exception),
                    'error_category' => 'provider_uncertain',
                ]);

            throw $exception;
        }
    }

    private function recoverRazorpayOrderReference(InvoicePaymentAttempt $attempt): void
    {
        $receipt = $attempt->razorpayReceipt();
        $orders = $this->razorpay->listOrdersByReceipt($receipt);

        foreach (Arr::array($orders, 'items', []) as $order) {
            if (! is_array($order)
                || Arr::string($order, 'receipt', '') !== $receipt
                || Arr::string($order, 'notes.payment_attempt_id', '') !== $attempt->public_id
                || Arr::integer($order, 'amount', 0) !== $attempt->amount_minor
                || strtoupper(Arr::string($order, 'currency', '')) !== $attempt->currency) {
                continue;
            }

            $reference = Arr::string($order, 'id', '');
            if ($reference !== '') {
                $attempt->newQuery()->whereKey($attempt->getKey())
                    ->where('status', InvoicePaymentAttempt::StatusProcessing)
                    ->whereNull('provider_reference')
                    ->whereNull('completed_at')
                    ->update([
                        'provider_reference' => $reference,
                        'status' => InvoicePaymentAttempt::StatusPending,
                    ]);
            }

            return;
        }
    }

    /** Process a previously verified inbox event with retry-safe state transitions. */
    public function process(PaymentWebhookEvent $event, bool $manualReplay = false): void
    {
        $claimed = PaymentWebhookEvent::query()
            ->whereKey($event->getKey())
            ->whereIn('processing_status', $manualReplay ? ['failed', 'quarantined'] : ['received', 'failed'])
            ->when(! $manualReplay, fn ($query) => $query->where('processing_attempts', '<', $this->webhookRetryLimit()))
            ->update([
                'processing_status' => 'processing',
                'processing_attempts' => DB::raw('processing_attempts + 1'),
                'next_retry_at' => null,
                'last_error_code' => null,
            ]);

        if ($claimed === 0) {
            return;
        }

        $event->refresh();
        $payload = $event->payload;
        $rawPayload = is_array($payload) ? ($payload['raw'] ?? null) : null;

        if (! is_string($rawPayload) || $rawPayload === '') {
            $this->recordProcessingFailure($event, 'missing_payload');

            return;
        }

        try {
            match ($event->provider) {
                'stripe' => $this->processStripeEnvelope(
                    $this->stripeParser->parse($rawPayload),
                    $event->payment_merchant_connection_id,
                ),
                'razorpay' => $this->processRazorpayEnvelope(
                    $this->razorpayParser->parse($rawPayload, $event->provider_event_id),
                    $event->payment_merchant_connection_id,
                ),
                default => throw new InvalidWebhookPayloadException('Unsupported payment provider.'),
            };

            $event->update([
                'processing_status' => 'processed',
                'processed_at' => now(),
                'next_retry_at' => null,
                'last_error_code' => null,
            ]);
            $event->reconciliationExceptions()
                ->where('reason_code', 'unmatched_provider_event')
                ->where('status', 'open')
                ->update(['status' => 'resolved', 'resolved_at' => now()]);
        } catch (UnmatchedPaymentEventException) {
            PaymentReconciliationException::query()->firstOrCreate(
                [
                    'payment_webhook_event_id' => $event->getKey(),
                    'reason_code' => 'unmatched_provider_event',
                ],
                [
                    'payment_merchant_connection_id' => $event->payment_merchant_connection_id,
                    'status' => 'open',
                    'evidence' => [
                        'provider' => $event->provider,
                        'provider_event_id' => $event->provider_event_id,
                        'event_type' => $event->event_type,
                    ],
                ],
            );

            $event->update([
                'processing_status' => 'quarantined',
                'processed_at' => null,
                'next_retry_at' => null,
                'last_error_code' => 'unmatched_provider_event',
            ]);

            Log::warning('Payment webhook needs manual reconciliation', ['webhook_id' => $event->getKey(), 'provider' => $event->provider]);
        } catch (Throwable $exception) {
            $this->recordProcessingFailure($event, class_basename($exception));

            throw $exception;
        }
    }

    private function processStripeEnvelope(WebhookEnvelope $webhook, int $connectionId): void
    {
        if ($webhook->topic === 'checkout.session.expired') {
            $checkout = Arr::get($webhook->payload, 'data.object');

            if (is_array($checkout)) {
                $this->recordExpiredCheckout($checkout, $connectionId);
            }
        }

        foreach ($this->stripeParser->events($webhook->topic, $webhook->payload) as $event) {
            match ($event->type) {
                GatewayEventType::StripeCheckoutSucceeded => $this->settleCheckout($event, $connectionId),
                GatewayEventType::StripePaymentSucceeded => $this->settlePaymentIntent($event, $connectionId),
                GatewayEventType::StripeRefundChanged => $this->refunds->processProviderEvent('stripe', $connectionId, $event->payload),
                GatewayEventType::StripeCheckoutFailed,
                GatewayEventType::StripePaymentFailed => $this->recordFailure($event, $connectionId),
                default => null,
            };
        }
    }

    private function processRazorpayEnvelope(WebhookEnvelope $webhook, int $connectionId): void
    {
        foreach ($this->razorpayParser->events($webhook->topic, $webhook->payload) as $event) {
            match ($event->type) {
                GatewayEventType::RazorpayOrderPaid => $this->settleRazorpayOrder($event, $connectionId),
                GatewayEventType::RazorpayPaymentChanged => $this->handleRazorpayPayment($event, $connectionId),
                GatewayEventType::RazorpayRefundChanged => $this->refunds->processProviderEvent('razorpay', $connectionId, $event->payload),
                default => null,
            };
        }
    }

    /** Store only encrypted raw payload data needed for deterministic replay. */
    private function storeWebhook(WebhookEnvelope $webhook, string $rawPayload): PaymentWebhookEvent
    {
        $connection = $this->connections->resolve($webhook->provider);
        $this->validateWebhookContext($webhook, $connection);
        $providerEventId = $webhook->webhookId ?? $webhook->eventKey;
        $event = PaymentWebhookEvent::query()->firstOrCreate(
            [
                'provider' => $webhook->provider,
                'provider_account_id' => $connection->provider_account_id,
                'mode' => $connection->mode,
                'provider_event_id' => $providerEventId,
            ],
            [
                'payment_merchant_connection_id' => $connection->getKey(),
                'event_type' => $webhook->topic,
                'payload_hash' => $webhook->payloadHash,
                'payload' => ['raw' => $rawPayload],
                'processing_status' => 'received',
                'processing_attempts' => 0,
                'received_at' => now(),
            ],
        );

        if (! hash_equals($event->payload_hash, $webhook->payloadHash)) {
            throw new InvalidWebhookPayloadException('Webhook identifier was reused with a different payload.');
        }

        if (in_array($event->processing_status, ['received', 'failed'], true)
            && $event->processing_attempts < $this->webhookRetryLimit()
            && ($event->next_retry_at === null || $event->next_retry_at->isPast())) {
            ProcessPaymentWebhookEvent::dispatch($event->getKey())->afterCommit();
        }

        return $event;
    }

    private function validateWebhookContext(
        WebhookEnvelope $webhook,
        PaymentMerchantConnection $connection,
    ): void {
        if ($webhook->provider === 'stripe' && Arr::has($webhook->payload, 'livemode')) {
            $liveMode = Arr::get($webhook->payload, 'livemode');

            if (! is_bool($liveMode) || $liveMode !== ($connection->mode === 'live')) {
                throw new InvalidWebhookPayloadException('Webhook environment does not match the merchant connection.');
            }
        }

        $configuredAccountId = trim((string) config("payments.provider_accounts.{$webhook->provider}", ''));
        $eventAccountId = match ($webhook->provider) {
            'stripe' => $this->scalarString(Arr::get($webhook->payload, 'account')),
            'razorpay' => $this->scalarString(Arr::get($webhook->payload, 'account_id')),
            default => '',
        };

        if (
            $configuredAccountId !== ''
            && $eventAccountId !== ''
            && ! hash_equals($configuredAccountId, $eventAccountId)
        ) {
            throw new InvalidWebhookPayloadException('Webhook account does not match the merchant connection.');
        }
    }

    private function recordProcessingFailure(PaymentWebhookEvent $event, string $errorCode): void
    {
        $event->update([
            'processing_status' => 'failed',
            'next_retry_at' => now()->addMinutes(5),
            'last_error_code' => $errorCode,
        ]);

        if ($event->processing_attempts === $this->webhookRetryLimit()) {
            Log::warning('Payment webhook exhausted automatic retries', ['webhook_id' => $event->getKey(), 'provider' => $event->provider]);
        }
    }

    private function webhookRetryLimit(): int
    {
        return max((int) config('payments.automatic_retry_limit', 10), 1);
    }

    private function settleCheckout(GatewayEvent $event, int $connectionId): void
    {
        if (Arr::string($event->payload, 'payment_status', '') !== 'paid') {
            return;
        }

        $attempt = $this->findStripeAttempt($event->payload, $connectionId);

        if (! $attempt) {
            throw new UnmatchedPaymentEventException('Stripe checkout could not be mapped to a payment attempt.');
        }

        $this->settle(
            attempt: $attempt,
            amountMinor: Arr::integer($event->payload, 'amount_total', 0),
            currency: Arr::string($event->payload, 'currency', ''),
            paymentReference: $this->stripeParser->reference($event->payload['payment_intent'] ?? null),
            occurredAt: $this->timestamp($event->payload['created'] ?? null),
        );
    }

    private function settlePaymentIntent(GatewayEvent $event, int $connectionId): void
    {
        if (Arr::string($event->payload, 'status', '') !== 'succeeded') {
            return;
        }

        $attempt = $this->findStripeAttempt($event->payload, $connectionId);

        if (! $attempt) {
            throw new UnmatchedPaymentEventException('Stripe payment could not be mapped to a payment attempt.');
        }

        $this->settle(
            attempt: $attempt,
            amountMinor: Arr::integer(
                $event->payload,
                'amount_received',
                Arr::integer($event->payload, 'amount', 0),
            ),
            currency: Arr::string($event->payload, 'currency', ''),
            paymentReference: $this->stripeParser->reference($event->payload['id'] ?? null),
            occurredAt: $this->timestamp($event->payload['created'] ?? null),
        );
    }

    private function recordFailure(GatewayEvent $event, int $connectionId): void
    {
        $attempt = $this->findStripeAttempt($event->payload, $connectionId);

        if (! $attempt) {
            throw new UnmatchedPaymentEventException('Stripe failure could not be mapped to a payment attempt.');
        }

        $this->markFailed($attempt);
    }

    /** @param array<string, mixed> $payload */
    private function recordExpiredCheckout(array $payload, int $connectionId): void
    {
        $attempt = $this->findStripeAttempt($payload, $connectionId);

        if (! $attempt) {
            throw new UnmatchedPaymentEventException('Expired Stripe checkout could not be mapped to a payment attempt.');
        }

        $attempt->newQuery()
            ->whereKey($attempt->getKey())
            ->whereNull('completed_at')
            ->where('status', '!=', InvoicePaymentAttempt::StatusReview)
            ->update([
                'status' => InvoicePaymentAttempt::StatusExpired,
                'failed_at' => now(),
                'failure_reason' => 'checkout_session_expired',
            ]);
    }

    /**
     * Settle one verified provider payment while serializing duplicate webhooks.
     */
    private function settle(
        InvoicePaymentAttempt $attempt,
        int $amountMinor,
        string $currency,
        ?string $paymentReference,
        Carbon $occurredAt,
    ): void {
        DB::transaction(function () use ($attempt, $amountMinor, $currency, $paymentReference, $occurredAt): void {
            $lockedAttempt = InvoicePaymentAttempt::query()
                ->lockForUpdate()
                ->findOrFail($attempt->getKey());

            $currency = strtoupper(trim($currency));

            if (
                $amountMinor <= 0
                || $currency === ''
                || $paymentReference === null
            ) {
                if ($lockedAttempt->completed_at !== null || $lockedAttempt->status === InvoicePaymentAttempt::StatusReview) {
                    return;
                }

                $this->markForReview(
                    $lockedAttempt,
                    'provider_payment_mismatch',
                    $amountMinor > 0 ? $amountMinor : null,
                    $currency !== '' ? $currency : null,
                    $paymentReference,
                    $occurredAt,
                );

                return;
            }

            $payment = $this->payments->capture(
                $lockedAttempt,
                $amountMinor,
                $currency,
                $paymentReference,
                $occurredAt,
            );

            if ($lockedAttempt->completed_at !== null || $lockedAttempt->status === InvoicePaymentAttempt::StatusReview) {
                if ($payment->wasRecentlyCreated) {
                    $this->recordCapturedException($lockedAttempt, 'additional_provider_capture', $amountMinor, $currency, $paymentReference, $payment->getKey());
                }

                return;
            }

            if (
                $amountMinor !== $lockedAttempt->amount_minor
                || $currency !== strtoupper($lockedAttempt->currency)
            ) {
                $this->markForReview(
                    $lockedAttempt,
                    'provider_payment_mismatch',
                    $amountMinor,
                    $currency,
                    $paymentReference,
                    $occurredAt,
                    $payment->getKey(),
                );

                return;
            }

            $invoice = Invoice::query()
                ->withTrashed()
                ->lockForUpdate()
                ->findOrFail($lockedAttempt->invoice_id);
            $invoiceDueMinor = Money::fromDecimal(
                (string) ($invoice->due_amount ?? '0'),
                $lockedAttempt->currency,
            )->minorAmount;

            if ($amountMinor > $invoiceDueMinor || $invoice->trashed()
                || in_array($invoice->status?->value, ['cancelled', 'refund'], true)) {
                $this->markForReview(
                    $lockedAttempt,
                    'invoice_balance_changed',
                    $amountMinor,
                    $currency,
                    $paymentReference,
                    $occurredAt,
                    $payment->getKey(),
                );

                return;
            }

            $this->payments->allocateToInvoice($payment, $invoice, $amountMinor);

            $wasRetriedAfterProviderFailure = $lockedAttempt->failure_reason === 'provider_payment_failed';

            $lockedAttempt->update([
                'status' => InvoicePaymentAttempt::StatusPaid,
                'provider_payment_reference' => $paymentReference,
                'received_amount_minor' => $amountMinor,
                'received_currency' => $currency,
                'provider_event_at' => $occurredAt,
                'completed_at' => now(),
                'failed_at' => $wasRetriedAfterProviderFailure ? $lockedAttempt->failed_at : null,
                'failure_reason' => $wasRetriedAfterProviderFailure ? 'provider_payment_failed' : null,
            ]);
        }, 3);
    }

    /** Preserve an unmatched collection for human reconciliation. */
    private function markForReview(
        InvoicePaymentAttempt $attempt,
        string $reason,
        ?int $amountMinor,
        ?string $currency,
        ?string $paymentReference,
        Carbon $occurredAt,
        ?int $paymentId = null,
    ): void {
        $attempt->update([
            'status' => InvoicePaymentAttempt::StatusReview,
            'provider_payment_reference' => $paymentReference,
            'received_amount_minor' => $amountMinor,
            'received_currency' => $currency,
            'provider_event_at' => $occurredAt,
            'failure_reason' => $reason,
        ]);

        $this->recordCapturedException($attempt, $reason, $amountMinor, $currency, $paymentReference, $paymentId);
    }

    private function recordCapturedException(
        InvoicePaymentAttempt $attempt,
        string $reason,
        ?int $amountMinor,
        ?string $currency,
        ?string $paymentReference,
        ?int $paymentId,
    ): void {
        PaymentReconciliationException::query()->firstOrCreate(
            [
                'invoice_payment_attempt_id' => $attempt->getKey(),
                'reason_code' => $reason,
                'status' => 'open',
                'payment_id' => $paymentId,
            ],
            [
                'payment_merchant_connection_id' => $attempt->payment_merchant_connection_id,
                'invoice_id' => $attempt->invoice_id,
                'evidence' => [
                    'amount_minor' => $amountMinor,
                    'currency' => $currency,
                    'provider_payment_id' => $paymentReference,
                ],
            ],
        );
    }

    /** @param array<string, mixed> $payload */
    private function findStripeAttempt(array $payload, int $connectionId): ?InvoicePaymentAttempt
    {
        $publicId = Arr::string($payload, 'metadata.payment_attempt_id', '');

        if ($publicId !== '') {
            return InvoicePaymentAttempt::query()
                ->where('public_id', $publicId)
                ->where('provider', 'stripe')
                ->where('payment_merchant_connection_id', $connectionId)
                ->first();
        }

        $providerReference = Arr::string($payload, 'id', '');

        return $providerReference === ''
            ? null
            : InvoicePaymentAttempt::query()
                ->where('provider_reference', $providerReference)
                ->where('provider', 'stripe')
                ->where('payment_merchant_connection_id', $connectionId)
                ->first();
    }

    private function settleRazorpayOrder(GatewayEvent $event, int $connectionId): void
    {
        $attempt = $this->findRazorpayAttempt($event->payload, $connectionId);
        $payment = $event->relatedPayload;

        if (! $attempt) {
            throw new UnmatchedPaymentEventException('Razorpay order could not be mapped to a payment attempt.');
        }

        if ($payment === null) {
            throw new InvalidWebhookPayloadException('Razorpay paid order does not include a payment.');
        }

        $this->settle(
            attempt: $attempt,
            amountMinor: Arr::integer(
                $event->payload,
                'amount_paid',
                Arr::integer($event->payload, 'amount', 0),
            ),
            currency: Arr::string($event->payload, 'currency', ''),
            paymentReference: $this->razorpayReference($payment['id'] ?? null),
            occurredAt: $this->timestamp($payment['created_at'] ?? $event->payload['created_at'] ?? null),
        );
    }

    private function handleRazorpayPayment(GatewayEvent $event, int $connectionId): void
    {
        $attempt = $this->findRazorpayAttempt($event->payload, $connectionId);

        if (! $attempt) {
            throw new UnmatchedPaymentEventException('Razorpay payment could not be mapped to a payment attempt.');
        }

        $status = $this->razorpayParser->normalizePaymentStatus(
            Arr::string($event->payload, 'status', ''),
            (bool) ($event->payload['captured'] ?? false),
        );

        if ($status === 'captured') {
            $this->settle(
                attempt: $attempt,
                amountMinor: Arr::integer($event->payload, 'amount', 0),
                currency: Arr::string($event->payload, 'currency', ''),
                paymentReference: $this->razorpayReference($event->payload['id'] ?? null),
                occurredAt: $this->timestamp($event->payload['created_at'] ?? null),
            );

            return;
        }

        if ($status === 'failed') {
            $this->markFailed($attempt);
        }
    }

    /** @param array<string, mixed> $payment */
    private function reconcileRazorpayPayment(InvoicePaymentAttempt $attempt, array $payment): void
    {
        $status = $this->razorpayParser->normalizePaymentStatus(
            Arr::string($payment, 'status', ''),
            (bool) ($payment['captured'] ?? false),
        );

        if ($status === 'captured') {
            $this->settle(
                attempt: $attempt,
                amountMinor: Arr::integer($payment, 'amount', 0),
                currency: Arr::string($payment, 'currency', ''),
                paymentReference: $this->razorpayReference($payment['id'] ?? null),
                occurredAt: $this->timestamp($payment['created_at'] ?? null),
            );

            return;
        }

        if ($status === 'failed') {
            $this->markFailed($attempt);
        }
    }

    /**
     * @param  array<string, mixed>  $collection
     * @return array<string, mixed>|null
     */
    private function capturedRazorpayPayment(array $collection, string $orderId): ?array
    {
        $payments = Arr::get($collection, 'items', []);

        if (! is_array($payments)) {
            return null;
        }

        foreach ($payments as $payment) {
            if (! is_array($payment)) {
                continue;
            }

            $status = $this->razorpayParser->normalizePaymentStatus(
                Arr::string($payment, 'status', ''),
                (bool) ($payment['captured'] ?? false),
            );

            if ($status === 'captured' && Arr::string($payment, 'order_id', '') === $orderId) {
                return $payment;
            }
        }

        return null;
    }

    /** @param array<string, mixed> $payload */
    private function findRazorpayAttempt(array $payload, int $connectionId): ?InvoicePaymentAttempt
    {
        $orderId = Arr::string($payload, 'order_id', Arr::string($payload, 'id', ''));
        $publicId = Arr::string($payload, 'notes.payment_attempt_id', '');

        if ($publicId !== '') {
            $attempt = InvoicePaymentAttempt::query()
                ->where('public_id', $publicId)
                ->where('provider', 'razorpay')
                ->where('payment_merchant_connection_id', $connectionId)
                ->first();

            if ($attempt === null) {
                return null;
            }

            if ($orderId !== '' && $attempt->provider_reference !== null && $attempt->provider_reference !== $orderId) {
                return null;
            }

            if ($attempt->provider_reference === null && $orderId !== '') {
                $attempt->update(['provider_reference' => $orderId]);
            }

            return $attempt;
        }

        return $orderId === ''
            ? null
            : InvoicePaymentAttempt::query()
                ->where('provider_reference', $orderId)
                ->where('provider', 'razorpay')
                ->where('payment_merchant_connection_id', $connectionId)
                ->first();
    }

    private function markFailed(InvoicePaymentAttempt $attempt): void
    {
        $attempt->newQuery()
            ->whereKey($attempt->getKey())
            ->whereNull('completed_at')
            ->where('status', '!=', InvoicePaymentAttempt::StatusReview)
            ->update([
                'status' => InvoicePaymentAttempt::StatusFailed,
                'failed_at' => now(),
                'failure_reason' => 'provider_payment_failed',
            ]);
    }

    private function razorpayReference(mixed $value): ?string
    {
        $reference = $this->scalarString($value);

        return $reference !== '' ? $reference : null;
    }

    private function scalarString(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    private function timestamp(mixed $value): Carbon
    {
        return is_numeric($value)
            ? Carbon::createFromTimestamp((int) $value)->timezone(AppConfig::timezone())
            : now()->timezone(AppConfig::timezone());
    }
}
