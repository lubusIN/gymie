<?php

declare(strict_types=1);

namespace App\Policies;

use Illuminate\Foundation\Auth\User as AuthUser;
use App\Models\StaffLeave;
use Illuminate\Auth\Access\HandlesAuthorization;

class StaffLeavePolicy
{
    use HandlesAuthorization;
    
    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:StaffLeave');
    }

    public function view(AuthUser $authUser, StaffLeave $staffLeave): bool
    {
        return $authUser->can('View:StaffLeave');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:StaffLeave');
    }

    public function update(AuthUser $authUser, StaffLeave $staffLeave): bool
    {
        return $authUser->can('Update:StaffLeave');
    }

    public function delete(AuthUser $authUser, StaffLeave $staffLeave): bool
    {
        return $authUser->can('Delete:StaffLeave');
    }

    public function restore(AuthUser $authUser, StaffLeave $staffLeave): bool
    {
        return $authUser->can('Restore:StaffLeave');
    }

    public function forceDelete(AuthUser $authUser, StaffLeave $staffLeave): bool
    {
        return $authUser->can('ForceDelete:StaffLeave');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:StaffLeave');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:StaffLeave');
    }

    public function replicate(AuthUser $authUser, StaffLeave $staffLeave): bool
    {
        return $authUser->can('Replicate:StaffLeave');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:StaffLeave');
    }

}