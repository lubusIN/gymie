<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\CommunicationTemplate;
use Illuminate\Auth\Access\HandlesAuthorization;
use Illuminate\Foundation\Auth\User as AuthUser;

class CommunicationTemplatePolicy
{
    use HandlesAuthorization;

    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:CommunicationTemplate');
    }

    public function view(AuthUser $authUser, CommunicationTemplate $communicationTemplate): bool
    {
        return $authUser->can('View:CommunicationTemplate');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:CommunicationTemplate');
    }

    public function update(AuthUser $authUser, CommunicationTemplate $communicationTemplate): bool
    {
        return $authUser->can('Update:CommunicationTemplate');
    }

    public function delete(AuthUser $authUser, CommunicationTemplate $communicationTemplate): bool
    {
        return $communicationTemplate->canBeDeleted()
            && $authUser->can('Delete:CommunicationTemplate');
    }

    public function restore(AuthUser $authUser, CommunicationTemplate $communicationTemplate): bool
    {
        return $authUser->can('Restore:CommunicationTemplate');
    }

    public function forceDelete(AuthUser $authUser, CommunicationTemplate $communicationTemplate): bool
    {
        return $communicationTemplate->canBeDeleted()
            && $authUser->can('ForceDelete:CommunicationTemplate');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:CommunicationTemplate');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:CommunicationTemplate');
    }

    public function replicate(AuthUser $authUser, CommunicationTemplate $communicationTemplate): bool
    {
        return $authUser->can('Replicate:CommunicationTemplate');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:CommunicationTemplate');
    }
}
