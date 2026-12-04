<div class="gymie-workspace-setup flex flex-col gap-6">
    <header class="flex flex-col items-center gap-4 text-center">
        @include('filament.auth.logo')

        <div class="gymie-setup-intro-business">
            <h1 class="fi-simple-header-heading">{{ __('app.setup.welcome') }}</h1>
            <p class="fi-simple-header-subheading">{{ __('app.setup.welcome_description') }}</p>
        </div>

        <div class="gymie-setup-intro-preferences">
            <h1 class="fi-simple-header-heading">{{ __('app.setup.almost_ready') }}</h1>
            <p class="fi-simple-header-subheading">{{ __('app.setup.almost_ready_description') }}</p>
        </div>
    </header>

    <div>
        @error('setup')
            <p role="alert" class="mb-4 text-sm text-danger-600 dark:text-danger-400">{{ $message }}</p>
        @enderror

        {{ $this->form }}
    </div>
</div>
