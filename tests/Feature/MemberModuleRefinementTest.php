<?php

use App\Enums\Status;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Filament\Resources\Members\RelationManagers\AttendancesRelationManager;
use App\Filament\Resources\Members\RelationManagers\InvoicesRelationManager;
use App\Filament\Resources\Members\RelationManagers\SubscriptionsRelationManager;
use App\Filament\Resources\Subscriptions\Pages\CreateSubscription;
use App\Helpers\Helpers;
use App\Models\Attendance;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Support\AppConfig;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');
});

it('displays refined member list columns, tabs, and counts', function (): void {

    $planA = Plan::factory()->create(['name' => 'Gold Plan']);
    $planB = Plan::factory()->create(['name' => 'Yoga Addon']);

    $singleSubMember = Member::factory()->create([
        'name' => 'Aarav Sharma',
        'code' => 'GYM-101',
        'contact' => '9876543210',
        'email' => 'aarav@example.com',
        'status' => Status::Active,
    ]);
    Subscription::factory()->for($singleSubMember)->for($planA)->create([
        'status' => Status::Ongoing,
        'start_date' => Carbon::today(AppConfig::timezone())->subDays(5),
        'end_date' => Carbon::today(AppConfig::timezone())->addDays(25),
    ]);

    $multiSubMember = Member::factory()->create([
        'name' => 'Priya Verma',
        'code' => 'GYM-102',
        'contact' => null,
        'email' => 'priya@example.com',
        'status' => Status::Active,
    ]);
    Subscription::factory()->for($multiSubMember)->for($planA)->create([
        'status' => Status::Ongoing,
        'start_date' => Carbon::today(AppConfig::timezone())->subDays(2),
        'end_date' => Carbon::today(AppConfig::timezone())->addDays(28),
    ]);
    Subscription::factory()->for($multiSubMember)->for($planB)->create([
        'status' => Status::Expiring,
        'start_date' => Carbon::today(AppConfig::timezone())->subDays(20),
        'end_date' => Carbon::today(AppConfig::timezone())->addDays(3),
    ]);

    $inactiveMember = Member::factory()->create([
        'name' => 'Rohan Mehta',
        'code' => 'GYM-103',
        'status' => Status::Inactive,
    ]);

    $eligibleWithoutSub = Member::factory()->create([
        'name' => 'Neha Kapoor',
        'code' => 'GYM-104',
        'status' => Status::Active,
    ]);

    Livewire::test(ListMembers::class)
        ->assertSuccessful()
        ->assertSet('activeTab', 'all')
        ->assertSee('Aarav Sharma')
        ->assertSee('GYM-101')
        ->assertSee('9876543210')
        ->assertSee('Gold Plan')
        ->assertSee('Ends '.Carbon::today(AppConfig::timezone())->addDays(25)->format('d M Y'))
        ->assertSee('Visits (30 days)')
        ->assertDontSee('app.fields.')
        ->assertSee('2 active subscriptions')
        ->assertSee('No active subscription')
        ->assertSee('Add subscription')
        ->assertSeeHtml('x-on:click.stop')
        ->assertSeeHtml('mountAction(\'add_subscription\'')
        ->assertSee('Never visited')
        ->assertSee('All')
        ->assertSee('Active')
        ->assertSee('Inactive');

    $viewerRole = Role::findOrCreate('member-sub-viewer');
    $viewerRole->givePermissionTo([
        Permission::findOrCreate('ViewAny:Member'),
        Permission::findOrCreate('View:Member'),
        Permission::findOrCreate('ViewAny:Subscription'),
    ]);

    $restrictedUser = User::factory()->create();
    $restrictedUser->assignRole($viewerRole);
    $this->actingAs($restrictedUser);

    Livewire::test(ListMembers::class)
        ->assertSuccessful()
        ->assertSee('No active subscription')
        ->assertDontSee('Add subscription');
});

