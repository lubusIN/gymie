<?php

use App\Enums\EnquiryActivityType;
use App\Enums\Status;
use App\Filament\Resources\Enquiries\Pages\ListEnquiries;
use App\Models\Enquiry;
use App\Models\FollowUp;
use App\Models\Service;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Enums\FiltersLayout;
use Filament\Tables\Enums\FiltersResetActionPosition;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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

it('orders visible enquiry table columns and configures toolbar labels and outlined icons', function (): void {
    Enquiry::factory()->create(['status' => Status::Lead]);

    $component = Livewire::test(ListEnquiries::class);
    $table = $component->instance()->getTable();

    $visibleColumns = array_keys(array_filter(
        $table->getColumns(),
        fn ($column): bool => ! $column->isToggledHiddenByDefault(),
    ));

    expect($visibleColumns)->toBe([
        'name',
        'source',
        'user.name',
        'next_follow_up_display',
        'status',
    ])
        ->and($table->getColumn('name')->getLabel())->toBe(__('app.fields.name'))
        ->and($table->getColumn('interested_in')->isToggledHiddenByDefault())->toBeTrue()
        ->and($table->getColumn('interested_in')->isToggleable())->toBeTrue()
        ->and($table->getSearchPlaceholder())->toBe('Search...')
        ->and($table->getFiltersTriggerAction()->getLabel())->toBe('Filter')
        ->and($table->getFiltersTriggerAction()->getIcon())->toBe(Heroicon::OutlinedFunnel)
        ->and($table->getColumnManagerTriggerAction()->getLabel())->toBe('Columns')
        ->and($table->getColumnManagerTriggerAction()->getIcon())->toBe(Heroicon::OutlinedViewColumns);
});

it('displays name with contact or email fallback and searches across name, phone, and email', function (): void {
    $phoneOnly = Enquiry::factory()->create([
        'name' => 'Alpha Phone Prospect',
        'contact' => '+91 9876500001',
        'email' => null,
    ]);
    $emailOnly = Enquiry::factory()->create([
        'name' => 'Beta Email Prospect',
        'contact' => null,
        'email' => 'beta.prospect@example.com',
    ]);
    $neither = Enquiry::factory()->create([
        'name' => 'Gamma No Contact',
        'contact' => null,
        'email' => null,
    ]);

    Livewire::test(ListEnquiries::class)
        ->assertCanSeeTableRecords([$phoneOnly, $emailOnly, $neither])
        ->assertSee('+91 9876500001')
        ->assertSee('beta.prospect@example.com')
        ->searchTable('Alpha Phone')
        ->assertCanSeeTableRecords([$phoneOnly])
        ->assertCanNotSeeTableRecords([$emailOnly, $neither])
        ->searchTable('9876500001')
        ->assertCanSeeTableRecords([$phoneOnly])
        ->assertCanNotSeeTableRecords([$emailOnly, $neither])
        ->searchTable('beta.prospect@example.com')
        ->assertCanSeeTableRecords([$emailOnly])
        ->assertCanNotSeeTableRecords([$phoneOnly, $neither]);
});

it('formats interested services with compact overflow count and em dash fallback when toggled visible', function (): void {
    $multi = Enquiry::factory()->create([
        'interested_in' => ['Strength Training', 'Yoga', 'Cardio'],
    ]);
    $single = Enquiry::factory()->create([
        'interested_in' => ['CrossFit'],
    ]);
    $none = Enquiry::factory()->create([
        'interested_in' => null,
    ]);

    $component = Livewire::test(ListEnquiries::class);
    $column = $component->instance()->getTable()->getColumn('interested_in');

    expect($column->isToggleable())->toBeTrue()
        ->and($column->isToggledHiddenByDefault())->toBeTrue()
        ->and($column->getPlaceholder())->toBe('—')
        ->and($column->record($multi)->getState())->toBe(['Strength Training', '+2'])
        ->and($column->record($single)->getState())->toBe(['CrossFit'])
        ->and($column->record($none)->getState())->toBeNull();
});

