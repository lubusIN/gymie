<?php

namespace App\Filament\Resources\Services\Pages;

use App\Filament\Resources\Services\ServiceResource;
use App\Models\Service;
use App\Support\Filament\MembershipCatalogTabs;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;

class ListServices extends ListRecords
{
    protected static string $resource = ServiceResource::class;

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                MembershipCatalogTabs::make(),
                ...parent::content($schema)->getComponents(withHidden: true),
            ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->modalHeading(__('app.actions.new', ['resource' => ServiceResource::getModelLabel()]))
                ->modalWidth(Width::Small)
                ->createAnother(false)
                ->visible(Service::exists()),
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
}
