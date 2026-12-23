<?php

use App\Enums\Status;
use App\Filament\Resources\Members\Pages\CreateMember;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Helpers\Helpers;
use App\Models\Enquiry;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Subscriptions\SubscriptionRenewalService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Carbon::setTestNow(Carbon::parse('2026-06-15 10:00:00', 'UTC'));

    Role::findOrCreate('super_admin', 'web');
    $this->admin = User::factory()->create()->assignRole('super_admin');
    $this->actingAs($this->admin);
    Filament::setCurrentPanel('admin');
});

afterEach(function (): void {
    Helpers::setTestSettingsOverride(null);
    Carbon::setTestNow();
});

it('assigns upcoming status immediately for future-dated Subscriptions -> New without running the scheduler', function (): void {
    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2000, 'days' => 30]);
    $existingMember = Member::factory()->create(['status' => Status::Active]);
    Subscription::factory()->create([
        'member_id' => $existingMember->id,
        'plan_id' => $plan->id,
        'status' => Status::Expired->value,
    ]);
    $member = Member::factory()->create(['status' => Status::Active]);

    $startDate = '2026-06-20';
    $endDate = '2026-07-19';

    $modal = Livewire::test(ListSubscriptions::class)
        ->mountAction('create')
        ->set('mountedActions.0.data.member_id', $member->id)
        ->set('mountedActions.0.data.plan_id', $plan->id)
        ->set('mountedActions.0.data.start_date', $startDate)
        ->set('mountedActions.0.data.end_date', $endDate);

    $invoiceKey = array_key_first($modal->get('mountedActions.0.data.invoices'));

    $modal
        ->set("mountedActions.0.data.invoices.{$invoiceKey}.date", '2026-06-15')
        ->set("mountedActions.0.data.invoices.{$invoiceKey}.due_date", '2026-06-15')
        ->set("mountedActions.0.data.invoices.{$invoiceKey}.payment_method", 'cash')
        ->set("mountedActions.0.data.invoices.{$invoiceKey}.paid_amount", 0)
        ->callMountedAction()
        ->assertHasNoFormErrors();

    $subscription = Subscription::query()->where('member_id', $member->id)->latest('id')->firstOrFail();

    expect($subscription->status)->toBe(Status::Upcoming)
        ->and($subscription->start_date?->toDateString())->toBe($startDate)
        ->and($member->fresh()->currentSubscriptionAt(Carbon::today('Asia/Kolkata')))->toBeNull();
});

it('preserves ongoing, expiring, and expired initial statuses for current and past start dates', function (): void {
    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);

    $sameDayOngoing = Subscription::create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
        'start_date' => '2026-06-15',
        'end_date' => '2026-07-14',
    ]);

    $pastOngoing = Subscription::create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
        'start_date' => '2026-06-01',
        'end_date' => '2026-06-30',
    ]);

    $shortExpiring = Subscription::create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
        'start_date' => '2026-06-15',
        'end_date' => '2026-06-19',
    ]);

    $pastExpired = Subscription::create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
        'start_date' => '2026-05-01',
        'end_date' => '2026-05-30',
    ]);

    expect($sameDayOngoing->fresh()->status)->toBe(Status::Ongoing)
        ->and($pastOngoing->fresh()->status)->toBe(Status::Ongoing)
        ->and($shortExpiring->fresh()->status)->toBe(Status::Expiring)
        ->and($pastExpired->fresh()->status)->toBe(Status::Expired);
});

it('does not override explicitly supplied historical or lifecycle statuses', function (): void {
    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);

    $explicitOngoing = Subscription::create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
        'start_date' => '2026-06-20',
        'end_date' => '2026-07-19',
        'status' => Status::Ongoing->value,
    ]);

    expect($explicitOngoing->fresh()->status)->toBe(Status::Ongoing);
});

