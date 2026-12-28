<?php

use App\Enums\Status;
use App\Enums\SubscriptionActivityType;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Filament\Resources\Subscriptions\Pages\ViewSubscription;
use App\Filament\Resources\Subscriptions\RelationManagers\InvoicesRelationManager;
use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Invoices\InvoiceTransactionService;
use App\Services\Subscriptions\SubscriptionRenewalService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-09-28 10:00:00');
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR'],
        'charges' => ['taxes' => 0, 'discounts' => []],
        'subscriptions' => ['expiring_days' => 7],
        'payments' => ['provider' => 'stripe'],
        'notifications' => ['email' => []],
    ]);

    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');
});

afterEach(function (): void {
    Carbon::setTestNow();
    Helpers::setTestSettingsOverride(null);
});

it('shows membership urgency and outstanding billing in the subscription workspace', function (): void {
    $member = Member::factory()->create([
        'code' => 'MEM-100',
        'name' => 'Taylor Member',
    ]);
    $plan = Plan::factory()->create([
        'code' => 'MONTHLY',
        'name' => 'Monthly',
    ]);
    $subscription = Subscription::factory()->for($member)->for($plan)->create([
        'start_date' => '2026-09-01',
        'end_date' => '2026-10-28',
        'status' => Status::Ongoing,
    ]);
    $invoice = Invoice::factory()->for($subscription)->create([
        'number' => 'INV-100',
        'subscription_fee' => 100,
        'discount_amount' => 0,
        'paid_amount' => 40,
        'due_date' => '2026-10-01',
    ])->refresh();

    $subscriptionTable = Livewire::test(ListSubscriptions::class);

    $subscriptionTable
        ->assertTableColumnStateSet('days_remaining', 30, $subscription)
        ->assertTableColumnExists('member.name')
        ->assertTableColumnExists('plan.name', fn (TextColumn $column): bool => $column->getVisibleFrom() === null)
        ->assertTableColumnExists('start_date', fn (TextColumn $column): bool => $column->getVisibleFrom() === null)
        ->assertTableColumnExists('end_date', fn (TextColumn $column): bool => $column->getVisibleFrom() === null)
        ->assertTableColumnExists('days_remaining', fn (TextColumn $column): bool => $column->getVisibleFrom() === null)
        ->assertTableColumnExists('status')
        ->assertTableColumnDoesNotExist('id')
        ->assertTableColumnDoesNotExist('invoice.due_amount')
        ->assertTableColumnDoesNotExist('created_at');

    Livewire::test(ViewSubscription::class, ['record' => $subscription->getRouteKey()])
        ->assertSchemaComponentExists('subscription_sections.details_tab')
        ->assertSchemaComponentExists('subscription_sections.details_tab.subscription_details')
        ->assertSchemaComponentDoesNotExist('subscription_sections.details_tab.subscription_payment_summary')
        ->assertSchemaComponentExists('subscription_sections.details_tab.invoice_relation_manager')
        ->assertSchemaComponentExists('subscription_sections.activity_tab')
        ->assertSchemaComponentDoesNotExist('subscription_sections.invoice_tab')
        ->assertActionDoesNotExist('view_invoice')
        ->assertActionExists('delete')
        ->assertSee('Taylor Member')
        ->assertSee('Monthly')
        ->assertSee('01 Sep 2026 – 28 Oct 2026')
        ->assertSee('30 days left')
        ->assertSee('INV-100');

    $invoiceTable = Livewire::test(InvoicesRelationManager::class, [
        'ownerRecord' => $subscription,
        'pageClass' => ViewSubscription::class,
    ]);

    $invoiceTable
        ->assertCanSeeTableRecords([$invoice])
        ->assertTableColumnExists('number')
        ->assertTableColumnExists('date')
        ->assertTableColumnExists('due_date')
        ->assertTableColumnExists('total_amount')
        ->assertTableColumnExists('due_amount')
        ->assertTableColumnExists('status')
        ->assertTableColumnDoesNotExist('id')
        ->assertTableColumnDoesNotExist('subscription.member.name');

    expect($invoiceTable->instance()->getTable()->isSearchable())->toBeFalse()
        ->and($invoiceTable->instance()->getTable()->getFilters())->toBe([])
        ->and($invoiceTable->instance()->getTable()->hasColumnManager())->toBeFalse();
});

it('does not count the waiting period before an upcoming subscription starts', function (): void {
    $member = Member::factory()->create([
        'name' => 'Future Member',
    ]);
    $plan = Plan::factory()->create();
    $subscription = Subscription::factory()->for($member)->for($plan)->create([
        'start_date' => '2026-10-05',
        'end_date' => '2026-11-04',
        'status' => Status::Upcoming,
    ]);

    Livewire::test(ListSubscriptions::class)
        ->assertSee('Future Member')
        ->assertTableColumnStateSet('days_remaining', null, $subscription);

    Livewire::test(ViewSubscription::class, ['record' => $subscription->getRouteKey()])
        ->assertActionDoesNotExist('view_invoice');
});

