<?php

use App\Enums\Status;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Invoices\Pages\EditInvoice;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Filament\Resources\Members\RelationManagers\InvoicesRelationManager as MemberInvoicesRelationManager;
use App\Filament\Resources\Subscriptions\Pages\ViewSubscription;
use App\Filament\Resources\Subscriptions\RelationManagers\InvoicesRelationManager as SubscriptionInvoicesRelationManager;
use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR'],
        'charges' => ['taxes' => 10, 'discounts' => [10]],
        'subscriptions' => ['expiring_days' => 7],
        'payments' => ['provider' => 'stripe'],
        'notifications' => ['email' => []],
    ]);

    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');
});

afterEach(function (): void {
    Helpers::setTestSettingsOverride(null);
});

it('keeps reactive invoice totals consistent across discount changes using historical subscription fee and tax', function (): void {
    $member = Member::factory()->create(['name' => 'Alex Member', 'code' => 'MEM-900']);
    $plan = Plan::factory()->create(['name' => 'Gold Plan', 'code' => 'GOLD-30', 'amount' => 1000.25]);
    $subscription = Subscription::factory()->for($member)->for($plan)->create([
        'start_date' => '2026-10-01',
        'end_date' => '2026-10-31',
    ]);
    $invoice = Invoice::factory()->for($subscription)->create([
        'number' => 'GY-93330',
        'date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'subscription_fee' => 1000.25,
        'discount' => null,
        'discount_amount' => 0,
        'paid_amount' => 0,
        'status' => Status::Issued->value,
    ]);

    // Changing current plan price or tax settings must not alter the invoice's historical rate/fee.
    $plan->update(['amount' => 2500]);
    Helpers::setTestSettingsOverride(['general' => ['currency' => 'INR'], 'charges' => ['taxes' => 20, 'discounts' => [10]]]);

    $component = Livewire::test(EditInvoice::class, ['record' => $invoice->getRouteKey()])
        ->assertSee('Alex Member')
        ->assertSee('MEM-900')
        ->assertSee('Gold Plan')
        ->assertSee('GOLD-30')
        ->assertSee('01 Oct 2026 – 31 Oct 2026')
        ->set('data.discount', 10);

    expect($component->get('data.discount_amount'))->toEqual(100.03)
        ->and($component->get('data.total_amount'))->toEqual(1000.25)
        ->and($component->get('data.due_amount'))->toEqual(1000.25);

    $component->set('data.discount_amount', 200);

    expect($component->get('data.discount_amount'))->toEqual(200)
        ->and($component->get('data.total_amount'))->toEqual(900.28)
        ->and($component->get('data.due_amount'))->toEqual(900.28);
});

it('opens the edit modal from list, view, and relation managers without changing historical totals when saved unchanged', function (): void {
    $member = Member::factory()->create();
    $plan = Plan::factory()->create(['amount' => 1000]);
    $subscription = Subscription::factory()->for($member)->for($plan)->create();
    $invoice = Invoice::factory()->for($subscription)->create([
        'number' => 'GY-10001',
        'date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'subscription_fee' => 1000,
        'discount' => 10,
        'discount_amount' => 100,
        'paid_amount' => 0,
        'status' => Status::Issued->value,
    ])->refresh();

    // Update current plan & tax rate after creation; opening & saving unchanged must preserve historical amounts.
    $plan->update(['amount' => 3000]);
    Helpers::setTestSettingsOverride(['general' => ['currency' => 'INR'], 'charges' => ['taxes' => 25, 'discounts' => [10]]]);

    $originalTotal = $invoice->total_amount;
    $originalTax = $invoice->tax;

    Livewire::test(ListInvoices::class)
        ->assertTableActionVisible('edit', $invoice)
        ->mountTableAction('edit', $invoice)
        ->setTableActionData([
            'discount_note' => 'Updated note',
            'payment_method' => 'online',
        ])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors()
        ->assertNotified();

    $invoice->refresh();
    expect($invoice->discount_note)->toBe('Updated note')
        ->and($invoice->payment_method)->toBe('online')
        ->and($invoice->discount_amount)->toBe('100.0000')
        ->and($invoice->total_amount)->toBe($originalTotal)
        ->and($invoice->tax)->toBe($originalTax);

    Livewire::test(ViewInvoice::class, ['record' => $invoice->getRouteKey()])
        ->assertActionVisible('edit')
        ->assertDontSee('Edit :resource')
        ->mountAction('edit')
        ->assertActionMounted('edit')
        ->setActionData(['discount_note' => 'From view modal'])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified()
        ->assertDispatched('invoices-changed');

    expect($invoice->fresh()->discount_note)->toBe('From view modal');

    Livewire::test(MemberInvoicesRelationManager::class, [
        'ownerRecord' => $member,
        'pageClass' => ViewMember::class,
    ])->assertTableActionVisible('edit', $invoice);

    Livewire::test(SubscriptionInvoicesRelationManager::class, [
        'ownerRecord' => $subscription,
        'pageClass' => ViewSubscription::class,
    ])->assertTableActionVisible('edit', $invoice);
});

it('prevents reassigning an existing invoice to another subscription and enforces edit eligibility', function (): void {
    $member = Member::factory()->create();
    $plan = Plan::factory()->create(['amount' => 1000]);
    $subscription = Subscription::factory()->for($member)->for($plan)->create();
    $otherSubscription = Subscription::factory()->for($member)->for($plan)->create();

    $issued = Invoice::factory()->for($subscription)->create([
        'subscription_fee' => 1000,
        'paid_amount' => 0,
        'status' => Status::Issued->value,
    ])->refresh();

    expect(fn () => $issued->update(['subscription_id' => $otherSubscription->getKey()]))
        ->toThrow(ValidationException::class);

    expect($issued->fresh()->subscription_id)->toBe($subscription->getKey());

    foreach ([Status::Overdue, Status::Partial, Status::Paid, Status::Refund, Status::Cancelled] as $status) {
        $lockedSub = Subscription::factory()->for($member)->for($plan)->create();
        $locked = Invoice::factory()->for($lockedSub)->create([
            'subscription_fee' => 1000,
            'paid_amount' => $status === Status::Paid ? 1000 : ($status === Status::Partial ? 200 : 0),
            'status' => $status->value,
        ]);

        // Force non-issued status where factory/observer might normalize.
        Invoice::query()->whereKey($locked->getKey())->update(['status' => $status->value]);
        $locked->refresh();

        $this->get(InvoiceResource::getUrl('edit', ['record' => $locked]))
            ->assertForbidden();

        Livewire::test(ViewInvoice::class, ['record' => $locked->getRouteKey()])
            ->assertActionHidden('edit');
    }
});

it('forbids editing invoices when user lacks update permission', function (): void {
    $this->actingAs(User::factory()->create());

    $invoice = Invoice::factory()->create([
        'status' => Status::Issued->value,
        'paid_amount' => 0,
    ]);

    $this->get(InvoiceResource::getUrl('edit', ['record' => $invoice]))
        ->assertForbidden();
});