it('supports searching and filtering members while keeping never visited distinct', function (): void {

    $today = Carbon::now(AppConfig::timezone());
    $plan = Plan::factory()->create(['name' => 'Strength']);

    $visitedToday = Member::factory()->create([
        'name' => 'Today Visitor',
        'code' => 'GYM-201',
        'contact' => '9111111111',
        'email' => 'today@example.com',
        'source' => 'promotions',
        'gender' => 'male',
    ]);
    Subscription::factory()->for($visitedToday)->for($plan)->create([
        'status' => Status::Ongoing,
        'start_date' => $today->copy()->subDays(5)->toDateString(),
        'end_date' => $today->copy()->addDays(25)->toDateString(),
    ]);
    Attendance::factory()->for($visitedToday)->create([
        'visited_on' => $today->toDateString(),
        'checked_in_at' => $today->copy()->setTime(9, 0)->utc(),
    ]);

    $inactiveVisitor = Member::factory()->create([
        'name' => 'Lapsed Visitor',
        'code' => 'GYM-202',
        'contact' => '9222222222',
        'email' => 'lapsed@example.com',
        'source' => 'word_of_mouth',
        'gender' => 'female',
    ]);
    Attendance::factory()->for($inactiveVisitor)->create([
        'visited_on' => $today->copy()->subDays(10)->toDateString(),
        'checked_in_at' => $today->copy()->subDays(10)->setTime(9, 0)->utc(),
    ]);

    $neverVisited = Member::factory()->create([
        'name' => 'Never Visited',
        'code' => 'GYM-203',
        'contact' => '9333333333',
        'email' => 'never@example.com',
    ]);

    Livewire::test(ListMembers::class)
        ->searchTable('never@example.com')
        ->assertCanSeeTableRecords([$neverVisited])
        ->assertCanNotSeeTableRecords([$visitedToday, $inactiveVisitor])
        ->searchTable('')
        ->filterTable('attendance_recency', '7')
        ->assertCanSeeTableRecords([$inactiveVisitor])
        ->assertCanNotSeeTableRecords([$visitedToday, $neverVisited])
        ->filterTable('attendance_recency', 'never')
        ->assertCanSeeTableRecords([$neverVisited])
        ->assertCanNotSeeTableRecords([$visitedToday, $inactiveVisitor])
        ->filterTable('subscription_status', Status::Ongoing->value)
        ->assertCanNotSeeTableRecords([$visitedToday, $inactiveVisitor, $neverVisited])
        ->assertSee('No matching members');
});

it('gates add subscription modal by member status and permission and creates subscription with invoice and payment', function (): void {
    $activeMember = Member::factory()->create([
        'name' => 'Aarav Patel',
        'code' => 'MEM901',
        'status' => Status::Active,
    ]);
    $inactiveMember = Member::factory()->create(['status' => Status::Inactive]);
    $plan = Plan::factory()->create([
        'name' => 'Gold Monthly',
        'amount' => 2000,
        'days' => 30,
        'status' => Status::Active,
    ]);

    $firstTest = Livewire::test(ListMembers::class)
        ->assertTableActionVisible('add_subscription', $activeMember)
        ->assertTableActionHidden('add_subscription', $inactiveMember)
        ->mountTableAction('add_subscription', $activeMember)
        ->assertSet('mountedActions.0.data.member_id', $activeMember->id)
        ->assertSet('mountedActions.0.data.start_date', fn ($value): bool => filled($value))
        ->assertSet('mountedActions.0.data.invoices', fn ($value): bool => is_array($value) && count($value) === 1)
        ->set('mountedActions.0.data.plan_id', $plan->id);

    $firstInvoiceKey = array_key_first($firstTest->get('mountedActions.0.data.invoices'));

    $firstTest
        ->callMountedTableAction()
        ->assertHasTableActionErrors(["invoices.{$firstInvoiceKey}.due_date" => 'required']);

    expect($activeMember->subscriptions()->count())->toBe(0);

    $listTest = Livewire::test(ListMembers::class)
        ->mountTableAction('add_subscription', $activeMember)
        ->set('mountedActions.0.data.plan_id', $plan->id);

    $invoiceKey = array_key_first($listTest->get('mountedActions.0.data.invoices'));

    $listTest
        ->set("mountedActions.0.data.invoices.{$invoiceKey}.due_date", now()->addDays(7)->toDateString())
        ->set("mountedActions.0.data.invoices.{$invoiceKey}.discount_amount", 200)
        ->set("mountedActions.0.data.invoices.{$invoiceKey}.paid_amount", 500)
        ->set("mountedActions.0.data.invoices.{$invoiceKey}.payment_method", 'cash')
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors()
        ->assertDispatched('members-changed');

    $subscription = $activeMember->subscriptions()->with('invoice.transactions')->first();

    expect($subscription)->not->toBeNull()
        ->and($subscription->plan_id)->toBe($plan->id)
        ->and($subscription->invoice)->not->toBeNull()
        ->and((float) $subscription->invoice->discount_amount)->toBe(200.0)
        ->and((float) $subscription->invoice->paid_amount)->toBe(500.0)
        ->and((float) $subscription->invoice->due_amount)->toBe(1300.0)
        ->and($subscription->invoice->status)->toBe(Status::Partial)
        ->and($subscription->invoice->transactions()->where('type', 'payment')->count())->toBe(1);

    $viewTest = Livewire::test(ViewMember::class, ['record' => $activeMember->getRouteKey()])
        ->assertActionVisible('add_subscription')
        ->mountAction('add_subscription')
        ->assertSet('mountedActions.0.data.start_date', fn ($value): bool => filled($value))
        ->assertSet('mountedActions.0.data.invoices', fn ($value): bool => is_array($value) && count($value) === 1)
        ->set('mountedActions.0.data.plan_id', $plan->id);

    $viewInvoiceKey = array_key_first($viewTest->get('mountedActions.0.data.invoices'));

    $viewTest
        ->set("mountedActions.0.data.invoices.{$viewInvoiceKey}.due_date", now()->addDays(7)->toDateString())
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertDispatched('members-changed');

    expect($activeMember->subscriptions()->count())->toBe(2);

    Livewire::withQueryParams(['member' => $activeMember->id])
        ->test(CreateSubscription::class)
        ->assertFormSet([
            'member_id' => $activeMember->id,
        ]);
});

