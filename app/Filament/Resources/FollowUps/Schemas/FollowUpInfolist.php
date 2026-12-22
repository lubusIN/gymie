<?php

namespace App\Filament\Resources\FollowUps\Schemas;

use App\Enums\Status;
use App\Models\FollowUp;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

class FollowUpInfolist
{
    /**
     * Configure the follow-up "view" infolist schema.
     */
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->schema([
                Grid::make(['default' => 1, 'sm' => 2])
                    ->schema([
                        TextEntry::make('enquiry.name')
                            ->label(__('app.resources.enquiries.singular'))
                            ->weight(FontWeight::Bold)
                            ->color('success')
                            ->placeholder('—')
                            ->url(fn (FollowUp $record): ?string => $record->enquiry !== null
                                && (auth()->user()?->can('view', $record->enquiry) ?? false)
                                ? route('filament.admin.resources.enquiries.view', $record->enquiry_id)
                                : null),
                        TextEntry::make('user.name')
                            ->label(__('app.fields.handled_by'))
                            ->weight(FontWeight::Bold)
                            ->color('success')
                            ->state(fn (FollowUp $record): ?string => $record->status === Status::Done
                                ? $record->user?->name
                                : null)
                            ->placeholder('—')
                            ->url(
                                fn (FollowUp $record): ?string => $record->status === Status::Done
                                    && $record->user !== null
                                    && (auth()->user()?->can('view', $record->user) ?? false)
                                    ? route('filament.admin.resources.users.view', $record->user_id)
                                    : null
                            ),
                        TextEntry::make('method')
                            ->label(__('app.fields.method'))
                            ->formatStateUsing(fn (?string $state): string => self::methodLabel($state)),
                        TextEntry::make('schedule_date')
                            ->label(__('app.fields.schedule_date'))
                            ->date('d-m-Y')
                            ->placeholder('—'),
                        TextEntry::make('outcome')
                            ->label(__('app.fields.outcome'))
                            ->state(fn (FollowUp $record): ?string => $record->status === Status::Done && filled($record->outcome)
                                ? (string) $record->outcome
                                : null)
                            ->placeholder('—')
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    private static function methodLabel(?string $state): string
    {
        if (blank($state)) {
            return '—';
        }

        $key = 'app.options.follow_up_method.'.$state;

        return Lang::has($key) ? __($key) : Str::headline($state);
    }
}
