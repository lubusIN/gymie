<?php

use App\Helpers\Helpers;
use App\Jobs\ProcessPaymentOutboxEvent;
use App\Jobs\ProcessPaymentWebhookEvent;
use App\Models\Invoice;
use App\Models\InvoicePaymentAttempt;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentFulfillment;
use App\Models\PaymentOutboxEvent;
use App\Models\PaymentReconciliationException;
use App\Models\PaymentRefund;
use App\Models\PaymentWebhookEvent;
use App\Models\Subscription;
use App\Services\Invoices\InvoiceTransactionService;
use App\Services\Payments\MerchantConnectionResolver;
use App\Services\Payments\PaymentReconciliationService;
use App\Services\Payments\SubscriptionPaymentFulfillmentService;
use Gymie\PaymentGateways\Contracts\RazorpayClient;
use Gymie\PaymentGateways\Contracts\StripeClient;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Mockery\MockInterface;

use function Pest\Laravel\mock;

uses(LazilyRefreshDatabase::class);

beforeEach(function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR'],
        'charges' => ['taxes' => 0, 'discounts' => []],
        'subscriptions' => ['expiring_days' => 7],
        'payments' => [
            'provider' => 'stripe',
            'enable_online_payments' => true,
        ],
        'notifications' => ['email' => ['enabled' => false]],
    ]);

    config()->set([
        'gymie-payment-gateways.stripe.publishable_key' => 'pk_test_online',
        'gymie-payment-gateways.stripe.secret_key' => 'sk_test_online',
        'gymie-payment-gateways.stripe.webhook_secret' => 'whsec_online',
    ]);
});

afterEach(function (): void {
    Helpers::setTestSettingsOverride(null);
});

it('rejects a webhook whose provider signature is invalid', function (): void {
    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')
            ->once()
            ->andReturnFalse();
    });

    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'invalid'],
        content: '{}',
    )->assertUnauthorized();
});

it('durably stores a verified webhook before queueing its processing', function (): void {
    Queue::fake();
    [, $attempt] = paymentAttempt();

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')
            ->once()
            ->andReturnTrue();
    });

    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
        content: stripeCheckoutPayload($attempt),
    )->assertOk();

    $event = PaymentWebhookEvent::query()->sole();

    expect($event->processing_status)->toBe('received')
        ->and($event->payload['raw'])->toContain('checkout.session.completed');
    Queue::assertPushed(
        ProcessPaymentWebhookEvent::class,
        fn (ProcessPaymentWebhookEvent $job): bool => $job->webhookEventId === $event->getKey(),
    );
});

it('rejects a signed Stripe event from the wrong provider environment', function (): void {
    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')
            ->once()
            ->andReturnTrue();
    });

    $payload = json_encode([
        'id' => 'evt_live_event_on_test_connection',
        'type' => 'checkout.session.completed',
        'livemode' => true,
        'data' => ['object' => ['id' => 'cs_live_mismatch']],
    ], JSON_THROW_ON_ERROR);

    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
        content: $payload,
    )->assertBadRequest();

    expect(PaymentWebhookEvent::query()->count())->toBe(0);
});

it('quarantines a verified payment event that cannot be mapped to an attempt', function (): void {
    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')
            ->once()
            ->andReturnTrue();
    });

    $payload = json_encode([
        'id' => 'evt_unmatched_payment',
        'type' => 'payment_intent.succeeded',
        'livemode' => false,
        'data' => [
            'object' => [
                'id' => 'pi_unmatched_payment',
                'status' => 'succeeded',
                'amount_received' => 10000,
                'currency' => 'inr',
                'created' => now()->timestamp,
                'metadata' => [],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
        content: $payload,
    )->assertOk();

    $event = PaymentWebhookEvent::query()->sole();
    $exception = PaymentReconciliationException::query()->sole();

    expect($event->processing_status)->toBe('quarantined')
        ->and($event->last_error_code)->toBe('unmatched_provider_event')
        ->and($exception->payment_webhook_event_id)->toBe($event->getKey())
        ->and($exception->reason_code)->toBe('unmatched_provider_event')
        ->and(Payment::query()->count())->toBe(0);
});

it('replays a quarantined webhook only through operator recovery and resolves its exception', function (): void {
    [$invoice, $attempt] = paymentAttempt();
    $payload = json_decode(stripeCheckoutPayload($attempt), true, flags: JSON_THROW_ON_ERROR);
    $payload['data']['object']['metadata'] = [];
    $attempt->update(['provider_reference' => null]);

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')->once()->andReturnTrue();
    });
    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
        content: json_encode($payload, JSON_THROW_ON_ERROR),
    )->assertOk();

    $event = PaymentWebhookEvent::query()->sole();
    expect($event->processing_status)->toBe('quarantined');

    $attempt->update(['provider_reference' => $payload['data']['object']['id']]);
    $this->artisan('gymie:payment-webhooks:retry', ['--event' => (string) $event->id])->assertSuccessful();

    expect($event->refresh()->processing_status)->toBe('processed');
    expect($event->reconciliationExceptions()->sole()->status)->toBe('resolved');
    expect($invoice->transactions()->count())->toBe(1);
    $this->artisan('gymie:payment-webhooks:retry', ['--event' => (string) $event->id])->assertFailed();
});

