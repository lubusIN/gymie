<x-filament::icon-button
    color="gray"
    :icon="\Filament\Support\Icons\Heroicon::OutlinedMagnifyingGlass"
    icon-size="md"
    :label="__('filament-panels::global-search.field.label')"
    :tooltip="__('filament-panels::global-search.field.label')"
    x-data
    x-on:click="
        const topbar = $el.closest('.fi-topbar');
        topbar?.classList.add('gymie-mobile-search-open');
        $nextTick(() => topbar?.querySelector('.fi-global-search-field input')?.focus());
    "
    class="gymie-mobile-search-open-btn sm:hidden"
/>
