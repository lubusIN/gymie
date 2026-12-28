<?php

use App\Enums\EnquiryActivityType;
use App\Enums\Status;
use App\Filament\Resources\Enquiries\EnquiryResource;
use App\Filament\Resources\Enquiries\Pages\EditEnquiry;
use App\Filament\Resources\Enquiries\Pages\ListEnquiries;
use App\Filament\Resources\Enquiries\Pages\ViewEnquiry;
use App\Filament\Resources\Enquiries\RelationManagers\FollowUpsRelationManager;
use App\Models\Enquiry;
use App\Models\FollowUp;
use App\Models\Member;
use App\Models\User;
use Filament\Actions\ActionGroup;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');
});

it('displays enquiry id, created date, and conditional modified date in the page header', function (): void {
    config()->set('app.timezone', 'UTC');

    $newEnquiry = Enquiry::factory()->create([
        'name' => 'Fresh Prospect',
        'created_at' => Carbon::parse('2026-12-01 09:00:00', 'UTC'),
        'updated_at' => Carbon::parse('2026-12-01 09:00:00', 'UTC'),
    ]);

    Livewire::test(ViewEnquiry::class, ['record' => $newEnquiry->getRouteKey()])
        ->assertSee("ID: #{$newEnquiry->id}")
        ->assertSee('Created: 01 Dec 2026')
        ->assertDontSee('Modified:');

    $updatedEnquiry = Enquiry::factory()->create([
        'name' => 'Updated Prospect',
        'created_at' => Carbon::parse('2026-12-01 09:00:00', 'UTC'),
        'updated_at' => Carbon::parse('2026-12-05 14:30:00', 'UTC'),
    ]);

    Livewire::test(ViewEnquiry::class, ['record' => $updatedEnquiry->getRouteKey()])
        ->assertSee("ID: #{$updatedEnquiry->id}")
        ->assertSee('Created: 01 Dec 2026')
        ->assertSee('Modified: 05 Dec 2026');
});

it('arranges header actions and overflow menu items without duplication', function (): void {
    $enquiry = Enquiry::factory()->create(['status' => Status::Lead]);

    $component = Livewire::test(ViewEnquiry::class, ['record' => $enquiry->getRouteKey()]);
    $page = $component->instance();

    $headerActions = $page->getCachedHeaderActions();
    expect(array_map(fn ($action): string => $action instanceof ActionGroup ? 'group' : $action->getName(), $headerActions))
        ->toBe(['edit', 'schedule_follow_up', 'convert_to_member', 'view_member', 'group']);

    expect($page->getAction('edit')?->isOutlined())->toBeFalse()
        ->and($page->getAction('edit')?->getColor())->toBe('gray')
        ->and($page->getAction('schedule_follow_up')?->isOutlined())->toBeTrue()
        ->and($page->getAction('schedule_follow_up')?->getColor())->toBe('primary')
        ->and($page->getAction('convert_to_member')?->isOutlined())->toBeFalse()
        ->and($page->getAction('convert_to_member')?->getColor())->toBe('primary');

    $overflowGroup = $headerActions[4];
    expect($overflowGroup)->toBeInstanceOf(ActionGroup::class);

    $flatOverflowNames = [];
    foreach ($overflowGroup->getActions() as $subGroup) {
        foreach ($subGroup->getActions() as $action) {
            $flatOverflowNames[] = $action->getName();
        }
    }

    expect($flatOverflowNames)->toBe(['add_note', 'mark_as_lost', 'delete'])
        ->and($page->getAction('add_note')?->getColor())->toBe('gray')
        ->and($page->getAction('mark_as_lost')?->getColor())->toBe('gray')
        ->and($page->getAction('delete')?->getColor())->toBe('danger');
});

