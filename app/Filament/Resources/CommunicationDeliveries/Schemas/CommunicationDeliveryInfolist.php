<?php

namespace App\Filament\Resources\CommunicationDeliveries\Schemas;

use App\Models\CommunicationDelivery;
use App\Support\AppConfig;
use App\Support\Filament\CommunicationRelatedRecord;
use App\Support\Filament\TableUi;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;

class CommunicationDeliveryInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->gap(false)
            ->components([
                View::make('filament.communication.delivery-view-modal')
                    ->viewData(function (CommunicationDelivery $record): array {
                        $timezone = AppConfig::timezone();
                        $timestamps = [];

                        if ($record->queued_at !== null) {
                            $timestamps[] = [
                                'label' => __('app.communication.fields.queued_at'),
                                'value' => (string) TableUi::calendarDate($record->queued_at, 'd M Y, h:i A', $timezone, showIcon: false),
                            ];
                        }

                        if ($record->sent_at !== null) {
                            $timestamps[] = [
                                'label' => __('app.communication.fields.sent_at'),
                                'value' => (string) TableUi::calendarDate($record->sent_at, 'd M Y, h:i A', $timezone, showIcon: false),
                            ];
                        }

                        if ($record->failed_at !== null) {
                            $timestamps[] = [
                                'label' => __('app.communication.fields.failed_at'),
                                'value' => (string) TableUi::calendarDate($record->failed_at, 'd M Y, h:i A', $timezone, showIcon: false),
                            ];
                        }

                        return [
                            'recipient' => filled($record->recipient) ? (string) $record->recipient : '—',
                            'sentBy' => filled($record->actor?->name) ? (string) $record->actor->name : __('app.placeholders.system'),
                            'deliveryType' => $record->is_test
                                ? __('app.communication.test_delivery')
                                : __('app.communication.delivery_types.standard'),
                            'relatedLabel' => $record->related !== null
                                ? CommunicationRelatedRecord::label($record)
                                : '—',
                            'relatedUrl' => CommunicationRelatedRecord::url($record),
                            'subject' => filled($record->subject) ? (string) $record->subject : null,
                            'failureReason' => filled($record->failure_reason) ? (string) $record->failure_reason : null,
                            'isStaleQueued' => $record->isStaleQueued(),
                            'timestamps' => $timestamps,
                        ];
                    })
                    ->columnSpanFull(),
            ]);
    }
}
