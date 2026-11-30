<?php

use App\Models\Invoice;
use App\Models\InvoicePaymentAttempt;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentIntent;
use App\Models\PaymentMerchantConnection;
use App\Models\PaymentRefund;
use App\Services\Invoices\InvoiceTransactionService;
use App\Services\Payments\ProviderRefundService;
use Gymie\PaymentGateways\Contracts\RazorpayClient;
use Gymie\PaymentGateways\Contracts\StripeClient;
use Gymie\PaymentGateways\Exceptions\InvalidWebhookPayloadException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Validation\ValidationException;
use Mockery\MockInterface;

use function Pest\Laravel\mock;

uses(LazilyRefreshDatabase::class);

it('records a Stripe refund only after the provider confirms success', function (): void {
    [$invoice, $payment] = refundableProviderPayment('stripe', 'pi_refundable_100');

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('createRefund')
            ->once()
            ->withArgs(fn (array $payload, string $key): bool => $payload['payment_intent'] === 'pi_refundable_100'
                && $payload['amount'] === 4000
                && $key !== '')
            ->andReturn([
                'id' => 're_partial_40',
                'payment_intent' => 'pi_refundable_100',
                'amount' => 4000,
                'currency' => 'inr',
                'status' => 'succeeded',
                'created' => now()->timestamp,
            ]);
    });

    $refund = app(ProviderRefundService::class)->request(
        $payment,
        $invoice,
        4000,
        'Member requested a partial refund.',
        null,
    );

    expect($refund->status)->toBe(PaymentRefund::StatusSucceeded)
        ->and($refund->provider_refund_id)->toBe('re_partial_40')
        ->and($invoice->transactions()->where('type', 'refund')->sole()->amount)->toBe('40.00')
        ->and(app(ProviderRefundService::class)->refundableMinor($payment, $invoice))->toBe(6000);
});

it('reserves pending refunds and prevents the reserved balance from being refunded twice', function (): void {
    [$invoice, $payment] = refundableProviderPayment('stripe', 'pi_pending_100');

    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('createRefund')->once()->andReturn([
            'id' => 're_pending_70',
            'payment_intent' => 'pi_pending_100',
            'amount' => 7000,
            'currency' => 'inr',
            'status' => 'pending',
            'created' => now()->timestamp,
        ]);
    });

    $service = app(ProviderRefundService::class);
    $refund = $service->request($payment, $invoice, 7000, null, null);

    expect($refund->status)->toBe(PaymentRefund::StatusPending)
        ->and($invoice->transactions()->where('type', 'refund')->exists())->toBeFalse()
        ->and($service->refundableMinor($payment, $invoice))->toBe(3000)
        ->and(fn () => $service->request($payment, $invoice, 4000, null, null))
        ->toThrow(ValidationException::class);
});

it('safely retries an uncertain Stripe refund with the original idempotency key', function (): void {
    [$invoice, $payment] = refundableProviderPayment('stripe', 'pi_uncertain_100');
    $refund = PaymentRefund::factory()->create([
        'payment_id' => $payment->getKey(),
        'invoice_id' => $invoice->getKey(),
        'payment_allocation_id' => $payment->allocations()->where('invoice_id', $invoice->getKey())->value('id'),
        'payment_merchant_connection_id' => $payment->payment_merchant_connection_id,
        'provider' => 'stripe',
        'provider_account_id' => $payment->provider_account_id,
        'mode' => $payment->mode,
        'provider_refund_id' => null,
        'amount_minor' => 2500,
        'currency' => 'INR',
        'status' => PaymentRefund::StatusPending,
        'submitted_at' => now()->subMinutes(5),
    ]);

    mock(StripeClient::class, function (MockInterface $mock) use ($refund): void {
        $mock->shouldReceive('createRefund')
            ->once()
            ->withArgs(fn (array $payload, string $key): bool => $payload['amount'] === 2500
                && $key === $refund->idempotency_key)
            ->andReturn([
                'id' => 're_uncertain_25',
                'payment_intent' => 'pi_uncertain_100',
                'amount' => 2500,
                'currency' => 'inr',
                'status' => 'succeeded',
            ]);
    });

    $service = app(ProviderRefundService::class);
    $reconciled = $service->reconcile($refund);

    expect($reconciled->status)->toBe(PaymentRefund::StatusSucceeded)
        ->and($invoice->transactions()->where('type', 'refund')->sole()->amount)->toBe('25.00');
});

