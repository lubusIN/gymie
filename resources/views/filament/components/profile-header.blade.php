@php
    use Filament\Support\Facades\FilamentView;
    use Filament\View\PanelsRenderHook;

    $breadcrumbs = $this->getBreadcrumbs();
    $actions = $this->getCachedHeaderActions();
@endphp

<header class="gymie-profile-header fi-header fi-header-has-breadcrumbs fi-header-has-subheading flex-col items-stretch gap-2">
    @include('filament.components.mobile-parent-link', ['page' => $this])

    @if ($breadcrumbs)
        <x-filament::breadcrumbs :breadcrumbs="$breadcrumbs" />
    @endif

    <div class="flex w-full flex-col gap-3 sm:flex-row sm:items-center sm:justify-between sm:gap-4">
        <div class="flex min-w-0 items-start gap-3 sm:items-center sm:gap-4">
            @if ($showAvatar ?? true)
                @if ($avatarUrl !== null)
                    <img
                        src="{{ $avatarUrl }}"
                        alt="{{ $name }}"
                        class="size-12 shrink-0 rounded-full object-cover ring-1 ring-gray-950/5 sm:size-20 dark:ring-white/10"
                    />
                @else
                    <span
                        class="inline-flex size-12 shrink-0 items-center justify-center rounded-full bg-gray-100 text-sm font-medium text-gray-700 ring-1 ring-gray-950/5 sm:size-20 sm:text-xl dark:bg-white/10 dark:text-gray-200 dark:ring-white/10"
                    >
                        {{ $initials }}
                    </span>
                @endif
            @endif

            <div class="flex min-w-0 flex-1 flex-col gap-1.5 sm:gap-3">
                {{ FilamentView::renderHook(PanelsRenderHook::PAGE_HEADER_HEADING_BEFORE, scopes: $this->getRenderHookScopes()) }}

                <h1 class="gymie-profile-heading fi-header-heading inline-flex flex-wrap items-center gap-3">
                    <span class="break-words">{{ $name }}</span>
                    @if ($statusBadge)
                        <span class="hidden sm:inline-flex">
                            {{ $statusBadge }}
                        </span>
                    @endif
                </h1>

                @if (filled($badgeText ?? null) || $statusBadge)
                    <div class="flex flex-wrap items-center gap-2 sm:hidden">
                        @if (filled($badgeText ?? null))
                            <span class="inline-flex items-center rounded-full border border-gray-200 bg-gray-50/50 px-2.5 py-0.5 text-xs font-medium text-gray-600 dark:border-white/15 dark:bg-white/5 dark:text-gray-300">
                                {{ $badgeText }}
                            </span>
                        @endif

                        @if ($statusBadge)
                            <span class="gymie-mobile-status-badge inline-flex">
                                {{ $statusBadge }}
                            </span>
                        @endif
                    </div>
                @endif

                {{ FilamentView::renderHook(PanelsRenderHook::PAGE_HEADER_HEADING_AFTER, scopes: $this->getRenderHookScopes()) }}

                <div class="hidden flex-wrap items-center gap-x-4 gap-y-1 text-sm font-normal text-gray-500 sm:flex dark:text-gray-400">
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

                    @foreach ($extraMetadata ?? [] as $item)
                        <span class="inline-flex items-center gap-1.5" @if (filled($item['tooltip'] ?? null)) title="{{ $item['tooltip'] }}" @endif>
                            <x-filament::icon icon="heroicon-o-calendar" class="size-4 shrink-0 text-gray-400 dark:text-gray-500" />
                            <span>{{ $item['label'] }}</span>
                        </span>
                    @endforeach
                </div>
            </div>
        </div>

        @if ($createdDate !== null || $modifiedDate !== null || filled($extraMetadata ?? []))
            <div class="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm font-normal text-gray-500 sm:hidden dark:text-gray-400">
                @if ($createdDate !== null)
                    <span class="inline-flex items-center gap-1.5 whitespace-nowrap">
                        <x-filament::icon icon="heroicon-o-calendar" class="size-4 shrink-0 text-gray-400 dark:text-gray-500" />
                        <span>{{ __('app.ui.created_at_date', ['date' => $createdDate]) }}</span>
                    </span>
                @endif

                @if ($modifiedDate !== null)
                    <span class="inline-flex items-center gap-1.5 whitespace-nowrap">
                        <x-filament::icon icon="heroicon-o-calendar" class="size-4 shrink-0 text-gray-400 dark:text-gray-500" />
                        <span>{{ __('app.ui.modified_at_date', ['date' => $modifiedDate]) }}</span>
                    </span>
                @endif

                @foreach ($extraMetadata ?? [] as $item)
                    <span class="inline-flex items-center gap-1.5 whitespace-nowrap" @if (filled($item['tooltip'] ?? null)) title="{{ $item['tooltip'] }}" @endif>
                        <x-filament::icon icon="heroicon-o-calendar" class="size-4 shrink-0 text-gray-400 dark:text-gray-500" />
                        <span>{{ $item['label'] }}</span>
                    </span>
                @endforeach
            </div>
        @endif

        @if ($actions)
            <div class="fi-header-actions-ctn w-full shrink-0 sm:w-auto">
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