it('orders left-aligned underline enquiry tabs with follow-ups count and no tab icons', function (): void {
    $enquiry = Enquiry::factory()->create(['status' => Status::FollowUpScheduled]);
    FollowUp::factory()->count(2)->create(['enquiry_id' => $enquiry->id]);

    $component = Livewire::test(ViewEnquiry::class, ['record' => $enquiry->getRouteKey()]);
    $tabs = $component->instance()->getSchema('infolist')->getComponent('enquiry_sections')->getChildComponents();

    expect(array_map(fn ($tab): string => $tab->getKey(), $tabs))
        ->toBe([
            'infolist.enquiry_sections.details_tab',
            'infolist.enquiry_sections.follow_ups_tab',
            'infolist.enquiry_sections.activity_tab',
        ])
        ->and($tabs[0]->getLabel())->toBe(__('app.ui.details'))
        ->and($tabs[0]->getIcon())->toBeNull()
        ->and($tabs[1]->getLabel())->toBe('Follow-ups (2)')
        ->and($tabs[1]->getIcon())->toBeNull()
        ->and($tabs[2]->getLabel())->toBe(__('app.activity.title'))
        ->and($tabs[2]->getIcon())->toBeNull();
});

it('displays contact details, individual location fields, lead details, and preferences in the details tab', function (): void {
    $owner = User::factory()->create(['name' => 'Rohan Mehta']);
    $enquiry = Enquiry::factory()->for($owner)->create([
        'name' => 'Priya Kapoor',
        'contact' => '+91 9876543210',
        'email' => 'priya.kapoor@example.com',
        'gender' => 'female',
        'address' => '42 MG Road',
        'city' => 'Bengaluru',
        'state' => 'Karnataka',
        'pincode' => '560001',
        'country' => 'India',
        'source' => 'word_of_mouth',
        'interested_in' => ['Strength Training', 'Yoga'],
        'goal' => 'fitness',
        'start_by' => '2026-12-20',
        'status' => Status::Lead,
    ]);

    Livewire::test(ViewEnquiry::class, ['record' => $enquiry->getRouteKey()])
        ->assertSee(__('app.ui.contact_details'))
        ->assertSee(__('app.ui.lead_details'))
        ->assertSee(__('app.ui.preferences'))
        ->assertSee('42 MG Road')
        ->assertSee(__('app.fields.country'))
        ->assertSee('India')
        ->assertSee(__('app.fields.state'))
        ->assertSee('Karnataka')
        ->assertSee(__('app.fields.city'))
        ->assertSee('Bengaluru')
        ->assertSee(__('app.fields.pincode'))
        ->assertSee('560001')
        ->assertSee('Rohan Mehta')
        ->assertSee('Word of mouth')
        ->assertSee('Strength Training')
        ->assertSee('Yoga')
        ->assertSee('Fitness')
        ->assertDontSee(__('app.ui.additional_details'))
        ->assertDontSee(__('app.fields.dob'))
        ->assertDontSee(__('app.fields.next_follow_up'));
});

it('handles missing optional fields, converted enquiries, and restricted staff permissions', function (): void {
    $member = Member::factory()->create(['name' => 'Converted Member']);
    $converted = Enquiry::factory()->create([
        'status' => Status::Member,
        'address' => null,
        'city' => null,
        'state' => null,
        'pincode' => null,
        'country' => null,
        'converted_at' => '2026-12-01 10:00:00',
    ]);
    $member->update(['enquiry_id' => $converted->id]);

    Livewire::test(ViewEnquiry::class, ['record' => $converted->getRouteKey()])
        ->assertActionVisible('view_member')
        ->assertActionHidden('schedule_follow_up')
        ->assertActionHidden('convert_to_member')
        ->assertActionHidden('mark_as_lost')
        ->assertSee('Converted: 01 Dec 2026')
        ->assertSee('01 Dec 2026, 10:00 AM')
        ->assertDontSee(__('app.fields.converted_at'))
        ->assertDontSee($member->name)
        ->assertSee(__('app.placeholders.na'));

    $readOnlyRole = Role::findOrCreate('enquiry_view_only', 'web');
    $readOnlyRole->syncPermissions([
        Permission::findOrCreate('ViewAny:Enquiry', 'web'),
        Permission::findOrCreate('View:Enquiry', 'web'),
    ]);
    $staff = User::factory()->create()->assignRole($readOnlyRole);
    $lead = Enquiry::factory()->create(['status' => Status::Lead]);

    $this->actingAs($staff);

    Livewire::test(ViewEnquiry::class, ['record' => $lead->getRouteKey()])
        ->assertDontSee('Converted:')
        ->assertDontSee(__('app.fields.converted_at'))
        ->assertActionHidden('edit')
        ->assertActionHidden('schedule_follow_up')
        ->assertActionHidden('convert_to_member')
        ->assertActionHidden('add_note')
        ->assertActionHidden('mark_as_lost')
        ->assertActionHidden('delete');
});

