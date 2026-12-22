@php
/** @var string $heading */
/** @var int $totalActiveSubscriptions */
/** @var string $labelReserve */
/** @var string|null $viewPlansUrl */
/** @var \Illuminate\Support\Collection<int, array{name: string, formatted_price: string, count: int, share_percent: float, width_percent: float, is_top: bool}> $plans */
/** @var list<array{value: int, position: float}> $ticks */
@endphp

<x-filament-widgets::widget class="h-full">
    <x-filament::section :heading="$heading" class="fi-wi-chart gymie-popular-plans-section h-full">
        <x-slot name="afterHeader">
            <span class="text-sm font-medium tabular-nums text-gray-500 dark:text-gray-400">
                {{ __('app.widgets.active_subscriptions_summary', ['count' => $totalActiveSubscriptions]) }}
            </span>
        </x-slot>

        @if ($plans->isEmpty())
            <div class="flex min-h-32 items-center justify-center text-sm text-gray-500 dark:text-gray-400">
                {{ __('app.widgets.no_active_subscriptions') }}
            </div>
        @else
            <div x-ref="chartArea" style="padding-inline-end: {{ $labelReserve }};">
                <div class="relative">
                    <div class="pointer-events-none absolute inset-0" aria-hidden="true">
                        @foreach ($ticks as $tick)
                            <div
                                class="absolute inset-y-0 border-s border-dashed border-gray-200 dark:border-white/10"
                                style="inset-inline-start: {{ $tick['position'] }}%;"></div>
                        @endforeach
                    </div>

                    <div class="relative z-10 flex flex-col gap-5">
                        @foreach ($plans as $plan)
                            <div
                                x-ref="row"
                                x-data="{
                                    open: false,
                                    placement: '{{ $plan['width_percent'] >= 18 ? 'inside' : 'outside' }}',
                                    tooltipX: 0,
                                    tooltipY: 0,
                                    observer: null,
                                    showTooltip() {
                                        this.open = true;
                                        this.$nextTick(() => this.positionTooltip());
                                    },
                                    hideTooltip() {
                                        this.open = false;
                                    },
                                    positionTooltip() {
                                        const row = this.$refs.row;
                                        const bar = this.$refs.bar;
                                        const tooltip = this.$refs.tooltip;
                                        const chartArea = this.$refs.chartArea;

                                        if (! row || ! bar || ! tooltip || ! chartArea) {
                                            return;
                                        }

                                        const rowRect = row.getBoundingClientRect();
                                        const barRect = bar.getBoundingClientRect();
                                        const tooltipRect = tooltip.getBoundingClientRect();
                                        const boundsEl = chartArea.closest('.fi-section-content') ?? chartArea;
                                        const boundsRect = boundsEl.getBoundingClientRect();

                                        const minLeft = Math.max(8, boundsRect.left);
                                        const maxLeft = Math.min(window.innerWidth - 8, boundsRect.right) - tooltipRect.width;
                                        const idealLeft = barRect.left + (barRect.width / 2) - (tooltipRect.width / 2);
                                        const clampedLeft = maxLeft >= minLeft
                                            ? Math.min(Math.max(idealLeft, minLeft), maxLeft)
                                            : minLeft;

                                        const gap = 8;
                                        const aboveTop = barRect.top - gap - tooltipRect.height;
                                        const belowTop = barRect.bottom + gap;
                                        const minTop = Math.max(8, boundsRect.top);
                                        const targetTop = aboveTop >= minTop
                                            ? aboveTop
                                            : (belowTop + tooltipRect.height <= window.innerHeight - 8 ? belowTop : Math.max(8, aboveTop));

                                        this.tooltipX = Math.round(clampedLeft - rowRect.left);
                                        this.tooltipY = Math.round(targetTop - rowRect.top);
                                    },
                                    updatePlacement() {
                                        const chartArea = this.$refs.chartArea;
                                        const bar = this.$refs.bar;
                                        const pctMeasure = this.$refs.pctMeasure;
                                        const price = this.$refs.price;

                                        if (! chartArea || ! bar || ! pctMeasure || ! price) {
                                            return;
                                        }

                                        const barWidth = bar.getBoundingClientRect().width;
                                        const pctWidth = pctMeasure.getBoundingClientRect().width;
                                        const priceWidth = price.getBoundingClientRect().width;
                                        const totalWidth = chartArea.getBoundingClientRect().width;

                                        if (barWidth >= pctWidth + 16) {
                                            this.placement = 'inside';
                                        } else {
                                            const availableRight = totalWidth - barWidth - 8;
                                            this.placement = availableRight >= pctWidth + 8 + priceWidth ? 'outside' : 'tooltip';
                                        }

                                        if (this.open) {
                                            this.$nextTick(() => this.positionTooltip());
                                        }
                                    },
                                    init() {
                                        this.$nextTick(() => this.updatePlacement());

                                        if (typeof ResizeObserver !== 'undefined') {
                                            this.observer = new ResizeObserver(() => this.updatePlacement());
                                            if (this.$refs.chartArea) {
                                                this.observer.observe(this.$refs.chartArea);
                                            }
                                        }
                                    },
                                    destroy() {
                                        this.observer?.disconnect();
                                    },
                                }"
                                x-on:mouseenter="showTooltip()"
                                x-on:mouseleave="hideTooltip()"
                                x-on:focusin="showTooltip()"
                                x-on:focusout="hideTooltip()"
                                x-on:scroll.window.passive="if (open) positionTooltip()"
                                x-on:resize.window.passive="updatePlacement()"
                                tabindex="0"
                                class="relative rounded-md outline-none focus-visible:ring-2 focus-visible:ring-primary-500/40"
                            >
                                <span
                                    x-ref="pctMeasure"
                                    aria-hidden="true"
                                    class="pointer-events-none invisible absolute text-xs font-medium tabular-nums whitespace-nowrap"
                                >{{ $plan['share_percent'] }}%</span>

                                <div
                                    class="truncate text-sm font-medium text-gray-950 dark:text-white"
                                    title="{{ $plan['name'] }}">
                                    {{ $plan['name'] }}
                                </div>

                                <div class="mt-2 flex items-center gap-2">
                                    <div
                                        x-ref="bar"
                                        x-bind:class="placement === 'inside' ? 'px-2' : ''"
                                        class="flex h-5 shrink-0 items-center justify-end rounded-none {{ $plan['is_top'] ? 'bg-primary-600 dark:bg-primary-500' : 'bg-gray-300 dark:bg-gray-600' }}"
                                        style="width: {{ $plan['width_percent'] }}%; min-width: 2px;"
                                    >
                                        <span
                                            x-show="placement === 'inside'"
                                            class="text-xs leading-none font-medium tabular-nums whitespace-nowrap {{ $plan['is_top'] ? 'text-white' : 'text-gray-700 dark:text-gray-100' }}"
                                        >
                                            {{ $plan['share_percent'] }}%
                                        </span>
                                    </div>
                                    <span
                                        x-show="placement === 'outside'"
                                        x-cloak
                                        class="shrink-0 text-xs font-medium tabular-nums whitespace-nowrap text-gray-600 dark:text-gray-300"
                                    >
                                        {{ $plan['share_percent'] }}%
                                    </span>
                                    <span
                                        x-ref="price"
                                        class="shrink-0 text-sm font-medium tabular-nums whitespace-nowrap text-gray-600 dark:text-gray-300"
                                    >
                                        {{ $plan['formatted_price'] }}
                                    </span>
                                </div>

                                <div
                                    x-ref="tooltip"
                                    x-show="open"
                                    x-cloak
                                    role="tooltip"
                                    x-bind:style="`left: ${tooltipX}px; top: ${tooltipY}px;`"
                                    class="pointer-events-none absolute z-20 rounded-lg border border-gray-200 bg-white/95 px-3 py-1.5 text-xs font-medium whitespace-nowrap text-gray-950 shadow-md backdrop-blur-sm dark:border-white/10 dark:bg-gray-900/95 dark:text-white"
                                >
                                    <span class="tabular-nums">{{ __('app.ui.active_subscriptions_count', ['count' => $plan['count']]) }}</span><template x-if="placement === 'tooltip'"><span class="tabular-nums text-gray-500 dark:text-gray-400"> ({{ $plan['share_percent'] }}%)</span></template>
                                </div>
                            </div>
                        @endforeach
                    </div>
                </div>

                @if ($ticks !== [])
                    <div class="relative mt-3 h-5 text-xs tabular-nums text-gray-500 dark:text-gray-400" aria-hidden="true">
                        @foreach ($ticks as $tick)
                            <span
                                class="absolute top-0 {{ $loop->first ? '' : ($loop->last ? '-translate-x-full rtl:translate-x-full' : '-translate-x-1/2 rtl:translate-x-1/2') }}"
                                style="inset-inline-start: {{ $tick['position'] }}%;">
                                {{ $tick['value'] }}
                            </span>
                        @endforeach
                    </div>
                @endif
            </div>
        @endif

        @if (filled($viewPlansUrl))
            <x-slot name="footer">
                @include('filament.widgets.analytics.memberships-footer', [
                    'url' => $viewPlansUrl,
                    'label' => __('app.actions.view_plans'),
                ])
            </x-slot>
        @endif
    </x-filament::section>
</x-filament-widgets::widget>
