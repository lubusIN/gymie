<?php

use App\Enums\Status;
use App\Filament\Resources\Attendances\AttendanceResource;
use App\Filament\Resources\Attendances\Pages\ListAttendances;
use App\Filament\Resources\StaffAttendances\Pages\ListStaffAttendances;
use App\Filament\Resources\StaffAttendances\StaffAttendanceResource;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\RelationManagers\StaffAttendancesRelationManager;
use App\Helpers\Helpers;
use App\Models\StaffActivity;
use App\Models\StaffAttendance;
use App\Models\User;
use App\Services\AttendanceService;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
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

it('records one attendance per active staff member and business day', function (): void {
    $staff = User::factory()->create(['status' => Status::Active]);
    $service = app(AttendanceService::class);

    $attendance = $service->checkInStaff(
        $staff,
        $this->user,
        Carbon::parse('2026-10-07 08:00:00'),
    );

    expect($attendance->staff_id)->toBe($staff->id)
        ->and($attendance->checked_in_by_id)->toBe($this->user->id)
        ->and($attendance->visited_on->toDateString())->toBe('2026-10-07');

    expect(fn () => $service->checkInStaff(
        $staff,
        $this->user,
        Carbon::parse('2026-10-07 09:00:00'),
    ))->toThrow(ValidationException::class);

    expect(StaffAttendance::query()->whereBelongsTo($staff, 'staff')->count())->toBe(1);
});

it('rejects attendance for inactive staff', function (): void {
    $staff = User::factory()->inactive()->create();

    expect(fn () => app(AttendanceService::class)->checkInStaff(
        $staff,
        $this->user,
        Carbon::parse('2026-10-07 08:00:00'),
    ))->toThrow(DomainException::class, 'Only active staff');

    expect(StaffAttendance::query()->exists())->toBeFalse();
});

it('records staff attendance from the attendance workspace', function (): void {
    Helpers::setTestSettingsOverride(['general' => ['timezone' => 'America/New_York']]);
    $this->travelTo(Carbon::parse('2026-10-07 23:30:00', 'America/New_York'));
    $staff = User::factory()->create(['status' => Status::Active]);

    try {
        $page = Livewire::test(ListStaffAttendances::class)
            ->callAction('check_in_staff', [
                'staff_id' => $staff->id,
                'checked_in_at' => '2026-10-07 23:15:00',
            ])
            ->assertHasNoActionErrors();

        $attendance = StaffAttendance::query()->whereBelongsTo($staff, 'staff')->sole();
        $activity = StaffActivity::query()
            ->whereMorphedTo('subject', $attendance)
            ->sole();

        expect($attendance->checked_in_at->toDateTimeString())->toBe('2026-10-08 03:15:00')
            ->and($attendance->visited_on->toDateString())->toBe('2026-10-07')
            ->and($activity->causer_id)->toBe($this->user->id);

        $page->call('setPeriod', 'today')->assertCanSeeTableRecords([$attendance])->assertSee('07 Oct 2026, 11:15 PM');
    } finally {
        Helpers::setTestSettingsOverride(null);
    }
});

it('warns about duplicate staff attendance and closes the check-in modal', function (): void {
    $this->travelTo('2026-10-07 09:00:00');
    $staff = User::factory()->create(['name' => 'Casey Reed', 'status' => Status::Active]);
    app(AttendanceService::class)->checkInStaff($staff, $this->user, Carbon::parse('2026-10-07 08:00:00'));

    Livewire::test(ListStaffAttendances::class)
        ->callAction('check_in_staff', ['staff_id' => $staff->id, 'checked_in_at' => '2026-10-07 09:00:00'])
        ->assertNotified(Notification::make()
            ->warning()
            ->title('Already checked in')
            ->body('Casey Reed has already checked in today at 08:00 AM.'))
        ->assertActionNotMounted('check_in_staff');

    expect(StaffAttendance::query()->whereBelongsTo($staff, 'staff')->count())->toBe(1);
});

it('shows staff attendance on the individual staff profile', function (): void {
    $staff = User::factory()->create();
    $attendance = StaffAttendance::factory()->for($staff, 'staff')->create();

    Livewire::test(ViewUser::class, ['record' => $staff->getRouteKey()])
        ->assertSchemaComponentExists('user_sections.attendance_tab');

    Livewire::test(StaffAttendancesRelationManager::class, [
        'ownerRecord' => $staff,
        'pageClass' => ViewUser::class,
    ])->assertCanSeeTableRecords([$attendance]);
});

it('keeps member and staff attendance tabs inside their tables', function (): void {
    expect(StaffAttendanceResource::shouldRegisterNavigation())->toBeFalse();

    Livewire::test(ListStaffAttendances::class)
        ->assertSeeHtml('data-table-tabs')
        ->assertSet('activeTab', 'staff')
        ->assertSee(__('app.attendance.members'))
        ->assertSee(__('app.attendance.staff'))
        ->call('selectTableTab', 'members')
        ->assertRedirect(AttendanceResource::getUrl());

    Livewire::test(ListAttendances::class)
        ->assertSeeHtml('data-table-tabs')
        ->assertSet('activeTab', 'members')
        ->call('selectTableTab', 'staff')
        ->assertRedirect(StaffAttendanceResource::getUrl());
});

it('filters staff attendance with the page period selector', function (): void {
    $this->travelTo('2026-10-15 12:00:00');

    $recentAttendance = StaffAttendance::factory()->create([
        'checked_in_at' => '2026-10-14 08:00:00',
    ]);
    $todayAttendance = StaffAttendance::factory()->create([
        'checked_in_at' => '2026-10-15 08:00:00',
    ]);
    $olderAttendance = StaffAttendance::factory()->create([
        'checked_in_at' => '2026-09-20 08:00:00',
    ]);

    Livewire::test(ListStaffAttendances::class)
        ->assertSet('filters.period', 'today')
        ->assertSet('filters.startDate', '2026-10-15')
        ->assertSet('filters.endDate', '2026-10-15')
        ->assertCanSeeTableRecords([$todayAttendance])
        ->assertCanNotSeeTableRecords([$recentAttendance, $olderAttendance])
        ->call('setPeriod', 'all')
        ->assertCanSeeTableRecords([$todayAttendance, $recentAttendance, $olderAttendance]);
});

it('hides staff check-in from users without attendance write permission', function (): void {
    $role = Role::findOrCreate('attendance_viewer', 'web');
    $role->givePermissionTo([
        Permission::findOrCreate('ViewAny:Attendance', 'web'),
        Permission::findOrCreate('View:Attendance', 'web'),
    ]);
    $this->actingAs(User::factory()->create()->assignRole($role));

    Livewire::test(ListStaffAttendances::class)
        ->assertActionHidden('check_in_staff');
});
