<x-dynamic-component
    :component="$getEntryWrapperView()"
    :entry="$entry"
>
    @php($timeline = $getTimeline())

    <div {{ $getExtraAttributeBag() }}>
        @if ($timeline === [])
            <div class="flex min-h-48 flex-col items-center justify-center gap-3 text-center">
                <span class="flex size-10 items-center justify-center rounded-full bg-gray-50 text-gray-400 ring-1 ring-gray-950/5 dark:bg-white/5 dark:text-gray-500 dark:ring-white/10">
                    <x-filament::icon icon="heroicon-o-clock" class="size-5" />
                </span>

                <div class="flex flex-col gap-1">
                    <p class="text-sm font-medium text-gray-950 dark:text-white">
                        {{ __('app.activity.empty_title') }}
                    </p>
                    <p class="text-sm text-gray-500 dark:text-gray-400">
                        {{ __('app.activity.empty_description') }}
                    </p>
                </div>
            </div>
        @else
            <ol class="flex flex-col gap-7">
                @foreach ($timeline as $item)
                    <li class="grid grid-cols-[1.25rem_minmax(0,1fr)] gap-5">
                        <div class="relative flex justify-center">
                            @unless ($loop->last)
                                <span class="absolute top-6.5 -bottom-5.5 w-px bg-gray-200 dark:bg-white/10" aria-hidden="true"></span>
                            @endunless

                            <span class="relative z-10 flex size-5 items-center justify-center text-gray-950 dark:text-gray-100">
                                <x-filament::icon :icon="$item['icon']" class="size-5" />
                            </span>
                        </div>

                        <div class="min-w-0">
                            <div class="flex flex-col gap-1 sm:flex-row sm:items-start sm:justify-between sm:gap-4">
                                <p class="text-sm leading-5 text-gray-500 dark:text-gray-400">
                                    {{ $item['description'] }}
                                </p>

                                <time
                                    class="shrink-0 text-xs text-gray-500 dark:text-gray-400"
                                    title="{{ $item['timestamp'] }}"
                                    x-tooltip="{ content: @js($item['timestamp']), theme: $store.theme }"
                                >
                                    {{ $item['relative_time'] }}
                                </time>
                            </div>

                            @if ($item['body'])
                                <div class="mt-2 whitespace-pre-line break-words rounded-lg bg-gray-50 px-3.5 py-2.5 text-sm leading-6 text-gray-700 dark:bg-white/5 dark:text-gray-200">{{ $item['body'] }}</div>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ol>
        @endif
    </div>
</x-dynamic-component>
