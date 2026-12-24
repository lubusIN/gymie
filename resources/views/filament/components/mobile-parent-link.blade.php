@php
    use App\Support\Filament\MobileParentLink;

    $link = isset($page) && is_object($page) ? MobileParentLink::resolve($page) : null;
@endphp

@if ($link !== null)
    <div class="sm:hidden">
        <a
            href="{{ $link['url'] }}"
            wire:navigate
            class="inline-flex min-h-9 items-center gap-1.5 text-sm font-medium text-gray-600 transition hover:text-gray-900 dark:text-gray-400 dark:hover:text-white"
        >
            <x-filament::icon icon="heroicon-o-chevron-left" class="size-4 shrink-0 rtl:rotate-180" />
            <span>{{ $link['label'] }}</span>
        </a>
    </div>
@endif
