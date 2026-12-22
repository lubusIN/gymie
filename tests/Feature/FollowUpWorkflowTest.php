<?php

use App\Enums\EnquiryActivityType;
use App\Enums\Status;
use App\Filament\Resources\Enquiries\Pages\ViewEnquiry;
use App\Filament\Resources\Enquiries\RelationManagers\FollowUpsRelationManager;
use App\Filament\Resources\FollowUps\FollowUpResource;
use App\Filament\Resources\FollowUps\Pages\ListFollowUps;
use App\Filament\Resources\FollowUps\Schemas\FollowUpInfolist;
use App\Models\Enquiry;
use App\Models\FollowUp;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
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

it('configures operational tabs, default all tab, derived statuses, and simplified date column', function (): void {
    $enquiry = Enquiry::factory()->create([
        'name' => 'Aarav Mehta',
        'contact' => '+91 9876543210',
        'status' => Status::FollowUpScheduled,
    ]);
    $followUp = FollowUp::factory()->create([
        'enquiry_id' => $enquiry->id,
        'user_id' => auth()->id(),
        'method' => 'in_person',
        'status' => Status::Pending,
        'schedule_date' => today()->toDateString(),
    ]);

    $component = Livewire::test(ListFollowUps::class)
        ->assertSee('In person')
        ->assertSee('Due today')
        ->assertSee(today()->format('d-m-Y'))
        ->assertSee('—');

    $page = $component->instance();
    $table = $page->getTable();

    $overflowGroup = $table->getRecordActions()[1];
    $overflowOrder = [];
    foreach ($overflowGroup->getActions() as $subGroup) {
        foreach ($subGroup->getActions() as $action) {
            $overflowOrder[] = $action->getName();
        }
    }

    expect($table->getColumn('method')->record($followUp)->formatState($followUp->method))->toBe('In person')
        ->and($table->getColumn('user.name')->record($followUp)->getState())->toBeNull()
        ->and($table->getColumn('status')->record($followUp)->getState())->toBe('Due today')
        ->and($table->getColumn('status')->record($followUp)->getColor($followUp->displayStatus()['label']))->toBe('warning')
        ->and($table->getRecordAction($followUp))->toBe('view')
        ->and($overflowOrder)->toBe(['mark_as_done', 'view_enquiry', 'edit', 'delete'])
        ->and($table->getAction('mark_as_done')?->getLabel())->toBe('Mark as completed')
        ->and($page->getDefaultActiveTab())->toBe('all')
        ->and(array_keys($page->getTabs()))->toBe(['all', 'overdue', 'today', 'upcoming', 'completed'])
        ->and(array_keys(array_filter($table->getColumns(), fn ($column): bool => ! $column->isToggledHiddenByDefault())))
        ->toBe(['enquiry.name', 'method', 'schedule_date', 'user.name', 'status'])
        ->and($table->getColumn('outcome')->isToggledHiddenByDefault())->toBeTrue()
        ->and($table->getSearchPlaceholder())->toBe('Search...')
        ->and($table->getFiltersTriggerAction()->getLabel())->toBe('Filter')
        ->and($table->getFiltersTriggerAction()->getIcon())->toBe(Heroicon::OutlinedFunnel)
        ->and($table->getColumnManagerTriggerAction()->getLabel())->toBe('Columns')
        ->and($table->getColumnManagerTriggerAction()->getIcon())->toBe(Heroicon::OutlinedViewColumns);
});

