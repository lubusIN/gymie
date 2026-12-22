<?php

use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\User;
use App\Services\Invoices\InvoiceTransactionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;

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

it('records and refunds transactions while keeping invoice totals synchronized', function (): void {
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

    expect($transaction->amount)->toBe('40.2500')
        ->and($invoice->fresh()->paid_amount)->toBe('40.2500')
        ->and($invoice->fresh()->due_amount)->toBe('59.7500');

    $service->record($invoice, [
        'type' => 'refund',
        'amount' => 40.25,
        'occurred_at' => now(),
    ]);

    expect($invoice->fresh()->paid_amount)->toBe('0.0000')
        ->and($invoice->fresh()->due_amount)->toBe('0.0000')
        ->and($invoice->fresh()->transactions()->count())->toBe(2);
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

it('enforces unique member codes at the database boundary', function (): void {
    Member::factory()->create(['code' => 'GY-100']);

    expect(fn () => Member::factory()->create(['code' => 'GY-100']))
        ->toThrow(QueryException::class);
});

it('replays a partial payment once and accepts an intentional second payment for the same amount', function (): void {
    $invoice = Invoice::factory()->create(['subscription_fee' => 100, 'discount_amount' => 0, 'paid_amount' => 0]);
    $service = app(InvoiceTransactionService::class);
    $payment = ['type' => 'payment', 'amount' => 40.25, 'payment_method' => 'cash'];

    $first = $service->record($invoice, $payment, 'first-submit');
    $retry = $service->record($invoice, $payment, 'first-submit');
    $second = $service->record($invoice, $payment, 'second-submit');

    expect($retry->is($first))->toBeTrue()
        ->and($second->is($first))->toBeFalse()
        ->and($invoice->refresh()->paid_amount)->toBe('80.5000');
    expect(fn () => $service->record($invoice, [...$payment, 'amount' => 45], 'first-submit'))
        ->toThrow(ValidationException::class, __('app.validation.payment_submission_conflict'));
    $this->assertDatabaseCount('invoice_transactions', 2);
});

it('returns the original API payment when given the same idempotency key', function (): void {
    $invoice = Invoice::factory()->create(['subscription_fee' => 100, 'discount_amount' => 0, 'paid_amount' => 0]);
    Sanctum::actingAs(User::factory()->create()->givePermissionTo(Permission::findOrCreate('Update:Invoice', 'web')));
    $url = "/api/v1/invoices/{$invoice->id}/transactions";
    $input = [
        'type' => 'payment', 'amount' => 12.50, 'payment_method' => 'cash',
        'reference_id' => '001', 'occurred_at' => '2026-09-20T15:30:00+05:30',
    ];
    $headers = ['Idempotency-Key' => 'offline-payment-request-1'];

    $first = $this->postJson($url, $input, $headers)->assertCreated()->json('data.id');
    $this->postJson($url, [...$input, 'occurred_at' => '2026-09-20T10:00:00Z'], $headers)
        ->assertOk()->assertJsonPath('data.id', $first);

    foreach ([
        ['reference_id' => '1'],
        ['type' => 'refund'],
        ['occurred_at' => '2026-09-20T10:00:01Z'],
    ] as $changed) {
        $this->postJson($url, [...$input, ...$changed], $headers)
            ->assertUnprocessable()
            ->assertJsonPath('errors.amount.0', __('app.validation.payment_submission_conflict'));
    }

    $this->postJson($url, [...$input, 'amount' => 12.501], $headers)
        ->assertUnprocessable()
        ->assertJsonPath('errors.amount.0', __('app.validation.payment_amount_precision'));

    $this->assertDatabaseCount('invoice_transactions', 1);
    expect($invoice->refresh()->paid_amount)->toBe('12.5000');
});

it('accepts a four-decimal payment through the API for the recorded invoice currency', function (): void {
    Helpers::setTestSettingsOverride(['general' => ['currency' => 'CLF'], 'charges' => ['taxes' => 0]]);
    $invoice = Invoice::factory()->create(['subscription_fee' => 2.0001, 'discount_amount' => 0, 'paid_amount' => 0]);
    Sanctum::actingAs(User::factory()->create()->givePermissionTo(Permission::findOrCreate('Update:Invoice', 'web')));

    $this->postJson("/api/v1/invoices/{$invoice->id}/transactions", ['type' => 'payment', 'amount' => 0.0001])
        ->assertCreated()->assertJsonPath('data.amount', 0.0001);

    expect((float) $invoice->refresh()->paid_amount)->toBe(0.0001)
        ->and((float) $invoice->due_amount)->toBe(2.0);
});