it('formats source as plain text with em dash fallback', function (): void {
    $withSource = Enquiry::factory()->create([
        'source' => 'word_of_mouth',
    ]);
    $withoutSource = Enquiry::factory()->create([
        'source' => null,
    ]);

    $component = Livewire::test(ListEnquiries::class)
        ->assertCanSeeTableRecords([$withSource, $withoutSource])
        ->assertSee('Word of mouth');

    $column = $component->instance()->getTable()->getColumn('source');
    expect($column->isBadge())->toBeFalse()
        ->and($column->getPlaceholder())->toBe('—');
});

it('renders lead owner with avatar or local initials fallback without external avatar service', function (): void {
    $ownerWithoutPhoto = User::factory()->create([
        'name' => 'Aarav Sharma',
        'photo' => null,
    ]);
    $ownerWithPhoto = User::factory()->create([
        'name' => 'Maya Verma',
        'photo' => 'avatars/maya.jpg',
    ]);

    $enquiryNoPhoto = Enquiry::factory()->create(['user_id' => $ownerWithoutPhoto->id]);
    $enquiryWithPhoto = Enquiry::factory()->create(['user_id' => $ownerWithPhoto->id]);

    Livewire::test(ListEnquiries::class)
        ->assertCanSeeTableRecords([$enquiryNoPhoto, $enquiryWithPhoto])
        ->assertSee('Aarav Sharma')
        ->assertSee('AS')
        ->assertSee('Maya Verma')
        ->assertDontSee('ui-avatars.com');
});

it('formats next follow-up states for schedule action, overdue, today, tomorrow, upcoming, and terminal statuses', function (): void {
    Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
    config()->set('app.timezone', 'UTC');

    $overdue = Enquiry::factory()->create(['status' => Status::FollowUpScheduled]);
    FollowUp::factory()->create([
        'enquiry_id' => $overdue->id,
        'status' => Status::Pending,
        'schedule_date' => '2026-12-08',
    ]);

    $today = Enquiry::factory()->create(['status' => Status::FollowUpScheduled]);
    FollowUp::factory()->create([
        'enquiry_id' => $today->id,
        'status' => Status::Pending,
        'schedule_date' => '2026-12-10',
    ]);

    $tomorrow = Enquiry::factory()->create(['status' => Status::FollowUpScheduled]);
    FollowUp::factory()->create([
        'enquiry_id' => $tomorrow->id,
        'status' => Status::Pending,
        'schedule_date' => '2026-12-11',
    ]);

    $upcoming = Enquiry::factory()->create(['status' => Status::FollowUpScheduled]);
    FollowUp::factory()->create([
        'enquiry_id' => $upcoming->id,
        'status' => Status::Pending,
        'schedule_date' => '2026-12-20',
    ]);

    $notScheduled = Enquiry::factory()->create(['status' => Status::Lead]);
    $lost = Enquiry::factory()->create(['status' => Status::Lost]);

    $html = Livewire::test(ListEnquiries::class)
        ->assertCanSeeTableRecords([$overdue, $today, $tomorrow, $upcoming, $notScheduled, $lost])
        ->assertSee('08-12-2026')
        ->assertSee('Overdue')
        ->assertSee('Today')
        ->assertSee('Tomorrow')
        ->assertSee('20-12-2026')
        ->assertSee('Schedule')
        ->html();

    expect($html)
        ->toContain('mountAction(\'schedule_follow_up\'')
        ->toContain('<svg')
        ->not->toContain('text-gray-500 dark:text-gray-400">Not scheduled');

    Carbon::setTestNow();
});

it('displays accurate total and status counts on enquiry tabs', function (): void {
    Enquiry::factory()->count(2)->create(['status' => Status::Lead]);
    Enquiry::factory()->create(['status' => Status::FollowUpScheduled]);
    Enquiry::factory()->create(['status' => Status::Member]);
    Enquiry::factory()->create(['status' => Status::Lost]);

    $tabs = Livewire::test(ListEnquiries::class)->instance()->getTabs();

    expect((int) $tabs['all']->getBadge())->toBe(5)
        ->and((int) $tabs[Status::Lead->value]->getBadge())->toBe(2)
        ->and($tabs[Status::FollowUpScheduled->value]->getLabel())->toBe('Follow-up')
        ->and((int) $tabs[Status::FollowUpScheduled->value]->getBadge())->toBe(1)
        ->and((int) $tabs[Status::Member->value]->getBadge())->toBe(1)
        ->and((int) $tabs[Status::Lost->value]->getBadge())->toBe(1);
});

