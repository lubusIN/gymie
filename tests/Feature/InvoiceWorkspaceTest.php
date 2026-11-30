<?php

use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Resources\Invoices\RelationManagers\InvoicePaymentAttemptsRelationManager;
use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\InvoicePaymentAttempt;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR'],
        'charges' => ['taxes' => 0, 'discounts' => []],
        'payments' => [
            'provider' => 'stripe',
            'enable_online_payments' => true,
        ],
    ]);
    config()->set([
        'gymie-payment-gateways.stripe.publishable_key' => 'pk_test_workspace',
        'gymie-payment-gateways.stripe.secret_key' => 'sk_test_workspace',
        'gymie-payment-gateways.stripe.webhook_secret' => 'whsec_workspace',
    ]);

    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');
});

afterEach(function (): void {
    $this->travelBack();
    Helpers::setTestSettingsOverride(null);
});

it('organizes invoice details and payment history into a focused workspace', function (): void {
    $this->travelTo(Carbon::parse('2026-10-19 12:00:00'));

    $member = Member::factory()->create([
        'code' => 'MEM-100',
        'name' => 'Taylor Member',
    ]);
    $plan = Plan::factory()->create([
        'code' => 'STRENGTH-30',
        'name' => 'Strength 30',
    ]);
    $subscription = Subscription::factory()->for($member)->for($plan)->create([
        'start_date' => '2026-10-01',
        'end_date' => '2026-10-30',
        'status' => 'ongoing',
    ]);
    $invoice = Invoice::query()->create([
        'number' => 'INV-100',
        'subscription_id' => $subscription->getKey(),
        'date' => '2026-10-01',
        'due_date' => '2026-10-05',
        'payment_method' => 'online',
        'status' => 'issued',
        'subscription_fee' => 5000,
        'discount' => 10,
        'discount_amount' => 500,
        'discount_note' => 'October offer',
        'paid_amount' => 1000,
    ])->refresh();
    $attempt = InvoicePaymentAttempt::factory()->for($invoice)->create([
        'status' => InvoicePaymentAttempt::StatusPending,
        'provider' => 'stripe',
        'provider_reference' => 'cs_invoice_workspace',
        'expires_at' => now()->addMinutes(30),
    ]);

    Livewire::test(ViewInvoice::class, ['record' => $invoice->getRouteKey()])
        ->assertSchemaComponentExists('invoice_sections.details_tab')
        ->assertSchemaComponentExists('invoice_sections.payment_history_tab')
        ->assertActionVisible('send_payment_request')
        ->assertActionVisible('open_payment_page')
        ->assertActionHidden('add_payment')
        ->assertActionHidden('send_payment_reminder')
        ->assertActionVisible('add_payment_menu')
        ->assertActionHidden('email_invoice')
        ->assertActionVisible('email_invoice_menu')
        ->assertActionVisible('preview_invoice')
        ->assertActionVisible('payment_link')
        ->assertActionHidden('download_invoice')
        ->assertActionVisible('download_invoice_menu')
        ->assertSee('Invoice #INV-100')
        ->assertDontSee('Invoice No.')
        ->assertSee('Taylor Member')
        ->assertSee('Strength 30')
        ->assertSee('Membership Period')
        ->assertSee('01 Oct 2026 – 30 Oct 2026')
        ->assertSee('14 days overdue')
        ->assertSee('Payment Summary')
        ->assertSee('Checkout Attempts')
        ->assertDontSee('Online Payment')
        ->assertSee(Helpers::formatCurrency((float) $invoice->total_amount))
        ->assertSee(Helpers::formatCurrency((float) $invoice->due_amount));

    Livewire::test(InvoicePaymentAttemptsRelationManager::class, [
        'ownerRecord' => $invoice,
        'pageClass' => ViewInvoice::class,
    ])
        ->assertActionVisible(TestAction::make('recheck_provider_status')->table($attempt))
        ->assertSee('cs_invoice_workspace')
        ->assertSee('Stripe')
        ->assertSee('Pending');
});

it('labels a recovered online checkout as paid after retry', function (): void {
    $invoice = Invoice::factory()->create();
    $attempt = InvoicePaymentAttempt::factory()->for($invoice)->create([
        'status' => InvoicePaymentAttempt::StatusPaid,
        'provider' => 'stripe',
        'provider_reference' => 'cs_recovered_checkout',
        'provider_payment_reference' => 'pi_recovered_payment',
        'failed_at' => now()->subMinute(),
        'failure_reason' => 'provider_payment_failed',
        'completed_at' => now(),
    ]);

    Livewire::test(InvoicePaymentAttemptsRelationManager::class, [
        'ownerRecord' => $invoice,
        'pageClass' => ViewInvoice::class,
    ])
        ->assertCanSeeTableRecords([$attempt])
        ->assertSee('Paid after retry')
        ->assertSee('Provider reported a failed payment');
});

it('shows document actions before the menu for paid invoices', function (): void {
    $member = Member::factory()->create();
    $plan = Plan::factory()->create();
    $subscription = Subscription::factory()->for($member)->for($plan)->create();
    $invoice = Invoice::query()->create([
        'number' => 'INV-PAID',
        'subscription_id' => $subscription->getKey(),
        'date' => now()->toDateString(),
        'due_date' => now()->addWeek()->toDateString(),
        'payment_method' => 'cash',
        'status' => 'issued',
        'subscription_fee' => 5000,
        'paid_amount' => 5000,
    ])->refresh();

    Livewire::test(ViewInvoice::class, ['record' => $invoice->getRouteKey()])
        ->assertActionHidden('add_payment')
        ->assertActionHidden('send_payment_reminder')
        ->assertActionVisible('download_invoice')
        ->assertActionVisible('email_invoice')
        ->assertActionHidden('payment_link')
        ->assertActionHidden('download_invoice_menu')
        ->assertActionHidden('email_invoice_menu');
});

it('surfaces invoices whose provider payments require review', function (): void {
    $reviewInvoice = Invoice::factory()->create([
        'date' => now()->toDateString(),
    ]);
    $regularInvoice = Invoice::factory()->create([
        'date' => now()->toDateString(),
    ]);

    InvoicePaymentAttempt::factory()->for($reviewInvoice)->create([
        'status' => InvoicePaymentAttempt::StatusReview,
        'received_amount' => 500,
        'received_currency' => 'INR',
        'provider_payment_reference' => 'pi_review_queue',
        'failure_reason' => 'provider_payment_mismatch',
    ]);
    InvoicePaymentAttempt::factory()->for($regularInvoice)->create();

    $component = Livewire::test(ListInvoices::class)
        ->call('selectTableTab', 'payment_issues')
        ->assertSet('activeTab', 'payment_issues')
        ->assertCanSeeTableRecords([$reviewInvoice])
        ->assertCanNotSeeTableRecords([$regularInvoice]);

    expect($component->instance()->getCachedTabs()['payment_issues']->getBadge())->toBe('1');
});