it('schedules a follow-up from the dedicated page using searchable eligible enquiries and refreshes tab counts', function (): void {
    $eligible = Enquiry::factory()->create([
        'name' => 'Eligible Lead',
        'contact' => '+91 9998887776',
        'email' => 'eligible@example.com',
        'status' => Status::Lead,
    ]);
    $alreadyScheduled = Enquiry::factory()->create([
        'name' => 'Already Pending',
        'status' => Status::FollowUpScheduled,
    ]);
    FollowUp::factory()->create([
        'enquiry_id' => $alreadyScheduled->id,
        'status' => Status::Pending,
        'schedule_date' => today()->addDay()->toDateString(),
    ]);
    $lost = Enquiry::factory()->create(['name' => 'Lost Lead', 'status' => Status::Lost]);

    $component = Livewire::test(ListFollowUps::class);
    expect((int) $component->instance()->getCachedTabs()['all']->getBadge())->toBe(1)
        ->and((int) $component->instance()->getCachedTabs()['upcoming']->getBadge())->toBe(1);

    $schema = $component->instance()->getAction('create')->getSchema(
        Schema::make($component->instance())
    );
    $enquirySelect = $schema->getComponent('enquiry_id');
    $options = $enquirySelect->getOptions();

    expect($options)->toHaveKey($eligible->id)
        ->not->toHaveKey($alreadyScheduled->id)
        ->not->toHaveKey($lost->id)
        ->and($enquirySelect->getSearchResults('9998887776'))->toHaveKey($eligible->id)
        ->and($enquirySelect->getSearchResults('eligible@example.com'))->toHaveKey($eligible->id);

    $scheduledDate = today()->toDateString();

    $component->callAction('create', [
        'enquiry_id' => $eligible->id,
        'method' => 'whatsapp',
        'schedule_date' => $scheduledDate,
    ])->assertHasNoActionErrors();

    $followUp = $eligible->followUps()->sole();

    expect($followUp->method)->toBe('whatsapp')
        ->and($followUp->schedule_date?->toDateString())->toBe($scheduledDate)
        ->and($followUp->status)->toBe(Status::Pending)
        ->and($eligible->refresh()->status)->toBe(Status::FollowUpScheduled)
        ->and((int) $component->instance()->getCachedTabs()['all']->getBadge())->toBe(2)
        ->and((int) $component->instance()->getCachedTabs()['today']->getBadge())->toBe(1);
});

it('sorts all tab by operational urgency and keeps tab counts mutually exclusive across timezone boundaries', function (): void {
    config()->set('app.timezone', 'Asia/Kolkata');
    Carbon::setTestNow(Carbon::parse('2026-12-10 20:00:00', 'UTC')); // 2026-12-11 01:30 IST

    $overdueOldest = FollowUp::factory()->create([
        'status' => Status::Pending,
        'schedule_date' => '2026-12-08',
    ]);
    $overdueNewer = FollowUp::factory()->create([
        'status' => Status::Pending,
        'schedule_date' => '2026-12-10',
    ]);
    $todayIst = FollowUp::factory()->create([
        'status' => Status::Pending,
        'schedule_date' => '2026-12-11',
    ]);
    $upcoming = FollowUp::factory()->create([
        'status' => Status::Pending,
        'schedule_date' => '2026-12-15',
    ]);
    $doneOlder = FollowUp::factory()->create([
        'status' => Status::Done,
        'schedule_date' => '2026-12-12', // future schedule date but Done -> Completed!
        'updated_at' => Carbon::parse('2026-12-02 10:00:00', 'UTC'),
    ]);
    $doneNewer = FollowUp::factory()->create([
        'status' => Status::Done,
        'schedule_date' => '2026-12-03',
        'updated_at' => Carbon::parse('2026-12-05 10:00:00', 'UTC'),
    ]);
    // Cancelled follow-up should not appear in operational tabs or skew All count.
    $cancelled = FollowUp::factory()->create([
        'status' => Status::Cancelled,
        'schedule_date' => '2026-12-11',
    ]);

    $component = Livewire::test(ListFollowUps::class);
    $tabs = $component->instance()->getTabs();

    expect((int) $tabs['all']->getBadge())->toBe(6)
        ->and((int) $tabs['overdue']->getBadge())->toBe(2)
        ->and((int) $tabs['today']->getBadge())->toBe(1)
        ->and((int) $tabs['upcoming']->getBadge())->toBe(1)
        ->and((int) $tabs['completed']->getBadge())->toBe(2);

    $component
        ->assertCanSeeTableRecords([$overdueOldest, $overdueNewer, $todayIst, $upcoming, $doneNewer, $doneOlder], inOrder: true)
        ->assertCanNotSeeTableRecords([$cancelled]);

    $component->call('selectTableTab', 'overdue')
        ->assertCanSeeTableRecords([$overdueOldest, $overdueNewer], inOrder: true)
        ->assertCanNotSeeTableRecords([$todayIst, $upcoming, $doneOlder]);

    $component->call('selectTableTab', 'today')
        ->assertCanSeeTableRecords([$todayIst])
        ->assertCanNotSeeTableRecords([$overdueOldest, $upcoming, $doneOlder]);

    $component->call('selectTableTab', 'upcoming')
        ->assertCanSeeTableRecords([$upcoming])
        ->assertCanNotSeeTableRecords([$overdueOldest, $todayIst, $doneOlder]);

    $doneHtml = $component->call('selectTableTab', 'completed')
        ->assertCanSeeTableRecords([$doneNewer, $doneOlder], inOrder: true)
        ->assertCanNotSeeTableRecords([$overdueOldest, $todayIst, $upcoming])
        ->html();

    expect($doneHtml)
        ->toContain('03-12-2026')
        ->toContain('12-12-2026')
        ->toContain('<svg');

    Carbon::setTestNow();
});

