<?php

namespace App\Support\Filament;

use App\Filament\Resources\Plans\PlanResource;
use App\Filament\Resources\Services\ServiceResource;
use Filament\Schemas\Components\View as ViewComponent;

final class MembershipCatalogTabs
{
    private function __construct() {}

    public static function make(): ViewComponent
    {
        return ViewComponent::make('filament.components.plans-services-tabs')
            ->visible(fn (): bool => PlanResource::canViewAny() && ServiceResource::canViewAny());
    }
}
