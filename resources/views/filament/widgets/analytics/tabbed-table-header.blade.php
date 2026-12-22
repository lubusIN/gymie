<div class="fi-ta-header gymie-memberships-widget-header flex flex-row flex-wrap items-center justify-between gap-2">
    <div>
        <h3 class="fi-ta-header-heading">
            {{ $title }}
        </h3>
    </div>

    <div class="fi-ta-actions fi-align-end fi-wrapped">
        <x-filament::button.group>
            @foreach ($tabs as $key => $label)
                <x-filament::button
                    size="sm"
                    :color="$activeTab === $key ? 'primary' : 'gray'"
                    :outlined="$activeTab !== $key"
                    wire:click="$set('activeTab', '{{ $key }}')"
                >
                    {{ $label }}
                </x-filament::button>
            @endforeach
        </x-filament::button.group>
    </div>
</div>
