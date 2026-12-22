@php
/** @var string $url */
/** @var string $label */
@endphp

<div class="mt-auto flex items-center justify-center border-t border-gray-200 px-4 py-3 dark:border-white/10">
    <a
        href="{{ $url }}"
        class="inline-flex items-center gap-1.5 text-sm font-medium text-primary-600 transition hover:text-primary-500 dark:text-primary-400 dark:hover:text-primary-300"
    >
        <span>{{ $label }}</span>
        <x-filament::icon icon="heroicon-o-arrow-right" class="size-4 rtl:rotate-180" />
    </a>
</div>