it('settles a verified checkout exactly once across webhook retries', function (): void {
    [$invoice, $attempt] = paymentAttempt();

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')
            ->twice()
            ->andReturnTrue();
    });

    $payload = stripeCheckoutPayload($attempt);

    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
        content: $payload,
    )->assertOk();

    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
        content: $payload,
    )->assertOk();

    $transaction = $invoice->transactions()->sole();

    expect($transaction->amount)->toBe('100.00')
        ->and($transaction->payment_method)->toBe('stripe')
        ->and($transaction->reference_id)->toBe('stripe:pi_invoice_100')
        ->and($invoice->fresh()->status?->value)->toBe('paid')
        ->and($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusPaid)
        ->and($attempt->fresh()->provider_payment_reference)->toBe('pi_invoice_100')
        ->and(PaymentWebhookEvent::query()->count())->toBe(1)
        ->and(PaymentWebhookEvent::query()->sole()->processing_status)->toBe('processed')
        ->and(Payment::query()->count())->toBe(1)
        ->and(PaymentAllocation::query()->count())->toBe(1)
        ->and(Payment::query()->sole()->amount_minor)->toBe(10000);
});

it('settles a pending provider refund from a verified Stripe webhook', function (): void {
    [$invoice, $attempt] = paymentAttempt();

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')->twice()->andReturnTrue();
    });

    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
        content: stripeCheckoutPayload($attempt),
    )->assertOk();

    $payment = Payment::query()->sole();
    $refund = PaymentRefund::factory()->create([
        'payment_id' => $payment->getKey(),
        'invoice_id' => $invoice->getKey(),
        'payment_allocation_id' => $payment->allocations()->where('invoice_id', $invoice->getKey())->value('id'),
        'payment_merchant_connection_id' => $payment->payment_merchant_connection_id,
        'provider' => 'stripe',
        'provider_account_id' => $payment->provider_account_id,
        'mode' => $payment->mode,
        'provider_refund_id' => 're_webhook_invoice_100',
        'amount_minor' => 3000,
        'currency' => 'INR',
        'status' => PaymentRefund::StatusPending,
    ]);
    $payload = json_encode([
        'id' => 'evt_refund_invoice_100',
        'type' => 'refund.updated',
        'data' => ['object' => [
            'id' => 're_webhook_invoice_100',
            'payment_intent' => $payment->provider_payment_id,
            'amount' => 3000,
            'currency' => 'inr',
            'status' => 'succeeded',
            'created' => now()->timestamp,
            'metadata' => ['payment_refund_id' => $refund->public_id],
        ]],
    ], JSON_THROW_ON_ERROR);

    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
        content: $payload,
    )->assertOk();

    expect($refund->fresh()->status)->toBe(PaymentRefund::StatusSucceeded)
        ->and($invoice->transactions()->where('type', 'refund')->sole()->amount)->toBe('30.00')
        ->and(PaymentWebhookEvent::query()->where('event_type', 'refund.updated')->sole()->processing_status)
        ->toBe('processed');
});

