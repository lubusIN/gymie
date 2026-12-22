<?php

namespace App\Filament\Resources\CommunicationDeliveries\Pages;

use App\Enums\CommunicationDeliveryStatus;
use App\Filament\Pages\ListRecordsWithTableTabs;
use App\Filament\Resources\CommunicationDeliveries\CommunicationDeliveryResource;
use App\Models\CommunicationDelivery;
use App\Support\Filament\TableUi;

class ListCommunicationDeliveries extends ListRecordsWithTableTabs
{
    protected static string $resource = CommunicationDeliveryResource::class;

    public function getTitle(): string
    {
        return CommunicationDeliveryResource::getPluralModelLabel();
    }

    public function getTabs(): array
    {
        return TableUi::statusTabs(
            CommunicationDelivery::class,
            CommunicationDeliveryStatus::cases(),
        );
    }

    public function getBreadcrumbs(): array
    {
        return [
            __('app.navigation.groups.communication'),
            CommunicationDeliveryResource::getNavigationLabel(),
        ];
    }
}
