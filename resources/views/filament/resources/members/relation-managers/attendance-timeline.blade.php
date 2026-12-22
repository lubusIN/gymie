@php
    use App\Support\AppConfig;
    use Carbon\Carbon;

    $timezone = AppConfig::timezone();
    $groups = $records
        ->getCollection()
        ->groupBy(function ($record) use ($timezone): string {
            $date = $record->visited_on
                ? Carbon::parse($record->visited_on)
                : $record->checked_in_at?->copy()->timezone($timezone);

            return $date ? $date->translatedFormat('F Y') : '—';
        });
@endphp

<div class="px-6 py-5">
    <div class="flex flex-col gap-6">
        @foreach ($groups as $monthLabel => $items)
            <div class="flex flex-col gap-4">
                <h3 class="text-xs font-medium text-gray-500 dark:text-gray-400">
                    {{ $monthLabel }}
                </h3>

                <ol class="flex flex-col gap-7">
                    @foreach ($items as $attendance)
                        @php
                            $date = $attendance->visited_on
                                ? Carbon::parse($attendance->visited_on)
                                : $attendance->checked_in_at?->copy()->timezone($timezone);
                            $dateLabel = $date?->format('d M Y') ?? '—';
                            $weekdayLabel = $date?->translatedFormat('l');
                            $checkInTime = $attendance->checked_in_at
                                ? $attendance->checked_in_at->copy()->timezone($timezone)->format('h:i A')
                                : '—';
                        @endphp

                        <li wire:key="{{ $this->getId() }}.table.records.{{ $attendance->getKey() }}" class="grid grid-cols-[1.25rem_minmax(0,1fr)] gap-5">
                            <div class="relative flex justify-center">
                                @unless ($loop->last)
                                    <span class="absolute top-6.5 -bottom-5.5 w-px bg-gray-200 dark:bg-white/10" aria-hidden="true"></span>
                                @endunless

                                <span class="relative z-10 flex size-5 items-center justify-center text-gray-950 dark:text-gray-100">
                                    <svg
                                        xmlns="http://www.w3.org/2000/svg"
                                        fill="none"
                                        viewBox="0 0 24 24"
                                        stroke-width="1.5"
                                        stroke="currentColor"
                                        class="size-5"
                                        aria-hidden="true"
                                    >
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M8 2v3m8-3v3M3.75 9.25h16.5M5.25 4.5h13.5A2.25 2.25 0 0 1 21 6.75v12A2.25 2.25 0 0 1 18.75 21H5.25A2.25 2.25 0 0 1 3 18.75v-12A2.25 2.25 0 0 1 5.25 4.5Zm3.75 9.75 2 2 4-4" />
                                    </svg>
                                </span>
                            </div>

                            <div class="min-w-0">
                                <div class="flex flex-col gap-1 sm:flex-row sm:items-center sm:justify-between sm:gap-4">
                                    <p class="text-sm leading-5 text-gray-950 dark:text-white">
                                        <span>{{ $dateLabel }}</span>
                                        @if (filled($weekdayLabel))
                                            <span class="text-gray-500 dark:text-gray-400"> &middot; {{ $weekdayLabel }}</span>
                                        @endif
                                    </p>

                                    <span class="inline-flex shrink-0 items-center gap-1.5 text-xs text-gray-500 dark:text-gray-400">
                                        <x-filament::icon icon="heroicon-o-clock" class="size-3.5 shrink-0" />
                                        <span>{{ $checkInTime }}</span>
                                    </span>
                                </div>
                            </div>
                        </li>
                    @endforeach
                </ol>
            </div>
        @endforeach
    </div>
</div>
