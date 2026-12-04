<span class="gymie-setup-count">{{ __('app.setup.step_count', ['step' => 2]) }}</span>

<x-filament::button wire:click="finish" wire:target="finish" wire:loading.attr="disabled">
    {{ __('app.setup.finish') }}
</x-filament::button>
