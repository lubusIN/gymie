<?php

namespace App\Filament\Resources\StaffLeaves\Schemas;

use App\Enums\Status;
use App\Models\StaffLeave;
use App\Support\Filament\TableUi;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class StaffLeaveInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Grid::make(['default' => 1, 'sm' => 2])
                    ->extraAttributes(['class' => 'gymie-adaptive-details'], merge: true)
                    ->schema([
                        TextEntry::make('type')
                            ->label(__('app.fields.leave_type')),
                        TextEntry::make('duration')
                            ->label(__('app.fields.duration'))
                            ->state(fn (StaffLeave $record): string => trans_choice(
                                'app.staff_leave.days',
                                $record->durationInDays(),
                                ['count' => $record->durationInDays()],
                            )),
                        TextEntry::make('start_date')
                            ->label(__('app.fields.start_date'))
                            ->state(fn (StaffLeave $record): ?string => TableUi::calendarDate($record->start_date, showIcon: false))
                            ->placeholder(__('app.placeholders.na')),
                        TextEntry::make('end_date')
                            ->label(__('app.fields.end_date'))
                            ->state(fn (StaffLeave $record): ?string => TableUi::calendarDate($record->end_date, showIcon: false))
                            ->placeholder(__('app.placeholders.na')),
                        TextEntry::make('reason')
                            ->label(__('app.fields.reason'))
                            ->extraAttributes(['class' => 'gymie-infolist-stacked'], merge: true)
                            ->columnSpanFull(),
                    ]),
                Section::make(__('app.staff_leave.review_details'))
                    ->secondary()
                    ->compact()
                    ->extraAttributes(['class' => 'gymie-adaptive-details'], merge: true)
                    ->schema([
                        TextEntry::make('reviewedBy.name')
                            ->label(__('app.fields.reviewed_by'))
                            ->placeholder(__('app.placeholders.na')),
                        TextEntry::make('reviewed_at')
                            ->label(__('app.fields.reviewed_at'))
                            ->dateTime('d M Y, h:i A')
                            ->placeholder(__('app.placeholders.na')),
                        TextEntry::make('review_note')
                            ->label(__('app.fields.review_note'))
                            ->placeholder(__('app.placeholders.na'))
                            ->extraAttributes(['class' => 'gymie-infolist-stacked'], merge: true)
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->visible(fn (StaffLeave $record): bool => $record->reviewed_at !== null),
                Section::make(__('app.staff_leave.cancellation_details'))
                    ->secondary()
                    ->compact()
                    ->extraAttributes(['class' => 'gymie-adaptive-details'], merge: true)
                    ->schema([
                        TextEntry::make('cancelledBy.name')
                            ->label(__('app.fields.cancelled_by'))
                            ->placeholder(__('app.placeholders.na')),
                        TextEntry::make('cancelled_at')
                            ->label(__('app.fields.cancelled_at'))
                            ->dateTime('d M Y, h:i A')
                            ->placeholder(__('app.placeholders.na')),
                        TextEntry::make('cancellation_reason')
                            ->label(__('app.fields.cancellation_reason'))
                            ->placeholder(__('app.placeholders.na'))
                            ->extraAttributes(['class' => 'gymie-infolist-stacked'], merge: true)
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->visible(fn (StaffLeave $record): bool => $record->status === Status::Cancelled),
            ]);
    }
}
