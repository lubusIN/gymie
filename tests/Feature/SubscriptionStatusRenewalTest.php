<?php

use App\Enums\Status;
use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Services\Invoices\InvoiceTransactionService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::parse('2026-02-11 12:00:00'));

    Helpers::setTestSettingsOverride([
        'subscriptions' => [
            'expiring_days' => 7,
        ],
    ]);

    Role::findOrCreate('super_admin', 'web');
});

it('keeps an online membership pending until its invoice is fully paid', function (): void {
    $membership = Subscription::factory()->create([
        'start_date' => now()->subDay(),
        'end_date' => now()->addMonth(),
        'status' => Status::Pending,
    ]);
    $invoice = Invoice::factory()->for($membership)->create([
        'subscription_fee' => 100,
        'discount_amount' => 0,
        'paid_amount' => 0,
        'payment_method' => 'online',
    ]);
    $transactions = app(InvoiceTransactionService::class);
    $payment = ['type' => 'payment', 'amount' => 50, 'occurred_at' => now(), 'payment_method' => 'cash'];

    $transactions->record($invoice, $payment);
    $this->artisan('gymie:subscriptions')->assertSuccessful();

    expect($membership->refresh()->status)->toBe(Status::Pending);
    expect($membership->member->currentSubscriptionAt(now()))->toBeNull();
    expect(fn () => $membership->update(['status' => Status::Ongoing]))
        ->toThrow(ValidationException::class);

    $transactions->record($invoice, $payment);

    expect($membership->refresh()->status)->toBe(Status::Ongoing);
});

afterEach(function (): void {
    Helpers::setTestSettingsOverride(null);
    Carbon::setTestNow();
});

it('marks an expired subscription with a renewal as renewed', function (): void {
    $originalSubscription = Subscription::factory()->create([
        'start_date' => now()->subMonths(2),
        'end_date' => now()->subDay(),
        'status' => Status::Ongoing,
    ]);

    $renewalSubscription = Subscription::factory()->create([
        'renewed_from_subscription_id' => $originalSubscription->getKey(),
        'start_date' => now(),
        'end_date' => now()->addMonth(),
        'status' => Status::Ongoing,
    ]);

    $this->artisan('gymie:subscriptions', ['--mark-expired' => true])
        ->expectsOutputToContain('1 renewed')
        ->assertSuccessful();

    expect($originalSubscription->refresh()->status)->toBe(Status::Renewed)
        ->and($renewalSubscription->refresh()->status)->toBe(Status::Ongoing);
});
