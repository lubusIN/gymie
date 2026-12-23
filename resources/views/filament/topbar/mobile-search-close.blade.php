<div
    x-data="{
        closeMobileSearch(triggerEl = null, restoreFocus = false) {
            const topbar = (triggerEl ?? this.$el).closest('.fi-topbar');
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
    x-init="window.gymieCloseMobileSearch = (el, restoreFocus) => closeMobileSearch(el, restoreFocus)"
    x-on:keydown.escape.window="closeMobileSearch($el, true)"
    x-on:click.outside.window="
        const ctn = $el.closest('.fi-global-search-ctn');
        if (ctn && ! ctn.contains($event.target) && ! $event.target.closest('.gymie-mobile-search-open-btn')) {
            closeMobileSearch($el, false);
        }
    "
    class="hidden"
    aria-hidden="true"
></div>
