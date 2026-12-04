<?php

declare(strict_types=1);

namespace App\Policies;

use Illuminate\Foundation\Auth\User as AuthUser;
use App\Models\CommunicationDelivery;
use Illuminate\Auth\Access\HandlesAuthorization;

class CommunicationDeliveryPolicy
{
    use HandlesAuthorization;
    
    public function viewAny(AuthUser $authUser): bool
    {
        return $authUser->can('ViewAny:CommunicationDelivery');
    }

    public function view(AuthUser $authUser, CommunicationDelivery $communicationDelivery): bool
    {
        return $authUser->can('View:CommunicationDelivery');
    }

    public function create(AuthUser $authUser): bool
    {
        return $authUser->can('Create:CommunicationDelivery');
    }

    public function update(AuthUser $authUser, CommunicationDelivery $communicationDelivery): bool
    {
        return $authUser->can('Update:CommunicationDelivery');
    }

    public function delete(AuthUser $authUser, CommunicationDelivery $communicationDelivery): bool
    {
        return $authUser->can('Delete:CommunicationDelivery');
    }

    public function restore(AuthUser $authUser, CommunicationDelivery $communicationDelivery): bool
    {
        return $authUser->can('Restore:CommunicationDelivery');
    }

    public function forceDelete(AuthUser $authUser, CommunicationDelivery $communicationDelivery): bool
    {
        return $authUser->can('ForceDelete:CommunicationDelivery');
    }

    public function forceDeleteAny(AuthUser $authUser): bool
    {
        return $authUser->can('ForceDeleteAny:CommunicationDelivery');
    }

    public function restoreAny(AuthUser $authUser): bool
    {
        return $authUser->can('RestoreAny:CommunicationDelivery');
    }

    public function replicate(AuthUser $authUser, CommunicationDelivery $communicationDelivery): bool
    {
        return $authUser->can('Replicate:CommunicationDelivery');
    }

    public function reorder(AuthUser $authUser): bool
    {
        return $authUser->can('Reorder:CommunicationDelivery');
    }

}