it('does not let an out-of-order failure overwrite a confirmed payment', function (): void {
    [$invoice, $attempt] = paymentAttempt();

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')
            ->twice()
            ->andReturnTrue();
    });

    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
        content: stripeCheckoutPayload($attempt),
    )->assertOk();

    $failedPayload = json_encode([
        'id' => 'evt_late_payment_failure',
        'type' => 'payment_intent.payment_failed',
        'data' => [
            'object' => [
                'id' => 'pi_invoice_100',
                'status' => 'requires_payment_method',
                'metadata' => [
                    'payment_attempt_id' => $attempt->public_id,
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
        content: $failedPayload,
    )->assertOk();

    expect($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusPaid)
        ->and($attempt->fresh()->completed_at)->not->toBeNull()
        ->and($invoice->fresh()->status?->value)->toBe('paid')
        ->and(Payment::query()->count())->toBe(1)
        ->and(PaymentAllocation::query()->count())->toBe(1);
});

it('preserves a failed provider try when the same checkout later succeeds', function (): void {
    [$invoice, $attempt] = paymentAttempt();

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')
            ->twice()
            ->andReturnTrue();
    });

    $failedPayload = json_encode([
        'id' => 'evt_payment_retry_failed',
        'type' => 'payment_intent.payment_failed',
        'data' => [
            'object' => [
                'id' => 'pi_invoice_100',
                'status' => 'requires_payment_method',
                'metadata' => [
                    'payment_attempt_id' => $attempt->public_id,
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
        content: $failedPayload,
    )->assertOk();

    $failedAt = $attempt->fresh()->failed_at;

    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
        content: stripeCheckoutPayload($attempt),
    )->assertOk();

    expect($invoice->fresh()->status?->value)->toBe('paid')
        ->and($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusPaid)
        ->and($attempt->fresh()->failed_at?->equalTo($failedAt))->toBeTrue()
        ->and($attempt->fresh()->failure_reason)->toBe('provider_payment_failed')
        ->and(Payment::query()->count())->toBe(1)
        ->and(PaymentAllocation::query()->count())->toBe(1);
});

it('preserves a second successful collection as an unallocated payment for review', function (): void {
    [$invoice, $firstAttempt] = paymentAttempt();
    $connection = $firstAttempt->merchantConnection;
    $secondAttempt = InvoicePaymentAttempt::factory()->for($invoice)->create([
        'payment_merchant_connection_id' => $connection->getKey(),
        'provider_account_id' => $connection->provider_account_id,
        'mode' => $connection->mode,
        'amount' => 100,
        'currency' => 'INR',
        'provider_reference' => 'cs_invoice_second_100',
    ]);

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')
            ->twice()
            ->andReturnTrue();
    });

    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
        content: stripeCheckoutPayload($firstAttempt),
    )->assertOk();

    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
        content: stripeCheckoutPayload(
            $secondAttempt,
            eventId: 'evt_invoice_second_100',
            paymentReference: 'pi_invoice_second_100',
        ),
    )->assertOk();

    expect($invoice->fresh()->status?->value)->toBe('paid')
        ->and($invoice->transactions()->count())->toBe(1)
        ->and(Payment::query()->count())->toBe(2)
        ->and(PaymentAllocation::query()->count())->toBe(1)
        ->and($secondAttempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusReview)
        ->and($secondAttempt->fresh()->failure_reason)->toBe('invoice_balance_changed')
        ->and(PaymentReconciliationException::query()
            ->where('invoice_payment_attempt_id', $secondAttempt->getKey())
            ->where('reason_code', 'invoice_balance_changed')
            ->exists())->toBeTrue();
});

it('preserves an additional capture on the same attempt without reallocating the invoice', function (): void {
    [$invoice, $attempt] = paymentAttempt();
    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')->twice()->andReturnTrue();
    });

    foreach (['first', 'second'] as $capture) {
        $this->call(
            'POST',
            route('payments.webhooks.stripe'),
            server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
            content: stripeCheckoutPayload($attempt, eventId: 'evt_'.$capture, paymentReference: 'pi_'.$capture),
        )->assertOk();
    }

    expect($attempt->refresh()->status)->toBe(InvoicePaymentAttempt::StatusPaid);
    expect($invoice->transactions()->count())->toBe(1);
    expect($attempt->payments()->count())->toBe(2);
    expect($attempt->reconciliationExceptions()->sole()->reason_code)->toBe('additional_provider_capture');
});

it('activates a pending membership only after its online invoice is fully paid', function (): void {
    [$subscription, $invoice, $attempt] = pendingMembershipPaymentAttempt();

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')
            ->once()
            ->andReturnTrue();
    });

    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
        content: stripeCheckoutPayload($attempt),
    )->assertOk();

    expect($subscription->fresh()->status?->value)->toBe('ongoing')
        ->and($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusPaid)
        ->and($invoice->fresh()->status?->value)->toBe('paid')
        ->and(PaymentOutboxEvent::query()->sole()->state)->toBe('processed')
        ->and(PaymentFulfillment::query()->sole()->status)->toBe('completed');
});

it('recovers pending membership fulfillment after the outbox worker is unavailable', function (): void {
    Queue::fake([ProcessPaymentOutboxEvent::class]);
    [$subscription, $invoice, $attempt] = pendingMembershipPaymentAttempt();

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')
            ->once()
            ->andReturnTrue();
    });

    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
        content: stripeCheckoutPayload($attempt),
    )->assertOk();

    $outbox = PaymentOutboxEvent::query()->sole();

    expect($invoice->fresh()->status?->value)->toBe('paid')
        ->and($subscription->fresh()->status?->value)->toBe('pending')
        ->and($outbox->state)->toBe('pending');
    Queue::assertPushed(ProcessPaymentOutboxEvent::class);

    (new ProcessPaymentOutboxEvent($outbox->getKey()))
        ->handle(app(SubscriptionPaymentFulfillmentService::class));

    expect($subscription->fresh()->status?->value)->toBe('ongoing')
        ->and($outbox->fresh()->state)->toBe('processed');
});