it('renders refined activity timeline sentences, neutral icons, and escaped note bodies', function (): void {
    config()->set('app.timezone', 'UTC');

    $actor = User::factory()->create(['name' => 'Test User'])->assignRole('super_admin');
    $this->actingAs($actor);

    $ownerA = User::factory()->create(['name' => 'John']);
    $ownerB = User::factory()->create(['name' => 'Sarah']);

    $enquiry = Enquiry::factory()->for($ownerA)->create([
        'source' => 'word_of_mouth',
        'status' => Status::Lead,
    ]);

    $enquiry->update([
        'user_id' => $ownerB->id,
        'source' => 'promotions',
    ]);

    $followUp = FollowUp::factory()->create([
        'enquiry_id' => $enquiry->id,
        'method' => 'in_person',
        'schedule_date' => '2026-12-12',
        'status' => Status::Pending,
    ]);

    $followUp->update([
        'status' => Status::Done,
        'outcome' => 'Prospect visited and requested pricing.',
    ]);

    $enquiry->recordActivity(EnquiryActivityType::NoteAdded, [
        'note' => 'First line\n<script>alert(1)</script>',
    ]);

    $enquiry->applyPipelineChanges([
        'status' => Status::Lost,
        'lost_reason' => 'Joined another gym',
    ]);

    $html = Livewire::test(ViewEnquiry::class, ['record' => $enquiry->getRouteKey()])
        ->assertSeeHtml('created this enquiry.')
        ->assertSeeHtml('changed Lead owner from')
        ->assertSeeHtml('changed Source from')
        ->assertSeeHtml('scheduled an in-person follow-up for')
        ->assertSeeHtml('12 Dec 2026')
        ->assertSeeHtml('completed a follow-up.')
        ->assertSeeHtml('added a note.')
        ->assertSeeHtml('marked this enquiry as lost.')
        ->assertSee('Prospect visited and requested pricing.')
        ->assertSee('Joined another gym')
        ->assertSeeHtml('&lt;script&gt;alert(1)&lt;/script&gt;')
        ->assertDontSeeHtml('<script>alert(1)</script>')
        ->html();

    expect($html)
        ->toContain('size-5')
        ->toContain('text-gray-950 dark:text-gray-100')
        ->not->toContain('bg-primary-50')
        ->not->toContain('bg-warning-50')
        ->not->toContain('bg-success-50')
        ->not->toContain('bg-danger-50');
});

it('renders empty state when enquiry has no activity records', function (): void {
    $enquiry = Enquiry::factory()->create(['status' => Status::Lead]);
    $enquiry->activitiesAsSubject()->delete();

    Livewire::test(ViewEnquiry::class, ['record' => $enquiry->getRouteKey()])
        ->assertSee(__('app.activity.empty_title'))
        ->assertSee(__('app.activity.empty_description'));
});

it('renders a compact follow-ups relation manager without redundant toolbar controls and with translated method labels', function (): void {
    $handler = User::factory()->create(['name' => 'Karan Gill']);
    $enquiry = Enquiry::factory()->create(['status' => Status::FollowUpScheduled]);
    $followUp = FollowUp::factory()->create([
        'enquiry_id' => $enquiry->id,
        'user_id' => $handler->id,
        'method' => 'in_person',
        'schedule_date' => '2026-12-15',
        'status' => Status::Pending,
    ]);

    $component = Livewire::test(FollowUpsRelationManager::class, [
        'ownerRecord' => $enquiry,
        'pageClass' => ViewEnquiry::class,
    ])
        ->assertCanSeeTableRecords([$followUp])
        ->assertSee('In person')
        ->assertDontSee('in_person')
        ->assertSee('Karan Gill');

    $table = $component->instance()->getTable();

    expect($table->getHeading())->toBeNull()
        ->and(array_keys($table->getColumns()))->toBe(['schedule_date', 'method', 'user.name', 'status'])
        ->and($table->hasColumnManager())->toBeFalse()
        ->and($table->isSearchable())->toBeFalse()
        ->and($table->getFilters())->toBeEmpty()
        ->and($table->getHeaderActions())->toBeEmpty()
        ->and($table->getToolbarActions())->toBeEmpty()
        ->and($table->getPaginationPageOptions())->toBe([10])
        ->and($table->getAction('mark_as_done')?->getColor())->toBe('gray')
        ->and($table->getAction('view')?->getColor())->toBe('gray')
        ->and($table->getAction('edit')?->getColor())->toBe('gray')
        ->and($table->getAction('delete')?->getColor())->toBe('danger');
});

