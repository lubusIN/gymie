<?php

namespace App\Filament\Resources\CommunicationTemplates\Schemas;

use App\Enums\CommunicationDeliveryStatus;
use App\Models\CommunicationTemplate;
use App\Support\AppConfig;
use App\Support\Filament\TableUi;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;

class CommunicationTemplateInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->gap(false)
            ->components([
                View::make('filament.communication.template-view-modal')
                    ->viewData(function (CommunicationTemplate $record): array {
                        $eventLabel = $record->eventKey()?->getLabel();
                        $showEvent = filled($eventLabel)
                            && Str::lower(trim($record->name)) !== Str::lower(trim((string) $eventLabel));

                        $deliveryMode = match (true) {
                            ! $record->isUsedForEvent() => null,
                            $record->isAutomaticDeliveryEnabled() => __('app.communication.modes.automatic'),
                            default => __('app.communication.modes.manual'),
                        };

                        $sentCount = (int) ($record->sent_count ?? $record->deliveries()
                            ->where('status', CommunicationDeliveryStatus::Sent->value)
                            ->where('is_test', false)
                            ->count());

                        return [
                            'eventLabel' => $showEvent ? $eventLabel : null,
                            'subjectHtml' => self::highlightVariables(e((string) $record->subject)),
                            'bodyHtml' => self::highlightVariables(
                                Str::markdown(trim((string) $record->body), [
                                    'html_input' => 'strip',
                                    'allow_unsafe_links' => false,
                                ]),
                            ),
                            'deliveryMode' => $deliveryMode,
                            'sentCount' => $sentCount,
                            'lastUpdated' => (string) TableUi::calendarDate(
                                $record->updated_at,
                                'd M Y, h:i A',
                                AppConfig::timezone(),
                                showIcon: false,
                            ),
                        ];
                    })
                    ->columnSpanFull(),
            ]);
    }

    private static function highlightVariables(string $html): string
    {
        return (string) preg_replace_callback(
            '/\{\{\s*([a-z_]+)\s*\}\}/i',
            static fn (array $matches): string => '<span class="inline-flex items-center rounded bg-gray-100 px-1.5 py-0.5 font-mono text-xs font-medium text-gray-700 ring-1 ring-inset ring-gray-200 dark:bg-white/10 dark:text-gray-200 dark:ring-white/15">'
                .e($matches[0])
                .'</span>',
            $html,
        );
    }
}