it('respects workspace timezone boundaries when resolving initial subscription status', function (): void {
    // 2026-06-16 02:00:00 UTC is still 2026-06-15 22:00:00 in America/New_York.
    Carbon::setTestNow(Carbon::parse('2026-06-16 02:00:00', 'UTC'));
    Helpers::setTestSettingsOverride([
        'general' => [
            'timezone' => 'America/New_York',
        ],
        'subscriptions' => [
            'expiring_days' => 7,
        ],
    ]);

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);

    $nyToday = Subscription::create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
        'start_date' => '2026-06-15',
        'end_date' => '2026-07-14',
    ]);

    $nyTomorrow = Subscription::create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
        'start_date' => '2026-06-16',
        'end_date' => '2026-07-15',
    ]);

    expect($nyToday->fresh()->status)->toBe(Status::Ongoing)
        ->and($nyTomorrow->fresh()->status)->toBe(Status::Upcoming);

    // 2026-06-15 20:00:00 UTC is already 2026-06-16 01:30:00 in Asia/Kolkata.
    Carbon::setTestNow(Carbon::parse('2026-06-15 20:00:00', 'UTC'));
    Helpers::setTestSettingsOverride([
        'general' => [
            'timezone' => 'Asia/Kolkata',
        ],
        'subscriptions' => [
            'expiring_days' => 7,
        ],
    ]);

    $kolkataToday = Subscription::create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
        'start_date' => '2026-06-16',
        'end_date' => '2026-07-15',
    ]);

    expect($kolkataToday->fresh()->status)->toBe(Status::Ongoing);
});

