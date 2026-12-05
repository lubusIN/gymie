<?php

namespace App\Filament\Resources\Expenses\Tables;

use App\Enums\ExpensePaymentMethod;
use App\Enums\Status;
use App\Filament\Resources\Expenses\Schemas\ExpenseInfolist;
use App\Helpers\Helpers;
use App\Models\Expense;
use App\Support\AppConfig;
use App\Support\Filament\StatusAction;
use App\Support\Filament\TableUi;
use Filament\Actions\Action;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\CreateAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ExpenseTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->defaultSort('date', 'desc')
            ->columns([
                TextColumn::make('name')
                    ->label(__('app.resources.expenses.singular'))
                    ->searchable(),
                TextColumn::make('date')
                    ->label(__('app.fields.date'))
                    ->date()
                    ->sortable(),
                TextColumn::make('amount')
                    ->label(__('app.fields.amount'))
                    ->numeric(decimalPlaces: 2)
                    ->prefix(Helpers::getCurrencySymbol())
                    ->sortable(),
                TextColumn::make('category')
                    ->label(__('app.fields.category'))
                    ->searchable()
                    ->formatStateUsing(fn (?string $state): string => Helpers::getExpenseCategoryLabel($state) ?? __('app.placeholders.na')),
                TextColumn::make('status')
                    ->label(__('app.fields.status'))
                    ->badge()
                    ->color(fn (Status $state): string => $state->getColor()),
                TextColumn::make('vendor')
                    ->label(__('app.fields.vendor'))
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('due_date')
                    ->label(__('app.fields.due_date'))
                    ->date()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('paid_at')
                    ->label(__('app.fields.paid_at'))
                    ->dateTime('d M Y, h:i A')
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('payment_method')
                    ->label(__('app.fields.payment_method'))
                    ->formatStateUsing(fn (?string $state): string => ExpensePaymentMethod::tryFrom((string) $state)?->getLabel() ?? __('app.placeholders.na'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('payment_reference')
                    ->label(__('app.fields.payment_reference'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label(__('app.fields.created_at'))
                    ->since()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('category')
                    ->label(__('app.fields.category'))
                    ->options(fn (): array => Helpers::getExpenseCategoryOptions())
                    ->searchable(),
                SelectFilter::make('vendor')
                    ->label(__('app.fields.vendor'))
                    ->options(fn (): array => Expense::query()
                        ->whereNotNull('vendor')
                        ->where('vendor', '!=', '')
                        ->orderBy('vendor')
                        ->distinct()
                        ->pluck('vendor', 'vendor')
                        ->all())
                    ->searchable(),
                SelectFilter::make('payment_method')
                    ->label(__('app.fields.payment_method'))
                    ->options(ExpensePaymentMethod::class),
            ])
            ->recordActions([
                TableUi::actionGroup(
                    primaryLabel: __('app.fields.status'),
                    primaryActions: [
                        self::statusAction(Status::Paid),
                        self::statusAction(Status::Overdue),
                        self::statusAction(Status::Pending),
                        self::statusAction(Status::Cancelled),
                    ],
                    recordActions: [
                        ViewAction::make()
                            ->modal()
                            ->url(null)
                            ->modalCancelAction(false)
                            ->modalWidth(Width::ScreenSmall)
                            ->schema(fn ($livewire, Expense $record): array => ExpenseInfolist::configure(
                                Schema::make($livewire)->model($record)->record($record),
                            )->getComponents(withActions: false)),
                        EditAction::make()
                            ->modalHeading(__('app.actions.edit', ['resource' => __('app.resources.expenses.singular')]))
                            ->modalWidth(Width::ScreenLarge)
                            ->closeModalByClickingAway(false)
                            ->using(fn (Expense $record, array $data): Expense => $record->applyChanges($data)),
                        Action::make('reverse_payment')
                            ->label(__('app.actions.reverse_expense_payment'))
                            ->icon('heroicon-o-arrow-uturn-left')
                            ->color('danger')
                            ->authorize('update')
                            ->visible(fn (Expense $record): bool => $record->status === Status::Paid)
                            ->modalDescription(__('app.help.reverse_expense_payment'))
                            ->schema([
                                TextInput::make('reason')->label(__('app.fields.reason'))->required()->maxLength(255),
                            ])
                            ->action(function (Expense $record, array $data): void {
                                $record->reversePayment($data['reason']);
                                Notification::make()->title(__('app.notifications.expense_payment_reversed'))->success()->send();
                            }),
                        DeleteAction::make(),
                    ],
                    primaryVisible: fn (Expense $record): bool => in_array(
                        $record->status,
                        [Status::Pending, Status::Overdue],
                        true,
                    ),
                )
                    ->label(__('app.actions.record_actions'))
                    ->icon('heroicon-o-ellipsis-vertical')
                    ->dropdown(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                ]),
            ])
            ->emptyStateIcon('heroicon-o-banknotes')
            ->emptyStateHeading(function ($livewire): string {
                if (! Expense::exists()) {
                    return __('app.empty.no_records', ['records' => __('app.resources.expenses.plural')]);
                }

                return TableUi::emptyStateHeading($livewire, Expense::class, 'expenses');
            })
            ->emptyStateDescription(function ($livewire): string {
                if (! Expense::exists()) {
                    return __('app.empty.create_to_get_started', ['resource' => __('app.resources.expenses.singular')]);
                }

                return TableUi::emptyStateDescription($livewire, Expense::class, 'expenses');
            })
            ->emptyStateActions([
                CreateAction::make()
                    ->modalHeading(__('app.actions.new', ['resource' => __('app.resources.expenses.singular')]))
                    ->createAnother(false)
                    ->modalWidth(Width::ScreenLarge)
                    ->closeModalByClickingAway(false)
                    ->visible(fn () => ! Expense::exists()),
            ]);
    }

    private static function statusAction(Status $targetStatus): Action
    {
        return StatusAction::make('mark_as_'.$targetStatus->value, $targetStatus)
            ->label(__('app.actions.mark_as_status', ['status' => $targetStatus->getLabel()]))
            ->color($targetStatus->getColor())
            ->requiresConfirmation()
            ->schema($targetStatus === Status::Paid ? [
                DateTimePicker::make('paid_at')
                    ->label(__('app.fields.paid_at'))
                    ->seconds(false)
                    ->timezone(AppConfig::timezone())
                    ->default(fn (): string => now()->utc()->toDateTimeString())
                    ->required(),
                Select::make('payment_method')
                    ->label(__('app.fields.payment_method'))
                    ->options(ExpensePaymentMethod::class)
                    ->required(),
                TextInput::make('payment_reference')
                    ->label(__('app.fields.payment_reference'))
                    ->placeholder(__('app.placeholders.payment_reference'))
                    ->maxLength(255),
            ] : [])
            ->authorize(fn (Expense $record): bool => auth()->user()?->can('update', $record) ?? false)
            ->action(function (Expense $record, array $data) use ($targetStatus): void {
                $record->applyChanges([...$data, 'status' => $targetStatus]);

                Notification::make()
                    ->title(__('app.notifications.expense_marked_as', ['status' => $targetStatus->getLabel()]))
                    ->success()
                    ->send();
            })
            ->visible(fn (Expense $record): bool => $record->status !== $targetStatus && in_array($targetStatus, $record->allowedStatuses(), true));
    }
}