it('edits, completes, deletes, and updates tab counts and view modal operational status', function (): void {
    $currentUser = auth()->user();
    $enquiry = Enquiry::factory()->create([
        'name' => 'Meera Nair',
        'contact' => '+91 9000012345',
        'status' => Status::FollowUpScheduled,
    ]);
    $followUp = FollowUp::factory()->create([
        'enquiry_id' => $enquiry->id,
        'user_id' => null,
        'method' => 'call',
        'schedule_date' => today()->subDay()->toDateString(),
        'status' => Status::Pending,
    ]);

    $component = Livewire::test(ListFollowUps::class)
        ->assertSee('Meera Nair')
        ->assertSee('+91 9000012345')
        ->assertSee('Overdue');

    expect((int) $component->instance()->getCachedTabs()['overdue']->getBadge())->toBe(1)
        ->and((int) $component->instance()->getCachedTabs()['upcoming']->getBadge())->toBe(0);

    // Rescheduling from overdue to upcoming updates status and tab counts immediately.
    $component->callTableAction('edit', $followUp, [
        'method' => 'email',
        'schedule_date' => today()->addDays(3)->toDateString(),
    ])->assertHasNoTableActionErrors();

    expect($followUp->refresh()->method)->toBe('email')
        ->and($followUp->displayStatus()['label'])->toBe('Upcoming')
        ->and((int) $component->instance()->getCachedTabs()['overdue']->getBadge())->toBe(0)
        ->and((int) $component->instance()->getCachedTabs()['upcoming']->getBadge())->toBe(1);

    // Completing updates status to Completed and refreshes tab counts.
    $component->callTableAction('mark_as_done', $followUp, [
        'user_id' => $currentUser->id,
        'outcome' => "Discussed annual plan.\n<script>alert(1)</script>",
    ])
        ->assertHasNoTableActionErrors()
        ->assertNotified('Marked as completed');

    expect($followUp->refresh()->status)->toBe(Status::Done)
        ->and($followUp->displayStatus()['label'])->toBe('Completed')
        ->and($followUp->user_id)->toBe($currentUser->id)
        ->and($enquiry->refresh()->status)->toBe(Status::Lead)
        ->and(Activity::query()->forSubject($enquiry)->forEvent(EnquiryActivityType::FollowUpCompleted->value)->exists())->toBeTrue()
        ->and((int) $component->instance()->getCachedTabs()['upcoming']->getBadge())->toBe(0)
        ->and((int) $component->instance()->getCachedTabs()['completed']->getBadge())->toBe(1);

    $component
        ->assertTableActionHidden('mark_as_done', $followUp)
        ->assertTableActionHidden('edit', $followUp)
        ->mountTableAction('view', $followUp)
        ->assertActionMounted(TestAction::make('view')->table($followUp));

    $headingHtml = (string) $component->instance()->getTable()->getAction('view')->record($followUp->fresh())->getModalHeading();

    expect($headingHtml)
        ->toContain(__('app.titles.follow_up_details'))
        ->toContain('Completed');

    $infolistHtml = FollowUpResource::infolist(Schema::make($component->instance())->record($followUp->fresh(['enquiry', 'user'])))
        ->toHtml();

    expect($infolistHtml)
        ->toContain('Meera Nair')
        ->toContain('Email')
        ->toContain('Discussed annual plan.')
        ->toContain('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->not->toContain('+91 9000012345')
        ->not->toContain('<script>alert(1)</script>')
        ->not->toContain(__('app.fields.lead_owner'));

    // Relation manager also reflects the derived status label.
    Livewire::test(FollowUpsRelationManager::class, [
        'ownerRecord' => $enquiry,
        'pageClass' => ViewEnquiry::class,
    ])->assertSee('Completed');

    // Deleting refreshes tab counts.
    $deleteComponent = Livewire::test(ListFollowUps::class);
    $deleteComponent->callTableAction('delete', $followUp);
    expect((int) $deleteComponent->instance()->getCachedTabs()['all']->getBadge())->toBe(0)
        ->and((int) $deleteComponent->instance()->getCachedTabs()['completed']->getBadge())->toBe(0);

    // Stale/duplicate submission: if a pending record is completed concurrently after the modal opens, submitting does not overwrite it.
    $stale = FollowUp::factory()->create([
        'enquiry_id' => $enquiry->id,
        'status' => Status::Pending,
        'schedule_date' => today()->addDay()->toDateString(),
    ]);
    $staleComponent = Livewire::test(ListFollowUps::class)
        ->mountTableAction('mark_as_done', $stale);

    $stale->update(['status' => Status::Done, 'outcome' => 'First outcome']);

    $staleComponent
        ->set('mountedActions.0.data', [
            'user_id' => $currentUser->id,
            'outcome' => 'Duplicate overwrite',
        ])
        ->callMountedAction();

    expect($stale->refresh()->outcome)->toBe('First outcome');
});

it('filters follow-ups by recorded handler, method, and schedule date range with contextual empty states', function (): void {
    $handler = User::factory()->create(['name' => 'Riya Sen']);
    $pendingWithOwner = FollowUp::factory()->create([
        'user_id' => $handler->id,
        'method' => 'call',
        'schedule_date' => '2026-12-12',
        'status' => Status::Pending,
    ]);
    $doneByHandler = FollowUp::factory()->create([
        'user_id' => $handler->id,
        'method' => 'email',
        'schedule_date' => '2026-12-10',
        'status' => Status::Done,
    ]);

    $component = Livewire::test(ListFollowUps::class);
    $table = $component->instance()->getTable();

    expect($table->getFiltersLayout())->toBe(FiltersLayout::Dropdown)
        ->and($table->getFiltersFormWidth())->toBe(Width::Medium)
        ->and($table->getFiltersResetActionPosition())->toBe(FiltersResetActionPosition::Footer)
        ->and($table->hasDeferredFilters())->toBeTrue()
        ->and(array_keys($table->getFilters()))->toBe(['user_id', 'method', 'schedule_date_range']);

    $component->filterTable('user_id', $handler->id)
        ->assertCanSeeTableRecords([$doneByHandler])
        ->assertCanNotSeeTableRecords([$pendingWithOwner]);

    $component->resetTableFilters()
        ->filterTable('method', 'call')
        ->assertCanSeeTableRecords([$pendingWithOwner])
        ->assertCanNotSeeTableRecords([$doneByHandler]);

    $component->resetTableFilters()
        ->filterTable('schedule_date_range', ['date_from' => '2026-12-11', 'date_to' => '2026-12-13'])
        ->assertCanSeeTableRecords([$pendingWithOwner])
        ->assertCanNotSeeTableRecords([$doneByHandler]);

    $component->filterTable('method', 'email')
        ->assertSee(__('app.empty.no_matching_follow_ups'))
        ->assertSee(__('app.empty.try_adjusting_filters'))
        ->assertSee(__('app.actions.clear_filters'));
});

it('respects permissions on follow-up actions', function (): void {
    $readOnlyRole = Role::findOrCreate('follow_up_viewer', 'web');
    $readOnlyRole->syncPermissions([
        Permission::findOrCreate('ViewAny:FollowUp', 'web'),
        Permission::findOrCreate('View:FollowUp', 'web'),
    ]);

    $staff = User::factory()->create()->assignRole($readOnlyRole);
    $followUp = FollowUp::factory()->create(['status' => Status::Pending]);

    $this->actingAs($staff);

    Livewire::test(ListFollowUps::class)
        ->assertCanSeeTableRecords([$followUp])
        ->assertActionHidden('create')
        ->assertTableActionVisible('view', $followUp)
        ->assertTableActionHidden('mark_as_done', $followUp)
        ->assertTableActionHidden('edit', $followUp)
        ->assertTableActionHidden('delete', $followUp);
});

it('displays follow-up details modal heading with status badge and two-column grid without fieldset', function (): void {
    $enquiry = Enquiry::factory()->create(['name' => 'Maya Rao']);
    $handler = User::factory()->create(['name' => 'Coach Arjun']);

    $overdue = FollowUp::factory()->for($enquiry)->create([
        'status' => Status::Pending,
        'schedule_date' => today()->subDays(2),
    ]);
    $upcoming = FollowUp::factory()->for($enquiry)->create([
        'status' => Status::Pending,
        'schedule_date' => today()->addDays(3),
    ]);
    $completed = FollowUp::factory()->for($enquiry)->for($handler)->create([
        'status' => Status::Done,
        'schedule_date' => today()->subDay(),
        'outcome' => 'Scheduled a trial session',
    ]);

    $component = Livewire::test(ListFollowUps::class);
    $viewAction = $component->instance()->getTable()->getAction('view');

    foreach ([
        [$overdue, __('app.follow_up_status.overdue')],
        [$upcoming, __('app.follow_up_status.upcoming')],
        [$completed, __('app.follow_up_status.completed')],
    ] as [$record, $expectedLabel]) {
        $headingHtml = (string) $viewAction->record($record)->getModalHeading();

        expect($headingHtml)->toContain(__('app.titles.follow_up_details'))
            ->and($headingHtml)->toContain($expectedLabel);
    }

    $schema = FollowUpInfolist::configure(
        Schema::make($component->instance())->model($completed)->record($completed),
    );
    $grid = $schema->getComponents(withHidden: true)[0] ?? null;

    expect($grid)->toBeInstanceOf(Grid::class)
        ->and($grid->getColumns())->toMatchArray(['default' => 1, 'sm' => 2]);

    $entries = collect($grid->getChildSchema()->getComponents());

    expect($entries->every(fn ($entry): bool => $entry instanceof TextEntry))->toBeTrue()
        ->and($entries->map(fn (TextEntry $entry): string => $entry->getName())->all())->toBe([
            'enquiry.name',
            'user.name',
            'method',
            'schedule_date',
            'outcome',
        ]);

    $scheduleEntry = $entries->first(fn (TextEntry $entry): bool => $entry->getName() === 'schedule_date');
    expect($scheduleEntry->getIcon($completed->schedule_date))->toBeNull();
});