it('hides zero filter badge when inactive and shows count when a filter is active', function (): void {
    Enquiry::factory()->create(['source' => 'word_of_mouth']);

    $component = Livewire::test(ListEnquiries::class);

    $inactiveTrigger = $component->instance()->getTable()->getFiltersTriggerAction();
    expect($inactiveTrigger->getExtraAttributes()['class'] ?? '')->toContain('[&_.fi-btn-badge-ctn]:hidden');

    $component->filterTable('source', 'word_of_mouth');

    $activeTrigger = $component->instance()->getTable()->getFiltersTriggerAction();
    expect($activeTrigger->getExtraAttributes()['class'] ?? '')->not->toContain('[&_.fi-btn-badge-ctn]:hidden');
});

it('uses neutral colors for grouped actions except delete and respects permissions', function (): void {
    $enquiry = Enquiry::factory()->create(['status' => Status::Lead]);

    $component = Livewire::test(ListEnquiries::class);
    $table = $component->instance()->getTable();

    expect($table->getAction('schedule_follow_up')?->getColor())->toBe('gray')
        ->and($table->getAction('convert_to_member')?->getColor())->toBe('gray')
        ->and($table->getAction('mark_as_lost')?->getColor())->toBe('gray')
        ->and($table->getAction('edit')?->getColor())->toBe('gray')
        ->and($table->getAction('delete')?->getColor())->toBe('danger');

    $readOnlyRole = Role::findOrCreate('enquiry_viewer', 'web');
    $viewEnquiries = Permission::findOrCreate('ViewAny:Enquiry', 'web');
    $viewEnquiry = Permission::findOrCreate('View:Enquiry', 'web');
    $readOnlyRole->syncPermissions([$viewEnquiries, $viewEnquiry]);

    $staff = User::factory()->create()->assignRole($readOnlyRole);
    $this->actingAs($staff);

    Livewire::test(ListEnquiries::class)
        ->assertCanSeeTableRecords([$enquiry])
        ->assertSee('Not scheduled')
        ->assertDontSee('mountAction(\'schedule_follow_up\'')
        ->assertTableActionHidden('schedule_follow_up', $enquiry)
        ->assertTableActionHidden('convert_to_member', $enquiry)
        ->assertTableActionHidden('add_note', $enquiry)
        ->assertTableActionHidden('mark_as_lost', $enquiry)
        ->assertTableActionHidden('edit', $enquiry)
        ->assertTableActionHidden('delete', $enquiry);
});

