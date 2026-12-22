<?php

namespace App\Filament\Resources\Subscriptions\Pages;

use App\Enums\Status;
use App\Filament\Pages\ListRecordsWithTableTabs;
use App\Filament\Resources\Subscriptions\Schemas\SubscriptionForm;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Models\Subscription;
use App\Support\Filament\TableUi;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Actions\EditAction;
use Livewire\Attributes\On;

class ListSubscriptions extends ListRecordsWithTableTabs
{
    protected static string $resource = SubscriptionResource::class;

    #[On('subscriptions-changed')]
    public function resetCachedTabs(): void
    {
        unset($this->cachedTabs);
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'all';
    }

    public function getDefaultActionUrl(Action $action): ?string
    {
        if ($action instanceof EditAction) {
            return null;
        }

        return parent::getDefaultActionUrl($action);
    }

    public function applyTableFilters(): void
    {
        $this->getTableFiltersForm()->validate();

        parent::applyTableFilters();
    }

    protected function getHeaderActions(): array
    {
        return [
            SubscriptionForm::configureCreateAction(CreateAction::make())
                ->visible(Subscription::exists())
                ->after(fn () => $this->resetCachedTabs()),
        ];
    }

    public function getTabs(): array
    {
        return TableUi::statusTabs(Subscription::class, [
            Status::Upcoming,
            Status::Ongoing,
            Status::Expiring,
            Status::Expired,
            Status::Renewed,
        ]);
    }

    public function getBreadcrumbs(): array
    {
        return [
            __('app.navigation.groups.memberships'),
            SubscriptionResource::getUrl('index') => SubscriptionResource::getNavigationLabel(),
        ];
    }
}
