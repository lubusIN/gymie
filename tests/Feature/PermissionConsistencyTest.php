<?php

use App\Enums\Status;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Filament\Resources\Plans\Pages\ListPlans;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Filament\Resources\Users\Pages\CreateUser;
use App\Filament\Resources\Users\Pages\EditUser;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Widgets\Analytics\ExpiringSoonSubscriptionsTableWidget;
use App\Filament\Widgets\Analytics\MembershipMetricsWidget;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\User;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\CreateRole;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\EditRole;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\ListRoles;
use BezhanSalleh\FilamentShield\Resources\Roles\Pages\ViewRole;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app()->setLocale('en');
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Filament::setCurrentPanel('admin');
});

function grantPermissions(User $user, array $permissions): User
{
    foreach ($permissions as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    return $user;
}

it('prevents non-super-admin staff without Update:Role from assigning roles and preserves existing roles on edit', function (): void {
    $superAdminRole = Role::findOrCreate('super_admin', 'web');
    $trainerRole = Role::findOrCreate('trainer', 'web');

    $actor = grantPermissions(User::factory()->create(), ['ViewAny:User', 'View:User', 'Create:User', 'Update:User']);
    $target = User::factory()->create([
        'name' => 'Original Staff',
        'country' => null,
        'state' => null,
        'city' => null,
    ])->assignRole($trainerRole);

    $this->actingAs($actor);

    Livewire::test(CreateUser::class)
        ->assertFormFieldHidden('role')
        ->fillForm([
            'name' => 'Tampered New Staff',
            'email' => 'tampered-new@example.com',
            'contact' => '+91 9876543210',
            'gender' => 'male',
            'password' => 'SecretPass123!',
            'password_confirmation' => 'SecretPass123!',
        ])
        ->set('data.role', $superAdminRole->id)
        ->call('create')
        ->assertHasNoFormErrors();

    $created = User::query()->where('email', 'tampered-new@example.com')->firstOrFail();
    expect($created->hasRole('super_admin'))->toBeFalse()
        ->and($created->roles)->toHaveCount(0);

    Livewire::test(EditUser::class, ['record' => $target->getRouteKey()])
        ->assertFormFieldHidden('role')
        ->fillForm([
            'name' => 'Updated Staff Name',
        ])
        ->set('data.role', $superAdminRole->id)
        ->call('save')
        ->assertHasNoFormErrors();

    $target->refresh();
    expect($target->name)->toBe('Updated Staff Name')
        ->and($target->hasRole('trainer'))->toBeTrue()
        ->and($target->hasRole('super_admin'))->toBeFalse();
});

it('prevents delegated admins with Update:Role from assigning super_admin or unheld roles in UI and API', function (): void {
    $superAdminRole = Role::findOrCreate('super_admin', 'web');
    $managerRole = Role::findOrCreate('manager', 'web');
    $auditorRole = Role::findOrCreate('auditor', 'web');

    foreach (['ViewAny:User', 'View:User', 'Create:User', 'Update:User', 'Update:Role'] as $permission) {
        $managerRole->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    $delegatedAdmin = User::factory()->create()->assignRole($managerRole);
    $staff = User::factory()->create([
        'country' => null,
        'state' => null,
        'city' => null,
    ]);

    $this->actingAs($delegatedAdmin);

    // UI: cannot assign super_admin or unheld auditor role
    Livewire::test(CreateUser::class)
        ->assertFormFieldVisible('role')
        ->fillForm([
            'name' => 'Delegated Escalation',
            'email' => 'delegated-esc@example.com',
            'contact' => '+91 9876500001',
            'gender' => 'female',
            'role' => $superAdminRole->id,
            'password' => 'SecretPass123!',
            'password_confirmation' => 'SecretPass123!',
        ])
        ->call('create')
        ->assertHasFormErrors(['role']);

    expect(User::query()->where('email', 'delegated-esc@example.com')->exists())->toBeFalse();

    Livewire::test(EditUser::class, ['record' => $staff->getRouteKey()])
        ->fillForm(['role' => $auditorRole->id])
        ->call('save')
        ->assertHasFormErrors(['role']);

    expect($staff->refresh()->hasRole('auditor'))->toBeFalse();

    // UI: can assign a role the actor holds
    Livewire::test(EditUser::class, ['record' => $staff->getRouteKey()])
        ->fillForm(['role' => $managerRole->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($staff->refresh()->hasRole('manager'))->toBeTrue();

    // API: rejects super_admin, unheld role, and self-escalation without Update:Role
    Sanctum::actingAs($delegatedAdmin);

    $this->postJson('/api/v1/users', [
        'name' => 'API Escalation',
        'email' => 'api-esc@example.com',
        'contact' => '+91 9876500002',
        'password' => 'SecretPass123!',
        'password_confirmation' => 'SecretPass123!',
        'role_ids' => [$auditorRole->id],
    ])->assertUnprocessable()->assertJsonValidationErrors(['role_ids']);

    $plainStaff = User::factory()->create();
    Sanctum::actingAs($plainStaff);

    $this->putJson("/api/v1/users/{$plainStaff->id}", [
        'role_ids' => [$managerRole->id],
    ])->assertForbidden();
});

it('protects super_admin accounts and the super_admin role from non-super-admin users across UI and API', function (): void {
    $superAdminRole = Role::findOrCreate('super_admin', 'web');
    $superAdmin = User::factory()->create(['status' => Status::Active])->assignRole($superAdminRole);
    $trashedSuperAdmin = User::factory()->create(['status' => Status::Active])->assignRole($superAdminRole);
    $trashedSuperAdmin->delete();

    $delegatedAdmin = grantPermissions(User::factory()->create(), [
        'ViewAny:User',
        'View:User',
        'Update:User',
        'Delete:User',
        'Restore:User',
        'RestoreAny:User',
        'ForceDelete:User',
        'ForceDeleteAny:User',
        'ViewAny:Role',
        'View:Role',
        'Update:Role',
        'Delete:Role',
        'Restore:Role',
        'ForceDelete:Role',
    ]);

    expect($delegatedAdmin->can('update', $superAdmin))->toBeFalse()
        ->and($delegatedAdmin->can('delete', $superAdmin))->toBeFalse()
        ->and($delegatedAdmin->can('restore', $trashedSuperAdmin))->toBeFalse()
        ->and($delegatedAdmin->can('forceDelete', $trashedSuperAdmin))->toBeFalse()
        ->and($delegatedAdmin->can('update', $superAdminRole))->toBeFalse()
        ->and($delegatedAdmin->can('delete', $superAdminRole))->toBeFalse();

    $this->actingAs($delegatedAdmin);

    $this->get(EditUser::getUrl(['record' => $superAdmin]))->assertForbidden();

    Livewire::test(ViewUser::class, ['record' => $superAdmin->getRouteKey()])
        ->assertActionHidden('inactive')
        ->assertActionHidden('delete');

    Livewire::test(ListUsers::class)
        ->assertTableActionHidden('inactive', $superAdmin)
        ->assertTableActionHidden('edit', $superAdmin)
        ->assertTableActionHidden('delete', $superAdmin);

    Sanctum::actingAs($delegatedAdmin);

    $this->putJson("/api/v1/users/{$superAdmin->id}", ['name' => 'Hacked Admin'])->assertForbidden();
    $this->deleteJson("/api/v1/users/{$superAdmin->id}")->assertForbidden();
    $this->postJson("/api/v1/users/{$trashedSuperAdmin->id}/restore")->assertForbidden();
    $this->deleteJson("/api/v1/users/{$trashedSuperAdmin->id}/force")->assertForbidden();

    // Legitimate super_admin retains full access
    expect($superAdmin->can('update', $superAdmin))->toBeTrue()
        ->and($superAdmin->can('update', $superAdminRole))->toBeTrue();
});

it('authorizes MembershipMetricsWidget and ExpiringSoonSubscriptionsTableWidget on mount and hydration', function (): void {
    $unauthorized = grantPermissions(User::factory()->create(), ['ViewAny:Member']);
    $this->actingAs($unauthorized);

    expect(MembershipMetricsWidget::canView())->toBeFalse()
        ->and(ExpiringSoonSubscriptionsTableWidget::canView())->toBeFalse();

    Livewire::test(MembershipMetricsWidget::class)->assertForbidden();
    Livewire::test(ExpiringSoonSubscriptionsTableWidget::class)->assertForbidden();

    $authorized = grantPermissions(User::factory()->create(), ['ViewAny:Member', 'ViewAny:Subscription']);
    $this->actingAs($authorized);

    expect(MembershipMetricsWidget::canView())->toBeTrue()
        ->and(ExpiringSoonSubscriptionsTableWidget::canView())->toBeTrue();

    Livewire::test(MembershipMetricsWidget::class)->assertSuccessful();
    Livewire::test(ExpiringSoonSubscriptionsTableWidget::class)->assertSuccessful();
});

it('blocks read-only users from executing status actions via Livewire while allowing authorized updates', function (): void {
    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'status' => Status::Active]);
    $member = Member::factory()->create(['status' => Status::Active]);
    $subscription = Subscription::factory()->create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
        'status' => Status::Ongoing,
    ]);
    $staffUser = User::factory()->create(['status' => Status::Active]);

    $readOnlyUser = grantPermissions(User::factory()->create(), [
        'ViewAny:User',
        'View:User',
        'ViewAny:Member',
        'View:Member',
        'ViewAny:Subscription',
        'View:Subscription',
        'ViewAny:Plan',
        'View:Plan',
    ]);

    $this->actingAs($readOnlyUser);

    Livewire::test(ListUsers::class)
        ->assertTableActionHidden('inactive', $staffUser);

    Livewire::test(ListMembers::class)
        ->assertTableActionHidden('mark_as_inactive', $member);

    Livewire::test(ListSubscriptions::class)
        ->assertTableActionHidden('mark_expired', $subscription);

    Livewire::test(ListPlans::class)
        ->assertTableActionHidden('mark_as_inactive', $plan);

    expect($staffUser->refresh()->status)->toBe(Status::Active)
        ->and($member->refresh()->status)->toBe(Status::Active)
        ->and($subscription->refresh()->status)->toBe(Status::Ongoing)
        ->and($plan->refresh()->status)->toBe(Status::Active);

    $editor = grantPermissions(User::factory()->create(), [
        'ViewAny:Member',
        'Update:Member',
    ]);
    $this->actingAs($editor);

    Livewire::test(ListMembers::class)
        ->assertTableActionVisible('mark_as_inactive', $member)
        ->callTableAction('mark_as_inactive', $member)
        ->assertHasNoTableActionErrors();

    expect($member->refresh()->status)->toBe(Status::Inactive);
});