it('renders member view header, underline tabs, invoices tab, and timezone-aware attendance', function (): void {

    $member = Member::factory()->create([
        'name' => 'Kabir Singh',
        'code' => 'GYM-500',
        'status' => Status::Active,
    ]);

    $plan = Plan::factory()->create(['name' => 'Annual Pro']);
    $subscription = Subscription::factory()->for($member)->for($plan)->create([
        'status' => Status::Ongoing,
    ]);
    $invoice = Invoice::factory()->for($subscription)->create([
        'number' => 'INV-9001',
        'total_amount' => 5000,
        'paid_amount' => 5000,
        'due_amount' => 0,
        'status' => Status::Paid,
    ]);

    // 03:30 UTC == 09:00 AM in Asia/Kolkata (+05:30)
    $utcCheckIn = Carbon::create(2026, 6, 15, 3, 30, 0, 'UTC');
    $attendance = Attendance::factory()->for($member)->create([
        'visited_on' => '2026-06-15',
        'checked_in_at' => $utcCheckIn,
    ]);

    Livewire::test(ViewMember::class, ['record' => $member->getRouteKey()])
        ->assertSuccessful()
        ->assertSee('Kabir Singh')
        ->assertDontSee('Member Kabir Singh')
        ->assertSee('Code: GYM-500')
        ->assertSeeHtml('size-12')
        ->assertSeeHtml('sm:size-20')
        ->assertSee('Back to members')
        ->assertSee('Subscriptions (1)')
        ->assertSee('Invoices (1)')
        ->assertSee('Total visits');

    $honorificMember = Member::factory()->create([
        'name' => 'Mrs. Reba Carroll',
        'code' => 'MEM727',
        'photo' => null,
        'status' => Status::Active,
    ]);

    Livewire::test(ViewMember::class, ['record' => $honorificMember->getRouteKey()])
        ->assertSuccessful()
        ->assertSee('Code: MEM727')
        ->assertSee('RC');

    Livewire::test(InvoicesRelationManager::class, [
        'ownerRecord' => $member,
        'pageClass' => ViewMember::class,
    ])
        ->assertCanSeeTableRecords([$invoice])
        ->assertSee('INV-9001');

    Livewire::test(SubscriptionsRelationManager::class, [
        'ownerRecord' => $member,
        'pageClass' => ViewMember::class,
    ])
        ->assertCanSeeTableRecords([$subscription])
        ->assertTableActionVisible('view_invoice', $subscription);

    Livewire::test(AttendancesRelationManager::class, [
        'ownerRecord' => $member,
        'pageClass' => ViewMember::class,
    ])
        ->assertCanSeeTableRecords([$attendance])
        ->assertSee('Attendance history')
        ->assertSee('June 2026')
        ->assertSee('15 Jun 2026')
        ->assertSee('Monday')
        ->assertSee($utcCheckIn->copy()->timezone(AppConfig::timezone())->format('h:i A'));
});

