<?php

use App\Enums\Status;
use App\Filament\Resources\Enquiries\Pages\ListEnquiries;
use App\Filament\Resources\Expenses\Pages\ListExpenses;
use App\Filament\Resources\FollowUps\Pages\ListFollowUps;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Filament\Resources\Plans\Pages\ListPlans;
use App\Filament\Resources\Services\Pages\ListServices;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Filament\Resources\Subscriptions\Pages\ViewSubscription;
use App\Filament\Resources\Subscriptions\RelationManagers\InvoicesRelationManager;
use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\User;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow('2026-09-28 10:00:00');
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC'],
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

it('displays refined subscription list columns, defaults to all tab, and searches member and plan details', function (): void {
    $memberOne = Member::factory()->create(['name' => 'Alice Runner', 'code' => 'MEM101']);
    $memberTwo = Member::factory()->create(['name' => 'Bob Lifter', 'code' => 'MEM202']);
    $planOne = Plan::factory()->create(['name' => 'Gold Monthly', 'code' => 'GLD01']);
    $planTwo = Plan::factory()->create(['name' => 'Silver Annual', 'code' => 'SLV99']);

    $ongoing = Subscription::factory()->for($memberOne)->for($planOne)->create([
        'start_date' => '2026-09-01',
        'end_date' => '2026-10-13',
        'status' => Status::Ongoing,
    ]);
    $expiring = Subscription::factory()->for($memberTwo)->for($planTwo)->create([
        'start_date' => '2026-09-01',
        'end_date' => '2026-10-03',
        'status' => Status::Expiring,
    ]);
    $upcoming = Subscription::factory()->for($memberOne)->for($planTwo)->create([
        'start_date' => '2026-10-10',
        'end_date' => '2026-11-10',
        'status' => Status::Upcoming,
    ]);
    $expired = Subscription::factory()->for($memberTwo)->for($planOne)->create([
        'start_date' => '2026-08-01',
        'end_date' => '2026-08-31',
        'status' => Status::Expired,
    ]);
    $renewed = Subscription::factory()->for($memberOne)->for($planOne)->create([
        'start_date' => '2026-07-01',
        'end_date' => '2026-07-31',
        'status' => Status::Renewed,
    ]);

    $component = Livewire::test(ListSubscriptions::class)
        ->assertSet('activeTab', 'all')
        ->assertCanSeeTableRecords([$ongoing, $expiring, $upcoming, $expired, $renewed])
        ->assertTableColumnExists('member.name')
        ->assertTableColumnExists('plan.name')
        ->assertTableColumnExists('start_date')
        ->assertTableColumnExists('end_date')
        ->assertTableColumnExists('days_remaining')
        ->assertTableColumnExists('status')
        ->assertTableColumnFormattedStateSet('days_remaining', '15 days', $ongoing)
        ->assertTableColumnFormattedStateSet('days_remaining', '5 days', $expiring)
        ->assertTableColumnStateSet('days_remaining', null, $upcoming)
        ->assertTableColumnStateSet('days_remaining', null, $expired)
        ->assertTableColumnStateSet('days_remaining', null, $renewed)
        ->assertSee('—')
        ->assertSee('MEM101')
        ->assertSee('GLD01');

    expect($component->instance()->getCachedTabs()['all']->getBadge())->toBe('5');

    $component
        ->searchTable('MEM202')
        ->assertCanSeeTableRecords([$expiring, $expired])
        ->assertCanNotSeeTableRecords([$ongoing, $upcoming, $renewed])
        ->searchTable('SLV99')
        ->assertCanSeeTableRecords([$expiring, $upcoming])
        ->assertCanNotSeeTableRecords([$ongoing, $expired, $renewed]);
});

