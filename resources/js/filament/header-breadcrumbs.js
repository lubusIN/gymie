(() => {
    const syncHeaderBreadcrumbs = () => {
        const target = document.getElementById('gymie-header-breadcrumbs');
        if (!target) {
            return;
        }

        const source = document.querySelector('.fi-main .fi-header .fi-breadcrumbs');
        if (!source) {
            target.replaceChildren();
            return;
        }

        const clone = source.cloneNode(true);
        target.replaceChildren(clone);
    };

    window.gymieSyncHeaderBreadcrumbs = syncHeaderBreadcrumbs;

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', syncHeaderBreadcrumbs);
    } else {
        syncHeaderBreadcrumbs();
    }

    document.addEventListener('livewire:navigated', syncHeaderBreadcrumbs);
    document.addEventListener('livewire:initialized', () => {
        syncHeaderBreadcrumbs();

        if (window.Livewire?.hook) {
            window.Livewire.hook('morphed', () => syncHeaderBreadcrumbs());
        }
    });
})();
