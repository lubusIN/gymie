@props(['page'])

<div
    x-data="{
        canScrollLeft: false,
        canScrollRight: false,
        resizeObserver: null,
        mutationObserver: null,
        init() {
            this.$nextTick(() => {
                this.updateScrollState();
                this.scrollActiveTabIntoView('auto');
            });

            if (typeof ResizeObserver !== 'undefined') {
                this.resizeObserver = new ResizeObserver(() => this.updateScrollState());
                this.resizeObserver.observe(this.$refs.scroller);
            }

            if (typeof MutationObserver !== 'undefined') {
                this.mutationObserver = new MutationObserver(() => {
                    this.$nextTick(() => this.updateScrollState());
                });
                this.mutationObserver.observe(this.$refs.scroller, {
                    childList: true,
                    subtree: true,
                    characterData: true,
                });
            }
        },
        destroy() {
            this.resizeObserver?.disconnect();
            this.mutationObserver?.disconnect();
        },
        updateScrollState() {
            const el = this.$refs.scroller;
            if (! el) {
                return;
            }

            const maxScroll = Math.max(0, el.scrollWidth - el.clientWidth);
            this.canScrollLeft = el.scrollLeft > 2;
            this.canScrollRight = (maxScroll - el.scrollLeft) > 2;
        },
        scrollTabs(direction) {
            const el = this.$refs.scroller;
            if (! el) {
                return;
            }

            const tabs = Array.from(el.querySelectorAll('.fi-tabs-item'));
            const maxScroll = Math.max(0, el.scrollWidth - el.clientWidth);

            if (tabs.length === 0) {
                const step = Math.max(140, Math.floor(el.clientWidth * 0.6));
                el.scrollBy({ left: direction * step, behavior: 'smooth' });
                return;
            }

            const currentLeft = el.scrollLeft;
            const currentRight = currentLeft + el.clientWidth;

            if (direction > 0) {
                const nextTab = tabs.find((tab) => (tab.offsetLeft + tab.offsetWidth) > (currentRight + 2));
                if (! nextTab) {
                    el.scrollTo({ left: maxScroll, behavior: 'smooth' });
                    return;
                }

                const target = Math.min(maxScroll, Math.max(currentLeft + 1, nextTab.offsetLeft));
                el.scrollTo({ left: (maxScroll - target) <= 4 ? maxScroll : target, behavior: 'smooth' });
                return;
            }

            const prevTab = [...tabs].reverse().find((tab) => tab.offsetLeft < (currentLeft - 2));
            if (! prevTab) {
                el.scrollTo({ left: 0, behavior: 'smooth' });
                return;
            }

            const target = Math.max(0, Math.min(currentLeft - 1, (prevTab.offsetLeft + prevTab.offsetWidth) - el.clientWidth));
            el.scrollTo({ left: target <= 4 ? 0 : target, behavior: 'smooth' });
        },
        scrollActiveTabIntoView(behavior = 'smooth') {
            const el = this.$refs.scroller;
            if (! el) {
                return;
            }

            const active = el.querySelector('.fi-active, [aria-selected=&quot;true&quot;]');
            if (active && typeof active.scrollIntoView === 'function') {
                active.scrollIntoView({ behavior, block: 'nearest', inline: 'nearest' });
            }
        },
    }"
    x-on:resize.window="updateScrollState()"
    x-on:livewire:navigated.window="updateScrollState(); scrollActiveTabIntoView('auto')"
    class="relative flex min-w-0 max-w-full flex-1 items-center"
    data-table-tabs>
    <button
        type="button"
        x-show="canScrollLeft"
        x-cloak
        x-on:click="scrollTabs(-1)"
        aria-label="{{ __('app.actions.previous') }}"
        class="mr-1 inline-flex size-7 shrink-0 items-center justify-center rounded-lg border border-gray-200 bg-white text-gray-500 shadow-xs transition hover:bg-gray-50 hover:text-gray-700 focus-visible:outline-2 focus-visible:outline-primary-600 dark:border-white/10 dark:bg-gray-900 dark:text-gray-400 dark:hover:bg-white/5 dark:hover:text-gray-200">
        <x-filament::icon icon="heroicon-m-chevron-left" class="size-4" />
    </button>

    <div
        x-ref="scroller"
        x-on:scroll.passive="updateScrollState()"
        x-on:focusin="if ($event.target?.closest('.fi-tabs-item')) { $event.target.closest('.fi-tabs-item').scrollIntoView({ block: 'nearest', inline: 'nearest' }); }"
        class="min-w-0 flex-1 overflow-x-auto scroll-smooth [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
        <x-filament::tabs class="min-w-max border-0 ring-0 shadow-none">
            @foreach ($page->getCachedTabs() as $tabKey => $tab)
                @php
                    $tabKey = (string) $tabKey;
                    $badge = $tab->getBadge();
                @endphp

                <x-filament::tabs.item
                    :active="(string) $page->activeTab === $tabKey"
                    :badge="$badge"
                    :badge-color="$tab->getBadgeColor($badge)"
                    :badge-tooltip="$tab->getBadgeTooltip($badge)"
                    :icon="$tab->getIcon()"
                    :icon-position="$tab->getIconPosition()"
                    class="shrink-0 whitespace-nowrap"
                    wire:click="selectTableTab('{{ $tabKey }}')"
                    x-on:click="$nextTick(() => scrollActiveTabIntoView('smooth'))"
                    wire:loading.attr="disabled"
                    wire:key="{{ $page->getId() }}.table-tab.{{ $tabKey }}">
                    {{ $tab->getLabel() }}
                </x-filament::tabs.item>
            @endforeach
        </x-filament::tabs>
    </div>

    <button
        type="button"
        x-show="canScrollRight"
        x-cloak
        x-on:click="scrollTabs(1)"
        aria-label="{{ __('app.actions.next') }}"
        class="ml-1 inline-flex size-7 shrink-0 items-center justify-center rounded-lg border border-gray-200 bg-white text-gray-500 shadow-xs transition hover:bg-gray-50 hover:text-gray-700 focus-visible:outline-2 focus-visible:outline-primary-600 dark:border-white/10 dark:bg-gray-900 dark:text-gray-400 dark:hover:bg-white/5 dark:hover:text-gray-200">
        <x-filament::icon icon="heroicon-m-chevron-right" class="size-4" />
    </button>
</div>
