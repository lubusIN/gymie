@props([
    'recipient',
    'sentBy',
    'deliveryType',
    'relatedLabel',
    'relatedUrl' => null,
    'subject' => null,
    'failureReason' => null,
    'isStaleQueued' => false,
    'timestamps' => [],
])

<div>
    @include('filament.communication.partials.view-modal-styles')
    <style>
        .gymie-delivery-view-grid {
            display: grid;
            grid-template-columns: repeat(1, minmax(0, 1fr));
            gap: 20px 24px;
        }

        @media (min-width: 640px) {
            .gymie-delivery-view-grid {
                grid-template-columns: repeat(2, minmax(0, 1fr));
            }
        }
    </style>

    <div class="gymie-comm-view">
        <div class="gymie-delivery-view-grid">
            <div class="gymie-comm-view-group">
                <div class="text-sm font-medium text-gray-500 dark:text-gray-400">
                    {{ __('app.communication.fields.recipient') }}
                </div>
                <div class="text-[15px] font-medium text-gray-950 dark:text-white break-all">
                    {{ $recipient }}
                </div>
            </div>

            <div class="gymie-comm-view-group">
                <div class="text-sm font-medium text-gray-500 dark:text-gray-400">
                    {{ __('app.communication.fields.actor') }}
                </div>
                <div class="text-[15px] font-medium text-gray-950 dark:text-white">
                    {{ $sentBy }}
                </div>
            </div>

            <div class="gymie-comm-view-group">
                <div class="text-sm font-medium text-gray-500 dark:text-gray-400">
                    {{ __('app.communication.fields.delivery_type') }}
                </div>
                <div class="text-[15px] font-medium text-gray-950 dark:text-white">
                    {{ $deliveryType }}
                </div>
            </div>

            <div class="gymie-comm-view-group">
                <div class="text-sm font-medium text-gray-500 dark:text-gray-400">
                    {{ __('app.communication.fields.related') }}
                </div>
                <div class="text-[15px] font-medium text-gray-950 dark:text-white">
                    @if (filled($relatedUrl))
                        <a href="{{ $relatedUrl }}" class="text-primary-600 hover:underline dark:text-primary-400">
                            {{ $relatedLabel }}
                        </a>
                    @else
                        {{ $relatedLabel }}
                    @endif
                </div>
            </div>
        </div>

        @if (filled($subject))
            <div class="gymie-comm-view-group">
                <div class="text-sm font-medium text-gray-500 dark:text-gray-400">
                    {{ __('app.communication.fields.subject') }}
                </div>
                <div class="text-base font-medium leading-normal text-gray-950 dark:text-white">
                    {{ $subject }}
                </div>
            </div>
        @endif

        @if (filled($failureReason))
            <div class="gymie-comm-view-group">
                <div class="text-sm font-medium text-gray-500 dark:text-gray-400">
                    {{ __('app.communication.fields.failure_reason') }}
                </div>
                <div class="text-[15px] leading-normal text-gray-700 dark:text-gray-200">
                    {{ $failureReason }}
                </div>
            </div>
        @endif

        @if ($isStaleQueued)
            <div role="status" class="flex items-start gap-2 rounded-md bg-warning-50/70 px-3 py-2 text-[13px] leading-5 text-warning-800 ring-1 ring-inset ring-warning-200/80 dark:bg-warning-500/10 dark:text-warning-300 dark:ring-warning-500/20">
                <x-filament::icon icon="heroicon-o-exclamation-triangle" class="mt-0.5 size-4 shrink-0 text-warning-600 dark:text-warning-400" />
                <span>{{ __('app.communication.stale_queued_warning') }}</span>
            </div>
        @endif

        @if ($timestamps !== [])
            <hr class="gymie-comm-view-divider" />

            <div class="gymie-comm-view-footer text-[13px] leading-5">
                @foreach ($timestamps as $item)
                    @if (! $loop->first)
                        <span class="gymie-comm-view-separator" aria-hidden="true"></span>
                    @endif

                    <div class="inline-flex items-baseline gap-1.5">
                        <span class="text-gray-500 dark:text-gray-400">{{ $item['label'] }}:</span>
                        <span class="font-medium text-gray-900 dark:text-white">{{ $item['value'] }}</span>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</div>
