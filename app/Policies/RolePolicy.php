<?php

declare(strict_types=1);

namespace App\Policies;

use App\Support\RoleAssignmentGuard;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;
use Spatie\Permission\Models\Role;

class RolePolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:Role');
    }

    public function view(AuthUser $authUser, Role $role): bool
    {
        return $authUser->can('View:Role');
    }

    public function create(AuthUser $authUser): bool
    {
        return RoleAssignmentGuard::isSuperAdmin($authUser);
    }

    public function update(AuthUser $authUser, Role $role): bool
    {
        return RoleAssignmentGuard::isSuperAdmin($authUser);
    }

    public function delete(AuthUser $authUser, Role $role): bool
    {
        return RoleAssignmentGuard::isSuperAdmin($authUser);
    }

    public function deleteAny(AuthUser $authUser): bool
    {
        return RoleAssignmentGuard::isSuperAdmin($authUser);
    }

    public function restore(AuthUser $authUser, Role $role): bool
    {
        return RoleAssignmentGuard::isSuperAdmin($authUser);
    }

    public function forceDelete(AuthUser $authUser, Role $role): bool
    {
        return RoleAssignmentGuard::isSuperAdmin($authUser);
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return RoleAssignmentGuard::isSuperAdmin($authUser);
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return RoleAssignmentGuard::isSuperAdmin($authUser);
    }

    public function replicate(AuthUser $authUser, Role $role): bool
    {
        return RoleAssignmentGuard::isSuperAdmin($authUser);
    }

    public function reorder(AuthUser $authUser): bool
    {
        return RoleAssignmentGuard::isSuperAdmin($authUser);
    }
}
