@php
/** @var \Filament\Pages\Page $page */
/** @var \Filament\Schemas\Schema $dateRangeForm */

$heading = $page->getHeading();
$breadcrumbs = filament()->hasBreadcrumbs() ? $page->getBreadcrumbs() : [];
$subheading = $page->getSubheading();
$period = (string) ($page->filters['period'] ?? '7days');
$actions = $page->getCachedHeaderActions();
$actionsAlignment = $page->getHeaderActionsAlignment();
$actionsBeforeForm = (bool) ($actionsBeforeForm ?? false);
$twoRowMobileHeader = (bool) ($twoRowMobileHeader ?? false);
$headerClass = $headerClass ?? null;

$beforeActions = \Filament\Support\Facades\FilamentView::renderHook(
\Filament\View\PanelsRenderHook::PAGE_HEADER_ACTIONS_BEFORE,
scopes: $page->getRenderHookScopes(),
);
$afterActions = \Filament\Support\Facades\FilamentView::renderHook(
\Filament\View\PanelsRenderHook::PAGE_HEADER_ACTIONS_AFTER,
scopes: $page->getRenderHookScopes(),
);
@endphp

<header @class(['fi-header', 'gymie-date-range-header' => $twoRowMobileHeader, $headerClass => filled($headerClass), 'fi-header-has-breadcrumbs'=> $breadcrumbs])>
    <div class="gymie-date-range-header-title">
        @if ($breadcrumbs)
        <x-filament::breadcrumbs :breadcrumbs="$breadcrumbs" />
        @endif

        @if (filled($heading))
        <h1 class="fi-header-heading">
            {{ $heading }}
        </h1>
        @endif

        @if (filled($subheading))
        <p class="fi-header-subheading">
            {{ $subheading }}
        </p>
        @endif
    </div>

    <div class="fi-header-actions-ctn flex-wrap" wire:init="ensureDefaultFilters">
        {{ $beforeActions }}

        @if ($actionsBeforeForm && $actions)
        <div class="gymie-date-range-actions">
            <x-filament::actions
                :actions="$actions"
                :alignment="$actionsAlignment" />
        </div>
        @endif

        <div class="gymie-date-range-controls flex flex-wrap items-center justify-end gap-2">
            {{ $dateRangeForm }}

            @if ($period === 'custom')
            <div class="gymie-date-range-apply">
                <x-filament::button color="gray" outlined size="sm" wire:click="applyCustomRangeFromFilters">
                    {{ __('app.dashboard.actions.apply') }}
                </x-filament::button>
            </div>
            @endif
        </div>

        @if (! $actionsBeforeForm && $actions)
        <div class="gymie-date-range-actions">
            <x-filament::actions
                :actions="$actions"
                :alignment="$actionsAlignment" />
        </div>
        @endif

        {{ $afterActions }}
    </div>
</header>