it('renews a subscription from the subscriptions table', function (): void {
    Helpers::setTestSettingsOverride(['general' => ['currency' => 'INR'], 'charges' => ['taxes' => 12.5]]);
    $member = Member::factory()->create();
    $plan = Plan::factory()->create([
        'amount' => 199.99,
        'days' => 30,
    ]);
    $subscription = Subscription::factory()->for($member)->for($plan)->create([
        'start_date' => '2026-08-28',
        'end_date' => '2026-09-27',
        'status' => Status::Expired,
    ]);

    Livewire::test(ListSubscriptions::class)
        ->mountTableAction('renew', $subscription)
        ->assertTableActionDataSet(['tax' => 25.0, 'total_amount' => 224.99])
        ->setTableActionData([
            'plan_id' => $plan->getKey(),
            'start_date' => '2026-09-28',
            'end_date' => '2026-10-27',
            'invoice_number' => 'INV-RENEW-001',
            'invoice_date' => '2026-09-28',
            'invoice_due_date' => '2026-09-28',
            'payment_method' => 'cash',
            'discount_amount' => 0,
            'paid_amount' => 0,
        ])->callMountedTableAction()
        ->assertHasNoTableActionErrors()
        ->assertNotified();

    $renewal = Subscription::query()
        ->where('renewed_from_subscription_id', $subscription->getKey())
        ->sole();
    $invoice = Invoice::query()
        ->where('subscription_id', $renewal->getKey())
        ->sole();

    expect($renewal->start_date?->toDateString())->toBe('2026-09-28')
        ->and($renewal->end_date?->toDateString())->toBe('2026-10-27')
        ->and($subscription->fresh()->status)->toBe(Status::Renewed)
        ->and((float) $invoice->subscription_fee)->toBe(199.99)
        ->and((float) $invoice->tax_rate)->toBe(12.5)
        ->and((float) $invoice->total_amount)->toBe(224.99);
});

it('reuses simplified discount layout without invoice details section or admission fee on renewal', function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR'],
        'charges' => ['taxes' => 0, 'discounts' => [10], 'admission_fee' => 500],
    ]);

    $member = Member::factory()->create();
    $plan = Plan::factory()->create(['amount' => 1000, 'days' => 30]);
    $subscription = Subscription::factory()->for($member)->for($plan)->create([
        'start_date' => '2026-08-28',
        'end_date' => '2026-09-27',
        'status' => Status::Expired,
    ]);

    $component = Livewire::test(ListSubscriptions::class)
        ->mountTableAction('renew', $subscription)
        ->assertDontSee(__('app.titles.invoice_details'))
        ->assertDontSee(__('app.actions.adjust_fee'))
        ->assertSeeInOrder([
            __('app.fields.plan'),
            __('app.fields.start_date'),
            __('app.fields.end_date'),
            __('app.fields.invoice_number'),
            __('app.fields.invoice_date'),
            __('app.fields.invoice_due_date'),
            __('app.fields.discount'),
            __('app.fields.paid_amount'),
            __('app.fields.payment_method'),
        ])
        ->assertFormFieldIsHidden('discount_amount')
        ->assertFormFieldIsHidden('discount_note')
        ->setTableActionData(['discount' => '10'])
        ->assertFormFieldIsHidden('discount_amount')
        ->assertFormFieldIsHidden('discount_note')
        ->assertTableActionDataSet(['discount_amount' => 100.0, 'total_amount' => 900.0])
        ->setTableActionData(['discount' => 'custom'])
        ->assertFormFieldIsVisible('discount_amount')
        ->assertFormFieldIsVisible('discount_note')
        ->assertTableActionDataSet(['discount_amount' => 0.0, 'total_amount' => 1000.0])
        ->setTableActionData([
            'discount_amount' => 250,
            'discount_note' => 'Renewal loyalty',
        ])
        ->assertTableActionDataSet(['total_amount' => 750.0])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    $renewal = Subscription::query()
        ->where('renewed_from_subscription_id', $subscription->getKey())
        ->sole();
    $invoice = Invoice::query()
        ->where('subscription_id', $renewal->getKey())
        ->sole();

    expect($invoice->discount)->toBeNull()
        ->and((float) $invoice->discount_amount)->toBe(250.0)
        ->and($invoice->discount_note)->toBe('Renewal loyalty')
        ->and((float) $invoice->total_amount)->toBe(750.0);
});

