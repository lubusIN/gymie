<?php

use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Helpers\Helpers;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['gym_name' => 'Gymie', 'currency' => 'USD', 'timezone' => 'Asia/Kolkata'],
    ]);

    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    Helpers::setTestSettingsOverride(null);
});

it('renders the three simplified sections, defaults joining date in workspace timezone, and creates staff with optional personal and location fields', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-03-10 20:00:00', 'UTC')); // 2026-03-11 in Asia/Kolkata
    $trainerRole = Role::findOrCreate('trainer', 'web');

    Livewire::test(CreateUser::class)
        ->assertSee('New staff member')
        ->assertSee(__('app.ui.staff_details'))
        ->assertSee(__('app.ui.account_access'))
        ->assertSee(__('app.ui.location'))
        ->assertFormSet([
            'joining_date' => '2026-03-11',
            'gender' => null,
        ])
        ->fillForm([
            'name' => 'Casey Morgan',
            'email' => 'casey@gymie.test',
            'contact' => '9876543210',
            'role' => $trainerRole->getKey(),
            'password' => 'SecretPass123!',
            'password_confirmation' => 'SecretPass123!',
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $staff = User::query()->where('email', 'casey@gymie.test')->sole();

    expect($staff->name)->toBe('Casey Morgan')
        ->and($staff->dob)->toBeNull()
        ->and($staff->gender)->toBeNull()
        ->and($staff->joining_date?->toDateString())->toBe('2026-03-11')
        ->and($staff->address)->toBeNull()
        ->and($staff->hasRole($trainerRole))->toBeTrue()
        ->and(Hash::check('SecretPass123!', $staff->password))->toBeTrue();
});

it('preserves existing password on edit when blank and requires confirmation when updating password', function (): void {
    $trainerRole = Role::findOrCreate('trainer', 'web');
    $staff = User::factory()->create([
        'name' => 'Jordan Lee',
        'email' => 'jordan@gymie.test',
        'contact' => '9876543211',
        'country' => null,
        'state' => null,
        'city' => null,
        'password' => Hash::make('OriginalPass123!'),
    ])->assignRole($trainerRole);

    Livewire::test(EditUser::class, ['record' => $staff->getRouteKey()])
        ->assertSee('Edit staff member')
        ->fillForm([
            'name' => 'Jordan Lee Updated',
            'password' => '',
            'password_confirmation' => '',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $staff->refresh();

    expect($staff->name)->toBe('Jordan Lee Updated')
        ->and(Hash::check('OriginalPass123!', $staff->password))->toBeTrue();

    Livewire::test(EditUser::class, ['record' => $staff->getRouteKey()])
        ->fillForm([
            'password' => 'NewPass123!',
            'password_confirmation' => '',
        ])
        ->call('save')
        ->assertHasFormErrors(['password_confirmation']);
});
