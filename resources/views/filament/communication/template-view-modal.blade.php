@props([
    'eventLabel' => null,
    'subjectHtml',
    'bodyHtml',
    'deliveryMode',
    'sentCount',
    'lastUpdated',
])

<div>
    <div class="gymie-comm-view">
        @if (filled($eventLabel))
            <div class="gymie-comm-view-group">
                <div class="text-sm font-medium text-gray-500 dark:text-gray-400">
                    {{ __('app.communication.fields.event') }}
                </div>
                <div class="text-sm font-medium text-gray-900 dark:text-white">
                    {{ $eventLabel }}
                </div>
            </div>
        @endif

        <div class="gymie-comm-view-group">
            <div class="text-sm font-medium text-gray-500 dark:text-gray-400">
                {{ __('app.communication.fields.subject') }}
            </div>
            <div class="text-base font-medium leading-normal text-gray-950 dark:text-white">
                {!! $subjectHtml !!}
            </div>
        </div>

        <div class="gymie-comm-view-group">
            <div class="text-sm font-medium text-gray-500 dark:text-gray-400">
                {{ __('app.communication.fields.body') }}
            </div>
            <div class="fi-prose gymie-template-view-prose max-w-none text-[15px] text-gray-700 dark:text-gray-200">
                {!! $bodyHtml !!}
            </div>
        </div>

        <hr class="gymie-comm-view-divider" />

        <div class="gymie-comm-view-footer gymie-template-view-footer text-[13px] leading-5">
            <div class="inline-flex items-baseline gap-1.5">
                <span class="text-gray-500 dark:text-gray-400">{{ __('app.communication.fields.delivery_mode') }}:</span>
                <span class="font-medium text-gray-900 dark:text-white">{{ $deliveryMode ?? '—' }}</span>
            </div>

            <span class="gymie-comm-view-separator" aria-hidden="true"></span>

            <div class="inline-flex items-baseline gap-1.5">
                <span class="text-gray-500 dark:text-gray-400">{{ __('app.communication.status.sent') }}:</span>
                <span class="font-medium tabular-nums text-gray-900 dark:text-white">{{ number_format((int) $sentCount) }}</span>
            </div>

            <span class="gymie-comm-view-separator" aria-hidden="true"></span>

            <div class="inline-flex items-baseline gap-1.5">
                <span class="text-gray-500 dark:text-gray-400">{{ __('app.fields.last_updated') }}:</span>
                <span class="font-medium text-gray-900 dark:text-white">{{ $lastUpdated }}</span>
            </div>
        </div>
    </div>
</div>