it('filters subscriptions by member, plan, service, and date ranges and validates invalid date ranges', function (): void {
    $serviceA = Service::factory()->create(['name' => 'Strength']);
    $serviceB = Service::factory()->create(['name' => 'Yoga']);
    $planA = Plan::factory()->for($serviceA)->create(['name' => 'Strength Plan']);
    $planB = Plan::factory()->for($serviceB)->create(['name' => 'Yoga Plan']);
    $memberA = Member::factory()->create(['name' => 'Member Alpha']);
    $memberB = Member::factory()->create(['name' => 'Member Beta']);

    $subA = Subscription::factory()->for($memberA)->for($planA)->create([
        'start_date' => '2026-09-10',
        'end_date' => '2026-10-10',
        'status' => Status::Ongoing,
    ]);
    $subB = Subscription::factory()->for($memberB)->for($planB)->create([
        'start_date' => '2026-11-01',
        'end_date' => '2026-12-01',
        'status' => Status::Upcoming,
    ]);

    Livewire::test(ListSubscriptions::class)
        ->filterTable('member_id', $memberA->id)
        ->assertCanSeeTableRecords([$subA])
        ->assertCanNotSeeTableRecords([$subB])
        ->resetTableFilters()
        ->filterTable('plan_id', $planB->id)
        ->assertCanSeeTableRecords([$subB])
        ->assertCanNotSeeTableRecords([$subA])
        ->resetTableFilters()
        ->filterTable('service_id', $serviceA->id)
        ->assertCanSeeTableRecords([$subA])
        ->assertCanNotSeeTableRecords([$subB])
        ->resetTableFilters()
        ->filterTable('start_date', ['start_from' => '2026-10-01', 'start_to' => '2026-12-31'])
        ->assertCanSeeTableRecords([$subB])
        ->assertCanNotSeeTableRecords([$subA])
        ->resetTableFilters()
        ->filterTable('end_date', ['end_from' => '2026-10-01', 'end_to' => '2026-10-31'])
        ->assertCanSeeTableRecords([$subA])
        ->assertCanNotSeeTableRecords([$subB])
        ->resetTableFilters()
        ->filterTable('member_id', -1)
        ->assertSee(__('app.empty.no_matching_subscriptions'));

    Livewire::test(ListSubscriptions::class)
        ->set('tableDeferredFilters.start_date.start_from', '2026-10-15')
        ->set('tableDeferredFilters.start_date.start_to', '2026-10-01')
        ->call('applyTableFilters')
        ->assertHasErrors(['tableDeferredFilters.start_date.start_to']);

    Livewire::test(ListSubscriptions::class)
        ->set('tableDeferredFilters.end_date.end_from', '2026-12-15')
        ->set('tableDeferredFilters.end_date.end_to', '2026-12-01')
        ->call('applyTableFilters')
        ->assertHasErrors(['tableDeferredFilters.end_date.end_to']);
});

it('renders the refined subscription view page header, details card, and authorization-gated member link', function (): void {
    $service = Service::factory()->create(['name' => 'CrossFit']);
    $plan = Plan::factory()->for($service)->create(['name' => 'Pro Box', 'code' => 'PRO99']);
    $member = Member::factory()->create(['name' => 'Jordan Lift', 'code' => 'MEM777']);

    $expiring = Subscription::factory()->for($member)->for($plan)->create([
        'start_date' => '2026-09-01',
        'end_date' => '2026-10-02',
        'status' => Status::Expiring,
    ]);

    $viewUrl = MemberResource::getUrl('view', ['record' => $member]);

    $page = Livewire::test(ViewSubscription::class, ['record' => $expiring->getRouteKey()])
        ->assertDontSee('Subscription Details')
        ->assertSee('Jordan Lift')
        ->assertDontSee('Subscription #')
        ->assertSee('MEM777')
        ->assertSee($viewUrl)
        ->assertSee('Pro Box')
        ->assertSee('PRO99')
        ->assertSee('CrossFit')
        ->assertSee('01 Sep 2026 – 02 Oct 2026')
        ->assertSee('4 days left')
        ->assertSchemaComponentExists('subscription_sections.details_tab')
        ->assertSchemaComponentExists('subscription_sections.activity_tab')
        ->assertActionExists('renew')
        ->assertActionExists('edit')
        ->assertActionExists('delete');

    expect((string) $page->instance()->getHeading())
        ->toContain('Jordan Lift')
        ->not->toContain('Subscription #');

    $upcoming = Subscription::factory()->for($member)->for($plan)->create([
        'start_date' => '2026-10-15',
        'end_date' => '2026-11-15',
        'status' => Status::Upcoming,
    ]);

    Livewire::test(ViewSubscription::class, ['record' => $upcoming->getRouteKey()])
        ->assertDontSee('days left');

    $restrictedRole = Role::findOrCreate('sub_viewer', 'web');
    Permission::findOrCreate('ViewAny:Subscription', 'web');
    Permission::findOrCreate('View:Subscription', 'web');
    $restrictedRole->syncPermissions(['ViewAny:Subscription', 'View:Subscription']);
    $restrictedUser = User::factory()->create()->assignRole($restrictedRole);
    $this->actingAs($restrictedUser);

    Livewire::test(ViewSubscription::class, ['record' => $expiring->getRouteKey()])
        ->assertDontSee($viewUrl);
});

