<?php

namespace App\Filament\Resources\Users\Tables;

use App\Enums\Status;
use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Support\Filament\StatusAction;
use App\Support\Filament\TableUi;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\Str;

class UserTable
{
    /**
     * Configure the user table schema.
     */
    public static function configure(Table $table): Table
    {
        return TableUi::dropdownFilters($table)
            ->columns([
                TextColumn::make('id')
                    ->label(__('app.fields.id'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TableUi::identityColumn(
                    'name',
                    __('app.resources.users.singular'),
                    fn (User $record): string => (string) $record->email,
                )
                    ->searchable(['name', 'email', 'contact'])
                    ->sortable(),
                TextColumn::make('contact')
                    ->label(__('app.fields.contact'))
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('gender')
                    ->label(__('app.fields.gender'))
                    ->searchable()
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'male' => __('app.options.gender.male'),
                        'female' => __('app.options.gender.female'),
                        'other' => __('app.options.gender.other'),
                        default => filled($state) ? ucfirst((string) $state) : __('app.placeholders.dash'),
                    })
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('roles.name')
                    ->label(__('app.fields.role'))
                    ->placeholder(__('app.placeholders.na'))
                    ->searchable()
                    ->formatStateUsing(
                        fn ($state): string => Str::headline($state)
                    ),
                TextColumn::make('joining_date')
                    ->label(__('app.fields.joining_date'))
                    ->state(fn (User $record): ?string => TableUi::calendarDate($record->joining_date))
                    ->html()
                    ->placeholder(__('app.placeholders.na'))
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('app.fields.status'))
                    ->badge(),
            ])
            ->emptyStateIcon('heroicon-o-users')
            ->emptyStateHeading(fn ($livewire): string => TableUi::emptyStateHeading($livewire, User::class, 'users'))
            ->emptyStateDescription(fn ($livewire): string => TableUi::emptyStateDescription($livewire, User::class, 'users'))
            ->filters([
                SelectFilter::make('roles')
                    ->label(__('app.fields.role'))
                    ->relationship('roles', 'name')
                    ->getOptionLabelFromRecordUsing(fn ($record): string => Str::headline((string) $record->name))
                    ->multiple()
                    ->searchable()
                    ->preload(),
                SelectFilter::make('gender')
                    ->label(__('app.fields.gender'))
                    ->placeholder(__('app.common.all'))
                    ->options([
                        'male' => __('app.options.gender.male'),
                        'female' => __('app.options.gender.female'),
                        'other' => __('app.options.gender.other'),
                    ]),
                TableUi::dateRangeFilter(
                    column: 'joining_date',
                    name: 'joining_date',
                    heading: __('app.fields.joining_date'),
                    fromKey: 'joining_from',
                    toKey: 'joining_to',
                )->columnSpanFull(),
            ])
            ->recordActions([
                TableUi::actionGroup(
                    primaryLabel: __('app.fields.status'),
                    primaryActions: [
                        StatusAction::make('inactive', Status::Inactive)
                            ->label(__('app.actions.mark_as_inactive'))
                            ->color('gray')
                            ->modalHeading(__('app.actions.mark_as_inactive'))
                            ->modalDescription(fn (User $record): string => __('app.ui.confirm_mark_inactive', ['name' => $record->name]))
                            ->modalSubmitActionLabel(__('app.actions.mark_as_inactive'))
                            ->action(fn (User $record) => tap($record, function ($record) {
                                $record->update(['status' => 'inactive']);
                                Notification::make()
                                    ->title(__('app.notifications.user_inactivated'))
                                    ->danger()
                                    ->body(__('app.notifications.user_inactivated_body', ['name' => $record->name]))
                                    ->send();
                            }))
                            ->visible(fn ($record) => $record->status->value === 'active'),
                        StatusAction::make('active', Status::Active)
                            ->label(__('app.actions.mark_as_active'))
                            ->color('gray')
                            ->modalHeading(__('app.actions.mark_as_active'))
                            ->modalDescription(fn (User $record): string => __('app.ui.confirm_mark_active', ['name' => $record->name]))
                            ->modalSubmitActionLabel(__('app.actions.mark_as_active'))
                            ->action(fn (User $record) => tap($record, function ($record) {
                                $record->update(['status' => 'active']);
                                Notification::make()
                                    ->title(__('app.notifications.user_activated'))
                                    ->success()
                                    ->body(__('app.notifications.user_activated_body', ['name' => $record->name]))
                                    ->send();
                            }))
                            ->visible(fn ($record) => $record->status->value === 'inactive'),
                    ],
                    recordActions: [
                        EditAction::make()->color('gray'),
                        DeleteAction::make()->color('danger'),
                        RestoreAction::make()->color('gray'),
                    ],
                ),
            ])
            ->recordUrl(fn (User $record): ?string => UserResource::canView($record)
                ? UserResource::getUrl('view', ['record' => $record])
                : null)
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->authorizeIndividualRecords('delete'),
                ]),
            ]);
    }
}