it('hides invoices and subscription column when user lacks permissions', function (): void {
    $role = Role::findOrCreate('member-viewer');
    $viewMemberPermission = Permission::findOrCreate('View:Member');
    $viewAnyMemberPermission = Permission::findOrCreate('ViewAny:Member');
    $role->givePermissionTo([$viewMemberPermission, $viewAnyMemberPermission]);

    $restrictedUser = User::factory()->create();
    $restrictedUser->assignRole($role);
    $this->actingAs($restrictedUser);

    $member = Member::factory()->create(['status' => Status::Active]);

    expect(InvoicesRelationManager::canViewForRecord($member, ViewMember::class))->toBeFalse();

    Livewire::test(ViewMember::class, ['record' => $member->getRouteKey()])
        ->assertActionHidden('add_subscription')
        ->assertDontSee('Invoices (');
});

it('exposes grouped invoice row actions based on payment status and permissions', function (): void {
    $member = Member::factory()->create(['status' => Status::Active]);
    $plan = Plan::factory()->create(['name' => 'Pro Plan']);
    $subscriptionUnpaid = Subscription::factory()->for($member)->for($plan)->create([
        'status' => Status::Ongoing,
    ]);
    $subscriptionPartial = Subscription::factory()->for($member)->for($plan)->create([
        'status' => Status::Ongoing,
    ]);
    $subscriptionPaid = Subscription::factory()->for($member)->for($plan)->create([
        'status' => Status::Ongoing,
    ]);

    $unpaidInvoice = Invoice::factory()->for($subscriptionUnpaid)->create([
        'number' => 'INV-UNPAID',
        'date' => now()->toDateString(),
        'due_date' => now()->addDays(15)->toDateString(),
        'subscription_fee' => 2000,
        'discount_amount' => 0,
        'tax' => 0,
        'total_amount' => 2000,
        'paid_amount' => 0,
        'due_amount' => 2000,
        'status' => Status::Issued,
    ]);

    $partialInvoice = Invoice::factory()->for($subscriptionPartial)->create([
        'number' => 'INV-PARTIAL',
        'date' => now()->toDateString(),
        'due_date' => now()->addDays(15)->toDateString(),
        'subscription_fee' => 2000,
        'discount_amount' => 0,
        'tax' => 0,
        'total_amount' => 2000,
        'paid_amount' => 500,
        'due_amount' => 1500,
        'status' => Status::Partial,
    ]);
    $partialInvoice->transactions()->create([
        'type' => 'payment',
        'amount' => 500,
        'occurred_at' => now(),
        'payment_method' => 'cash',
    ]);

    $paidInvoice = Invoice::factory()->for($subscriptionPaid)->create([
        'number' => 'INV-PAID',
        'subscription_fee' => 2000,
        'discount_amount' => 0,
        'tax' => 0,
        'total_amount' => 2000,
        'paid_amount' => 2000,
        'due_amount' => 0,
        'status' => Status::Paid,
    ]);

    Livewire::test(InvoicesRelationManager::class, [
        'ownerRecord' => $member,
        'pageClass' => ViewMember::class,
    ])
        ->assertTableActionVisible('add_payment', $unpaidInvoice)
        ->assertTableActionVisible('send_payment_reminder', $unpaidInvoice)
        ->assertTableActionVisible('cancel_invoice', $unpaidInvoice)
        ->assertTableActionVisible('edit', $unpaidInvoice)
        ->assertTableActionVisible('download_invoice', $unpaidInvoice)
        ->assertTableActionHidden('refund', $unpaidInvoice)
        ->assertTableActionDoesNotExist('view')
        ->assertTableActionVisible('add_payment', $partialInvoice)
        ->assertTableActionVisible('refund', $partialInvoice)
        ->assertTableActionHidden('cancel_invoice', $partialInvoice)
        ->assertTableActionHidden('edit', $partialInvoice)
        ->assertTableActionVisible('refund', $paidInvoice)
        ->assertTableActionVisible('email_receipt', $paidInvoice)
        ->assertTableActionHidden('add_payment', $paidInvoice)
        ->assertTableActionHidden('cancel_invoice', $paidInvoice)
        ->assertTableActionHidden('edit', $paidInvoice);

    $readOnlyRole = Role::findOrCreate('invoice-viewer');
    $readOnlyRole->givePermissionTo([
        Permission::findOrCreate('ViewAny:Invoice'),
        Permission::findOrCreate('View:Invoice'),
    ]);

    $restrictedUser = User::factory()->create();
    $restrictedUser->assignRole($readOnlyRole);
    $this->actingAs($restrictedUser);

    Livewire::test(InvoicesRelationManager::class, [
        'ownerRecord' => $member,
        'pageClass' => ViewMember::class,
    ])
        ->assertTableActionVisible('download_invoice', $unpaidInvoice)
        ->assertTableActionHidden('add_payment', $unpaidInvoice)
        ->assertTableActionHidden('cancel_invoice', $unpaidInvoice)
        ->assertTableActionHidden('edit', $unpaidInvoice)
        ->assertTableActionHidden('refund', $paidInvoice);
});