it('configures subscription invoices relation manager columns, row navigation, and permissions', function (): void {
    $member = Member::factory()->create(['name' => 'Elena Cardio']);
    $plan = Plan::factory()->create();
    $subscription = Subscription::factory()->for($member)->for($plan)->create([
        'start_date' => '2026-09-01',
        'end_date' => '2026-10-15',
        'status' => Status::Ongoing,
    ]);
    $invoice = Invoice::factory()->for($subscription)->create([
        'number' => 'INV-909',
        'date' => '2026-09-01',
        'due_date' => '2026-09-10',
        'total_amount' => 2500,
        'due_amount' => 500,
        'status' => Status::Issued,
    ]);

    $relationManager = Livewire::test(InvoicesRelationManager::class, [
        'ownerRecord' => $subscription,
        'pageClass' => ViewSubscription::class,
    ])
        ->assertCanSeeTableRecords([$invoice])
        ->assertTableColumnExists('number')
        ->assertTableColumnExists('date')
        ->assertTableColumnExists('due_date')
        ->assertTableColumnExists('total_amount')
        ->assertTableColumnExists('due_amount')
        ->assertTableColumnExists('status')
        ->assertTableActionExists('add_payment', record: $invoice)
        ->assertTableActionExists('download_invoice', record: $invoice);

    expect($relationManager->instance()->getTable()->getRecordUrl($invoice))
        ->toBe(InvoiceResource::getUrl('view', ['record' => $invoice]));

    $noInvoiceRole = Role::findOrCreate('sub_no_invoice', 'web');
    Permission::findOrCreate('ViewAny:Subscription', 'web');
    Permission::findOrCreate('View:Subscription', 'web');
    $noInvoiceRole->syncPermissions(['ViewAny:Subscription', 'View:Subscription']);
    $noInvoiceUser = User::factory()->create()->assignRole($noInvoiceRole);
    $this->actingAs($noInvoiceUser);

    expect(InvoicesRelationManager::canViewForRecord($subscription, ViewSubscription::class))->toBeFalse();
});

it('calculates daysRemaining using the configured workspace timezone', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-09-28 20:00:00', 'UTC'));
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'Asia/Kolkata'],
        'charges' => ['taxes' => 0, 'discounts' => []],
        'subscriptions' => ['expiring_days' => 7],
        'payments' => ['provider' => 'stripe'],
        'notifications' => ['email' => []],
    ]);

    $subscription = Subscription::factory()->create([
        'start_date' => '2026-09-01',
        'end_date' => '2026-09-29',
        'status' => Status::Expiring,
    ]);

    expect($subscription->daysRemaining())->toBe(0);
});

it('edits an eligible subscription via modal from the list and view pages and enforces permissions and status restrictions', function (): void {
    $member = Member::factory()->create(['name' => 'Maya Strength']);
    $otherMember = Member::factory()->create(['name' => 'Noah Endurance']);
    $plan30 = Plan::factory()->create(['name' => 'Monthly 30', 'code' => 'M30', 'days' => 30]);
    $plan60 = Plan::factory()->create(['name' => 'Bi-Monthly 60', 'code' => 'M60', 'days' => 60]);

    $ongoing = Subscription::factory()->for($member)->for($plan30)->create([
        'start_date' => '2026-09-01',
        'end_date' => '2026-09-30',
        'status' => Status::Ongoing,
    ]);
    $expired = Subscription::factory()->for($member)->for($plan30)->create([
        'start_date' => '2026-07-01',
        'end_date' => '2026-07-30',
        'status' => Status::Expired,
    ]);

    Livewire::test(ListSubscriptions::class)
        ->assertTableActionVisible('edit', $ongoing)
        ->assertTableActionHidden('edit', $expired)
        ->callTableAction('edit', $ongoing, data: [
            'member_id' => $otherMember->id,
            'plan_id' => $plan60->id,
            'start_date' => '2026-09-10',
        ])
        ->assertHasNoTableActionErrors()
        ->assertNoRedirect()
        ->assertNotified();

    $ongoing->refresh();
    expect($ongoing->member_id)->toBe($otherMember->id)
        ->and($ongoing->plan_id)->toBe($plan60->id)
        ->and($ongoing->start_date?->toDateString())->toBe('2026-09-10')
        ->and($ongoing->end_date?->toDateString())->toBe('2026-11-09');

    Livewire::test(ListSubscriptions::class)
        ->callTableAction('edit', $ongoing, data: [
            'member_id' => $otherMember->id,
            'plan_id' => null,
            'start_date' => '2026-09-10',
        ])
        ->assertHasTableActionErrors(['plan_id' => 'required']);

    Livewire::test(ViewSubscription::class, ['record' => $ongoing->getRouteKey()])
        ->assertActionVisible('edit')
        ->callAction('edit', data: [
            'member_id' => $member->id,
            'plan_id' => $plan30->id,
            'start_date' => '2026-09-15',
        ])
        ->assertHasNoActionErrors()
        ->assertNoRedirect()
        ->assertNotified()
        ->assertSee('Maya Strength')
        ->assertSee('Monthly 30')
        ->assertSee('15 Sep 2026 – 15 Oct 2026');

    Livewire::test(ViewSubscription::class, ['record' => $expired->getRouteKey()])
        ->assertActionHidden('edit');

    $viewerRole = Role::findOrCreate('sub_edit_restricted', 'web');
    Permission::findOrCreate('ViewAny:Subscription', 'web');
    Permission::findOrCreate('View:Subscription', 'web');
    $viewerRole->syncPermissions(['ViewAny:Subscription', 'View:Subscription']);
    $viewerUser = User::factory()->create()->assignRole($viewerRole);
    $this->actingAs($viewerUser);

    Livewire::test(ListSubscriptions::class)
        ->assertTableActionHidden('edit', $ongoing);

    Livewire::test(ViewSubscription::class, ['record' => $ongoing->getRouteKey()])
        ->assertActionHidden('edit');
});

