@php
    use App\Filament\Resources\Plans\PlanResource;
    use App\Filament\Resources\Services\ServiceResource;
@endphp

<div class="gymie-enquiry-tabs">
    <x-filament::tabs :contained="false" :label="PlanResource::getNavigationLabel()">
        <x-filament::tabs.item
            :active="request()->routeIs('filament.admin.resources.plans.*')"
            :href="PlanResource::getUrl('index')"
            tag="a"
            wire:navigate
        >
            {{ PlanResource::getNavigationLabel() }}
        </x-filament::tabs.item>

        <x-filament::tabs.item
            :active="request()->routeIs('filament.admin.resources.services.*')"
            :href="ServiceResource::getUrl('index')"
            tag="a"
            wire:navigate
        >
            {{ ServiceResource::getNavigationLabel() }}
        </x-filament::tabs.item>
    </x-filament::tabs>
</div>
