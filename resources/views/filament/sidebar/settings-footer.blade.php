@props(['active', 'icon', 'label', 'url'])

<div class="fi-sidebar-footer shrink-0" data-settings-sidebar-footer>
    <ul class="list-none">
        <x-filament-panels::sidebar.item
            :active="$active"
            :icon="$icon"
            :url="$url">
            {{ $label }}
        </x-filament-panels::sidebar.item>
    </ul>
</div>