it('holds a mismatched provider amount for review without changing the invoice ledger', function (): void {
    [$invoice, $attempt] = paymentAttempt();

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')
            ->once()
            ->andReturnTrue();
    });

    $payload = stripeCheckoutPayload($attempt, amountMinor: 9900);

    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
        content: $payload,
    )->assertOk();

    expect($invoice->transactions()->count())->toBe(0)
        ->and($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusReview)
        ->and($attempt->fresh()->received_amount)->toBe('99.00')
        ->and($attempt->fresh()->received_currency)->toBe('INR')
        ->and($attempt->fresh()->provider_payment_reference)->toBe('pi_invoice_100')
        ->and($attempt->fresh()->failure_reason)->toBe('provider_payment_mismatch')
        ->and(Payment::query()->sole()->amount_minor)->toBe(9900)
        ->and(PaymentAllocation::query()->count())->toBe(0)
        ->and(PaymentReconciliationException::query()->sole()->reason_code)
        ->toBe('provider_payment_mismatch');
});

it('holds a late provider payment for review when the invoice balance changed', function (): void {
    [$invoice, $attempt] = paymentAttempt();

    app(InvoiceTransactionService::class)->record($invoice, [
        'type' => 'payment',
        'amount' => 25,
        'occurred_at' => now(),
        'payment_method' => 'cash',
    ]);

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')
            ->once()
            ->andReturnTrue();
    });

    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
        content: stripeCheckoutPayload($attempt),
    )->assertOk();

    expect($invoice->transactions()->count())->toBe(1)
        ->and($invoice->fresh()->due_amount)->toBe('75.00')
        ->and($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusReview)
        ->and($attempt->fresh()->failure_reason)->toBe('invoice_balance_changed');
});

it('accepts a reviewed provider payment exactly once', function (): void {
    [$invoice, $attempt] = paymentAttempt();
    $attempt->update([
        'status' => InvoicePaymentAttempt::StatusReview,
        'provider_payment_reference' => 'pi_reviewed_100',
        'received_amount' => 99,
        'received_currency' => 'INR',
        'provider_event_at' => now(),
        'failure_reason' => 'provider_payment_mismatch',
    ]);
    $service = app(PaymentReconciliationService::class);

    $service->approve($attempt, 'Amount confirmed with the provider.', null);
    $service->approve($attempt->fresh(), 'Duplicate decision.', null);

    $transaction = $invoice->transactions()->sole();

    expect($transaction->amount)->toBe('99.00')
        ->and($transaction->reference_id)->toBe('stripe:pi_reviewed_100')
        ->and($invoice->fresh()->status?->value)->toBe('partial')
        ->and($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusPaid)
        ->and($attempt->fresh()->review_note)->toBe('Amount confirmed with the provider.');
});

it('rejects a reviewed provider payment without changing the invoice ledger', function (): void {
    [$invoice, $attempt] = paymentAttempt();
    $attempt->update([
        'status' => InvoicePaymentAttempt::StatusReview,
        'provider_payment_reference' => 'pi_rejected_100',
        'received_amount' => 100,
        'received_currency' => 'INR',
        'failure_reason' => 'invoice_balance_changed',
    ]);

    app(PaymentReconciliationService::class)->reject(
        $attempt,
        'Provider record could not be reconciled.',
        null,
    );

    expect($invoice->transactions()->count())->toBe(0)
        ->and($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusFailed)
        ->and($attempt->fresh()->failure_reason)->toBe('review_rejected')
        ->and($attempt->fresh()->review_note)->toBe('Provider record could not be reconciled.');
});

it('expires a checkout without changing the invoice ledger', function (): void {
    [$invoice, $attempt] = paymentAttempt();
    $invoiceStatus = $invoice->fresh()->status?->value;

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')
            ->once()
            ->andReturnTrue();
    });

    $payload = json_encode([
        'id' => 'evt_invoice_expired',
        'type' => 'checkout.session.expired',
        'data' => [
            'object' => [
                'id' => 'cs_invoice_100',
                'metadata' => [
                    'payment_attempt_id' => $attempt->public_id,
                    'invoice_id' => (string) $attempt->invoice_id,
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
        content: $payload,
    )->assertOk();

    expect($invoice->transactions()->count())->toBe(0)
        ->and($invoice->fresh()->status?->value)->toBe($invoiceStatus)
        ->and($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusExpired)
        ->and($attempt->fresh()->failure_reason)->toBe('checkout_session_expired');
});

it('still settles a verified late payment after its checkout was marked expired', function (): void {
    [$invoice, $attempt] = paymentAttempt();
    $attempt->update([
        'status' => InvoicePaymentAttempt::StatusExpired,
        'failed_at' => now(),
        'failure_reason' => 'checkout_session_expired',
    ]);

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')
            ->once()
            ->andReturnTrue();
    });

    $this->call(
        'POST',
        route('payments.webhooks.stripe'),
        server: ['HTTP_STRIPE_SIGNATURE' => 'verified'],
        content: stripeCheckoutPayload($attempt),
    )->assertOk();

    expect($invoice->transactions()->count())->toBe(1)
        ->and($invoice->fresh()->status?->value)->toBe('paid')
        ->and($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusPaid)
        ->and($attempt->fresh()->failure_reason)->toBeNull();
});

