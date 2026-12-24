<?php

namespace App\Filament\Resources\Plans\Schemas;

use App\Helpers\Helpers;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;

class PlanInfolist
{
    /**
     * Configure the plan "view" infolist schema.
     */
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Grid::make(['default' => 1, 'sm' => 2])
                    ->extraAttributes(['class' => 'gymie-adaptive-details'])
                    ->schema([
                        TextEntry::make('code')
                            ->label(__('app.fields.code')),
                        TextEntry::make('service.name')
                            ->label(__('app.fields.service'))
                            ->placeholder('—'),
                        TextEntry::make('days')
                            ->label(__('app.fields.duration'))
                            ->formatStateUsing(fn ($state): ?string => filled($state)
                                ? trans_choice('app.staff_leave.days', (int) $state, ['count' => (int) $state])
                                : null)
                            ->placeholder('—'),
                        TextEntry::make('amount')
                            ->label(__('app.fields.price'))
                            ->money(Helpers::getCurrencyCode()),
                        TextEntry::make('description')
                            ->label(__('app.fields.description'))
                            ->placeholder('—')
                            ->extraAttributes(['class' => 'gymie-infolist-stacked break-words'])
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
