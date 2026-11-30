<?php

use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Resources\Invoices\RelationManagers\InvoicePaymentAttemptsRelationManager;
use App\Filament\Resources\Invoices\RelationManagers\InvoiceRefundsRelationManager;
use App\Filament\Resources\Invoices\RelationManagers\PaymentOutboxEventsRelationManager;
use App\Jobs\ProcessPaymentOutboxEvent;
use App\Jobs\ProcessPaymentWebhookEvent;
use App\Models\Invoice;
use App\Models\InvoicePaymentAttempt;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentIntent;
use App\Models\PaymentMerchantConnection;
use App\Models\PaymentOutboxEvent;
use App\Models\PaymentReconciliationException;
use App\Models\PaymentRefund;
use App\Models\PaymentWebhookEvent;
use App\Models\User;
use App\Services\Payments\PaymentReconciliationService;
use App\Services\Payments\PaymentRecoveryService;
use App\Services\Payments\ProviderRefundService;
use Filament\Facades\Filament;
use Gymie\PaymentGateways\Contracts\StripeClient;
use Gymie\PaymentGateways\Exceptions\GatewayRequestException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Mockery\MockInterface;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\mock;

uses(RefreshDatabase::class);

it('returns captured unapplied money without changing the invoice ledger', function (): void {
    [$invoice, $attempt, $payment, $exception] = capturedUnallocatedPayment();

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('createRefund')
            ->once()
            ->andReturn([
                'id' => 're_unallocated_100',
                'payment_intent' => 'pi_unallocated_100',
                'amount' => 10000,
                'currency' => 'inr',
                'status' => 'succeeded',
                'created' => now()->timestamp,
            ]);
    });

    $refund = app(ProviderRefundService::class)->requestUnallocated(
        $exception,
        'Duplicate payment returned to the member.',
        null,
    );

    expect($refund->status)->toBe(PaymentRefund::StatusSucceeded)
        ->and($refund->payment_allocation_id)->toBeNull()
        ->and($refund->amount_minor)->toBe(10000)
        ->and($invoice->transactions()->where('type', 'refund')->exists())->toBeFalse()
        ->and($invoice->fresh()->paid_amount)->toBe('0.00')
        ->and($exception->fresh()->status)->toBe('resolved')
        ->and($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusRefunded)
        ->and($payment->allocations()->exists())->toBeFalse();
});

it('does not allow captured money to be rejected from reconciliation', function (): void {
    [, $attempt, , $exception] = capturedUnallocatedPayment();

    expect(fn () => app(PaymentReconciliationService::class)->reject(
        $attempt,
        'Reject captured funds.',
        null,
    ))->toThrow(ValidationException::class);

    expect($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusReview)
        ->and($exception->fresh()->status)->toBe('open');
});

it('keeps a refund reserved after an ambiguous provider response and blocks approval', function (): void {
    [$invoice, $attempt, $payment, $exception] = capturedUnallocatedPayment();

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('createRefund')->once()->andThrow(new GatewayRequestException(
            message: 'Unknown refund outcome.',
            provider: 'stripe',
            operation: 'refund',
            status: 500,
        ));
    });

    $refund = app(ProviderRefundService::class)->requestUnallocated($exception, 'Return funds', null);

    expect($refund->status)->toBe(PaymentRefund::StatusPending);
    expect(app(ProviderRefundService::class)->unallocatedMinor($payment))->toBe(0);
    expect(fn () => app(PaymentReconciliationService::class)->approve($attempt, null, null))
        ->toThrow(ValidationException::class);
    expect($invoice->transactions()->count())->toBe(0);
});

it('requeues failed membership fulfillment with an audit identity', function (): void {
    Queue::fake([ProcessPaymentOutboxEvent::class]);
    $staff = User::factory()->create();
    [$invoice, , $payment] = capturedUnallocatedPayment();
    $allocation = PaymentAllocation::factory()
        ->for($payment)
        ->for($invoice)
        ->create(['amount_minor' => $payment->amount_minor]);
    $event = PaymentOutboxEvent::factory()->create([
        'event_type' => 'payment.allocated',
        'aggregate_type' => 'payment_allocation',
        'aggregate_id' => $allocation->getKey(),
        'payload' => ['payment_allocation_id' => $allocation->getKey()],
        'state' => 'failed',
        'attempts' => 5,
        'last_error_code' => 'RuntimeException',
    ]);

    app(PaymentRecoveryService::class)->retryFulfillment($event, $staff->getKey());

    expect($event->fresh()->state)->toBe('pending')
        ->and($event->fresh()->last_error_code)->toBeNull()
        ->and($event->fresh()->last_retried_by)->toBe($staff->getKey())
        ->and($event->fresh()->last_retried_at)->not->toBeNull();
    Queue::assertPushed(
        ProcessPaymentOutboxEvent::class,
        fn (ProcessPaymentOutboxEvent $job): bool => $job->outboxEventId === $event->getKey(),
    );
});

