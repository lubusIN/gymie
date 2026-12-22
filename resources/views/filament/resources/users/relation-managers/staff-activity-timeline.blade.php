@php
    use App\Models\StaffActivity;
    use App\Support\AppConfig;
    use Illuminate\Support\Str;

    $timezone = AppConfig::timezone();
    $formatValue = static function (mixed $value): string {
        if ($value === null || $value === '') {
            return __('app.placeholders.dash');
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_array($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: __('app.placeholders.dash');
        }

        return (string) $value;
    };
@endphp

<div class="px-6 py-5">
    <ol class="flex flex-col gap-7">
        @foreach ($records->getCollection() as $activity)
            @php
                /** @var StaffActivity $activity */
                $icon = match ($activity->event) {
                    'created' => 'heroicon-o-plus-circle',
                    'deleted', 'force_deleted' => 'heroicon-o-trash',
                    'restored' => 'heroicon-o-arrow-uturn-left',
                    default => 'heroicon-o-pencil-square',
                };

                $occurredAt = $activity->created_at?->copy()->timezone($timezone);
                $timestamp = $occurredAt?->format('d M Y, h:i A') ?? __('app.placeholders.dash');
                $relativeTime = $occurredAt?->diffForHumans() ?? __('app.placeholders.dash');

                $oldValues = $activity->oldValues();
                $newValues = $activity->newValues();
                $changedFields = $newValues->merge($oldValues)->keys()->unique()->values();
                $hasChanges = $changedFields->isNotEmpty();

                $subjectUrl = $activity->subjectUrl();
                $subjectLabel = $activity->subjectLabel();
                $moduleLabel = $activity->moduleLabel();
                $actionLabel = Str::lower($activity->actionLabel());
            @endphp

            <li
                wire:key="{{ $this->getId() }}.table.records.{{ $activity->getKey() }}"
                x-data="{ expanded: false }"
                class="grid grid-cols-[1.25rem_minmax(0,1fr)] gap-5"
            >
                <div class="relative flex justify-center">
                    @unless ($loop->last)
                        <span class="absolute top-6.5 -bottom-5.5 w-px bg-gray-200 dark:bg-white/10" aria-hidden="true"></span>
                    @endunless

                    <span class="relative z-10 flex size-5 items-center justify-center text-gray-950 dark:text-gray-100">
                        <x-filament::icon :icon="$icon" class="size-5" />
                    </span>
                </div>

                <div class="min-w-0">
                    <div class="flex flex-col gap-1 sm:flex-row sm:items-start sm:justify-between sm:gap-4">
                        <div class="min-w-0">
                            <p class="text-sm leading-5 text-gray-500 dark:text-gray-400">
                                <span class="font-medium text-gray-950 dark:text-white">{{ $activity->actionLabel() }}</span>
                                <span>{{ $moduleLabel }}</span>
                                @if ($subjectUrl !== null)
                                    <a
                                        href="{{ $subjectUrl }}"
                                        class="font-medium text-primary-600 hover:underline dark:text-primary-400"
                                    >{{ $subjectLabel }}</a>
                                @else
                                    <span class="font-medium text-gray-950 dark:text-white">{{ $subjectLabel }}</span>
                                @endif
                            </p>

                            @if ($hasChanges)
                                <button
                                    type="button"
                                    x-on:click="expanded = ! expanded"
                                    class="mt-1.5 inline-flex items-center gap-1 text-xs font-medium text-gray-500 transition hover:text-gray-950 dark:text-gray-400 dark:hover:text-white"
                                >
                                    <span x-text="expanded ? @js(__('app.staff_activity.hide_details')) : @js(__('app.staff_activity.view_details'))">
                                        {{ __('app.staff_activity.view_details') }}
                                    </span>
                                    <x-filament::icon
                                        icon="heroicon-o-chevron-down"
                                        class="size-3.5 transition-transform duration-150"
                                        x-bind:class="expanded ? 'rotate-180' : ''"
                                    />
                                </button>
                            @endif
                        </div>

                        <time
                            class="shrink-0 text-xs text-gray-500 dark:text-gray-400"
                            title="{{ $timestamp }}"
                            x-tooltip="{ content: @js($timestamp), theme: $store.theme }"
                        >
                            {{ $relativeTime }}
                        </time>
                    </div>

                    @if ($hasChanges)
                        <div
                            x-show="expanded"
                            x-cloak
                            class="mt-2.5 overflow-hidden rounded-lg border border-gray-200 bg-gray-50/70 text-xs dark:border-white/10 dark:bg-white/5"
                        >
                            <div class="divide-y divide-gray-200 dark:divide-white/10">
                                @foreach ($changedFields as $field)
                                    <div class="grid grid-cols-1 gap-1 px-3.5 py-2 sm:grid-cols-[12rem_minmax(0,1fr)] sm:gap-4">
                                        <span class="font-medium text-gray-700 dark:text-gray-200">
                                            {{ Str::headline((string) $field) }}
                                        </span>
                                        <div class="flex flex-wrap items-center gap-x-2 gap-y-1 text-gray-600 dark:text-gray-300">
                                            @if ($oldValues->has($field))
                                                <span class="line-through text-gray-400 dark:text-gray-500">{{ $formatValue($oldValues->get($field)) }}</span>
                                                <span aria-hidden="true">&rarr;</span>
                                            @endif
                                            <span class="font-medium text-gray-950 dark:text-white">{{ $formatValue($newValues->get($field)) }}</span>
                                        </div>
                                    </div>
                                @endforeach
                            </div>
                        </div>
                    @endif
                </div>
            </li>
        @endforeach
    </ol>
</div>