it('uses the shared scrollable status tabs and standard Search... placeholder across tabbed resources without adding tabs to untabbed resources', function (): void {
    $tabbedPages = [
        ListSubscriptions::class,
        ListMembers::class,
        ListEnquiries::class,
        ListFollowUps::class,
        ListPlans::class,
        ListInvoices::class,
        ListExpenses::class,
    ];

    foreach ($tabbedPages as $pageClass) {
        $component = Livewire::test($pageClass);
        $html = $component->html();

        expect($component->instance()->getTable()->getSearchPlaceholder())->toBe('Search...')
            ->and($html)->toContain('data-table-tabs')
            ->and($html)->toContain('aria-label="Previous"')
            ->and($html)->toContain('aria-label="Next"')
            ->and(strpos($html, 'fi-ta-header-toolbar'))->toBeLessThan(strpos($html, 'data-table-tabs'));
    }

    $servicesComponent = Livewire::test(ListServices::class);
    $servicesHtml = $servicesComponent->html();

    expect($servicesComponent->instance()->getTable()->getSearchPlaceholder())->toBe('Search...')
        ->and($servicesHtml)->not->toContain('data-table-tabs');
});

it('creates a subscription via the wide modal with reactive summary, conditional discount note, partial payment, and online payment handling', function (): void {
    $member = Member::factory()->create(['name' => 'Riya Kapoor']);
    $plan = Plan::factory()->create([
        'name' => 'Quarterly Gold',
        'amount' => 1000,
        'days' => 90,
    ]);

    // Ensure CreateAction is visible in header on ListSubscriptions
    Subscription::factory()->create();

    $component = Livewire::test(ListSubscriptions::class)
        ->mountAction('create')
        ->assertSet('mountedActions.0.data.start_date', fn ($value): bool => filled($value))
        ->set('mountedActions.0.data.member_id', $member->id)
        ->set('mountedActions.0.data.plan_id', $plan->id);

    $invoiceKey = array_key_first($component->get('mountedActions.0.data.invoices'));

    // Discount note hidden initially when discount is 0
    $component
        ->assertFormFieldIsHidden("invoices.{$invoiceKey}.discount_note")
        ->set("mountedActions.0.data.invoices.{$invoiceKey}.due_date", now()->addDays(7)->toDateString())
        ->set("mountedActions.0.data.invoices.{$invoiceKey}.discount", 'custom')
        ->set("mountedActions.0.data.invoices.{$invoiceKey}.discount_amount", 200)
        ->assertFormFieldIsVisible("invoices.{$invoiceKey}.discount_note")
        ->set("mountedActions.0.data.invoices.{$invoiceKey}.discount_note", 'Seasonal offer')
        ->set("mountedActions.0.data.invoices.{$invoiceKey}.paid_amount", 300)
        ->assertSet("mountedActions.0.data.invoices.{$invoiceKey}.subscription_fee", 1000)
        ->assertSet("mountedActions.0.data.invoices.{$invoiceKey}.due_amount", 500);

    // Online payment hides paid_amount and resets it to 0
    $component
        ->set("mountedActions.0.data.invoices.{$invoiceKey}.payment_method", 'online')
        ->assertSet("mountedActions.0.data.invoices.{$invoiceKey}.paid_amount", 0)
        ->assertFormFieldIsHidden("invoices.{$invoiceKey}.paid_amount")
        ->set("mountedActions.0.data.invoices.{$invoiceKey}.payment_method", 'cash')
        ->set("mountedActions.0.data.invoices.{$invoiceKey}.paid_amount", 300)
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $created = $member->subscriptions()->latest('id')->with('invoice')->first();
    expect($created)->not->toBeNull()
        ->and($created->invoice)->not->toBeNull()
        ->and((float) $created->invoice->subscription_fee)->toBe(1000.0)
        ->and((float) $created->invoice->discount_amount)->toBe(200.0)
        ->and((float) $created->invoice->paid_amount)->toBe(300.0)
        ->and((float) $created->invoice->due_amount)->toBe(500.0)
        ->and($created->invoice->discount_note)->toBe('Seasonal offer');
});