it('reconciles a paid Stripe checkout after its creation response was uncertain', function (): void {
    [$invoice, $attempt] = paymentAttempt();
    $attempt->update([
        'status' => InvoicePaymentAttempt::StatusProcessing,
        'failure_reason' => 'checkout_creation_uncertain',
    ]);

    mock(StripeClient::class, function (MockInterface $mock) use ($attempt): void {
        $mock->shouldReceive('retrieveCheckoutSession')
            ->once()
            ->with('cs_invoice_100')
            ->andReturn([
                'id' => 'cs_invoice_100',
                'status' => 'complete',
                'payment_status' => 'paid',
                'amount_total' => 10000,
                'currency' => 'inr',
                'payment_intent' => 'pi_reconciled_100',
                'created' => now()->timestamp,
                'metadata' => [
                    'payment_attempt_id' => $attempt->public_id,
                ],
            ]);
    });

    $this->artisan('gymie:payment-attempts:reconcile')
        ->expectsOutput('1 uncertain payment attempt(s) checked.')
        ->assertSuccessful();

    expect($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusPaid)
        ->and($attempt->fresh()->provider_payment_reference)->toBe('pi_reconciled_100')
        ->and($attempt->paymentIntent->fresh()->last_status_checked_at)->not->toBeNull()
        ->and($invoice->fresh()->status?->value)->toBe('paid')
        ->and(Payment::query()->count())->toBe(1)
        ->and(PaymentAllocation::query()->count())->toBe(1);
});

it('recovers a paid pending Stripe checkout when its webhook was missed', function (): void {
    [$invoice, $attempt] = paymentAttempt();

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('retrieveCheckoutSession')
            ->once()
            ->with('cs_invoice_100')
            ->andReturn([
                'id' => 'cs_invoice_100',
                'status' => 'complete',
                'payment_status' => 'paid',
                'amount_total' => 10000,
                'currency' => 'inr',
                'payment_intent' => 'pi_missed_webhook_100',
                'created' => now()->timestamp,
            ]);
    });

    $this->artisan('gymie:payment-attempts:reconcile')->assertSuccessful();

    expect($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusPaid)
        ->and($attempt->fresh()->provider_payment_reference)->toBe('pi_missed_webhook_100')
        ->and($invoice->fresh()->status?->value)->toBe('paid')
        ->and(Payment::query()->count())->toBe(1)
        ->and(PaymentAllocation::query()->count())->toBe(1);
});

it('leaves an unpaid open Stripe checkout unresolved for a later check', function (): void {
    [, $attempt] = paymentAttempt();
    $attempt->update([
        'status' => InvoicePaymentAttempt::StatusProcessing,
        'failure_reason' => 'checkout_creation_uncertain',
    ]);

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('retrieveCheckoutSession')
            ->once()
            ->with('cs_invoice_100')
            ->andReturn([
                'id' => 'cs_invoice_100',
                'status' => 'open',
                'payment_status' => 'unpaid',
            ]);
    });

    $this->artisan('gymie:payment-attempts:reconcile')->assertSuccessful();

    expect($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusProcessing)
        ->and($attempt->fresh()->completed_at)->toBeNull()
        ->and($attempt->paymentIntent->fresh()->last_status_checked_at)->not->toBeNull()
        ->and(Payment::query()->count())->toBe(0);
});

it('recovers a paid Razorpay order when its webhook was missed', function (): void {
    configureRazorpayWebhook();
    [$invoice, $attempt] = razorpayPaymentAttempt();

    mock(RazorpayClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('retrieveOrder')
            ->once()
            ->with('order_invoice_100')
            ->andReturn([
                'id' => 'order_invoice_100',
                'status' => 'paid',
                'amount_paid' => 10000,
                'currency' => 'INR',
            ]);
        $mock->shouldReceive('listOrderPayments')
            ->once()
            ->with('order_invoice_100')
            ->andReturn([
                'count' => 1,
                'items' => [[
                    'id' => 'pay_recovered_100',
                    'order_id' => 'order_invoice_100',
                    'status' => 'captured',
                    'captured' => true,
                    'amount' => 10000,
                    'currency' => 'INR',
                    'created_at' => now()->timestamp,
                ]],
            ]);
    });

    $this->artisan('gymie:payment-attempts:reconcile')
        ->expectsOutput('1 uncertain payment attempt(s) checked.')
        ->assertSuccessful();

    expect($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusPaid)
        ->and($attempt->fresh()->provider_payment_reference)->toBe('pay_recovered_100')
        ->and($attempt->paymentIntent->fresh()->last_status_checked_at)->not->toBeNull()
        ->and($invoice->fresh()->status?->value)->toBe('paid')
        ->and(Payment::query()->count())->toBe(1)
        ->and(PaymentAllocation::query()->count())->toBe(1);
});

