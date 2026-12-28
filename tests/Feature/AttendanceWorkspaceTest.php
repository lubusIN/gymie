<?php

use App\Enums\MemberActivityType;
use App\Enums\Status;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\Attendances\Pages\ListAttendances;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Filament\Resources\Members\RelationManagers\AttendancesRelationManager;
use App\Filament\Widgets\AttendanceOverviewWidget;
use App\Helpers\Helpers;
use App\Models\Attendance;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\StaffAttendance;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AttendanceService;
use App\Support\AttendanceAlreadyRecorded;
use App\Support\Billing\Currency;
use Database\Seeders\AttendanceSeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Activitylog\Models\Activity;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->user = User::factory()->create()->assignRole('super_admin');
    $this->actingAs($this->user);
    Filament::setCurrentPanel('admin');
});

it('records a visit for an active member', function (): void {
    $member = Member::factory()->create(['status' => Status::Active]);
    $subscription = Subscription::factory()->for($member)->create([
        'start_date' => '2026-09-01',
        'end_date' => '2026-09-30',
        'status' => Status::Ongoing,
    ]);
    $service = app(AttendanceService::class);

    $attendance = $service->checkIn(
        $member,
        $this->user,
        Carbon::parse('2026-09-28 08:00:00'),
    );

    expect($attendance->subscription_id)->toBe($subscription->id)
        ->and($attendance->checked_in_by_id)->toBe($this->user->id)
        ->and($attendance->visited_on->toDateString())->toBe('2026-09-28');
});

it('records at most one visit per member per business day', function (): void {
    $member = Member::factory()->create(['status' => Status::Active]);
    Subscription::factory()->for($member)->create([
        'start_date' => '2026-09-01',
        'end_date' => '2026-09-30',
        'status' => Status::Ongoing,
    ]);
    $service = app(AttendanceService::class);
    $service->checkIn($member, $this->user, Carbon::parse('2026-09-28 08:00:00'));

    expect(fn () => $service->checkIn(
        $member,
        $this->user,
        Carbon::parse('2026-09-28 08:05:00'),
    ))->toThrow(ValidationException::class);

    $nextDayVisit = $service->checkIn(
        $member,
        $this->user,
        Carbon::parse('2026-09-29 08:00:00'),
    );

    expect(fn () => $nextDayVisit->update([
        'checked_in_at' => Carbon::parse('2026-09-28 09:00:00'),
    ]))->toThrow(ValidationException::class);

    expect(Attendance::query()->whereBelongsTo($member)->count())->toBe(2);
});

it('seeds overlapping subscriptions without duplicating member visit dates', function (): void {
    $this->travelTo('2026-09-28 12:00:00');
    $member = Member::factory()->create(['status' => Status::Active]);
    Subscription::factory()->count(2)->for($member)->current()->create();

    $this->seed(AttendanceSeeder::class);
    $this->seed(AttendanceSeeder::class);

    $attendances = Attendance::query()->whereBelongsTo($member)->get();

    expect($attendances)->toHaveCount(3)
        ->and($attendances->pluck('visited_on')->unique()->count())->toBe(3);
});

