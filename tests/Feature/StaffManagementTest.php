<?php

use App\Enums\Status;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

it('creates a staff profile', function (): void {
    $role = Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole($role));
    Filament::setCurrentPanel('admin');

    Livewire::test(CreateUser::class)
        ->fillForm([
            'name' => 'Taylor Morgan',
            'email' => 'taylor@example.com',
            'contact' => '+91 9000000001',
            'emergency_contact' => '+91 9000000002',
            'gender' => 'other',
            'dob' => '1995-04-10',
            'joining_date' => '2026-10-01',
            'address' => '12 Market Street',
            'country' => 'India',
            'role' => $role->getKey(),
            'password' => 'password',
            'password_confirmation' => 'password',
        ])
        ->call('create')
        ->assertHasNoFormErrors()
        ->assertNotified()
        ->assertRedirect();

    $staff = User::query()->where('email', 'taylor@example.com')->firstOrFail();

    expect($staff->emergency_contact)->toBe('+91 9000000002')
        ->and($staff->joining_date?->toDateString())->toBe('2026-10-01')
        ->and($staff->hasRole($role))->toBeTrue();
});

it('creates staff profile details through the API', function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate('Create:User', 'web');

    $actor = User::factory()->create();
    $actor->givePermissionTo('Create:User');
    Sanctum::actingAs($actor);

    $response = $this->postJson('/api/v1/users', [
        'name' => 'Morgan Lee',
        'email' => 'morgan@example.com',
        'contact' => '+91 9000000011',
        'emergency_contact' => '+91 9000000012',
        'gender' => 'female',
        'dob' => '1994-02-18',
        'joining_date' => '2026-09-15',
        'password' => 'password',
        'password_confirmation' => 'password',
    ]);

    $response
        ->assertCreated()
        ->assertJsonPath('data.emergency_contact', '+91 9000000012')
        ->assertJsonPath('data.joining_date', '2026-09-15');

    $staff = User::query()->where('email', 'morgan@example.com')->firstOrFail();

    expect($staff->emergency_contact)->toBe('+91 9000000012');
});

it('rejects a future staff joining date through the API', function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate('Create:User', 'web');

    $actor = User::factory()->create();
    $actor->givePermissionTo('Create:User');
    Sanctum::actingAs($actor);

    $this->postJson('/api/v1/users', [
        'name' => 'Future Staff',
        'email' => 'future@example.com',
        'joining_date' => '2999-01-01',
        'password' => 'password',
        'password_confirmation' => 'password',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('joining_date');
});

it('restricts staff self-profile updates to non-administrative fields unless Update:User is granted', function (): void {
    $staffRole = Role::findOrCreate('staff', 'web');
    $adminRole = Role::findOrCreate('manager', 'web');
    $staff = User::factory()->create([
        'name' => 'Original Staff',
        'status' => Status::Active,
        'joining_date' => '2025-01-15',
    ])->assignRole($staffRole);

    Sanctum::actingAs($staff);

    // Allowed self-profile update succeeds.
    $this->putJson("/api/v1/users/{$staff->id}", [
        'name' => 'Updated Self Name',
        'contact' => '+91 9876543210',
    ])->assertSuccessful();

    expect($staff->fresh()->name)->toBe('Updated Self Name');

    // Mixed payload containing administrative fields is rejected completely without partial update.
    $this->putJson("/api/v1/users/{$staff->id}", [
        'name' => 'Should Not Apply',
        'status' => 'inactive',
    ])->assertForbidden();

    $this->putJson("/api/v1/users/{$staff->id}", [
        'name' => 'Should Not Apply',
        'joining_date' => '2024-01-01',
    ])->assertForbidden();

    $this->putJson("/api/v1/users/{$staff->id}", [
        'name' => 'Should Not Apply',
        'role_ids' => [$adminRole->id],
    ])->assertForbidden();

    expect($staff->fresh())
        ->name->toBe('Updated Self Name')
        ->status->toBe(Status::Active)
        ->and($staff->fresh()->joining_date?->toDateString())->toBe('2025-01-15')
        ->and($staff->fresh()->hasRole($adminRole))->toBeFalse();

    // Authorized administrator with Update:User + Update:Role can update administrative fields.
    $admin = User::factory()->create();
    $admin->givePermissionTo([
        Permission::findOrCreate('Update:User', 'web'),
        Permission::findOrCreate('Update:Role', 'web'),
    ]);
    $admin->assignRole($adminRole);
    Sanctum::actingAs($admin);

    $this->putJson("/api/v1/users/{$staff->id}", [
        'status' => 'inactive',
        'joining_date' => '2025-02-01',
        'role_ids' => [$adminRole->id],
    ])->assertSuccessful();

    expect($staff->fresh())
        ->status->toBe(Status::Inactive)
        ->and($staff->fresh()->joining_date?->toDateString())->toBe('2025-02-01')
        ->and($staff->fresh()->hasRole($adminRole))->toBeTrue();
});