it('restricts role definitions and permission editing to super_admin while preserving read-only role access and guarded staff role assignment', function (): void {
    $superAdminRole = Role::findOrCreate('super_admin', 'web');
    $managerRole = Role::findOrCreate('manager', 'web');
    $trainerRole = Role::findOrCreate('trainer', 'web');

    $delegatedPermissions = [
        'ViewAny:Role',
        'View:Role',
        'Create:Role',
        'Update:Role',
        'Delete:Role',
        'Restore:Role',
        'ForceDelete:Role',
        'ForceDeleteAny:Role',
        'RestoreAny:Role',
        'Replicate:Role',
        'Reorder:Role',
        'ViewAny:User',
        'View:User',
        'Update:User',
    ];

    foreach ($delegatedPermissions as $permission) {
        $managerRole->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }

    $delegatedAdmin = User::factory()->create()->assignRole($managerRole);
    $staff = User::factory()->create([
        'country' => null,
        'state' => null,
        'city' => null,
    ]);
    $superAdmin = User::factory()->create()->assignRole($superAdminRole);

    // Read-only role access is preserved, while all role mutations are denied for non-super-admin.
    expect($delegatedAdmin->can('viewAny', Role::class))->toBeTrue()
        ->and($delegatedAdmin->can('view', $trainerRole))->toBeTrue()
        ->and($delegatedAdmin->can('create', Role::class))->toBeFalse()
        ->and($delegatedAdmin->can('update', $trainerRole))->toBeFalse()
        ->and($delegatedAdmin->can('delete', $trainerRole))->toBeFalse()
        ->and($delegatedAdmin->can('deleteAny', Role::class))->toBeFalse()
        ->and($delegatedAdmin->can('restore', $trainerRole))->toBeFalse()
        ->and($delegatedAdmin->can('forceDelete', $trainerRole))->toBeFalse()
        ->and($delegatedAdmin->can('replicate', $trainerRole))->toBeFalse()
        ->and($delegatedAdmin->can('reorder', Role::class))->toBeFalse();

    $this->actingAs($delegatedAdmin);

    $this->get(ListRoles::getUrl())->assertSuccessful();
    $this->get(ViewRole::getUrl(['record' => $trainerRole]))->assertSuccessful();
    $this->get(CreateRole::getUrl())->assertForbidden();
    $this->get(EditRole::getUrl(['record' => $trainerRole]))->assertForbidden();
    $this->get(EditRole::getUrl(['record' => $superAdminRole]))->assertForbidden();

    Livewire::test(ListRoles::class)
        ->assertActionHidden('create')
        ->assertTableActionHidden('edit', $trainerRole)
        ->assertTableActionHidden('delete', $trainerRole);

    // Guarded staff role assignment still works without permission to modify role definitions.
    Livewire::test(EditUser::class, ['record' => $staff->getRouteKey()])
        ->assertFormFieldVisible('role')
        ->fillForm(['role' => $managerRole->id])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($staff->refresh()->hasRole('manager'))->toBeTrue();

    // Super-admin retains full role definition management.
    $this->actingAs($superAdmin);
    $this->get(CreateRole::getUrl())->assertSuccessful();
    $this->get(EditRole::getUrl(['record' => $trainerRole]))->assertSuccessful();

    // Read-only role API endpoints remain accessible to authorized staff.
    Sanctum::actingAs($delegatedAdmin);
    $this->getJson('/api/v1/roles')->assertSuccessful();
    $this->getJson('/api/v1/permissions')->assertSuccessful();
});