it('seeds member and staff visits on their workspace dates around midnight', function (string $timezone): void {
    Helpers::setTestSettingsOverride(['general' => ['timezone' => $timezone]]);
    $this->travelTo(Carbon::parse('2026-03-09 00:30:00', $timezone));
    $member = Member::factory()->create(['status' => Status::Active]);
    $subscriptions = Subscription::factory()->count(2)->for($member)->create([
        'start_date' => '2026-03-06', 'end_date' => '2026-03-08', 'status' => Status::Expired,
    ]);
    $nextDay = Attendance::factory()->for($member)->create([
        'checked_in_at' => Carbon::parse('2026-03-09 00:05:00', $timezone)->utc(),
    ]);

    try {
        fake()->seed(4);
        $this->seed(AttendanceSeeder::class);
        fake()->seed(23);
        $this->seed(AttendanceSeeder::class);

        $memberVisits = Attendance::query()->whereBelongsTo($member)->whereKeyNot($nextDay->getKey())->orderBy('visited_on')->get();
        expect($memberVisits->map(fn (Attendance $visit): string => $visit->checked_in_at->timezone($timezone)->toDateString())->all())
            ->toBe(['2026-03-06', '2026-03-07', '2026-03-08']);
        expect($memberVisits->pluck('subscription_id')->unique()->all())->toBe([$subscriptions->first()->id]);

        $staffVisits = StaffAttendance::query()->whereBelongsTo($this->user, 'staff')->orderBy('visited_on')->get();
        expect($staffVisits->map(fn (StaffAttendance $visit): string => $visit->checked_in_at->timezone($timezone)->format('Y-m-d H'))->all())
            ->toBe(['2026-03-05 08', '2026-03-06 08', '2026-03-07 08']);
    } finally {
        fake()->seed();
        Helpers::setTestSettingsOverride(null);
    }
})->with(['UTC', 'Asia/Kolkata', 'America/New_York']);

it('prevents inactive members from checking in', function (): void {
    $member = Member::factory()->create(['status' => Status::Inactive]);

    expect(fn () => app(AttendanceService::class)->checkIn(
        $member,
        $this->user,
        Carbon::parse('2026-09-28 08:00:00'),
    ))->toThrow(DomainException::class, 'Only active members');

    expect(Attendance::query()->exists())->toBeFalse();
});

it('requires a current membership', function (): void {
    $member = Member::factory()->create(['status' => Status::Active]);
    $service = app(AttendanceService::class);

    expect(fn () => $service->checkIn(
        $member,
        $this->user,
        Carbon::parse('2026-09-28 08:00:00'),
    ))->toThrow(DomainException::class, 'current membership');

    expect(Attendance::query()->exists())->toBeFalse();
});

it('records member visits from the attendance workspace using the server timestamp', function (): void {
    Helpers::setTestSettingsOverride(['general' => ['timezone' => 'Asia/Kolkata']]);

    try {
        $this->travelTo(Carbon::parse('2026-09-28 08:00:00', 'UTC'));

        $member = Member::factory()->create(['status' => Status::Active]);
        Subscription::factory()->for($member)->create([
            'start_date' => '2026-09-01',
            'end_date' => '2026-09-30',
            'status' => Status::Ongoing,
        ]);

        Livewire::test(ListAttendances::class)
            ->mountAction('check_in')
            ->assertSchemaComponentDoesNotExist('checked_in_at')
            ->assertSchemaComponentDoesNotExist('checked_in_at_display');

        Livewire::test(ListAttendances::class)
            ->callAction('check_in', [
                'member_id' => $member->id,
                'checked_in_at' => '2026-09-10 01:00:00',
            ])
            ->assertHasNoActionErrors()
            ->assertNotified(__('app.notifications.member_checked_in'))
            ->assertActionNotMounted('check_in');

        $attendance = Attendance::query()->whereBelongsTo($member)->firstOrFail();

        expect($attendance->checked_in_at->format('Y-m-d H:i:s'))->toBe('2026-09-28 08:00:00');
    } finally {
        $this->travelBack();
        Helpers::setTestSettingsOverride(null);
    }
});

