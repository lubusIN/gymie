<?php

use App\Models\Invoice;
use App\Models\InvoicePaymentAttempt;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentIntent;
use App\Models\PaymentMerchantConnection;
use App\Models\PaymentWebhookEvent;
use App\Services\Payments\MerchantConnectionResolver;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;

uses(LazilyRefreshDatabase::class);

it('stores a provider collection as exact minor units through the normalized payment graph', function (): void {
    $invoice = Invoice::factory()->create();
    $connection = PaymentMerchantConnection::factory()->create();
    $intent = PaymentIntent::factory()
        ->for($connection, 'merchantConnection')
        ->for($invoice)
        ->create(['amount_minor' => 12345, 'currency' => 'INR']);
    $attempt = InvoicePaymentAttempt::factory()
        ->for($intent, 'paymentIntent')
        ->for($connection, 'merchantConnection')
        ->for($invoice)
        ->create(['amount_minor' => 12345, 'currency' => 'INR']);
    $payment = Payment::factory()
        ->for($attempt, 'attempt')
        ->for($connection, 'merchantConnection')
        ->create(['amount_minor' => 12345, 'currency' => 'INR']);
    $allocation = PaymentAllocation::factory()
        ->for($payment)
        ->for($invoice)
        ->create(['amount_minor' => 12345]);

    expect($attempt->amount)->toBe('123.45')
        ->and($intent->amount_minor)->toBe(12345)
        ->and($payment->amount_minor)->toBe(12345)
        ->and($allocation->amount_minor)->toBe(12345)
        ->and($allocation->payment->attempt->paymentIntent->is($intent))->toBeTrue();
});

it('scopes provider payment identity by merchant account and mode', function (): void {
    $payment = Payment::factory()->create([
        'provider' => 'stripe',
        'provider_account_id' => 'acct_shared_reference',
        'mode' => 'test',
        'provider_payment_id' => 'pi_shared_reference',
    ]);

    Payment::factory()->create([
        'provider' => 'stripe',
        'provider_account_id' => 'acct_shared_reference',
        'mode' => 'live',
        'provider_payment_id' => 'pi_shared_reference',
    ]);

    expect(fn () => Payment::factory()->create([
        'payment_merchant_connection_id' => $payment->payment_merchant_connection_id,
        'provider' => 'stripe',
        'provider_account_id' => 'acct_shared_reference',
        'mode' => 'test',
        'provider_payment_id' => 'pi_shared_reference',
    ]))->toThrow(QueryException::class);
});

it('rejects duplicate webhook deliveries only within the same merchant account and mode', function (): void {
    $connection = PaymentMerchantConnection::factory()->create([
        'provider' => 'stripe',
        'provider_account_id' => 'acct_webhook',
        'mode' => 'test',
    ]);

    PaymentWebhookEvent::factory()
        ->for($connection, 'merchantConnection')
        ->create(['provider_event_id' => 'evt_duplicate']);

    $liveConnection = PaymentMerchantConnection::factory()->create([
        'provider' => 'stripe',
        'provider_account_id' => 'acct_webhook',
        'mode' => 'live',
    ]);

    PaymentWebhookEvent::factory()
        ->for($liveConnection, 'merchantConnection')
        ->create(['provider_event_id' => 'evt_duplicate']);

    expect(fn () => PaymentWebhookEvent::factory()
        ->for($connection, 'merchantConnection')
        ->create(['provider_event_id' => 'evt_duplicate']))
        ->toThrow(QueryException::class);
});

it('does not silently reactivate a disabled merchant connection', function (): void {
    $resolver = app(MerchantConnectionResolver::class);
    $connection = $resolver->resolve('stripe');
    $connection->update([
        'status' => 'disabled',
        'disabled_at' => now(),
    ]);

    $resolved = $resolver->resolve('stripe')->refresh();

    expect($resolved->is($connection))->toBeTrue()
        ->and($resolved->status)->toBe('disabled')
        ->and($resolved->disabled_at)->not->toBeNull();
});
