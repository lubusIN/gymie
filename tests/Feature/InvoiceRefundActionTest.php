<?php

use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Models\Invoice;
use App\Models\InvoicePaymentAttempt;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use App\Models\PaymentIntent;
use App\Models\PaymentMerchantConnection;
use App\Models\User;
use App\Services\Invoices\InvoiceTransactionService;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Gymie\PaymentGateways\Contracts\StripeClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Mockery\MockInterface;
use Spatie\Permission\Models\Role;

use function Pest\Laravel\mock;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->user = User::factory()->create()->assignRole('super_admin');
    $this->actingAs($this->user);
    Filament::setCurrentPanel('admin');
});

it('shows the refund amount as read only', function (): void {
    $invoice = Invoice::factory()->create([
        'date' => now()->toDateString(),
        'subscription_fee' => 100,
        'discount' => 0,
        'discount_amount' => 0,
        'paid_amount' => 60,
        'payment_method' => 'cash',
    ]);

    Livewire::test(ListInvoices::class)
        ->mountTableAction('refund', $invoice)
        ->assertSchemaComponentExists(
            'refund_amount',
            checkComponentUsing: fn ($component): bool => $component instanceof TextEntry,
        )
        ->assertSchemaComponentExists('occurred_at')
        ->assertSchemaComponentExists('note');
});

it('refunds the full paid balance', function (): void {
    $invoice = Invoice::factory()->create([
        'date' => now()->toDateString(),
        'subscription_fee' => 100,
        'discount' => 0,
        'discount_amount' => 0,
        'paid_amount' => 60,
        'payment_method' => 'cash',
    ]);
    $refundableAmount = (float) $invoice->paid_amount;

    Livewire::test(ListInvoices::class)
        ->callTableAction('refund', $invoice, [
            'amount' => 1,
            'occurred_at' => '2026-09-21 10:30:00',
            'note' => 'Customer requested a refund.',
        ])
        ->assertNotified();

    $refund = $invoice->transactions()
        ->where('type', 'refund')
        ->sole();

    expect((float) $refund->amount)->toBe($refundableAmount)
        ->and($refund->occurred_at?->format('Y-m-d H:i:s'))->toBe('2026-09-21 10:30:00')
        ->and($refund->note)->toBe('Customer requested a refund.')
        ->and($refund->created_by)->toBe($this->user->getKey())
        ->and($invoice->fresh()->status?->value)->toBe('refund');
});

it('submits provider refunds from the invoice without manual confirmation', function (): void {
    $invoice = Invoice::factory()->create([
        'date' => now()->toDateString(),
        'subscription_fee' => 100,
        'discount' => 0,
        'discount_amount' => 0,
        'paid_amount' => 0,
        'payment_method' => 'stripe',
    ]);
    $connection = PaymentMerchantConnection::factory()->create([
        'provider' => 'stripe',
        'provider_account_id' => 'acct_invoice_refund',
        'mode' => 'test',
    ]);
    $intent = PaymentIntent::factory()->for($connection, 'merchantConnection')->for($invoice)->create([
        'amount_minor' => 6000,
        'currency' => 'INR',
    ]);
    $attempt = InvoicePaymentAttempt::factory()
        ->for($intent, 'paymentIntent')
        ->for($connection, 'merchantConnection')
        ->for($invoice)
        ->create([
            'provider' => 'stripe',
            'provider_account_id' => 'acct_invoice_refund',
            'mode' => 'test',
            'amount_minor' => 6000,
            'currency' => 'INR',
        ]);
    $payment = Payment::factory()->for($attempt, 'attempt')->for($connection, 'merchantConnection')->create([
        'provider' => 'stripe',
        'provider_account_id' => 'acct_invoice_refund',
        'mode' => 'test',
        'provider_payment_id' => 'pi_invoice_refund',
        'amount_minor' => 6000,
        'currency' => 'INR',
    ]);
    PaymentAllocation::factory()->for($payment)->for($invoice)->create(['amount_minor' => 6000]);
    app(InvoiceTransactionService::class)->recordProviderPayment($invoice, [
        'amount' => '60.00',
        'occurred_at' => now(),
        'payment_method' => 'stripe',
        'reference_id' => 'stripe:pi_invoice_refund',
    ]);
    mock(StripeClient::class, function (MockInterface $mock): void {
        $mock->shouldReceive('createRefund')->once()->andReturn([
            'id' => 're_invoice_refund',
            'payment_intent' => 'pi_invoice_refund',
            'amount' => 6000,
            'currency' => 'inr',
            'status' => 'succeeded',
            'created' => now()->timestamp,
        ]);
    });

    Livewire::test(ListInvoices::class)
        ->mountTableAction('refund', $invoice)
        ->assertSchemaComponentExists(
            'payment_id',
            checkComponentUsing: fn ($component): bool => $component instanceof Select,
        )
        ->assertSchemaComponentExists(
            'amount',
            checkComponentUsing: fn ($component): bool => $component instanceof TextInput,
        );

    Livewire::test(ListInvoices::class)
        ->callTableAction('refund', $invoice, [
            'payment_id' => $payment->getKey(),
            'amount' => '60.00',
            'note' => 'Member requested a refund.',
        ])
        ->assertNotified();

    expect($invoice->transactions()->where('type', 'refund')->sole()->reference_id)
        ->toBe('stripe:refund:re_invoice_refund');
});