it('warns on repeated check-ins and accepts another visit after local midnight', function (): void {
    config(['app.time_format' => 'H:i']);
    Helpers::setTestSettingsOverride(['general' => ['timezone' => 'Asia/Kolkata']]);

    try {
        $this->travelTo(Carbon::parse('2026-09-29 23:58:00', 'Asia/Kolkata'));
        $member = Member::factory()->create(['name' => 'Alex Morgan', 'status' => Status::Active]);
        Subscription::factory()->for($member)->create([
            'start_date' => '2026-09-01',
            'end_date' => '2026-10-01',
            'status' => Status::Ongoing,
        ]);
        app(AttendanceService::class)->checkIn($member, $this->user, Carbon::parse('2026-09-29 18:24:00', 'UTC'));

        $page = Livewire::test(ListAttendances::class);
        foreach ([0, 1] as $_) {
            $page->callAction('check_in', [
                'member_id' => $member->id,
            ])
                ->assertNotified(Notification::make()
                    ->warning()
                    ->title('Already checked in')
                    ->body('Alex Morgan has already checked in today at 23:54.'))
                ->assertActionNotMounted('check_in');
        }
        expect(Attendance::query()->whereBelongsTo($member)->count())->toBe(1);

        $this->travelTo(Carbon::parse('2026-09-30 00:01:00', 'Asia/Kolkata'));
        $page->callAction('check_in', [
            'member_id' => $member->id,
        ])
            ->assertNotified(__('app.notifications.member_checked_in'))
            ->assertActionNotMounted('check_in');

        expect(Attendance::query()->whereBelongsTo($member)->orderBy('id')->get()->map(
            fn (Attendance $visit): array => [$visit->visited_on->toDateString(), $visit->checked_in_at->toDateTimeString()],
        )->all())->toBe([
            ['2026-09-29', '2026-09-29 18:24:00'],
            ['2026-09-30', '2026-09-29 18:31:00'],
        ]);
    } finally {
        $this->travelBack();
        Helpers::setTestSettingsOverride(null);
    }
});

it('uses the original visit when another check-in wins the insert race', function (): void {
    $member = Member::factory()->create(['status' => Status::Active]);
    $subscription = Subscription::factory()->for($member)->create([
        'start_date' => '2026-09-01',
        'end_date' => '2026-09-30',
        'status' => Status::Ongoing,
    ]);

    $winnerInserted = false;
    DB::connection()->beforeExecuting(function (string $sql) use (&$winnerInserted, $member, $subscription): void {
        if ($winnerInserted || ! preg_match('/^insert into ["`]attendances["`]/i', $sql)) {
            return;
        }

        $winnerInserted = true;
        Attendance::query()->create([
            'member_id' => $member->id,
            'subscription_id' => $subscription->id,
            'checked_in_at' => '2026-09-28 08:00:00',
        ]);
    });

    expect(fn () => app(AttendanceService::class)->checkIn(
        $member,
        $this->user,
        Carbon::parse('2026-09-28 08:01:00'),
    ))->toThrow(AttendanceAlreadyRecorded::class);

    expect(Attendance::query()->whereBelongsTo($member)->sole()->checked_in_at->format('H:i'))->toBe('08:00');
});

it('notifies staff about an unexpected failure and allows the modal to be reopened', function (): void {
    Exceptions::fake();
    $failure = new RuntimeException('Unexpected storage failure');
    $member = Member::factory()->create(['status' => Status::Active]);

    $this->mock(AttendanceService::class, fn ($mock) => $mock->shouldReceive('checkIn')->once()->andThrow($failure));

    Livewire::test(ListAttendances::class)
        ->callAction('check_in', ['member_id' => $member->id])
        ->assertNotified('Could not record check-in')
        ->assertActionNotMounted('check_in')
        ->mountAction('check_in')
        ->assertActionMounted('check_in');

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception === $failure);
    expect(Attendance::query()->whereBelongsTo($member)->exists())->toBeFalse();
});

