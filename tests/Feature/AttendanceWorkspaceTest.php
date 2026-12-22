<?php

use App\Enums\Status;
use App\Filament\Resources\Attendances\Pages\ListAttendances;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Filament\Resources\Members\RelationManagers\AttendancesRelationManager;
use App\Filament\Widgets\AttendanceOverviewWidget;
use App\Helpers\Helpers;
use App\Models\Attendance;
use App\Models\Member;
use App\Models\StaffAttendance;
use App\Models\Subscription;
use App\Models\User;
use App\Services\AttendanceService;
use App\Support\AttendanceAlreadyRecorded;
use Database\Seeders\AttendanceSeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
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
            ->assertSchemaComponentExists('checked_in_at_display')
            ->assertSchemaComponentStateSet('checked_in_at_display', '28 Sep 2026, 01:30 PM');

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

it('does not expose view or edit actions in the attendance table', function (): void {
    Livewire::test(ListAttendances::class)
        ->assertTableActionDoesNotExist('view')
        ->assertTableActionDoesNotExist('edit');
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
