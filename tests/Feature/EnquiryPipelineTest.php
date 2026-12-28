<?php

use App\Contracts\SettingsRepository;
use App\Enums\EnquiryActivityType;
use App\Enums\Status;
use App\Filament\Resources\Enquiries\Pages\CreateEnquiry;
use App\Filament\Resources\Enquiries\Pages\EditEnquiry;
use App\Filament\Resources\Enquiries\Pages\ListEnquiries;
use App\Filament\Resources\Enquiries\Pages\ViewEnquiry;
use App\Filament\Resources\Enquiries\RelationManagers\FollowUpsRelationManager;
use App\Filament\Resources\Members\Pages\CreateMember;
use App\Models\Enquiry;
use App\Models\FollowUp;
use App\Models\Member;
use App\Models\Plan;
use App\Models\User;
use App\Support\Filament\EnquiryPipelineActions;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');
});

it('creates enquiries in the lead stage', function (): void {
    $this->postJson('/api/v1/enquiries', [
        'name' => 'Taylor Prospect',
        'email' => 'taylor@example.com',
        'contact' => '+91 9000000000',
    ])
        ->assertSuccessful()
        ->assertJsonPath('data.status', Status::Lead->value);

    $this->assertDatabaseHas('enquiries', [
        'email' => 'taylor@example.com',
        'status' => Status::Lead->value,
    ]);

    $enquiry = Enquiry::query()->where('email', 'taylor@example.com')->sole();
    $activity = Activity::query()
        ->forSubject($enquiry)
        ->forEvent(EnquiryActivityType::LeadCreated->value)
        ->sole();

    expect($activity->causer?->is(auth()->user()))->toBeTrue();
});