it('lists active members with expired memberships in the manual check-in selector', function (): void {
    $expiredMember = Member::factory()->create([
        'code' => 'GY-EXPIRED-101',
        'status' => Status::Active,
    ]);
    Subscription::factory()->for($expiredMember)->create([
        'start_date' => '2026-08-01',
        'end_date' => '2026-09-27',
        'status' => Status::Expired,
    ]);
    $inactiveMember = Member::factory()->create([
        'code' => 'GY-INACTIVE-101',
        'status' => Status::Inactive,
    ]);

    Livewire::test(ListAttendances::class)
        ->mountAction('check_in')
        ->assertSchemaComponentExists(
            'member_id',
            checkComponentUsing: function (Select $component) use ($expiredMember, $inactiveMember): bool {
                $initialOptions = $component->getOptions();
                $expiredSearchResults = $component->getSearchResults($expiredMember->code);
                $inactiveSearchResults = $component->getSearchResults($inactiveMember->code);

                return ($initialOptions[$expiredMember->getKey()] ?? null) === "{$expiredMember->code} · {$expiredMember->name}"
                    && ($expiredSearchResults[$expiredMember->getKey()] ?? null) === "{$expiredMember->code} · {$expiredMember->name}"
                    && ! array_key_exists($inactiveMember->getKey(), $inactiveSearchResults);
            },
        );
});

it('rejects a manual check-in for an expired membership', function (): void {
    $this->travelTo('2026-09-29 08:30:00');
    $member = Member::factory()->create(['status' => Status::Active]);
    Subscription::factory()->for($member)->create([
        'start_date' => '2026-08-01',
        'end_date' => '2026-09-28',
        'status' => Status::Expired,
    ]);

    Livewire::test(ListAttendances::class)
        ->callAction('check_in', [
            'member_id' => $member->getKey(),
        ])
        ->assertNotified();

    expect(Attendance::query()->whereBelongsTo($member)->exists())->toBeFalse();
});

it('does not show a plan column in the attendance table', function (): void {
    Livewire::test(ListAttendances::class)
        ->assertTableColumnDoesNotExist('subscription.plan.name');
});

it('does not expose a view action in the attendance table', function (): void {
    Livewire::test(ListAttendances::class)
        ->assertTableActionDoesNotExist('view');
});

it('shows attendance history on the member profile', function (): void {
    $member = Member::factory()->create();
    $attendance = Attendance::factory()->for($member)->create();

    Livewire::test(ViewMember::class, ['record' => $member->getRouteKey()])
        ->assertSchemaComponentExists('member_sections.attendance_tab');

    Livewire::test(AttendancesRelationManager::class, [
        'ownerRecord' => $member,
        'pageClass' => ViewMember::class,
    ])->assertCanSeeTableRecords([$attendance]);
});

it('shows a downloadable shared attendance QR code', function (): void {
    Livewire::test(ListAttendances::class)
        ->mountAction('attendance_qr')
        ->assertActionMounted('attendance_qr')
        ->assertMountedActionModalSeeHtml('data:image/svg+xml;base64,')
        ->assertMountedActionModalSee(__('app.attendance.qr_description'));
});

it('filters members who need attendance follow-up', function (): void {
    $this->travelTo('2026-09-28 12:00:00');

    $recentMember = Member::factory()->create();
    Attendance::factory()->for($recentMember)->create([
        'checked_in_at' => '2026-09-25 08:00:00',
    ]);

    $inactiveMember = Member::factory()->create();
    Attendance::factory()->for($inactiveMember)->create([
        'checked_in_at' => '2026-09-01 08:00:00',
    ]);

    $neverVisitedMember = Member::factory()->create();

    Livewire::test(ListMembers::class)
        ->filterTable('attendance_recency', '15')
        ->assertCanSeeTableRecords([$inactiveMember])
        ->assertCanNotSeeTableRecords([$recentMember, $neverVisitedMember]);

    Livewire::test(ListMembers::class)
        ->filterTable('attendance_recency', 'never')
        ->assertCanSeeTableRecords([$neverVisitedMember])
        ->assertCanNotSeeTableRecords([$recentMember, $inactiveMember]);
});