it('finds invoices with failed refunds or failed fulfillment without flagging healthy invoices', function (): void {
    [$refundInvoice, , $refundPayment] = capturedUnallocatedPayment('pi_refund_issue');
    PaymentRefund::factory()->create([
        'payment_id' => $refundPayment->getKey(),
        'invoice_id' => $refundInvoice->getKey(),
        'payment_merchant_connection_id' => $refundPayment->payment_merchant_connection_id,
        'provider' => $refundPayment->provider,
        'provider_account_id' => $refundPayment->provider_account_id,
        'mode' => $refundPayment->mode,
        'amount_minor' => 10000,
        'currency' => 'INR',
        'status' => PaymentRefund::StatusFailed,
    ]);

    [$activationInvoice, , $activationPayment] = capturedUnallocatedPayment('pi_activation_issue');
    $allocation = PaymentAllocation::factory()
        ->for($activationPayment)
        ->for($activationInvoice)
        ->create(['amount_minor' => $activationPayment->amount_minor]);
    PaymentOutboxEvent::factory()->create([
        'event_type' => 'payment.allocated',
        'aggregate_type' => 'payment_allocation',
        'aggregate_id' => $allocation->getKey(),
        'state' => 'failed',
    ]);
    $healthyInvoice = Invoice::factory()->create();

    $invoiceIds = Invoice::query()->needsPaymentAttention()->pluck('id');

    expect($invoiceIds)->toContain($refundInvoice->getKey(), $activationInvoice->getKey())
        ->not->toContain($healthyInvoice->getKey());
});

it('renders authorized support recovery actions for every payment failure stage', function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');

    [$reviewInvoice, $reviewAttempt, $reviewPayment, $exception] = capturedUnallocatedPayment('pi_support_review');

    Livewire::test(InvoicePaymentAttemptsRelationManager::class, [
        'ownerRecord' => $reviewInvoice,
        'pageClass' => ViewInvoice::class,
    ])
        ->assertTableActionVisible('refund_unallocated_payment', $reviewAttempt)
        ->assertTableActionHidden('reject_reconciliation', $reviewAttempt);

    $pendingRefund = PaymentRefund::factory()->create([
        'payment_id' => $reviewPayment->getKey(),
        'invoice_id' => $reviewInvoice->getKey(),
        'payment_reconciliation_exception_id' => $exception->getKey(),
        'payment_merchant_connection_id' => $reviewPayment->payment_merchant_connection_id,
        'provider' => $reviewPayment->provider,
        'provider_account_id' => $reviewPayment->provider_account_id,
        'mode' => $reviewPayment->mode,
        'amount_minor' => 10000,
        'currency' => 'INR',
        'status' => PaymentRefund::StatusPending,
    ]);

    Livewire::test(InvoiceRefundsRelationManager::class, [
        'ownerRecord' => $reviewInvoice,
        'pageClass' => ViewInvoice::class,
    ])->assertTableActionVisible('recheck_refund', $pendingRefund);

    [$fulfillmentInvoice, , $fulfillmentPayment] = capturedUnallocatedPayment('pi_support_fulfillment');
    $allocation = PaymentAllocation::factory()
        ->for($fulfillmentPayment)
        ->for($fulfillmentInvoice)
        ->create(['amount_minor' => $fulfillmentPayment->amount_minor]);
    $failedEvent = PaymentOutboxEvent::factory()->create([
        'event_type' => 'payment.allocated',
        'aggregate_type' => 'payment_allocation',
        'aggregate_id' => $allocation->getKey(),
        'state' => 'failed',
    ]);

    Livewire::test(PaymentOutboxEventsRelationManager::class, [
        'ownerRecord' => $fulfillmentInvoice,
        'pageClass' => ViewInvoice::class,
    ])
        ->assertCanSeeTableRecords([$failedEvent])
        ->assertTableActionVisible('retry_fulfillment', $failedEvent);
});

