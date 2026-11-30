<?php

use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\InvoicePaymentAttempt;
use App\Models\Member;
use App\Services\Invoices\InvoiceTransactionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR'],
        'charges' => ['taxes' => 0, 'discounts' => []],
        'subscriptions' => ['expiring_days' => 7],
        'payments' => ['provider' => 'stripe'],
        'notifications' => ['email' => []],
    ]);
});

afterEach(function (): void {
    Helpers::setTestSettingsOverride(null);
});

it('records and removes transactions while keeping invoice totals synchronized', function (): void {
    $invoice = Invoice::factory()->create([
        'subscription_fee' => 100,
        'discount_amount' => 0,
        'paid_amount' => 0,
    ]);
    $service = app(InvoiceTransactionService::class);

    $transaction = $service->record($invoice, [
        'type' => 'payment',
        'amount' => 40.25,
        'occurred_at' => now(),
    ]);

    expect($transaction->amount)->toBe('40.25')
        ->and($invoice->fresh()->paid_amount)->toBe('40.25')
        ->and($invoice->fresh()->due_amount)->toBe('59.75');

    $service->delete($invoice, $transaction);

    expect($invoice->fresh()->paid_amount)->toBe('0.00')
        ->and($invoice->fresh()->due_amount)->toBe('100.00');
});

it('rejects a transaction that exceeds the available invoice balance', function (): void {
    $invoice = Invoice::factory()->create([
        'subscription_fee' => 100,
        'discount_amount' => 0,
        'paid_amount' => 0,
    ]);

    expect(fn () => app(InvoiceTransactionService::class)->record($invoice, [
        'type' => 'payment',
        'amount' => 100.01,
        'occurred_at' => now(),
    ]))->toThrow(ValidationException::class);

    expect($invoice->transactions()->count())->toBe(0);
});

it('protects gateway ledger entries from manual refunds and deletion', function (): void {
    $invoice = Invoice::factory()->create([
        'subscription_fee' => 100,
        'discount_amount' => 0,
        'paid_amount' => 0,
    ]);
    $service = app(InvoiceTransactionService::class);
    $transaction = $service->recordProviderPayment($invoice, [
        'amount' => 100,
        'occurred_at' => now(),
        'payment_method' => 'stripe',
        'reference_id' => 'stripe:pi_protected',
    ]);

    expect(fn () => $service->record($invoice, [
        'type' => 'refund',
        'amount' => 25,
        'occurred_at' => now(),
    ]))->toThrow(ValidationException::class);
    expect(fn () => $service->delete($invoice, $transaction))->toThrow(ValidationException::class);

    $this->assertModelExists($transaction);
    expect($invoice->refresh()->paid_amount)->toBe('100.00');
});

it('expires pending checkout attempts when the invoice balance changes', function (): void {
    $invoice = Invoice::factory()->create([
        'subscription_fee' => 100,
        'discount_amount' => 0,
        'paid_amount' => 0,
    ])->refresh();
    $attempt = InvoicePaymentAttempt::factory()->for($invoice)->create([
        'amount' => 100,
        'expires_at' => now()->addMinutes(30),
    ]);

    app(InvoiceTransactionService::class)->record($invoice, [
        'type' => 'payment',
        'amount' => 25,
        'occurred_at' => now(),
        'payment_method' => 'cash',
    ]);

    expect($attempt->fresh()->status)->toBe(InvoicePaymentAttempt::StatusExpired)
        ->and($attempt->fresh()->failure_reason)->toBe('invoice_balance_changed');
});

it('enforces unique member codes at the database boundary', function (): void {
    Member::factory()->create(['code' => 'GY-100']);

    expect(fn () => Member::factory()->create(['code' => 'GY-100']))
        ->toThrow(QueryException::class);
});