it('summarizes attendance for the selected period', function (): void {
    $this->travelTo('2026-09-28 12:00:00');
    $recentMember = Member::factory()->create(['status' => Status::Active]);
    Attendance::factory()->for($recentMember)->create([
        'checked_in_at' => '2026-09-28 08:00:00',
    ]);
    Attendance::factory()->for($recentMember)->create([
        'checked_in_at' => '2026-09-27 10:00:00',
    ]);
    Attendance::factory()->for(Member::factory()->create(['status' => Status::Active]))->create([
        'checked_in_at' => '2026-09-20 08:00:00',
    ]);
    Member::factory()->create(['status' => Status::Active]);

    Livewire::test(AttendanceOverviewWidget::class, [
        'pageFilters' => [
            'period' => 'custom',
            'startDate' => '2026-09-22',
            'endDate' => '2026-09-28',
        ],
    ])
        ->assertSee('2')
        ->assertSee('1')
        ->assertSee(__('app.widgets.total_check_ins'))
        ->assertSee(__('app.widgets.unique_members'))
        ->assertSee(__('app.widgets.members_without_visits'));
});

it('shows the attendance overview on the attendance page', function (): void {
    $page = Livewire::test(ListAttendances::class)->instance();

    expect($page->getVisibleHeaderWidgets())
        ->toContain(AttendanceOverviewWidget::class);
});

it('filters member attendance with the page period selector', function (): void {
    $this->travelTo('2026-10-15 12:00:00');

    $recentAttendance = Attendance::factory()->create([
        'checked_in_at' => '2026-10-14 08:00:00',
    ]);
    $todayAttendance = Attendance::factory()->create([
        'checked_in_at' => '2026-10-15 08:00:00',
    ]);
    $olderAttendance = Attendance::factory()->create([
        'checked_in_at' => '2026-09-20 08:00:00',
    ]);

    Livewire::test(ListAttendances::class)
        ->assertSet('filters.period', 'today')
        ->assertSet('filters.startDate', '2026-10-15')
        ->assertSet('filters.endDate', '2026-10-15')
        ->assertCanSeeTableRecords([$todayAttendance])
        ->assertCanNotSeeTableRecords([$recentAttendance, $olderAttendance])
        ->call('setPeriod', 'all')
        ->assertCanSeeTableRecords([$todayAttendance, $recentAttendance, $olderAttendance]);
});

it('hides attendance write actions from users without write permission', function (): void {
    $role = Role::findOrCreate('attendance_viewer', 'web');
    $role->givePermissionTo([
        Permission::findOrCreate('ViewAny:Attendance', 'web'),
        Permission::findOrCreate('View:Attendance', 'web'),
    ]);
    $this->actingAs(User::factory()->create()->assignRole($role));
    Livewire::test(ListAttendances::class)
        ->assertActionHidden('check_in');
});

it('corrects attendance timestamp with required reason, updates business date and subscription, and logs activity atomically', function (): void {
    $this->travelTo('2026-10-15 12:00:00');

    $originalRecorder = User::factory()->create(['name' => 'Morning Desk']);
    $member = Member::factory()->create(['status' => Status::Active]);

    $previousSub = Subscription::factory()->for($member)->create([
        'start_date' => '2026-10-01',
        'end_date' => '2026-10-10',
        'status' => Status::Ongoing,
    ]);
    $currentSub = Subscription::factory()->for($member)->create([
        'start_date' => '2026-10-11',
        'end_date' => '2026-10-31',
        'status' => Status::Ongoing,
    ]);

    $attendance = Attendance::factory()->create([
        'member_id' => $member->id,
        'subscription_id' => $currentSub->id,
        'checked_in_by_id' => $originalRecorder->id,
        'checked_in_at' => '2026-10-15 08:30:00',
    ]);

    Livewire::test(ListAttendances::class)
        ->callTableAction('edit', $attendance, [
            'checked_in_at' => '2026-10-08 09:15:00',
            'reason' => '',
        ])
        ->assertHasTableActionErrors(['reason' => 'required'])
        ->setTableActionData([
            'checked_in_at' => '2026-10-08 09:15:00',
            'reason' => 'Member arrived on 8 Oct; entered on wrong day',
        ])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    $attendance->refresh();

    expect($attendance->checked_in_at->format('Y-m-d H:i'))->toBe('2026-10-08 09:15')
        ->and($attendance->visited_on->toDateString())->toBe('2026-10-08')
        ->and($attendance->subscription_id)->toBe($previousSub->id)
        ->and($attendance->checked_in_by_id)->toBe($originalRecorder->id);

    $activity = Activity::query()
        ->where('subject_type', Member::class)
        ->where('subject_id', $member->id)
        ->where('event', MemberActivityType::AttendanceCorrected->value)
        ->sole();

    expect($activity->causer_id)->toBe($this->user->id)
        ->and($activity->properties['reason'])->toBe('Member arrived on 8 Oct; entered on wrong day')
        ->and($activity->properties['old_visited_on'])->toBe('2026-10-15')
        ->and($activity->properties['new_visited_on'])->toBe('2026-10-08');
});

