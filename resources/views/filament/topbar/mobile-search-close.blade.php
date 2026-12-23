<div
    x-data="{
        closeMobileSearch(restoreFocus = false) {
            const topbar = this.$el.closest('.fi-topbar');
            if (! topbar?.classList.contains('gymie-mobile-search-open')) {
                return;
            }
            const input = topbar.querySelector('.fi-global-search-field input');
            if (input && input.value !== '') {
                input.value = '';
                input.dispatchEvent(new Event('input', { bubbles: true }));
            }
            topbar.classList.remove('gymie-mobile-search-open');
            if (restoreFocus) {
                this.$nextTick(() => topbar.querySelector('.gymie-mobile-search-open-btn')?.focus());
            }
        }
    }"
    x-on:keydown.escape.window="closeMobileSearch(true)"
    x-on:click.outside.window="
        const ctn = $el.closest('.fi-global-search-ctn');
        if (ctn && ! ctn.contains($event.target) && ! $event.target.closest('.gymie-mobile-search-open-btn')) {
            closeMobileSearch(false);
        }
    "
    class="gymie-mobile-search-close-ctn sm:hidden"
>
    <x-filament::icon-button
        color="gray"
        :icon="\Filament\Support\Icons\Heroicon::OutlinedXMark"
        icon-size="md"
        :label="__('filament::components/modal.actions.close.label')"
        :tooltip="__('filament::components/modal.actions.close.label')"
        x-on:click="closeMobileSearch(true)"
        class="gymie-mobile-search-close-btn"
    />
</div>