it('rejects a stale retry without creating a second renewal or invoice', function (): void {
    $subscription = Subscription::factory()->create([
        'start_date' => '2026-08-28',
        'end_date' => '2026-09-27',
        'status' => Status::Expired,
    ]);
    $service = app(SubscriptionRenewalService::class);
    $input = ['plan_id' => $subscription->plan_id, 'start_date' => '2026-09-28'];

    $service->renew($subscription, $input);

    expect(fn () => $service->renew($subscription, $input))
        ->toThrow(ValidationException::class, __('app.validation.renewal_already_exists'));
    $this->assertDatabaseCount('subscriptions', 2);
    $this->assertDatabaseCount('invoices', 1);
});

it('rolls back a renewal when its invoice cannot be created', function (): void {
    $subscription = Subscription::factory()->create([
        'start_date' => '2026-08-28', 'end_date' => '2026-09-27', 'status' => Status::Expired,
    ]);
    Invoice::factory()->for($subscription)->create(['number' => 'IN-EXISTING', 'paid_amount' => 0]);

    expect(fn () => app(SubscriptionRenewalService::class)->renew($subscription, [
        'plan_id' => $subscription->plan_id,
        'start_date' => '2026-09-28',
        'invoice' => ['number' => 'IN-EXISTING'],
    ]))->toThrow(UniqueConstraintViolationException::class);

    expect($subscription->refresh()->status)->toBe(Status::Expired)
        ->and($subscription->renewals()->count())->toBe(0);
    $this->assertDatabaseCount('invoices', 1);
});

it('records membership and billing events on the subscription timeline', function (): void {
    $member = Member::factory()->create();
    $plan = Plan::factory()->create(['name' => 'Monthly']);
    $subscription = Subscription::factory()->for($member)->for($plan)->create([
        'start_date' => '2026-09-01',
        'end_date' => '2026-10-28',
        'status' => Status::Ongoing,
    ]);
    $subscription->update(['status' => Status::Expiring]);

    $invoice = Invoice::query()->create([
        'number' => 'INV-ACTIVITY',
        'subscription_id' => $subscription->getKey(),
        'date' => '2026-09-28',
        'subscription_fee' => 100,
        'discount_amount' => 0,
        'paid_amount' => 0,
    ])->refresh();

    $transactions = app(InvoiceTransactionService::class);
    $transactions->record($invoice, [
        'type' => 'payment',
        'amount' => 40,
        'occurred_at' => '2026-09-28 10:00:00',
        'payment_method' => 'cash',
        'note' => 'Front desk payment.',
        'created_by' => auth()->id(),
    ]);
    $transactions->refundPaidBalance($invoice->fresh(), [
        'occurred_at' => '2026-09-28 11:00:00',
        'note' => 'Membership cancelled.',
        'created_by' => auth()->id(),
    ]);

    expect(Activity::query()->forSubject($subscription)->forEvent(SubscriptionActivityType::SubscriptionCreated->value)->count())->toBe(1)
        ->and(Activity::query()->forSubject($subscription)->forEvent(SubscriptionActivityType::SubscriptionStatusChanged->value)->count())->toBe(1)
        ->and(Activity::query()->forSubject($subscription)->forEvent(SubscriptionActivityType::InvoiceCreated->value)->count())->toBe(1)
        ->and(Activity::query()->forSubject($subscription)->forEvent(SubscriptionActivityType::InvoiceStatusChanged->value)->count())->toBe(2)
        ->and(Activity::query()->forSubject($subscription)->forEvent(SubscriptionActivityType::PaymentRecorded->value)->count())->toBe(1)
        ->and(Activity::query()->forSubject($subscription)->forEvent(SubscriptionActivityType::RefundRecorded->value)->count())->toBe(1);

    $subscription->recordActivity(SubscriptionActivityType::InvoiceStatusChanged, [
        'invoice' => 'GY-89090',
        'new' => Status::Issued->value,
    ]);

    Livewire::test(ViewSubscription::class, ['record' => $subscription->getRouteKey()])
        ->assertSeeHtml('added a <span class="font-medium text-gray-950 dark:text-white">Monthly</span> subscription')
        ->assertSeeHtml('created invoice <span class="font-medium text-gray-950 dark:text-white">INV-ACTIVITY</span>')
        ->assertSee('recorded a payment')
        ->assertSee('recorded a refund')
        ->assertSee('Front desk payment.')
        ->assertSee('Membership cancelled.')
        ->assertSeeHtml('set invoice <span class="font-medium text-gray-950 dark:text-white">GY-89090</span> status to <span class="font-medium text-gray-950 dark:text-white">Issued</span>')
        ->assertDontSee('from N/A to Issued');
});