it('rejects duplicate-day or invalid-subscription attendance corrections without mutating the record', function (): void {
    $this->travelTo('2026-10-15 12:00:00');

    $member = Member::factory()->create(['status' => Status::Active]);
    $sub = Subscription::factory()->for($member)->create([
        'start_date' => '2026-10-10',
        'end_date' => '2026-10-31',
        'status' => Status::Ongoing,
    ]);

    $existing = Attendance::factory()->create([
        'member_id' => $member->id,
        'subscription_id' => $sub->id,
        'checked_in_at' => '2026-10-14 07:30:00',
    ]);
    $target = Attendance::factory()->create([
        'member_id' => $member->id,
        'subscription_id' => $sub->id,
        'checked_in_at' => '2026-10-15 08:30:00',
    ]);

    // Duplicate business day
    Livewire::test(ListAttendances::class)
        ->callTableAction('edit', $target, [
            'checked_in_at' => '2026-10-14 10:00:00',
            'reason' => 'Move to Oct 14',
        ])
        ->assertNotified(__('app.validation.attendance_already_recorded_today'));

    expect($target->fresh()->visited_on->toDateString())->toBe('2026-10-15')
        ->and($existing->fresh()->visited_on->toDateString())->toBe('2026-10-14');

    // Outside any eligible subscription
    Livewire::test(ListAttendances::class)
        ->callTableAction('edit', $target, [
            'checked_in_at' => '2026-10-05 10:00:00',
            'reason' => 'Before subscription start',
        ])
        ->assertNotified(__('app.validation.attendance_current_membership_required'));

    expect($target->fresh()->visited_on->toDateString())->toBe('2026-10-15');
});

it('deletes attendance with required reason, logs activity, and updates member visit statistics', function (): void {
    $this->travelTo('2026-10-15 12:00:00');

    $member = Member::factory()->create(['status' => Status::Active]);
    $sub = Subscription::factory()->for($member)->create([
        'start_date' => '2026-10-01',
        'end_date' => '2026-10-31',
        'status' => Status::Ongoing,
    ]);

    $older = Attendance::factory()->create([
        'member_id' => $member->id,
        'subscription_id' => $sub->id,
        'checked_in_at' => '2026-10-10 08:00:00',
    ]);
    $erroneous = Attendance::factory()->create([
        'member_id' => $member->id,
        'subscription_id' => $sub->id,
        'checked_in_at' => '2026-10-15 09:00:00',
    ]);

    Livewire::test(ListAttendances::class)
        ->callTableAction('delete', $erroneous, ['reason' => ''])
        ->assertHasTableActionErrors(['reason' => 'required'])
        ->setTableActionData(['reason' => 'Checked in wrong member'])
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors();

    expect(Attendance::query()->find($erroneous->id))->toBeNull()
        ->and($member->attendances()->count())->toBe(1)
        ->and($member->attendances()->max('checked_in_at'))->toBe($older->checked_in_at->format('Y-m-d H:i:s'));

    $activity = Activity::query()
        ->where('subject_type', Member::class)
        ->where('subject_id', $member->id)
        ->where('event', MemberActivityType::AttendanceDeleted->value)
        ->sole();

    expect($activity->causer_id)->toBe($this->user->id)
        ->and($activity->properties['reason'])->toBe('Checked in wrong member')
        ->and($activity->properties['visited_on'])->toBe('2026-10-15');

    // Unauthorised viewer cannot see edit or delete actions
    $viewerRole = Role::findOrCreate('attendance_readonly', 'web');
    $viewerRole->givePermissionTo([
        Permission::findOrCreate('ViewAny:Attendance', 'web'),
        Permission::findOrCreate('View:Attendance', 'web'),
    ]);
    $this->actingAs(User::factory()->create()->assignRole($viewerRole));

    Livewire::test(ListAttendances::class)
        ->call('setPeriod', 'all')
        ->assertTableActionHidden('edit', $older)
        ->assertTableActionHidden('delete', $older);
});