it('accepts phone-only and email-only enquiries but rejects missing contact details', function (): void {
    $this->postJson('/api/v1/enquiries', ['name' => 'Phone prospect', 'contact' => '+91 9000000111'])
        ->assertSuccessful()
        ->assertJsonPath('data.email', null);

    $this->postJson('/api/v1/enquiries', ['name' => 'Email prospect', 'email' => 'email@example.com'])
        ->assertSuccessful()
        ->assertJsonPath('data.contact', null);

    $this->postJson('/api/v1/enquiries', ['name' => 'No contact'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['email', 'contact']);

    $this->assertDatabaseHas('enquiries', ['name' => 'Phone prospect', 'gender' => null, 'source' => null]);
});

it('creates a minimal enquiry without a follow-up through the form', function (): void {
    Livewire::test(CreateEnquiry::class)
        ->assertFormFieldDoesNotExist('dob')
        ->fillForm(['name' => 'Minimal prospect', 'contact' => '+91 9000000111', 'email' => null])
        ->call('create')
        ->assertHasNoFormErrors();

    $enquiry = Enquiry::query()->where('name', 'Minimal prospect')->sole();

    expect($enquiry->followUps()->count())->toBe(0)
        ->and($enquiry->gender)->toBeNull()
        ->and($enquiry->dob)->toBeNull()
        ->and($enquiry->source)->toBeNull()
        ->and($enquiry->address)->toBeNull();
});

it('requires a name, phone, and lead owner in the enquiry form', function (): void {
    Livewire::test(CreateEnquiry::class)
        ->fillForm([
            'name' => null,
            'contact' => null,
            'email' => 'prospect@example.com',
            'user_id' => null,
        ])
        ->call('create')
        ->assertHasFormErrors([
            'name' => 'required',
            'contact' => 'required',
            'user_id' => 'required',
        ]);

    $this->assertDatabaseCount('enquiries', 0);
});

it('saves optional enquiry location details without inventing a country or state', function (): void {
    Livewire::test(CreateEnquiry::class)
        ->fillForm([
            'name' => 'Local prospect',
            'contact' => '+91 9000000999',
            'email' => 'local@example.com',
            'address' => 'Main Street',
            'pincode' => '400001',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $enquiry = Enquiry::query()->where('email', 'local@example.com')->sole();

    expect($enquiry->address)->toBe('Main Street')
        ->and($enquiry->pincode)->toBe('400001')
        ->and($enquiry->country)->toBeNull()
        ->and($enquiry->state)->toBeNull();
});

it('creates a scheduled follow-up only when requested on the enquiry form', function (): void {
    $date = today()->addDays(2)->toDateString();

    Livewire::test(CreateEnquiry::class)
        ->fillForm([
            'name' => 'Scheduled prospect',
            'contact' => '+91 9000000222',
            'email' => null,
            'follow_up_date' => $date,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $enquiry = Enquiry::query()->where('name', 'Scheduled prospect')->sole();

    expect($enquiry->followUps()->sole()->schedule_date?->toDateString())->toBe($date)
        ->and($enquiry->followUps()->sole()->method)->toBe('call')
        ->and($enquiry->refresh()->status)->toBe(Status::FollowUpScheduled);
});

it('preserves existing address details while editing an enquiry', function (): void {
    $enquiry = Enquiry::factory()->create([
        'country' => 'India',
        'state' => 'Maharashtra',
        'city' => 'Mumbai',
        'address' => 'Main Street',
        'pincode' => '400001',
    ]);

    Livewire::test(EditEnquiry::class, ['record' => $enquiry->getRouteKey()])
        ->fillForm(['name' => 'Updated prospect'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($enquiry->refresh()->name)->toBe('Updated prospect')
        ->and($enquiry->country)->toBe('India')
        ->and($enquiry->state)->toBe('Maharashtra')
        ->and($enquiry->city)->toBe('Mumbai')
        ->and($enquiry->address)->toBe('Main Street')
        ->and($enquiry->pincode)->toBe('400001');
});

it('clears dependent location fields when an enquiry country changes', function (): void {
    $enquiry = Enquiry::factory()->create([
        'country' => 'India',
        'state' => 'Maharashtra',
        'city' => 'Mumbai',
    ]);

    Livewire::test(EditEnquiry::class, ['record' => $enquiry->getRouteKey()])
        ->set('data.country', 'United States')
        ->assertSet('data.state', null)
        ->assertSet('data.city', null);
});

it('clears an enquiry city when its state changes', function (): void {
    $enquiry = Enquiry::factory()->create([
        'country' => 'India',
        'state' => 'Maharashtra',
        'city' => 'Mumbai',
    ]);

    Livewire::test(EditEnquiry::class, ['record' => $enquiry->getRouteKey()])
        ->set('data.state', 'Gujarat')
        ->assertSet('data.city', null);
});

it('keeps a valid contact method when an enquiry is updated through the API', function (): void {
    $enquiry = Enquiry::factory()->create(['email' => null, 'contact' => '+91 9000000333']);

    $this->patchJson("/api/v1/enquiries/{$enquiry->id}", ['contact' => null])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('email');

    $this->patchJson("/api/v1/enquiries/{$enquiry->id}", ['email' => 'new@example.com', 'contact' => null])
        ->assertSuccessful();

    expect($enquiry->refresh()->email)->toBe('new@example.com')
        ->and($enquiry->contact)->toBeNull();
});

it('preserves existing follow-ups when editing enquiry details', function (): void {
    $enquiry = Enquiry::factory()->create([
        'status' => Status::Lead,
        'country' => null,
        'state' => null,
        'city' => null,
    ]);
    $followUp = $enquiry->scheduleFollowUp('call', today()->addDay()->toDateString());

    Livewire::test(EditEnquiry::class, ['record' => $enquiry->getRouteKey()])
        ->fillForm(['name' => 'Updated prospect'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($enquiry->refresh()->name)->toBe('Updated prospect')
        ->and($enquiry->followUps()->count())->toBe(1)
        ->and($enquiry->followUps()->sole()->is($followUp))->toBeTrue();
});

it('schedules a follow-up from the edit form only when a date is provided', function (): void {
    $enquiry = Enquiry::factory()->create([
        'status' => Status::Lead,
        'country' => null,
        'state' => null,
        'city' => null,
    ]);
    $scheduledDate = today()->addDays(2)->toDateString();

    Livewire::test(EditEnquiry::class, ['record' => $enquiry->getRouteKey()])
        ->assertFormFieldDoesNotExist('dob')
        ->fillForm(['follow_up_date' => $scheduledDate])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($enquiry->followUps()->sole()->schedule_date?->toDateString())->toBe($scheduledDate)
        ->and($enquiry->followUps()->sole()->method)->toBe('call');
});

it('prefills a legacy birth date when converting an enquiry to a member', function (): void {
    $enquiry = Enquiry::factory()->create([
        'dob' => '1990-01-15',
        'country' => null,
        'state' => null,
        'city' => null,
    ]);

    Livewire::withQueryParams(['enquiry_id' => $enquiry->id])
        ->test(CreateMember::class)
        ->assertSet('data.dob', '1990-01-15 00:00:00');
});

it('prefills a partial enquiry but still requires missing member registration details', function (): void {
    $enquiry = Enquiry::factory()->create([
        'email' => null,
        'contact' => '+91 9000000444',
        'gender' => null,
        'dob' => null,
        'address' => null,
        'country' => null,
    ]);

    Livewire::withQueryParams(['enquiry_id' => $enquiry->id])
        ->test(CreateMember::class)
        ->assertSet('data.name', $enquiry->name)
        ->assertSet('data.contact', '+91 9000000444')
        ->call('create')
        ->assertHasFormErrors(['email' => 'required']);

    expect($enquiry->refresh()->member)->toBeNull()
        ->and($enquiry->status)->toBe(Status::Lead);
});

it('renders the available pipeline actions on the enquiry view', function (): void {
    $enquiry = Enquiry::factory()->create(['status' => Status::Lead, 'dob' => '1990-01-15']);

    Livewire::test(ViewEnquiry::class, ['record' => $enquiry->getRouteKey()])
        ->assertActionVisible('add_note')
        ->assertActionVisible('convert_to_member')
        ->assertActionVisible('mark_as_lost')
        ->assertDontSee(__('app.fields.dob'));
});

it('organizes enquiry details, activity, and follow-ups into tabs', function (): void {
    $enquiry = Enquiry::factory()->create(['status' => Status::Lead]);

    Livewire::test(ViewEnquiry::class, ['record' => $enquiry->getRouteKey()])
        ->assertSchemaComponentExists('enquiry_sections.details_tab')
        ->assertSchemaComponentExists('enquiry_sections.activity_tab')
        ->assertSchemaComponentExists('enquiry_sections.follow_ups_tab');
});

it('formats the lead conversion time for display', function (): void {
    config()->set('app.timezone', 'UTC');

    $enquiry = Enquiry::factory()->create([
        'status' => Status::Member,
        'converted_at' => '2026-09-26 18:47:57',
    ]);

    Livewire::test(ViewEnquiry::class, ['record' => $enquiry->getRouteKey()])
        ->assertSee('26 Sep 2026, 06:47 PM');
});

it('shows enquiry follow-ups through the relation manager', function (): void {
    $enquiry = Enquiry::factory()->create(['status' => Status::Lead]);
    $followUp = FollowUp::factory()->create([
        'enquiry_id' => $enquiry->id,
        'method' => 'whatsapp',
        'outcome' => 'Needs another call',
        'status' => Status::Pending,
    ]);

    Livewire::test(FollowUpsRelationManager::class, [
        'ownerRecord' => $enquiry,
        'pageClass' => ViewEnquiry::class,
    ])->assertCanSeeTableRecords([$followUp]);
});

it('refreshes the enquiry follow-ups relation manager without a standalone create header action', function (): void {
    $owner = User::factory()->create();
    $enquiry = Enquiry::factory()->for($owner)->create(['status' => Status::Lead]);
    $scheduledDate = today()->addDay()->toDateString();

    $component = Livewire::test(FollowUpsRelationManager::class, [
        'ownerRecord' => $enquiry,
        'pageClass' => ViewEnquiry::class,
    ]);

    expect($component->instance()->getTable()->getAction('create'))->toBeNull();

    $enquiry->scheduleFollowUp('call', $scheduledDate);
    $component->dispatch('enquiry-follow-ups-changed');

    $followUp = $enquiry->followUps()->sole();

    expect($followUp->user_id)->toBe($owner->id)
        ->and($followUp->schedule_date?->toDateString())->toBe($scheduledDate)
        ->and($followUp->status)->toBe(Status::Pending);

    $component->assertCanSeeTableRecords([$followUp]);
});

it('rejects a second outstanding follow-up and preserves the first', function (): void {
    $enquiry = Enquiry::factory()->create(['status' => Status::Lead]);
    $first = $enquiry->scheduleFollowUp('call', today()->addDay()->toDateString());

    $this->postJson("/api/v1/enquiries/{$enquiry->id}/follow-ups", [
        'method' => 'email',
        'schedule_date' => today()->addDays(2)->toDateString(),
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('schedule_date');

    expect($enquiry->followUps()->count())->toBe(1)
        ->and($enquiry->followUps()->sole()->is($first))->toBeTrue();
});

it('cancels pending follow-ups without deleting history when an enquiry is lost', function (): void {
    $enquiry = Enquiry::factory()->create(['status' => Status::Lead]);
    $followUp = $enquiry->scheduleFollowUp('call', today()->addDay()->toDateString());

    $this->patchJson("/api/v1/enquiries/{$enquiry->id}", [
        'status' => Status::Lost->value,
        'lost_reason' => 'Not interested',
    ])->assertSuccessful();

    expect($followUp->refresh()->status)->toBe(Status::Cancelled)
        ->and($enquiry->refresh()->nextFollowUp)->toBeNull()
        ->and($enquiry->followUps()->count())->toBe(1);
});

it('filters outstanding follow-ups relative to the workspace day', function (): void {
    $repository = app(SettingsRepository::class);
    $previousSettings = $repository->get();
    $settings = $previousSettings;
    data_set($settings, 'general.timezone', 'Asia/Kolkata');
    $repository->put($settings);

    try {
        $this->travelTo(Carbon::parse('2026-12-09 19:00:00', 'UTC'));

        $yesterday = Enquiry::factory()->create(['status' => Status::Lead]);
        $today = Enquiry::factory()->create(['status' => Status::Lead]);
        $future = Enquiry::factory()->create(['status' => Status::Lead]);

        $yesterday->scheduleFollowUp('call', '2026-12-09');
        $today->scheduleFollowUp('call', '2026-12-10');
        $future->scheduleFollowUp('call', '2026-12-11');

        Livewire::test(ListEnquiries::class)
            ->filterTable('follow_up_timing', ['period' => 'overdue'])
            ->assertCanSeeTableRecords([$yesterday])
            ->assertCanNotSeeTableRecords([$today, $future]);

        Livewire::test(ListEnquiries::class)
            ->filterTable('follow_up_timing', ['period' => 'today'])
            ->assertCanSeeTableRecords([$today])
            ->assertCanNotSeeTableRecords([$yesterday, $future]);
    } finally {
        $repository->put($previousSettings);
    }
});

it('keeps the enquiry pipeline aligned with pending follow-ups', function (): void {
    $enquiry = Enquiry::factory()->create(['status' => Status::Lead]);
    $firstFollowUp = FollowUp::factory()->create([
        'enquiry_id' => $enquiry->id,
        'schedule_date' => today()->addDay(),
        'status' => Status::Pending,
    ]);
    $secondFollowUp = FollowUp::factory()->create([
        'enquiry_id' => $enquiry->id,
        'schedule_date' => today()->addDays(2),
        'status' => Status::Pending,
    ]);

    expect($enquiry->refresh()->status)->toBe(Status::FollowUpScheduled)
        ->and($enquiry->nextFollowUp?->is($firstFollowUp))->toBeTrue();

    $firstFollowUp->update(['status' => Status::Done]);

    expect($enquiry->refresh()->status)->toBe(Status::FollowUpScheduled)
        ->and($enquiry->nextFollowUp?->is($secondFollowUp))->toBeTrue();

    $secondFollowUp->update(['status' => Status::Done]);

    expect($enquiry->refresh()->status)->toBe(Status::Lead)
        ->and($enquiry->nextFollowUp)->toBeNull()
        ->and(Activity::query()->forSubject($enquiry)->forEvent(EnquiryActivityType::FollowUpScheduled->value)->count())->toBe(2)
        ->and(Activity::query()->forSubject($enquiry)->forEvent(EnquiryActivityType::FollowUpCompleted->value)->count())->toBe(2);
});

it('schedules the next follow-up from the enquiry table', function (): void {
    $enquiry = Enquiry::factory()->create(['status' => Status::Lead]);
    $scheduledDate = today()->addDays(3)->toDateString();

    Livewire::test(ListEnquiries::class)
        ->callTableAction('schedule_follow_up', $enquiry, [
            'method' => 'call',
            'schedule_date' => $scheduledDate,
        ])
        ->assertDispatched('enquiry-follow-ups-changed')
        ->assertNotified();

    $followUp = $enquiry->followUps()->sole();

    expect($followUp->user_id)->toBe($enquiry->user_id)
        ->and($followUp->method)->toBe('call')
        ->and($followUp->schedule_date?->toDateString())->toBe($scheduledDate)
        ->and($enquiry->refresh()->status)->toBe(Status::FollowUpScheduled)
        ->and(Activity::query()
            ->forSubject($enquiry)
            ->forEvent(EnquiryActivityType::FollowUpScheduled->value)
            ->sole()
            ->properties
            ->get('method'))->toBe('call');

    Livewire::test(ListEnquiries::class)
        ->assertTableActionHidden('schedule_follow_up', $enquiry);
});

it('schedules a follow-up from the enquiry detail page', function (): void {
    $enquiry = Enquiry::factory()->create(['status' => Status::Lead]);
    $scheduledDate = today()->addDay()->toDateString();

    expect(EnquiryPipelineActions::scheduleFollowUp()->getEvent())->toBeNull();

    Livewire::test(ViewEnquiry::class, ['record' => $enquiry->getRouteKey()])
        ->assertActionVisible('schedule_follow_up')
        ->callAction('schedule_follow_up', [
            'method' => 'call',
            'schedule_date' => $scheduledDate,
        ])
        ->assertHasNoActionErrors()
        ->assertDispatched('enquiry-follow-ups-changed')
        ->assertNotified();

    expect($enquiry->followUps()->sole()->schedule_date?->toDateString())->toBe($scheduledDate);
});

it('requires and records a reason when an enquiry is lost', function (): void {
    $enquiry = Enquiry::factory()->create(['status' => Status::Lead]);

    Livewire::test(ListEnquiries::class)
        ->callTableAction('mark_as_lost', $enquiry, ['lost_reason' => null])
        ->assertHasTableActionErrors(['lost_reason' => 'required']);

    expect($enquiry->refresh()->status)->toBe(Status::Lead);

    Livewire::test(ListEnquiries::class)
        ->callTableAction('mark_as_lost', $enquiry, [
            'lost_reason' => 'Joined another gym',
        ])
        ->assertNotified();

    expect($enquiry->refresh()->status)->toBe(Status::Lost)
        ->and($enquiry->lost_reason)->toBe('Joined another gym')
        ->and(Activity::query()
            ->forSubject($enquiry)
            ->forEvent(EnquiryActivityType::MarkedLost->value)
            ->sole()
            ->properties
            ->get('reason'))->toBe('Joined another gym');
});

it('links the converted member and closes the enquiry pipeline', function (): void {
    $enquiry = Enquiry::factory()->create(['status' => Status::Lead]);
    $member = Member::factory()->create();

    $enquiry->convertTo($member);

    expect($enquiry->refresh()->status)->toBe(Status::Member)
        ->and($enquiry->converted_at)->not->toBeNull()
        ->and($enquiry->member?->is($member))->toBeTrue()
        ->and($member->refresh()->enquiry?->is($enquiry))->toBeTrue()
        ->and(Activity::query()
            ->forSubject($enquiry)
            ->forEvent(EnquiryActivityType::ConvertedToMember->value)
            ->sole()
            ->properties
            ->get('member'))->toBe($member->name);

    $anotherMember = Member::factory()->create();

    expect(fn () => $enquiry->convertTo($anotherMember))
        ->toThrow(LogicException::class, 'Only open enquiries can be converted.')
        ->and($anotherMember->refresh()->enquiry_id)->toBeNull();
});

it('records lead owner and source changes as separate activities', function (): void {
    $oldOwner = User::factory()->create(['name' => 'Old Owner']);
    $newOwner = User::factory()->create(['name' => 'New Owner']);
    $enquiry = Enquiry::factory()->for($oldOwner)->create([
        'source' => 'promotions',
    ]);

    $enquiry->update([
        'user_id' => $newOwner->id,
        'source' => 'word_of_mouth',
    ]);

    $ownerActivity = Activity::query()
        ->forSubject($enquiry)
        ->forEvent(EnquiryActivityType::LeadOwnerChanged->value)
        ->sole();
    $sourceActivity = Activity::query()
        ->forSubject($enquiry)
        ->forEvent(EnquiryActivityType::LeadSourceChanged->value)
        ->sole();

    expect($ownerActivity->properties->all())->toMatchArray([
        'old' => 'Old Owner',
        'new' => 'New Owner',
    ])->and($sourceActivity->properties->all())->toMatchArray([
        'old' => 'promotions',
        'new' => 'word_of_mouth',
    ]);
});

it('adds an escaped note to the enquiry activity timeline', function (): void {
    $enquiry = Enquiry::factory()->create(['status' => Status::Lead]);
    $note = '<script>alert("unsafe")</script> Follow up next week.';

    Livewire::test(ViewEnquiry::class, ['record' => $enquiry->getRouteKey()])
        ->callAction('add_note', ['note' => null])
        ->assertHasActionErrors(['note' => 'required']);

    Livewire::test(ViewEnquiry::class, ['record' => $enquiry->getRouteKey()])
        ->callAction('add_note', ['note' => $note])
        ->assertHasNoActionErrors()
        ->assertNotified();

    $activity = Activity::query()
        ->forSubject($enquiry)
        ->forEvent(EnquiryActivityType::NoteAdded->value)
        ->sole();

    expect($activity->properties->get('note'))->toBe($note);

    Livewire::test(ViewEnquiry::class, ['record' => $enquiry->getRouteKey()])
        ->assertSeeHtml('&lt;script&gt;alert(&quot;unsafe&quot;)&lt;/script&gt;')
        ->assertDontSeeHtml($note);
});

it('converts an enquiry through the member creation flow', function (): void {
    $enquiry = Enquiry::factory()->create(['status' => Status::Lead, 'dob' => '1990-01-15']);
    $plan = Plan::factory()->create(['status' => Status::Active]);

    $component = Livewire::withQueryParams(['enquiry_id' => $enquiry->id])
        ->test(CreateMember::class);
    $staleTab = Livewire::withQueryParams(['enquiry_id' => $enquiry->id])
        ->test(CreateMember::class);
    $subscriptionKey = array_key_first($component->get('data.subscriptions'));
    $invoiceKey = array_key_first($component->get("data.subscriptions.{$subscriptionKey}.invoices"));

    $component
        ->set('data.country', $enquiry->country)
        ->set('data.state', null)
        ->set('data.city', null)
        ->set("data.subscriptions.{$subscriptionKey}.plan_id", $plan->id)
        ->set("data.subscriptions.{$subscriptionKey}.invoices.{$invoiceKey}.due_date", today()->toDateString())
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified();

    $member = Member::query()->where('enquiry_id', $enquiry->id)->sole();

    expect($member->name)->toBe($enquiry->name)
        ->and($enquiry->refresh()->status)->toBe(Status::Member)
        ->and($enquiry->member?->is($member))->toBeTrue();

    $staleTab->call('create')->assertNotified(__('app.notifications.enquiry_already_converted'));
    Sanctum::actingAs(auth()->user());
    $this->patchJson("/api/v1/enquiries/{$enquiry->id}", ['status' => 'lost', 'lost_reason' => 'Stale update'])
        ->assertUnprocessable()->assertJsonValidationErrors('status');
    $this->assertDatabaseCount('members', 1);
    $this->assertDatabaseCount('subscriptions', 1);
    $this->assertDatabaseCount('invoices', 1);
});

it('rolls back the member, subscription, and invoice when conversion cannot finish', function (): void {
    $enquiry = Enquiry::factory()->create(['status' => Status::Lead, 'dob' => '1990-01-15']);
    $plan = Plan::factory()->create(['status' => Status::Active]);
    Event::listen('eloquent.updating: '.Enquiry::class, function (Enquiry $enquiry): void {
        if ($enquiry->status === Status::Member) {
            throw ValidationException::withMessages(['conversion' => 'Unable to save conversion.']);
        }
    });
    $component = Livewire::withQueryParams(['enquiry_id' => $enquiry->id])->test(CreateMember::class);
    $subscriptionKey = array_key_first($component->get('data.subscriptions'));
    $invoiceKey = array_key_first($component->get("data.subscriptions.{$subscriptionKey}.invoices"));

    $component
        ->set('data.state', null)
        ->set('data.city', null)
        ->set("data.subscriptions.{$subscriptionKey}.plan_id", $plan->id)
        ->set("data.subscriptions.{$subscriptionKey}.invoices.{$invoiceKey}.due_date", today()->toDateString())
        ->call('create')
        ->assertHasErrors('conversion');

    expect($enquiry->refresh()->status)->toBe(Status::Lead);
    $this->assertDatabaseCount('members', 0);
    $this->assertDatabaseCount('subscriptions', 0);
    $this->assertDatabaseCount('invoices', 0);
});

it('does not reopen a terminal enquiry when follow-ups change', function (Status $status): void {
    $enquiry = Enquiry::factory()->create([
        'status' => $status,
        'lost_reason' => $status === Status::Lost ? 'No longer interested' : null,
        'converted_at' => $status === Status::Member ? now() : null,
    ]);

    FollowUp::factory()->create([
        'enquiry_id' => $enquiry->id,
        'status' => Status::Pending,
    ]);

    expect($enquiry->refresh()->status)->toBe($status);
})->with([
    'member' => Status::Member,
    'lost' => Status::Lost,
]);

it('prevents clients from bypassing the initial pipeline state', function (): void {
    $this->postJson('/api/v1/enquiries', [
        'name' => 'Taylor Prospect',
        'email' => 'taylor@example.com',
        'contact' => '+91 9000000000',
        'status' => Status::Member->value,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');

    $this->assertDatabaseMissing('enquiries', ['email' => 'taylor@example.com']);
});

it('requires a loss reason when the pipeline is updated through the API', function (): void {
    $enquiry = Enquiry::factory()->create(['status' => Status::Lead]);

    $this->putJson("/api/v1/enquiries/{$enquiry->id}", [
        'status' => Status::Lost->value,
    ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('lost_reason');

    expect($enquiry->refresh()->status)->toBe(Status::Lead);

    $this->putJson("/api/v1/enquiries/{$enquiry->id}", [
        'status' => Status::Lost->value,
        'lost_reason' => 'No longer interested',
    ])
        ->assertSuccessful()
        ->assertJsonPath('data.status', Status::Lost->value)
        ->assertJsonPath('data.lost_reason', 'No longer interested');
});

it('hides pipeline write actions from users without update permission', function (): void {
    $role = Role::findOrCreate('enquiry_viewer', 'web');
    $role->givePermissionTo([
        Permission::findOrCreate('ViewAny:Enquiry', 'web'),
        Permission::findOrCreate('View:Enquiry', 'web'),
    ]);
    $this->actingAs(User::factory()->create()->assignRole($role));
    $enquiry = Enquiry::factory()->create(['status' => Status::Lead]);

    Livewire::test(ListEnquiries::class)
        ->assertTableActionHidden('schedule_follow_up', $enquiry)
        ->assertTableActionHidden('convert_to_member', $enquiry)
        ->assertTableActionHidden('mark_as_lost', $enquiry);

    Livewire::test(ViewEnquiry::class, ['record' => $enquiry->getRouteKey()])
        ->assertActionHidden('add_note');
});
