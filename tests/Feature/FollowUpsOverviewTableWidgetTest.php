<?php

use App\Enums\Status;
use App\Filament\Resources\FollowUps\FollowUpResource;
use App\Filament\Widgets\Analytics\FollowUpsOverviewTableWidget;
use App\Helpers\Helpers;
use App\Models\Enquiry;
use App\Models\FollowUp;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $owner = Role::findOrCreate('owner', 'web');
    $owner->givePermissionTo(
        Permission::findOrCreate('ViewAny:FollowUp', 'web'),
        Permission::findOrCreate('Update:FollowUp', 'web'),
    );
    $this->actingAs(User::factory()->create()->assignRole($owner));
});

it('rejects direct follow-ups widget requests when permission is missing', function (): void {
    $staff = User::factory()->create();
    $this->actingAs($staff);

    expect(FollowUpsOverviewTableWidget::canView())->toBeFalse();
    Livewire::withoutLazyLoading()->test(FollowUpsOverviewTableWidget::class)->assertForbidden();
});

it('displays up to 5 pending follow-ups per tab ordered earliest first with contextual dates and footer links', function (): void {
    config()->set('app.timezone', 'UTC');
    Helpers::setTestSettingsOverride([
        'general' => ['timezone' => 'Asia/Kolkata'],
    ]);

    try {
        CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-16 14:30:00', 'Asia/Kolkata'));

        $enquiry = Enquiry::factory()->create(['name' => 'Rohan Mehta']);

        // 6 due today (only 5 should appear), 1 done today (excluded)
        $todayRecords = collect(range(1, 6))->map(fn (): FollowUp => FollowUp::factory()->create([
            'enquiry_id' => $enquiry->id,
            'method' => 'call',
            'schedule_date' => '2026-12-16',
            'status' => Status::Pending,
        ]));
        $doneToday = FollowUp::factory()->create([
            'enquiry_id' => $enquiry->id,
            'method' => 'email',
            'schedule_date' => '2026-12-16',
            'status' => Status::Done,
        ]);

        // Overdue (2 days overdue)
        $overdue = FollowUp::factory()->create([
            'enquiry_id' => $enquiry->id,
            'method' => 'whatsapp',
            'schedule_date' => '2026-12-14',
            'status' => Status::Pending,
        ]);

        // Upcoming (tomorrow + 3 days later)
        $tomorrow = FollowUp::factory()->create([
            'enquiry_id' => $enquiry->id,
            'method' => 'in_person',
            'schedule_date' => '2026-12-17',
            'status' => Status::Pending,
        ]);
        $later = FollowUp::factory()->create([
            'enquiry_id' => $enquiry->id,
            'method' => 'call',
            'schedule_date' => '2026-12-19',
            'status' => Status::Pending,
        ]);

        Livewire::test(FollowUpsOverviewTableWidget::class)
            ->loadTable()
            ->assertCanSeeTableRecords($todayRecords->take(5))
            ->assertCanNotSeeTableRecords([$todayRecords->last(), $doneToday, $overdue, $tomorrow])
            ->assertSee('Rohan Mehta')
            ->assertSee("#{$enquiry->id} · ".__('app.options.follow_up_method.call'))
            ->assertSee(__('app.follow_up_timing.today'))
            ->assertSee('16 Dec 2026')
            ->assertSee(__('app.actions.view_follow_ups'))
            ->assertSee(FollowUpResource::getUrl('index', ['tab' => 'today']));

        Livewire::test(FollowUpsOverviewTableWidget::class, ['activeTab' => 'overdue'])
            ->loadTable()
            ->assertCanSeeTableRecords([$overdue])
            ->assertCanNotSeeTableRecords([$todayRecords->first(), $tomorrow])
            ->assertSee(trans_choice('app.help.days_overdue', 2, ['count' => 2]))
            ->assertSee('14 Dec 2026')
            ->assertSee(FollowUpResource::getUrl('index', ['tab' => 'overdue']));

        Livewire::test(FollowUpsOverviewTableWidget::class, ['activeTab' => 'upcoming'])
            ->loadTable()
            ->assertCanSeeTableRecords([$tomorrow, $later], inOrder: true)
            ->assertCanNotSeeTableRecords([$todayRecords->first(), $overdue])
            ->assertSee(__('app.follow_up_timing.tomorrow'))
            ->assertSee(trans_choice('app.ui.days_left_count', 3, ['count' => 3]))
            ->assertSee(FollowUpResource::getUrl('index', ['tab' => 'upcoming']));
    } finally {
        CarbonImmutable::setTestNow();
        Helpers::setTestSettingsOverride(null);
    }
});

it('displays contextual empty states matching the follow-ups resource for today, overdue, and upcoming tabs', function (): void {
    $todayWidget = Livewire::test(FollowUpsOverviewTableWidget::class)
        ->loadTable()
        ->assertSee(__('app.empty.no_today_follow_ups'))
        ->assertSee('fi-ta-empty-state', false);

    expect($todayWidget->instance()->getTable()->getEmptyStateIcon())->toBe('heroicon-o-calendar')
        ->and($todayWidget->instance()->getTable()->getEmptyStateDescription())->toBeNull();

    Livewire::test(FollowUpsOverviewTableWidget::class, ['activeTab' => 'overdue'])
        ->loadTable()
        ->assertSee(__('app.empty.no_overdue_follow_ups'));

    Livewire::test(FollowUpsOverviewTableWidget::class, ['activeTab' => 'upcoming'])
        ->loadTable()
        ->assertSee(__('app.empty.no_upcoming_follow_ups'));
});
