<?php

use App\Enums\Status;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use App\Models\User;
use App\Services\Analytics\AnalyticsService;
use App\Services\Invoices\InvoiceTransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::findOrCreate('super_admin', 'web');
    foreach (['View:Invoice', 'Update:Invoice'] as $perm) {
        Permission::findOrCreate($perm, 'web');
    }

    $this->admin = User::factory()->create()->assignRole('super_admin');
    $this->updater = User::factory()->create();
    $this->updater->givePermissionTo(['View:Invoice', 'Update:Invoice']);
    $this->unauthorised = User::factory()->create();
});

it('does not register a transaction DELETE route and preserves recorded financial history', function (): void {
    $hasDeleteTransactionRoute = collect(Route::getRoutes()->getRoutes())
        ->contains(fn ($route): bool => in_array('DELETE', $route->methods(), true)
            && str_contains($route->uri(), 'transactions'));

    expect($hasDeleteTransactionRoute)->toBeFalse();

    $invoice = Invoice::factory()->create([
        'subscription_fee' => 1000,
        'discount_amount' => 0,
        'paid_amount' => 0,
        'due_date' => now()->addDays(10)->toDateString(),
        'status' => Status::Issued->value,
    ]);

    $transaction = app(InvoiceTransactionService::class)->record($invoice, [
        'type' => 'payment',
        'amount' => 600,
        'payment_method' => 'cash',
        'occurred_at' => now(),
    ]);

    $invoice->refresh();
    $baselineCollected = (float) app(AnalyticsService::class)->invoiceStatusTotals()['paid'];

    // Unauthenticated request cannot destroy the transaction.
    $this->deleteJson("/api/v1/invoices/{$invoice->id}/transactions/{$transaction->id}")
        ->assertNotFound();

    // Unauthorised authenticated user cannot destroy the transaction.
    Sanctum::actingAs($this->unauthorised);
    $this->deleteJson("/api/v1/invoices/{$invoice->id}/transactions/{$transaction->id}")
        ->assertNotFound();

    // User with Update:Invoice cannot destroy the transaction.
    Sanctum::actingAs($this->updater);
    $this->deleteJson("/api/v1/invoices/{$invoice->id}/transactions/{$transaction->id}")
        ->assertNotFound();

    // Super admin cannot destroy the transaction.
    Sanctum::actingAs($this->admin);
    $this->deleteJson("/api/v1/invoices/{$invoice->id}/transactions/{$transaction->id}")
        ->assertNotFound();

    $invoice->refresh();
    expect(InvoiceTransaction::query()->whereKey($transaction->id)->exists())->toBeTrue()
        ->and((float) $invoice->paid_amount)->toBe(600.0)
        ->and((float) $invoice->due_amount)->toBe(400.0)
        ->and($invoice->status)->toBe(Status::Partial)
        ->and((float) app(AnalyticsService::class)->invoiceStatusTotals()['paid'])->toBe($baselineCollected);
});

it('preserves transaction listing, payment recording, and refund workflows on the API', function (): void {
    $invoice = Invoice::factory()->create([
        'subscription_fee' => 1000,
        'discount_amount' => 0,
        'paid_amount' => 0,
        'due_date' => now()->addDays(10)->toDateString(),
        'status' => Status::Issued->value,
    ]);

    Sanctum::actingAs($this->updater);

    $this->postJson("/api/v1/invoices/{$invoice->id}/transactions", [
        'type' => 'payment',
        'amount' => 1000,
        'payment_method' => 'cash',
    ])->assertCreated();

    $this->getJson("/api/v1/invoices/{$invoice->id}/transactions")
        ->assertOk()
        ->assertJsonCount(1, 'data');

    $this->postJson("/api/v1/invoices/{$invoice->id}/transactions", [
        'type' => 'refund',
        'amount' => 1000,
        'payment_method' => 'cash',
    ])->assertCreated();

    $this->getJson("/api/v1/invoices/{$invoice->id}/transactions")
        ->assertOk()
        ->assertJsonCount(2, 'data');

    $invoice->refresh();
    expect((float) $invoice->paid_amount)->toBe(0.0)
        ->and($invoice->status)->toBe(Status::Refund);
});
