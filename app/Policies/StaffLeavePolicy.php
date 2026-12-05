<?php

declare(strict_types=1);

namespace App\Policies;

use App\Enums\Status;
use App\Models\StaffLeave;
use App\Models\User;
use Illuminate\Auth\Access\HandlesAuthorization;

class StaffLeavePolicy
{
    use HandlesAuthorization;

    public function viewAny(User $user): bool
    {
        return $user->status === Status::Active;
    }

    public function view(User $user, StaffLeave $staffLeave): bool
    {
        return $staffLeave->staff_id === $user->getKey() || $user->can('View:StaffLeave');
    }

    public function create(User $user): bool
    {
        return $user->status === Status::Active;
    }

    public function update(User $user, StaffLeave $staffLeave): bool
    {
        return $staffLeave->isPending()
            && ($staffLeave->staff_id === $user->getKey() || $user->can('Update:StaffLeave'));
    }

    public function delete(User $user, StaffLeave $staffLeave): bool
    {
        return $staffLeave->isPending()
            && ($staffLeave->staff_id === $user->getKey() || $user->can('Delete:StaffLeave'));
    }

    public function restore(User $user, StaffLeave $staffLeave): bool
    {
        return false;
    }

    public function forceDelete(User $user, StaffLeave $staffLeave): bool
    {
        return false;
    }

    public function review(User $user, StaffLeave $staffLeave): bool
    {
        return $staffLeave->canBeReviewedBy($user) && $user->can('Update:StaffLeave');
    }

    public function cancel(User $user, StaffLeave $staffLeave): bool
    {
        return $staffLeave->canBeCancelledBy($user)
            && ($staffLeave->isPending() || $user->can('Update:StaffLeave'));
    }
}
