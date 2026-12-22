<?php

namespace App\Filament\Resources\Subscriptions\Pages;

use App\Enums\Status;
use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Models\Member;
use Filament\Resources\Pages\CreateRecord;

class CreateSubscription extends CreateRecord
{
    protected static string $resource = SubscriptionResource::class;

    protected function fillForm(): void
    {
        parent::fillForm();

        $memberId = request()->query('member');

        if (! is_numeric($memberId)) {
            return;
        }

        $member = MemberResource::getEloquentQuery()
            ->whereKey((int) $memberId)
            ->where('status', Status::Active->value)
            ->first();

        if ($member instanceof Member) {
            $this->data['member_id'] = $member->id;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        unset($data['submission_key']);

        return $data;
    }

    public function getTitle(): string
    {
        return __('app.actions.new', ['resource' => SubscriptionResource::getModelLabel()]);
    }

    public function getBreadcrumbs(): array
    {
        return [
            __('app.navigation.groups.memberships'),
            SubscriptionResource::getUrl('index') => SubscriptionResource::getNavigationLabel(),
        ];
    }
}