it('records a failed Razorpay payment found during reconciliation', function (): void {
    configureRazorpayWebhook();
    [, $attempt] = razorpayPaymentAttempt();
    $attempt->update([
        'status' => InvoicePaymentAttempt::StatusProcessing,
        'provider_payment_reference' => 'pay_failed_100',
    ]);

    mock(RazorpayClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('retrievePayment')
            ->once()
            ->with('pay_failed_100')
            ->andReturn([
                'id' => 'pay_failed_100',
                'order_id' => 'order_invoice_100',
                'status' => 'failed',
                'captured' => false,
                'amount' => 10000,
                'currency' => 'INR',
            ]);
        $mock->shouldReceive('retrieveOrder')
            ->once()
            ->with('order_invoice_100')
            ->andReturn(['status' => 'attempted']);
    });

    $this->artisan('gymie:payment-attempts:reconcile')->assertSuccessful();

    expect($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusFailed)
        ->and($attempt->fresh()->failure_reason)->toBe('provider_payment_failed')
        ->and($attempt->paymentIntent->fresh()->last_status_checked_at)->not->toBeNull()
        ->and(Payment::query()->count())->toBe(0);
});

it('recovers a missing Razorpay order reference by its receipt', function (): void {
    configureRazorpayWebhook();
    [, $attempt] = razorpayPaymentAttempt();
    $attempt->update(['status' => InvoicePaymentAttempt::StatusProcessing, 'provider_reference' => null]);

    mock(RazorpayClient::class, function (MockInterface $mock) use ($attempt): void {
        $mock->shouldReceive('listOrdersByReceipt')->once()->with($attempt->razorpayReceipt())->andReturn([
            'items' => [[
                'id' => 'order_recovered',
                'receipt' => $attempt->razorpayReceipt(),
                'amount' => $attempt->amount_minor,
                'currency' => $attempt->currency,
                'notes' => ['payment_attempt_id' => $attempt->public_id],
            ]],
        ]);
        $mock->shouldReceive('retrieveOrder')->once()->with('order_recovered')->andReturn(['status' => 'created']);
    });

    $this->artisan('gymie:payment-attempts:reconcile')->assertSuccessful();

    expect($attempt->refresh()->provider_reference)->toBe('order_recovered');
    expect($attempt->status)->toBe(InvoicePaymentAttempt::StatusPending);
});

it('settles a verified Razorpay order exactly once across webhook retries', function (): void {
    configureRazorpayWebhook();
    [$invoice, $attempt] = razorpayPaymentAttempt();

    mock(RazorpayClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')
            ->twice()
            ->andReturnTrue();
    });

    $payload = razorpayOrderPaidPayload($attempt);

    $this->call(
        'POST',
        route('payments.webhooks.razorpay'),
        server: ['HTTP_X_RAZORPAY_SIGNATURE' => 'verified'],
        content: $payload,
    )->assertOk();

    $this->call(
        'POST',
        route('payments.webhooks.razorpay'),
        server: ['HTTP_X_RAZORPAY_SIGNATURE' => 'verified'],
        content: $payload,
    )->assertOk();

    $transaction = $invoice->transactions()->sole();

    expect($transaction->amount)->toBe('100.00')
        ->and($transaction->payment_method)->toBe('razorpay')
        ->and($transaction->reference_id)->toBe('razorpay:pay_invoice_100')
        ->and($invoice->fresh()->status?->value)->toBe('paid')
        ->and($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusPaid)
        ->and($attempt->fresh()->provider_payment_reference)->toBe('pay_invoice_100');
});

