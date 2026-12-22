<?php

use App\Enums\Status;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Helpers\Helpers;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['gym_name' => 'Gymie', 'currency' => 'USD', 'timezone' => 'UTC'],
    ]);

    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create(['status' => Status::Active->value])->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');
});

afterEach(function (): void {
    Helpers::setTestSettingsOverride(null);
});

it('searches staff by name, email, and phone and excludes redundant status filter', function (): void {
    $alex = User::factory()->create([
        'name' => 'Alex Rivera',
        'email' => 'alex@gymie.test',
        'contact' => '9876500001',
    ]);
    $sam = User::factory()->create([
        'name' => 'Sam Coach',
        'email' => 'sam.coach@gymie.test',
        'contact' => '9876500002',
    ]);

    $component = Livewire::test(ListUsers::class);
    $table = $component->instance()->getTable();

    expect($table->getFilter('status'))->toBeNull()
        ->and($table->getFilter('roles'))->not->toBeNull()
        ->and($table->getFilter('gender'))->not->toBeNull()
        ->and($table->getFilter('joining_date'))->not->toBeNull();

    $component
        ->searchTable('Alex Rivera')
        ->assertCanSeeTableRecords([$alex])
        ->assertCanNotSeeTableRecords([$sam])
        ->searchTable('sam.coach@gymie.test')
        ->assertCanSeeTableRecords([$sam])
        ->assertCanNotSeeTableRecords([$alex])
        ->searchTable('9876500001')
        ->assertCanSeeTableRecords([$alex])
        ->assertCanNotSeeTableRecords([$sam]);
});

it('filters staff by role, gender, and joining date alongside status tabs', function (): void {
    $trainerRole = Role::findOrCreate('trainer', 'web');
    $managerRole = Role::findOrCreate('manager', 'web');

    $matchingTrainer = User::factory()->create([
        'name' => 'Taylor Trainer',
        'gender' => 'female',
        'joining_date' => '2026-02-10',
        'status' => Status::Active->value,
    ])->assignRole($trainerRole);

    $otherGenderTrainer = User::factory()->create([
        'name' => 'Jordan Trainer',
        'gender' => 'male',
        'joining_date' => '2026-02-10',
        'status' => Status::Active->value,
    ])->assignRole($trainerRole);

    $inactiveManager = User::factory()->create([
        'name' => 'Morgan Manager',
        'gender' => 'female',
        'joining_date' => '2026-01-05',
        'status' => Status::Inactive->value,
    ])->assignRole($managerRole);

    Livewire::test(ListUsers::class)
        ->filterTable('roles', [$trainerRole->getKey()])
        ->filterTable('gender', 'female')
        ->filterTable('joining_date', [
            'joining_from' => '2026-02-01',
            'joining_to' => '2026-02-28',
        ])
        ->assertCanSeeTableRecords([$matchingTrainer])
        ->assertCanNotSeeTableRecords([$otherGenderTrainer, $inactiveManager])
        ->call('selectTableTab', Status::Inactive->value)
        ->assertCanNotSeeTableRecords([$matchingTrainer])
        ->resetTableFilters()
        ->assertCanSeeTableRecords([$inactiveManager]);
});
