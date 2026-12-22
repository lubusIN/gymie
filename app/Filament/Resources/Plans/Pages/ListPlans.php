<?php

namespace App\Filament\Resources\Plans\Pages;

use App\Enums\Status;
use App\Filament\Pages\ListRecordsWithTableTabs;
use App\Filament\Resources\Plans\PlanResource;
use App\Models\Plan;
use App\Support\Filament\MembershipCatalogTabs;
use App\Support\Filament\TableUi;
use Filament\Actions\CreateAction;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Livewire\Attributes\On;

class ListPlans extends ListRecordsWithTableTabs
{
    protected static string $resource = PlanResource::class;

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                MembershipCatalogTabs::make(),
                ...parent::content($schema)->getComponents(withHidden: true),
            ]);
    }

    #[On('plans-changed')]
    public function resetCachedTabs(): void
    {
        unset($this->cachedTabs);
    }

    public function applyTableFilters(): void
    {
        $this->getTableFiltersForm()->validate();

        parent::applyTableFilters();
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'all';
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->modalWidth(Width::ExtraLarge)
                ->modalHeading(__('app.actions.new', ['resource' => PlanResource::getModelLabel()]))
                ->createAnother(false)
                ->visible(Plan::exists())
                ->after(fn () => $this->resetCachedTabs()),
        ];
    }

    public function getTitle(): string
    {
        return __('app.ui.plans_and_services');
    }

    public function getBreadcrumbs(): array
    {
        return [
            __('app.navigation.groups.memberships'),
            __('app.ui.plans_and_services'),
        ];
    }

    public function getTabs(): array
    {
        return TableUi::statusTabs(Plan::class, [Status::Active, Status::Inactive]);
    }
}