it('configures compact dropdown filters, footer actions, and contextual filtered empty state', function (): void {
    $me = auth()->user();
    $otherStaff = User::factory()->create(['name' => 'Devika Rao']);
    Service::factory()->create(['name' => 'Personal training']);
    Service::factory()->create(['name' => 'Yoga']);

    Carbon::setTestNow(Carbon::parse('2026-12-10 10:00:00', 'UTC'));
    config()->set('app.timezone', 'UTC');

    $overdueMine = Enquiry::factory()->for($me)->create([
        'source' => 'word_of_mouth',
        'interested_in' => ['Personal training'],
        'date' => '2026-12-05',
        'status' => Status::FollowUpScheduled,
    ]);
    FollowUp::factory()->create([
        'enquiry_id' => $overdueMine->id,
        'status' => Status::Pending,
        'schedule_date' => '2026-12-08',
    ]);

    $tomorrowUnassigned = Enquiry::factory()->create([
        'user_id' => null,
        'source' => 'promotions',
        'interested_in' => ['Yoga'],
        'date' => '2026-12-09',
        'status' => Status::FollowUpScheduled,
    ]);
    FollowUp::factory()->create([
        'enquiry_id' => $tomorrowUnassigned->id,
        'status' => Status::Pending,
        'schedule_date' => '2026-12-11',
    ]);

    $notScheduledDoneOnly = Enquiry::factory()->for($otherStaff)->create([
        'source' => 'others',
        'interested_in' => null,
        'date' => '2026-12-01',
        'status' => Status::Lead,
    ]);
    FollowUp::factory()->create([
        'enquiry_id' => $notScheduledDoneOnly->id,
        'status' => Status::Done,
        'schedule_date' => '2026-12-08',
    ]);

    $component = Livewire::test(ListEnquiries::class);
    $table = $component->instance()->getTable();

    expect($table->getFiltersLayout())->toBe(FiltersLayout::Dropdown)
        ->and($table->getFiltersFormWidth())->toBe(Width::Medium)
        ->and($table->getFiltersResetActionPosition())->toBe(FiltersResetActionPosition::Footer)
        ->and($table->hasDeferredFilters())->toBeTrue()
        ->and($table->getFiltersResetAction()->getLabel())->toBe(__('app.actions.reset_filters'))
        ->and($table->getFiltersResetAction()->getColor())->toBe('gray')
        ->and($table->getFiltersApplyAction()->getLabel())->toBe(__('app.actions.apply_filters'));

    $component
        ->filterTable('follow_up_timing', ['period' => 'overdue'])
        ->assertCanSeeTableRecords([$overdueMine])
        ->assertCanNotSeeTableRecords([$tomorrowUnassigned, $notScheduledDoneOnly])
        ->assertSee('Next follow-up: Overdue');

    $component
        ->filterTable('follow_up_timing', ['period' => 'not_scheduled'])
        ->assertCanSeeTableRecords([$notScheduledDoneOnly])
        ->assertCanNotSeeTableRecords([$overdueMine, $tomorrowUnassigned]);

    $component->resetTableFilters()
        ->filterTable('user', ['owner' => 'me'])
        ->assertCanSeeTableRecords([$overdueMine])
        ->assertCanNotSeeTableRecords([$tomorrowUnassigned, $notScheduledDoneOnly])
        ->assertSee('Lead owner: Assigned to me');

    $component
        ->filterTable('user', ['owner' => 'unassigned'])
        ->assertCanSeeTableRecords([$tomorrowUnassigned])
        ->assertCanNotSeeTableRecords([$overdueMine, $notScheduledDoneOnly]);

    $component->resetTableFilters()
        ->filterTable('interested_in', ['services' => ['Personal training']])
        ->assertCanSeeTableRecords([$overdueMine])
        ->assertCanNotSeeTableRecords([$tomorrowUnassigned, $notScheduledDoneOnly])
        ->assertSee('Interested in: Personal training');

    $component->resetTableFilters()
        ->filterTable('date', ['date_from' => '2026-12-08', 'date_to' => '2026-12-10'])
        ->assertCanSeeTableRecords([$tomorrowUnassigned])
        ->assertCanNotSeeTableRecords([$overdueMine, $notScheduledDoneOnly]);

    $component
        ->filterTable('source', 'promotions')
        ->filterTable('interested_in', ['services' => ['Personal training']])
        ->assertSee(__('app.empty.no_matching_enquiries'))
        ->assertSee(__('app.empty.try_adjusting_filters'))
        ->assertSee(__('app.actions.clear_filters'));

    Carbon::setTestNow();
});

it('adds a note from the grouped enquiry row action menu', function (): void {
    $enquiry = Enquiry::factory()->create(['status' => Status::Lead]);

    $component = Livewire::test(ListEnquiries::class);
    expect($component->instance()->getTable()->getAction('add_note')?->getColor())->toBe('gray');

    $component->callTableAction('add_note', $enquiry, [
        'note' => 'Called prospect from table overflow menu.',
    ])
        ->assertHasNoTableActionErrors()
        ->assertNotified();

    $activity = Activity::query()
        ->forSubject($enquiry)
        ->forEvent(EnquiryActivityType::NoteAdded->value)
        ->sole();

    expect($activity->properties->get('note'))->toBe('Called prospect from table overflow menu.');
});