it('displays multi-currency outstanding dues warning in both manual check-in modals without blocking active members', function (): void {
    $this->travelTo('2026-10-15 12:00:00');

    $member = Member::factory()->create(['status' => Status::Active]);
    $sub = Subscription::factory()->for($member)->create([
        'start_date' => '2026-10-01',
        'end_date' => '2026-10-31',
        'status' => Status::Ongoing,
    ]);

    $usdSub = Subscription::factory()->for($member)->create([
        'start_date' => '2026-10-01',
        'end_date' => '2026-10-31',
        'status' => Status::Ongoing,
    ]);
    $cancelledSub = Subscription::factory()->for($member)->create([
        'start_date' => '2026-10-01',
        'end_date' => '2026-10-31',
        'status' => Status::Ongoing,
    ]);

    Invoice::factory()->for($sub)->create([
        'subscription_fee' => 1500,
        'total_amount' => 1500,
        'paid_amount' => 0,
        'due_amount' => 1500,
        'currency' => 'INR',
        'status' => Status::Issued,
    ]);
    $usdInvoice = Invoice::factory()->for($usdSub)->create([
        'subscription_fee' => 50,
        'total_amount' => 50,
        'paid_amount' => 0,
        'due_amount' => 50,
        'currency' => 'USD',
        'status' => Status::Partial,
    ]);
    DB::table('invoices')->where('id', $usdInvoice->id)->update(['currency' => 'USD']);
    // Cancelled/paid invoices must be excluded
    Invoice::factory()->for($cancelledSub)->create([
        'subscription_fee' => 999,
        'total_amount' => 999,
        'paid_amount' => 0,
        'due_amount' => 999,
        'currency' => 'INR',
        'status' => Status::Cancelled,
    ]);

    $expectedBalance = Currency::format(1500, 'INR').' · '.Currency::format(50, 'USD');

    Livewire::test(ListAttendances::class)
        ->mountAction('check_in')
        ->assertSchemaComponentDoesNotExist('checked_in_at_display')
        ->setActionData(['member_id' => $member->id])
        ->assertSchemaComponentExists(
            'membership_status',
            checkComponentUsing: fn (TextEntry $entry): bool => $entry->getState() === Status::Ongoing->getLabel(),
        )
        ->assertSchemaComponentExists(
            'membership_plan',
            checkComponentUsing: fn (TextEntry $entry): bool => $entry->getState() === $sub->plan?->name,
        )
        ->assertSchemaComponentExists(
            'membership_expiry',
            checkComponentUsing: fn (TextEntry $entry): bool => $entry->getState() === __('app.attendance.ends_on', ['date' => '31 Oct 2026']),
        )
        ->assertSchemaComponentExists(
            'outstanding_dues_warning',
            checkComponentUsing: function (TextEntry $entry) use ($expectedBalance): bool {
                expect($entry->getState())->toBe($expectedBalance);

                return true;
            },
        )
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified(__('app.notifications.member_checked_in'));

    expect(Attendance::query()->whereBelongsTo($member)->count())->toBe(1);

    // Staff without ViewAny:Invoice can still check in, but do not see financial dues
    $deskRole = Role::findOrCreate('attendance_desk_no_finance', 'web');
    $deskRole->givePermissionTo([
        Permission::findOrCreate('ViewAny:Attendance', 'web'),
        Permission::findOrCreate('Create:Attendance', 'web'),
    ]);
    $deskUser = User::factory()->create()->assignRole($deskRole);
    $this->actingAs($deskUser);

    $secondMember = Member::factory()->create(['status' => Status::Active]);
    $secondSub = Subscription::factory()->for($secondMember)->create([
        'start_date' => '2026-10-01',
        'end_date' => '2026-10-31',
        'status' => Status::Ongoing,
    ]);
    Invoice::factory()->for($secondSub)->create([
        'subscription_fee' => 800,
        'total_amount' => 800,
        'paid_amount' => 0,
        'due_amount' => 800,
        'currency' => 'INR',
        'status' => Status::Overdue,
    ]);

    Livewire::test(ListAttendances::class)
        ->mountAction('check_in')
        ->setActionData(['member_id' => $secondMember->id])
        ->assertSchemaComponentExists(
            'outstanding_dues_warning',
            checkComponentUsing: fn (TextEntry $entry): bool => $entry->getContainer()->getParentComponent()?->getContainer()->getParentComponent()?->isHidden() ?? false,
        );

    // Dashboard Quick actions modal displays the warning for authorised staff
    $this->actingAs($this->user);

    $secondExpectedBalance = Currency::format(800, 'INR');

    Livewire::test(Dashboard::class)
        ->mountAction('check_in')
        ->assertSchemaComponentDoesNotExist('checked_in_at_display')
        ->setActionData(['member_id' => $secondMember->id])
        ->assertSchemaComponentExists(
            'outstanding_dues_warning',
            checkComponentUsing: fn (TextEntry $entry): bool => $entry->isVisible()
                && $entry->getState() === $secondExpectedBalance,
        )
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(Attendance::query()->whereBelongsTo($secondMember)->count())->toBe(1);
});

