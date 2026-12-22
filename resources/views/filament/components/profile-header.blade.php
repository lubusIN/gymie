@php
    use Filament\Support\Facades\FilamentView;
    use Filament\View\PanelsRenderHook;

    $breadcrumbs = $this->getBreadcrumbs();
    $actions = $this->getCachedHeaderActions();
@endphp

<header class="fi-header fi-header-has-breadcrumbs fi-header-has-subheading flex-col items-stretch gap-2">
    @if ($breadcrumbs)
        <x-filament::breadcrumbs :breadcrumbs="$breadcrumbs" />
    @endif

    <div class="flex w-full flex-col gap-4 sm:flex-row sm:items-center sm:justify-between">
        <div class="flex min-w-0 items-center gap-4">
            @if ($avatarUrl !== null)
                <img
                    src="{{ $avatarUrl }}"
                    alt="{{ $name }}"
                    style="width: 80px; height: 80px;"
                    class="shrink-0 rounded-full object-cover ring-1 ring-gray-950/5 dark:ring-white/10"
                />
            @else
                <span
                    style="width: 80px; height: 80px;"
                    class="inline-flex shrink-0 items-center justify-center rounded-full bg-gray-100 text-xl font-medium text-gray-700 ring-1 ring-gray-950/5 dark:bg-white/10 dark:text-gray-200 dark:ring-white/10"
                >
                    {{ $initials }}
                </span>
            @endif

            <div class="flex min-w-0 flex-col gap-3">
                {{ FilamentView::renderHook(PanelsRenderHook::PAGE_HEADER_HEADING_BEFORE, scopes: $this->getRenderHookScopes()) }}

                <h1 class="fi-header-heading inline-flex flex-wrap items-center gap-3">
                    <span>{{ $name }}</span>
                    @if ($statusBadge)
                        {{ $statusBadge }}
                    @endif
                </h1>

                {{ FilamentView::renderHook(PanelsRenderHook::PAGE_HEADER_HEADING_AFTER, scopes: $this->getRenderHookScopes()) }}

                <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm font-normal text-gray-500 dark:text-gray-400">
                    @if (filled($badgeText ?? null))
                        <span class="inline-flex items-center rounded-full border border-gray-200 bg-gray-50/50 px-2.5 py-0.5 text-xs font-medium text-gray-600 dark:border-white/15 dark:bg-white/5 dark:text-gray-300">
                            {{ $badgeText }}
                        </span>
                    @endif

                    @if ($createdDate !== null)
                        <span class="inline-flex items-center gap-1.5">
                            <x-filament::icon icon="heroicon-o-calendar" class="size-4 shrink-0 text-gray-400 dark:text-gray-500" />
                            <span>{{ __('app.ui.created_at_date', ['date' => $createdDate]) }}</span>
                        </span>
                    @endif

                    @if ($modifiedDate !== null)
                        <span class="inline-flex items-center gap-1.5">
                            <x-filament::icon icon="heroicon-o-calendar" class="size-4 shrink-0 text-gray-400 dark:text-gray-500" />
                            <span>{{ __('app.ui.modified_at_date', ['date' => $modifiedDate]) }}</span>
                        </span>
                    @endif
                </div>
            </div>
        </div>

        @if ($actions)
            <div class="fi-header-actions-ctn shrink-0">
                {{ FilamentView::renderHook(PanelsRenderHook::PAGE_HEADER_ACTIONS_BEFORE, scopes: $this->getRenderHookScopes()) }}

                <x-filament::actions
                    :actions="$actions"
                    :alignment="$this->getHeaderActionsAlignment()"
                />

                {{ FilamentView::renderHook(PanelsRenderHook::PAGE_HEADER_ACTIONS_AFTER, scopes: $this->getRenderHookScopes()) }}
            </div>
        @endif
    </div>
</header>
