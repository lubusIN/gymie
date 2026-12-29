<?php

namespace App\Policies;

use App\Models\User;
use App\Support\RoleAssignmentGuard;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class UserPolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:User');
    }

    public function view(AuthUser $authUser, User $user): bool
    {
        return $authUser->can('View:User');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:User');
    }

    public function update(AuthUser $authUser, User $user): bool
    {
        return $authUser->can('Update:User') && $this->canManageTargetUser($authUser, $user);
    }

    public function delete(AuthUser $authUser, User $user): bool
    {
        return $authUser->can('Delete:User') && $this->canManageTargetUser($authUser, $user);
    }

    public function restore(AuthUser $authUser, User $user): bool
    {
        return $authUser->can('Restore:User') && $this->canManageTargetUser($authUser, $user);
    }

    public function forceDelete(AuthUser $authUser, User $user): bool
    {
        return $authUser->can('ForceDelete:User') && $this->canManageTargetUser($authUser, $user);
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:User');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:User');
    }

    public function replicate(AuthUser $authUser, User $user): bool
    {
        return $authUser->can('Replicate:User') && $this->canManageTargetUser($authUser, $user);
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:User');
    }

    private function canManageTargetUser(AuthUser $authUser, User $user): bool
    {
        return ! RoleAssignmentGuard::isSuperAdmin($user) || RoleAssignmentGuard::isSuperAdmin($authUser);
    }
}
