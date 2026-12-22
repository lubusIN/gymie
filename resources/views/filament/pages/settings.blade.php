<x-filament-panels::page>
    <form wire:submit="save" class="gymie-settings-form space-y-6">
        {{ $this->form }}
        @if (static::canUpdate())
            <div
                x-data="filamentActionsSchemaComponent()"
                x-intersect:enter.half="disableSticky"
                x-intersect:leave="enableSticky"
                x-bind:class="{ 'fi-sticky': isSticky }"
                class="fi-sc-actions"
            >
                <div
                    x-bind:style="isSticky ? `width: ${width}px;` : ''"
                    class="fi-ac fi-align-end"
                >
                    <x-filament::button type="submit" form="save">
                        {{ __('app.settings.actions.save_settings') }}
                    </x-filament::button>
                    <span
                        wire:dirty
                        wire:target="data"
                        class="text-sm text-warning-600 dark:text-warning-400">
                        {{ __('app.settings.hints.unsaved_changes') }}
                    </span>
                </div>
            </div>
        @endif
    </form>
</x-filament-panels::page>