it('renders contextual empty state in the enquiry follow-ups relation manager', function (): void {
    $enquiry = Enquiry::factory()->create(['status' => Status::Lead]);

    Livewire::test(FollowUpsRelationManager::class, [
        'ownerRecord' => $enquiry,
        'pageClass' => ViewEnquiry::class,
    ])
        ->assertSee(__('app.empty.no_follow_ups'))
        ->assertSee(__('app.empty.no_follow_ups_description'))
        ->assertDontSee(__('app.actions.schedule_follow_up'));
});

it('treats converted enquiries as read-only across policies, direct edit routes, actions, and API updates', function (): void {
    $member = Member::factory()->create(['name' => 'Converted Member']);
    $converted = Enquiry::factory()->create([
        'name' => 'Original Prospect',
        'status' => Status::Member,
        'converted_at' => '2026-12-01 10:00:00',
    ]);
    $member->update(['enquiry_id' => $converted->id]);
    $lead = Enquiry::factory()->create(['status' => Status::Lead]);

    $this->get(EnquiryResource::getUrl('edit', ['record' => $converted]))
        ->assertForbidden();

    Livewire::test(EditEnquiry::class, ['record' => $converted->getRouteKey()])
        ->assertForbidden();

    Livewire::test(ViewEnquiry::class, ['record' => $converted->getRouteKey()])
        ->assertActionHidden('edit')
        ->assertActionHidden('schedule_follow_up')
        ->assertActionHidden('convert_to_member')
        ->assertActionHidden('mark_as_lost')
        ->assertActionHidden('add_note')
        ->assertActionVisible('view_member')
        ->assertSee('Original Prospect');

    Livewire::test(ListEnquiries::class)
        ->assertTableActionHidden('edit', $converted)
        ->assertTableActionHidden('schedule_follow_up', $converted)
        ->assertTableActionHidden('convert_to_member', $converted)
        ->assertTableActionHidden('mark_as_lost', $converted)
        ->assertTableActionHidden('add_note', $converted)
        ->assertTableActionVisible('view_member', $converted)
        ->assertTableActionVisible('edit', $lead);

    expect($converted->fresh()->name)->toBe('Original Prospect')
        ->and(EnquiryResource::canEdit($converted))->toBeFalse()
        ->and(EnquiryResource::canEdit($lead))->toBeTrue();

    $adminUser = auth()->user();

    $noDeleteOrMemberRole = Role::findOrCreate('enquiry_update_only', 'web');
    $noDeleteOrMemberRole->syncPermissions([
        Permission::findOrCreate('ViewAny:Enquiry', 'web'),
        Permission::findOrCreate('View:Enquiry', 'web'),
        Permission::findOrCreate('Update:Enquiry', 'web'),
    ]);
    $restrictedUser = User::factory()->create()->assignRole($noDeleteOrMemberRole);
    $this->actingAs($restrictedUser);

    expect($restrictedUser->can('update', $converted))->toBeFalse()
        ->and($restrictedUser->can('update', $lead))->toBeTrue();

    Livewire::test(ListEnquiries::class)
        ->assertTableActionHidden('edit', $converted)
        ->assertTableActionHidden('view_member', $converted)
        ->assertTableActionHidden('delete', $converted);

    Sanctum::actingAs($adminUser);
    $this->patchJson("/api/v1/enquiries/{$converted->id}", ['name' => 'Tampered Name'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('enquiry');

    expect($converted->fresh()->name)->toBe('Original Prospect');
});
