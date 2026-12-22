<?php

use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\UserResource;
use App\Helpers\Helpers;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['gym_name' => 'Gymie', 'currency' => 'USD', 'timezone' => 'UTC'],
    ]);

    Filament::setCurrentPanel('admin');
});

afterEach(function (): void {
    Helpers::setTestSettingsOverride(null);
});

it('navigates staff table row clicks to the view page instead of edit', function (): void {
    $role = Role::findOrCreate('staff_viewer', 'web');
    $role->givePermissionTo([
        Permission::findOrCreate('ViewAny:User', 'web'),
        Permission::findOrCreate('View:User', 'web'),
        Permission::findOrCreate('Update:User', 'web'),
    ]);

    $viewer = User::factory()->create()->assignRole($role);
    $staff = User::factory()->create(['name' => 'Alex Trainer']);

    $this->actingAs($viewer);

    $component = Livewire::test(ListUsers::class);
    $table = $component->instance()->getTable();

    expect($table->getRecordUrl($staff))
        ->toBe(UserResource::getUrl('view', ['record' => $staff]))
        ->not->toBe(UserResource::getUrl('edit', ['record' => $staff]));
});

it('does not link staff table rows when the user lacks view permission', function (): void {
    $role = Role::findOrCreate('staff_editor_only', 'web');
    $role->givePermissionTo([
        Permission::findOrCreate('ViewAny:User', 'web'),
        Permission::findOrCreate('Update:User', 'web'),
    ]);

    $viewer = User::factory()->create()->assignRole($role);
    $staff = User::factory()->create(['name' => 'Sam Coach']);

    $this->actingAs($viewer);

    $component = Livewire::test(ListUsers::class);
    $table = $component->instance()->getTable();

    expect($table->getRecordUrl($staff))->toBeNull();
});
