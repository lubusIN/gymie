<?php

declare(strict_types=1);

namespace App\Policies;

use Illuminate\Foundation\Auth\User as AuthUser;
use App\Models\StaffActivity;
use Illuminate\Auth\Access\HandlesAuthorization;

class StaffActivityPolicy
{
    use HandlesAuthorization;
    
    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:StaffActivity');
    }

    public function view(AuthUser $authUser, StaffActivity $staffActivity): bool
    {
        return $authUser->can('View:StaffActivity');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:StaffActivity');
    }

    public function update(AuthUser $authUser, StaffActivity $staffActivity): bool
    {
        return $authUser->can('Update:StaffActivity');
    }

    public function delete(AuthUser $authUser, StaffActivity $staffActivity): bool
    {
        return $authUser->can('Delete:StaffActivity');
    }

    public function restore(AuthUser $authUser, StaffActivity $staffActivity): bool
    {
        return $authUser->can('Restore:StaffActivity');
    }

    public function forceDelete(AuthUser $authUser, StaffActivity $staffActivity): bool
    {
        return $authUser->can('ForceDelete:StaffActivity');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:StaffActivity');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:StaffActivity');
    }

    public function replicate(AuthUser $authUser, StaffActivity $staffActivity): bool
    {
        return $authUser->can('Replicate:StaffActivity');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:StaffActivity');
    }

}