it('recovers a Razorpay order when its creation response was lost', function (): void {
    configureRazorpayWebhook();
    [$invoice, $attempt] = razorpayPaymentAttempt();
    $attempt->update([
        'status' => InvoicePaymentAttempt::StatusProcessing,
        'provider_reference' => null,
        'failure_reason' => 'checkout_creation_uncertain',
    ]);

    mock(RazorpayClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')
            ->once()
            ->andReturnTrue();
    });

    $payload = json_encode([
        'event' => 'order.paid',
        'payload' => [
            'order' => [
                'entity' => [
                    'id' => 'order_recovered_100',
                    'status' => 'paid',
                    'amount_paid' => 10000,
                    'currency' => 'INR',
                    'created_at' => now()->timestamp,
                    'notes' => ['payment_attempt_id' => $attempt->public_id],
                ],
            ],
            'payment' => [
                'entity' => [
                    'id' => 'pay_recovered_from_webhook_100',
                    'order_id' => 'order_recovered_100',
                    'status' => 'captured',
                    'captured' => true,
                    'amount' => 10000,
                    'currency' => 'INR',
                    'created_at' => now()->timestamp,
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call(
        'POST',
        route('payments.webhooks.razorpay'),
        server: ['HTTP_X_RAZORPAY_SIGNATURE' => 'verified'],
        content: $payload,
    )->assertOk();

    expect($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusPaid)
        ->and($attempt->fresh()->provider_reference)->toBe('order_recovered_100')
        ->and($attempt->fresh()->provider_payment_reference)->toBe('pay_recovered_from_webhook_100')
        ->and($invoice->fresh()->status?->value)->toBe('paid')
        ->and(Payment::query()->count())->toBe(1)
        ->and(PaymentAllocation::query()->count())->toBe(1);
});

it('quarantines a Razorpay order that conflicts with an existing attempt reference', function (): void {
    configureRazorpayWebhook();
    [$invoice, $attempt] = razorpayPaymentAttempt();

    mock(RazorpayClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')
            ->once()
            ->andReturnTrue();
    });

    $payload = json_encode([
        'event' => 'order.paid',
        'payload' => [
            'order' => [
                'entity' => [
                    'id' => 'order_conflicting_100',
                    'status' => 'paid',
                    'amount_paid' => 10000,
                    'currency' => 'INR',
                    'created_at' => now()->timestamp,
                    'notes' => ['payment_attempt_id' => $attempt->public_id],
                ],
            ],
            'payment' => [
                'entity' => [
                    'id' => 'pay_conflicting_100',
                    'order_id' => 'order_conflicting_100',
                    'status' => 'captured',
                    'captured' => true,
                    'amount' => 10000,
                    'currency' => 'INR',
                    'created_at' => now()->timestamp,
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call(
        'POST',
        route('payments.webhooks.razorpay'),
        server: ['HTTP_X_RAZORPAY_SIGNATURE' => 'verified'],
        content: $payload,
    )->assertOk();

    $event = PaymentWebhookEvent::query()->sole();

    expect($event->processing_status)->toBe('quarantined')
        ->and($event->last_error_code)->toBe('unmatched_provider_event')
        ->and($attempt->fresh()->provider_reference)->toBe('order_invoice_100')
        ->and($attempt->fresh()->status)->not->toBe(InvoicePaymentAttempt::StatusPaid)
        ->and($invoice->fresh()->status?->value)->not->toBe('paid')
        ->and(Payment::query()->count())->toBe(0)
        ->and(PaymentAllocation::query()->count())->toBe(0);
});

it('rejects a Razorpay webhook whose provider signature is invalid', function (): void {
    configureRazorpayWebhook();

    mock(RazorpayClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')
            ->once()
            ->andReturnFalse();
    });

    $this->call(
        'POST',
        route('payments.webhooks.razorpay'),
        server: ['HTTP_X_RAZORPAY_SIGNATURE' => 'invalid'],
        content: '{}',
    )->assertUnauthorized();
});

it('marks a verified failed Razorpay payment without changing the invoice ledger', function (): void {
    configureRazorpayWebhook();
    [$invoice, $attempt] = razorpayPaymentAttempt();

    mock(RazorpayClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('verifyWebhookSignature')
            ->once()
            ->andReturnTrue();
    });

    $payload = json_encode([
        'event' => 'payment.failed',
        'payload' => [
            'payment' => [
                'entity' => [
                    'id' => 'pay_failed_100',
                    'order_id' => $attempt->provider_reference,
                    'status' => 'failed',
                    'captured' => false,
                    'amount' => 10000,
                    'currency' => 'INR',
                    'created_at' => now()->timestamp,
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);

    $this->call(
        'POST',
        route('payments.webhooks.razorpay'),
        server: ['HTTP_X_RAZORPAY_SIGNATURE' => 'verified'],
        content: $payload,
    )->assertOk();

    expect($invoice->transactions()->count())->toBe(0)
        ->and($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusFailed)
        ->and($attempt->fresh()->failure_reason)->toBe('provider_payment_failed');
});

/** @return array{Invoice, InvoicePaymentAttempt} */
function paymentAttempt(): array
{
    $invoice = Invoice::factory()->create([
        'number' => 'INV-WEBHOOK-100',
        'subscription_fee' => 100,
        'discount_amount' => 0,
        'paid_amount' => 0,
        'status' => 'issued',
        'due_date' => now()->addMonth(),
    ])->refresh();
    $connection = app(MerchantConnectionResolver::class)->resolve('stripe');
    $attempt = InvoicePaymentAttempt::factory()->for($invoice)->create([
        'payment_merchant_connection_id' => $connection->getKey(),
        'provider_account_id' => $connection->provider_account_id,
        'mode' => $connection->mode,
        'amount' => 100,
        'currency' => 'INR',
        'provider_reference' => 'cs_invoice_100',
    ]);

    return [$invoice, $attempt];
}

/** @return array{Subscription, Invoice, InvoicePaymentAttempt} */
function pendingMembershipPaymentAttempt(): array
{
    $subscription = Subscription::factory()->current()->create(['status' => 'pending']);
    $invoice = Invoice::factory()->for($subscription)->create([
        'number' => 'INV-PENDING-MEMBERSHIP',
        'subscription_fee' => 100,
        'discount_amount' => 0,
        'paid_amount' => 0,
        'status' => 'issued',
        'due_date' => now()->addMonth(),
    ])->refresh();
    $connection = app(MerchantConnectionResolver::class)->resolve('stripe');
    $attempt = InvoicePaymentAttempt::factory()->for($invoice)->create([
        'payment_merchant_connection_id' => $connection->getKey(),
        'provider_account_id' => $connection->provider_account_id,
        'mode' => $connection->mode,
        'amount' => 100,
        'currency' => 'INR',
        'provider_reference' => 'cs_pending_membership',
    ]);

    return [$subscription, $invoice, $attempt];
}

function stripeCheckoutPayload(
    InvoicePaymentAttempt $attempt,
    int $amountMinor = 10000,
    string $eventId = 'evt_invoice_100',
    string $paymentReference = 'pi_invoice_100',
): string {
    return json_encode([
        'id' => $eventId,
        'type' => 'checkout.session.completed',
        'data' => [
            'object' => [
                'id' => 'cs_invoice_100',
                'payment_status' => 'paid',
                'amount_total' => $amountMinor,
                'currency' => 'inr',
                'payment_intent' => $paymentReference,
                'created' => now()->timestamp,
                'metadata' => [
                    'payment_attempt_id' => $attempt->public_id,
                    'invoice_id' => (string) $attempt->invoice_id,
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);
}

function configureRazorpayWebhook(): void
{
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR'],
        'charges' => ['taxes' => 0, 'discounts' => []],
        'subscriptions' => ['expiring_days' => 7],
        'payments' => [
            'provider' => 'razorpay',
            'enable_online_payments' => true,
        ],
        'notifications' => ['email' => ['enabled' => false]],
    ]);

    config()->set([
        'gymie-payment-gateways.razorpay.key_id' => 'rzp_test_online',
        'gymie-payment-gateways.razorpay.key_secret' => 'razorpay_secret_online',
        'gymie-payment-gateways.razorpay.webhook_secret' => 'razorpay_webhook_online',
    ]);
}

/** @return array{Invoice, InvoicePaymentAttempt} */
function razorpayPaymentAttempt(): array
{
    $invoice = Invoice::factory()->create([
        'number' => 'INV-RAZORPAY-100',
        'subscription_fee' => 100,
        'discount_amount' => 0,
        'paid_amount' => 0,
        'status' => 'issued',
    ])->refresh();
    $connection = app(MerchantConnectionResolver::class)->resolve('razorpay');
    $attempt = InvoicePaymentAttempt::factory()->for($invoice)->create([
        'payment_merchant_connection_id' => $connection->getKey(),
        'provider_account_id' => $connection->provider_account_id,
        'mode' => $connection->mode,
        'provider' => 'razorpay',
        'amount' => 100,
        'currency' => 'INR',
        'provider_reference' => 'order_invoice_100',
    ]);

    return [$invoice, $attempt];
}

function razorpayOrderPaidPayload(InvoicePaymentAttempt $attempt): string
{
    return json_encode([
        'event' => 'order.paid',
        'payload' => [
            'order' => [
                'entity' => [
                    'id' => $attempt->provider_reference,
                    'status' => 'paid',
                    'amount' => 10000,
                    'amount_paid' => 10000,
                    'currency' => 'INR',
                    'created_at' => now()->timestamp,
                ],
            ],
            'payment' => [
                'entity' => [
                    'id' => 'pay_invoice_100',
                    'order_id' => $attempt->provider_reference,
                    'status' => 'captured',
                    'captured' => true,
                    'amount' => 10000,
                    'currency' => 'INR',
                    'created_at' => now()->timestamp,
                ],
            ],
        ],
    ], JSON_THROW_ON_ERROR);
}