it('stops automatic payment retries at the configured safety limit', function (): void {
    Queue::fake([
        ProcessPaymentOutboxEvent::class,
        ProcessPaymentWebhookEvent::class,
    ]);
    config()->set('payments.automatic_retry_limit', 3);

    $eligibleOutbox = PaymentOutboxEvent::factory()->create([
        'state' => 'failed',
        'attempts' => 2,
        'available_at' => now()->subMinute(),
    ]);
    PaymentOutboxEvent::factory()->create([
        'state' => 'failed',
        'attempts' => 3,
        'available_at' => now()->subMinute(),
    ]);
    $eligibleWebhook = PaymentWebhookEvent::factory()->create([
        'processing_status' => 'failed',
        'processing_attempts' => 2,
        'next_retry_at' => now()->subMinute(),
    ]);
    PaymentWebhookEvent::factory()->create([
        'processing_status' => 'failed',
        'processing_attempts' => 3,
        'next_retry_at' => now()->subMinute(),
    ]);

    $this->artisan('gymie:payment-outbox:retry')->assertSuccessful();
    $this->artisan('gymie:payment-webhooks:retry')->assertSuccessful();

    Queue::assertPushed(
        ProcessPaymentOutboxEvent::class,
        fn (ProcessPaymentOutboxEvent $job): bool => $job->outboxEventId === $eligibleOutbox->getKey(),
    );
    Queue::assertPushed(ProcessPaymentOutboxEvent::class, 1);
    Queue::assertPushed(
        ProcessPaymentWebhookEvent::class,
        fn (ProcessPaymentWebhookEvent $job): bool => $job->webhookEventId === $eligibleWebhook->getKey(),
    );
    Queue::assertPushed(ProcessPaymentWebhookEvent::class, 1);
});

/** @return array{Invoice, InvoicePaymentAttempt, Payment, PaymentReconciliationException} */
function capturedUnallocatedPayment(string $providerPaymentId = 'pi_unallocated_100'): array
{
    $invoice = Invoice::factory()->create([
        'date' => now()->toDateString(),
        'subscription_fee' => 100,
        'discount' => 0,
        'discount_amount' => 0,
        'paid_amount' => 0,
    ]);
    $connection = PaymentMerchantConnection::factory()->create([
        'provider' => 'stripe',
        'provider_account_id' => 'merchant_'.$providerPaymentId,
        'mode' => 'test',
    ]);
    $intent = PaymentIntent::factory()
        ->for($connection, 'merchantConnection')
        ->for($invoice)
        ->create(['amount_minor' => 10000, 'currency' => 'INR']);
    $attempt = InvoicePaymentAttempt::factory()
        ->for($intent, 'paymentIntent')
        ->for($connection, 'merchantConnection')
        ->for($invoice)
        ->create([
            'provider' => 'stripe',
            'provider_account_id' => $connection->provider_account_id,
            'mode' => 'test',
            'status' => InvoicePaymentAttempt::StatusReview,
            'amount_minor' => 10000,
            'currency' => 'INR',
            'received_amount_minor' => 10000,
            'received_currency' => 'INR',
            'provider_payment_reference' => $providerPaymentId,
            'failure_reason' => 'invoice_balance_changed',
        ]);
    $payment = Payment::factory()
        ->for($attempt, 'attempt')
        ->for($connection, 'merchantConnection')
        ->create([
            'provider' => 'stripe',
            'provider_account_id' => $connection->provider_account_id,
            'mode' => 'test',
            'provider_payment_id' => $providerPaymentId,
            'amount_minor' => 10000,
            'currency' => 'INR',
        ]);
    $exception = PaymentReconciliationException::factory()->create([
        'payment_merchant_connection_id' => $connection->getKey(),
        'payment_id' => $payment->getKey(),
        'invoice_payment_attempt_id' => $attempt->getKey(),
        'invoice_id' => $invoice->getKey(),
        'reason_code' => 'invoice_balance_changed',
        'status' => 'open',
    ]);

    return [$invoice->fresh(), $attempt->fresh(), $payment, $exception];
}