it('filters member attendance recency accurately across 7, 15, and 30 day boundaries', function (): void {
    Helpers::setTestSettingsOverride(['general' => ['timezone' => 'Asia/Kolkata']]);

    try {
        $this->travelTo(Carbon::parse('2026-09-30 12:00:00', 'Asia/Kolkata'));
        $today = Carbon::now('Asia/Kolkata');

        $recordVisit = static function (Member $member, int $daysAgo) use ($today): void {
            $visitDay = $today->copy()->subDays($daysAgo);
            Attendance::factory()->for($member)->create([
                'visited_on' => $visitDay->toDateString(),
                'checked_in_at' => $visitDay->copy()->setTime(9, 0)->utc(),
            ]);
        };

        $recent = Member::factory()->create(['name' => 'Visited 2d ago']);
        $recordVisit($recent, 2);

        $at7 = Member::factory()->create(['name' => 'Visited 7d ago']);
        $recordVisit($at7, 7);

        $at8 = Member::factory()->create(['name' => 'Visited 8d ago']);
        $recordVisit($at8, 8);

        $at15 = Member::factory()->create(['name' => 'Visited 15d ago']);
        $recordVisit($at15, 15);

        $at16 = Member::factory()->create(['name' => 'Visited 16d ago']);
        $recordVisit($at16, 16);

        $at30 = Member::factory()->create(['name' => 'Visited 30d ago']);
        $recordVisit($at30, 30);

        $at31 = Member::factory()->create(['name' => 'Visited 31d ago']);
        $recordVisit($at31, 31);

        $neverVisited = Member::factory()->create(['name' => 'Never visited']);

        Livewire::test(ListMembers::class)
            ->filterTable('attendance_recency', '7')
            ->assertCanSeeTableRecords([$at8, $at15, $at16, $at30, $at31])
            ->assertCanNotSeeTableRecords([$recent, $at7, $neverVisited])
            ->filterTable('attendance_recency', '15')
            ->assertCanSeeTableRecords([$at16, $at30, $at31])
            ->assertCanNotSeeTableRecords([$recent, $at7, $at8, $at15, $neverVisited])
            ->filterTable('attendance_recency', '30')
            ->assertCanSeeTableRecords([$at31])
            ->assertCanNotSeeTableRecords([$recent, $at7, $at8, $at15, $at16, $at30, $neverVisited])
            ->filterTable('attendance_recency', 'never')
            ->assertCanSeeTableRecords([$neverVisited])
            ->assertCanNotSeeTableRecords([$recent, $at7, $at8, $at15, $at16, $at30, $at31]);
    } finally {
        $this->travelBack();
        Helpers::setTestSettingsOverride(null);
    }
});

it('eager-loads currentSubscriptions.plan in MemberTable without per-row plan queries', function (): void {
    $planA = Plan::factory()->create(['name' => 'Starter']);
    $planB = Plan::factory()->create(['name' => 'Pro']);

    foreach (range(1, 5) as $index) {
        $member = Member::factory()->create(['status' => Status::Active]);
        Subscription::factory()->for($member)->for($index % 2 === 0 ? $planA : $planB)->create([
            'start_date' => now()->subDays(5)->toDateString(),
            'end_date' => now()->addDays(25)->toDateString(),
            'status' => Status::Ongoing,
        ]);
    }

    DB::flushQueryLog();
    DB::enableQueryLog();

    Livewire::test(ListMembers::class)->assertOk();

    $planQueries = collect(DB::getQueryLog())
        ->filter(fn (array $entry): bool => str_contains(strtolower((string) $entry['query']), 'from "plans"')
            || str_contains(strtolower((string) $entry['query']), 'from `plans`'))
        ->count();

    DB::disableQueryLog();

    expect($planQueries)->toBeLessThanOrEqual(1);
});