it('handles stale correction and deletion requests safely without duplicate activity logs', function (): void {
    $this->travelTo('2026-10-15 12:00:00');

    $member = Member::factory()->create(['status' => Status::Active]);
    $sub = Subscription::factory()->for($member)->create([
        'start_date' => '2026-10-01',
        'end_date' => '2026-10-31',
        'status' => Status::Ongoing,
    ]);
    $attendance = Attendance::factory()->create([
        'member_id' => $member->id,
        'subscription_id' => $sub->id,
        'checked_in_at' => '2026-10-15 08:00:00',
    ]);
    $staleCopy = Attendance::query()->findOrFail($attendance->id);

    $service = app(AttendanceService::class);
    $service->delete($attendance, $this->user, 'Removed first');

    expect(fn () => $service->correct(
        $staleCopy,
        Carbon::parse('2026-10-14 09:00:00'),
        $this->user,
        'Stale edit after delete',
    ))->toThrow(DomainException::class, __('app.attendance.record_unavailable'));

    $service->delete($staleCopy, $this->user, 'Duplicate delete');

    expect(Activity::query()
        ->where('subject_type', Member::class)
        ->where('subject_id', $member->id)
        ->where('event', MemberActivityType::AttendanceDeleted->value)
        ->count())->toBe(1)
        ->and(Activity::query()
            ->where('subject_type', Member::class)
            ->where('subject_id', $member->id)
            ->where('event', MemberActivityType::AttendanceCorrected->value)
            ->count())->toBe(0);
});