it('reconciles an aged pending refund through the scheduled command', function (): void {
    config()->set([
        'gymie-payment-gateways.stripe.publishable_key' => 'pk_test_refunds',
        'gymie-payment-gateways.stripe.secret_key' => 'sk_test_refunds',
        'gymie-payment-gateways.stripe.webhook_secret' => 'whsec_refunds',
    ]);

    [$invoice, $payment] = refundableProviderPayment('stripe', 'pi_scheduled_refund_100');
    $refund = PaymentRefund::factory()->create([
        'payment_id' => $payment->getKey(),
        'invoice_id' => $invoice->getKey(),
        'payment_allocation_id' => $payment->allocations()->where('invoice_id', $invoice->getKey())->value('id'),
        'payment_merchant_connection_id' => $payment->payment_merchant_connection_id,
        'provider' => 'stripe',
        'provider_account_id' => $payment->provider_account_id,
        'mode' => $payment->mode,
        'provider_refund_id' => null,
        'amount_minor' => 1500,
        'currency' => 'INR',
        'status' => PaymentRefund::StatusPending,
        'submitted_at' => now()->subMinutes(10),
    ]);
    PaymentRefund::query()
        ->whereKey($refund->getKey())
        ->update(['updated_at' => now()->subMinutes(10)]);

    mock(StripeClient::class, function (MockInterface $mock) use ($refund): void {
        $mock->shouldReceive('createRefund')
            ->once()
            ->withArgs(fn (array $payload, string $key): bool => $payload['payment_intent'] === 'pi_scheduled_refund_100'
                && $payload['amount'] === 1500
                && $key === $refund->idempotency_key)
            ->andReturn([
                'id' => 're_scheduled_15',
                'payment_intent' => 'pi_scheduled_refund_100',
                'amount' => 1500,
                'currency' => 'inr',
                'status' => 'succeeded',
            ]);
    });

    $this->artisan('gymie:payment-refunds:reconcile')
        ->expectsOutput('1 pending refund(s) checked.')
        ->assertSuccessful();

    expect($refund->fresh()->status)->toBe(PaymentRefund::StatusSucceeded)
        ->and($invoice->transactions()->where('type', 'refund')->count())->toBe(1)
        ->and($invoice->transactions()->where('type', 'refund')->sole()->amount)->toBe('15.00');
});

it('settles a pending refund exactly once from verified webhook state', function (): void {
    [$invoice, $payment] = refundableProviderPayment('stripe', 'pi_webhook_100');
    $refund = PaymentRefund::factory()->create([
        'payment_id' => $payment->getKey(),
        'invoice_id' => $invoice->getKey(),
        'payment_allocation_id' => $payment->allocations()->where('invoice_id', $invoice->getKey())->value('id'),
        'payment_merchant_connection_id' => $payment->payment_merchant_connection_id,
        'provider' => 'stripe',
        'provider_account_id' => $payment->provider_account_id,
        'mode' => $payment->mode,
        'provider_refund_id' => 're_webhook_25',
        'amount_minor' => 2500,
        'currency' => 'INR',
        'status' => PaymentRefund::StatusPending,
    ]);
    $payload = [
        'id' => 're_webhook_25',
        'payment_intent' => 'pi_webhook_100',
        'amount' => 2500,
        'currency' => 'inr',
        'status' => 'succeeded',
        'created' => now()->timestamp,
        'metadata' => ['payment_refund_id' => $refund->public_id],
    ];
    $service = app(ProviderRefundService::class);

    $service->processProviderEvent('stripe', $payment->payment_merchant_connection_id, $payload);
    $service->processProviderEvent('stripe', $payment->payment_merchant_connection_id, $payload);

    expect($refund->fresh()->status)->toBe(PaymentRefund::StatusSucceeded)
        ->and($invoice->transactions()->where('type', 'refund')->count())->toBe(1)
        ->and($invoice->transactions()->where('type', 'refund')->sole()->reference_id)
        ->toBe('stripe:refund:re_webhook_25');
});