it('assigns upcoming status across member registration, enquiry conversion, quick subscribe, and API creation', function (): void {
    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2000, 'days' => 30]);
    $futureStart = '2026-06-20';
    $futureEnd = '2026-07-19';

    // 1. Member registration with future-dated subscription.
    $memberForm = Livewire::test(CreateMember::class);
    $subKey = array_key_first($memberForm->get('data.subscriptions'));
    $invKey = array_key_first($memberForm->get("data.subscriptions.{$subKey}.invoices"));

    $memberForm
        ->fillForm([
            'name' => 'Future Reg Member',
            'email' => 'future.reg@example.com',
            'contact' => '+919900112233',
            'dob' => '1995-05-10',
            'gender' => 'male',
            'address' => '123 MG Road',
            'country' => 'India',
            'pincode' => '560001',
            "subscriptions.{$subKey}.plan_id" => $plan->id,
            "subscriptions.{$subKey}.start_date" => $futureStart,
            "subscriptions.{$subKey}.end_date" => $futureEnd,
            "subscriptions.{$subKey}.invoices.{$invKey}.date" => '2026-06-15',
            "subscriptions.{$subKey}.invoices.{$invKey}.due_date" => '2026-06-15',
            "subscriptions.{$subKey}.invoices.{$invKey}.payment_method" => 'cash',
            "subscriptions.{$subKey}.invoices.{$invKey}.paid_amount" => 0,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $regMember = Member::query()->where('email', 'future.reg@example.com')->firstOrFail();
    expect($regMember->subscriptions()->firstOrFail()->status)->toBe(Status::Upcoming);

    // 2. Enquiry conversion with future-dated subscription.
    $enquiry = Enquiry::factory()->create([
        'name' => 'Future Enquiry Lead',
        'email' => 'future.enquiry@example.com',
        'contact' => '+919900112244',
        'status' => Status::Lead,
    ]);

    $convForm = Livewire::withQueryParams(['enquiry_id' => $enquiry->id])
        ->test(CreateMember::class);
    $convSubKey = array_key_first($convForm->get('data.subscriptions'));
    $convInvKey = array_key_first($convForm->get("data.subscriptions.{$convSubKey}.invoices"));

    $convForm
        ->fillForm([
            'dob' => '1996-03-12',
            'gender' => 'female',
            'address' => '456 Indiranagar',
            'country' => 'India',
            'pincode' => '560038',
            "subscriptions.{$convSubKey}.plan_id" => $plan->id,
            "subscriptions.{$convSubKey}.start_date" => $futureStart,
            "subscriptions.{$convSubKey}.end_date" => $futureEnd,
            "subscriptions.{$convSubKey}.invoices.{$convInvKey}.date" => '2026-06-15',
            "subscriptions.{$convSubKey}.invoices.{$convInvKey}.due_date" => '2026-06-15',
            "subscriptions.{$convSubKey}.invoices.{$convInvKey}.payment_method" => 'cash',
            "subscriptions.{$convSubKey}.invoices.{$convInvKey}.paid_amount" => 0,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $convMember = Member::query()->where('email', 'future.enquiry@example.com')->firstOrFail();
    expect($convMember->subscriptions()->firstOrFail()->status)->toBe(Status::Upcoming);

    // 3. Member table quick subscribe action.
    $quickMember = Member::factory()->create(['status' => Status::Active]);
    $quickModal = Livewire::test(ListMembers::class)
        ->mountAction(TestAction::make('add_subscription')->table($quickMember))
        ->set('mountedActions.0.data.plan_id', $plan->id)
        ->set('mountedActions.0.data.start_date', $futureStart)
        ->set('mountedActions.0.data.end_date', $futureEnd);
    $quickInvKey = array_key_first($quickModal->get('mountedActions.0.data.invoices'));

    $quickModal
        ->set("mountedActions.0.data.invoices.{$quickInvKey}.date", '2026-06-15')
        ->set("mountedActions.0.data.invoices.{$quickInvKey}.due_date", '2026-06-15')
        ->set("mountedActions.0.data.invoices.{$quickInvKey}.payment_method", 'cash')
        ->set("mountedActions.0.data.invoices.{$quickInvKey}.paid_amount", 0)
        ->callMountedAction()
        ->assertHasNoFormErrors();

    expect($quickMember->subscriptions()->firstOrFail()->status)->toBe(Status::Upcoming);

    // 4. API subscription creation without explicit status.
    $apiMember = Member::factory()->create(['status' => Status::Active]);
    Sanctum::actingAs($this->admin);

    $this->postJson('/api/v1/subscriptions', [
        'member_id' => $apiMember->id,
        'plan_id' => $plan->id,
        'start_date' => $futureStart,
        'end_date' => $futureEnd,
    ])->assertCreated()
        ->assertJsonPath('data.status', Status::Upcoming->value);
});

it('transitions legitimate upcoming subscriptions on start date while keeping discarded ones expired', function (): void {
    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2000, 'days' => 30]);
    $legitMember = Member::factory()->create(['status' => Status::Active]);
    $discardedMember = Member::factory()->create(['status' => Status::Active]);

    $legit = Subscription::create([
        'member_id' => $legitMember->id,
        'plan_id' => $plan->id,
        'start_date' => '2026-06-20',
        'end_date' => '2026-07-19',
    ]);
    $legit->invoices()->create([
        'date' => '2026-06-15',
        'due_date' => '2026-06-15',
        'subscription_fee' => 2000,
        'total_amount' => 2360,
        'due_amount' => 2360,
        'status' => Status::Issued->value,
    ]);

    $discarded = Subscription::create([
        'member_id' => $discardedMember->id,
        'plan_id' => $plan->id,
        'start_date' => '2026-06-20',
        'end_date' => '2026-07-19',
    ]);
    $discardedInvoice = $discarded->invoices()->create([
        'date' => '2026-06-15',
        'due_date' => '2026-06-15',
        'subscription_fee' => 2000,
        'total_amount' => 2360,
        'due_amount' => 2360,
        'status' => Status::Issued->value,
    ]);

    expect($legit->status)->toBe(Status::Upcoming)
        ->and($discarded->status)->toBe(Status::Upcoming)
        ->and($legitMember->currentSubscriptionAt(Carbon::today('Asia/Kolkata')))->toBeNull();

    // Cancel the incorrect subscription's invoice and expire it immediately without running the scheduler.
    $discardedInvoice->update(['status' => Status::Cancelled->value]);
    expect($discarded->fresh()->canBeManuallyExpired())->toBeTrue();

    Livewire::test(ListSubscriptions::class)
        ->callTableAction('mark_expired', $discarded)
        ->assertHasNoTableActionErrors();

    expect($discarded->fresh()->status)->toBe(Status::Expired);

    // Advance clock to start date window and run scheduled transitions.
    Carbon::setTestNow(Carbon::parse('2026-06-21 09:00:00', 'UTC'));
    Artisan::call('gymie:subscriptions');

    expect($legit->fresh()->status)->toBe(Status::Ongoing)
        ->and($legitMember->fresh()->currentSubscriptionAt(Carbon::today('Asia/Kolkata'))?->id)->toBe($legit->id)
        ->and($discarded->fresh()->status)->toBe(Status::Expired);
});

it('preserves existing subscription renewal status behaviour', function (): void {
    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);

    $current = Subscription::create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
        'start_date' => '2026-05-20',
        'end_date' => '2026-06-18',
    ]);

    $result = app(SubscriptionRenewalService::class)->renew($current, [
        'plan_id' => $plan->id,
        'start_date' => '2026-06-19',
        'end_date' => '2026-07-18',
        'invoice' => [
            'date' => '2026-06-15',
            'due_date' => '2026-06-15',
            'payment_method' => 'offline',
            'paid_amount' => 0,
        ],
    ]);

    expect($current->fresh()->status)->toBe(Status::Expiring)
        ->and($result['subscription']->status)->toBe(Status::Upcoming);
});
