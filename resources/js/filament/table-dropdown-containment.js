(() => {
    const MOBILE_BREAKPOINT = 640;
    const BOTTOM_CLEARANCE = 16;

    const getTargetPanels = () =>
        Array.from(document.querySelectorAll('.fi-ta-header-toolbar .fi-dropdown-panel')).filter(
            (panel) => panel.querySelector('.fi-ta-filters, .fi-ta-col-manager') !== null,
        );

    const updatePanelContainment = (panel) => {
        if (window.innerWidth >= MOBILE_BREAKPOINT || panel.offsetParent === null) {
            panel.style.maxHeight = '';
            return;
        }

        const rect = panel.getBoundingClientRect();
        if (rect.height === 0 && rect.width === 0) {
            return;
        }

        const available = Math.max(180, Math.floor(window.innerHeight - rect.top - BOTTOM_CLEARANCE));
        panel.style.maxHeight = `${available}px`;
    };

    const syncAllPanels = () => {
        window.requestAnimationFrame(() => {
            getTargetPanels().forEach(updatePanelContainment);
        });
    };

    const observer = new MutationObserver((mutations) => {
        for (const mutation of mutations) {
            if (
                mutation.target instanceof HTMLElement &&
                mutation.target.matches('.fi-ta-header-toolbar .fi-dropdown-panel')
            ) {
                syncAllPanels();
                return;
            }
        }
    });

    const attachObserver = () => {
        observer.disconnect();
        const toolbars = document.querySelectorAll('.fi-ta-header-toolbar');
        toolbars.forEach((toolbar) => {
            observer.observe(toolbar, {
                attributes: true,
                attributeFilter: ['style', 'class'],
                subtree: true,
            });
        });
        syncAllPanels();
    };

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', attachObserver);
    } else {
        attachObserver();
    }

    document.addEventListener('livewire:navigated', attachObserver);
    document.addEventListener('livewire:initialized', () => {
        attachObserver();
        if (window.Livewire?.hook) {
            window.Livewire.hook('morphed', () => attachObserver());
        }
    });

    window.addEventListener('resize', syncAllPanels, { passive: true });
})();
