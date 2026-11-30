<?php

use App\Models\InvoicePaymentAttempt;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('expires only pending checkout attempts whose window has elapsed', function (): void {
    $expired = InvoicePaymentAttempt::factory()->create([
        'status' => InvoicePaymentAttempt::StatusPending,
        'expires_at' => now()->subMinute(),
    ]);
    $active = InvoicePaymentAttempt::factory()->create([
        'status' => InvoicePaymentAttempt::StatusPending,
        'expires_at' => now()->addMinute(),
    ]);
    $paid = InvoicePaymentAttempt::factory()->create([
        'status' => InvoicePaymentAttempt::StatusPaid,
        'expires_at' => now()->subMinute(),
        'completed_at' => now()->subMinute(),
    ]);
    $stripeAwaitingProviderCheck = InvoicePaymentAttempt::factory()->create([
        'provider' => 'stripe',
        'provider_reference' => 'cs_requires_provider_check',
        'status' => InvoicePaymentAttempt::StatusPending,
        'expires_at' => now()->subMinute(),
    ]);

    $this->artisan('gymie:payment-attempts:expire')
        ->expectsOutput('1 payment attempt(s) expired.')
        ->assertSuccessful();

    expect($expired->fresh()->status)->toBe(InvoicePaymentAttempt::StatusExpired)
        ->and($expired->fresh()->failure_reason)->toBe('checkout_session_expired')
        ->and($active->fresh()->status)->toBe(InvoicePaymentAttempt::StatusPending)
        ->and($stripeAwaitingProviderCheck->fresh()->status)->toBe(InvoicePaymentAttempt::StatusPending)
        ->and($paid->fresh()->status)->toBe(InvoicePaymentAttempt::StatusPaid);
});
