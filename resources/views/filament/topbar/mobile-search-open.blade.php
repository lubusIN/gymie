@php
    $isRtl = __('filament-panels::layout.direction') === 'rtl';
    $backIcon = $isRtl
        ? \Filament\Support\Icons\Heroicon::OutlinedArrowRight
        : \Filament\Support\Icons\Heroicon::OutlinedArrowLeft;
@endphp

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

<x-filament::icon-button
    color="gray"
    :icon="$backIcon"
    icon-size="md"
    :label="__('app.actions.back')"
    :tooltip="__('app.actions.back')"
    x-data
    x-on:click="window.gymieCloseMobileSearch?.($el, true)"
    class="gymie-mobile-search-back-btn sm:hidden"
/>