it('does not change the invoice ledger when Razorpay reports a failed refund', function (): void {
    [$invoice, $payment] = refundableProviderPayment('razorpay', 'pay_refundable_100');

    mock(RazorpayClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('createRefund')->once()->andReturn([
            'id' => 'rfnd_failed_20',
            'payment_id' => 'pay_refundable_100',
            'amount' => 2000,
            'currency' => 'INR',
            'status' => 'failed',
            'created_at' => now()->timestamp,
            'error_description' => 'Insufficient balance',
        ]);
    });

    $refund = app(ProviderRefundService::class)->request($payment, $invoice, 2000, null, null);

    expect($refund->status)->toBe(PaymentRefund::StatusFailed)
        ->and($refund->failure_code)->toBe('Insufficient balance')
        ->and($invoice->transactions()->where('type', 'refund')->exists())->toBeFalse()
        ->and(app(ProviderRefundService::class)->refundableMinor($payment, $invoice))->toBe(10000);
});

it('rejects a refund response for a different provider payment', function (): void {
    [$invoice, $payment] = refundableProviderPayment('stripe', 'pi_expected_payment');
    $refund = PaymentRefund::factory()->create([
        'payment_id' => $payment->getKey(),
        'invoice_id' => $invoice->getKey(),
        'payment_allocation_id' => $payment->allocations()->where('invoice_id', $invoice->getKey())->value('id'),
        'payment_merchant_connection_id' => $payment->payment_merchant_connection_id,
        'provider' => 'stripe',
        'provider_account_id' => $payment->provider_account_id,
        'mode' => $payment->mode,
        'amount_minor' => 1000,
        'currency' => 'INR',
        'status' => PaymentRefund::StatusPending,
    ]);

    expect(fn () => app(ProviderRefundService::class)->applyProviderState($refund, [
        'id' => 're_wrong_payment',
        'payment_intent' => 'pi_different_payment',
        'amount' => 1000,
        'currency' => 'inr',
        'status' => 'succeeded',
    ]))->toThrow(InvalidWebhookPayloadException::class)
        ->and($invoice->transactions()->where('type', 'refund')->exists())->toBeFalse();
});

/** @return array{Invoice, Payment} */
function refundableProviderPayment(string $provider, string $providerPaymentId): array
{
    $invoice = Invoice::factory()->create([
        'date' => now()->toDateString(),
        'subscription_fee' => 100,
        'discount' => 0,
        'discount_amount' => 0,
        'paid_amount' => 0,
    ]);
    $connection = PaymentMerchantConnection::factory()->create([
        'provider' => $provider,
        'provider_account_id' => 'merchant_refunds',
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
            'provider' => $provider,
            'provider_account_id' => 'merchant_refunds',
            'mode' => 'test',
            'amount_minor' => 10000,
            'currency' => 'INR',
        ]);
    $payment = Payment::factory()
        ->for($attempt, 'attempt')
        ->for($connection, 'merchantConnection')
        ->create([
            'provider' => $provider,
            'provider_account_id' => 'merchant_refunds',
            'mode' => 'test',
            'provider_payment_id' => $providerPaymentId,
            'amount_minor' => 10000,
            'currency' => 'INR',
        ]);
    PaymentAllocation::factory()
        ->for($payment)
        ->for($invoice)
        ->create(['amount_minor' => 10000]);
    app(InvoiceTransactionService::class)->recordProviderPayment($invoice, [
        'amount' => '100.00',
        'occurred_at' => now(),
        'payment_method' => $provider,
        'reference_id' => $provider.':'.$providerPaymentId,
    ]);

    return [$invoice->fresh(), $payment];
}
