<?php

namespace App\Filament\Resources\Expenses\Tables;

use App\Enums\ExpensePaymentMethod;
use App\Enums\Status;
use App\Filament\Resources\Expenses\Schemas\ExpenseInfolist;
use App\Helpers\Helpers;
use App\Models\Expense;
use App\Support\AppConfig;
use App\Support\Filament\StatusAction;
use App\Support\Filament\StatusBadge;
use App\Support\Filament\TableUi;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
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
use Filament\Support\Enums\Alignment;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use Livewire\Component;

class ExpenseTable
{
    public static function configure(Table $table): Table
    {
        return TableUi::dropdownFilters($table)
            ->defaultSort('date', 'desc')
            ->recordAction('view')
            ->recordUrl(null)
            ->columns([
                TableUi::identityColumn(
                    'name',
                    __('app.resources.expenses.singular'),
                    fn (Expense $record): ?string => filled($record->vendor) ? $record->vendor : null,
                )
                    ->searchable(['name', 'vendor'])
                    ->sortable(),
                TextColumn::make('category')
                    ->label(__('app.fields.category'))
                    ->searchable()
                    ->wrap(false)
                    ->formatStateUsing(fn (?string $state): string => Helpers::getExpenseCategoryLabel($state)
                        ?? (filled($state) ? $state : __('app.placeholders.dash'))),
                TextColumn::make('date')
                    ->label(__('app.fields.expense_date'))
                    ->state(fn (Expense $record): HtmlString|string => TableUi::calendarDate($record->date))
                    ->sortable(),
                TextColumn::make('due_date')
                    ->label(__('app.fields.due_date'))
                    ->state(fn (Expense $record): HtmlString|string => TableUi::calendarDate($record->due_date))
                    ->sortable(),
                TextColumn::make('amount')
                    ->label(__('app.fields.amount'))
                    ->formatStateUsing(fn ($state): string => Helpers::formatCurrency((float) $state))
                    ->alignEnd()
                    ->wrap(false)
                    ->sortable(),
                TextColumn::make('status')
                    ->label(__('app.fields.status'))
                    ->badge(),
                TextColumn::make('paid_at')
                    ->label(__('app.fields.paid_at'))
                    ->dateTime('d M Y, h:i A', AppConfig::timezone())
                    ->wrap(false)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('payment_method')
                    ->label(__('app.fields.payment_method'))
                    ->formatStateUsing(fn (?string $state): string => ExpensePaymentMethod::tryFrom((string) $state)?->getLabel() ?? __('app.placeholders.dash'))
                    ->wrap(false)
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('payment_reference')
                    ->label(__('app.fields.payment_reference'))
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('created_at')
                    ->label(__('app.fields.created_at'))
                    ->since()
                    ->wrap(false)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('category')
                    ->label(__('app.fields.category'))
                    ->options(function (): array {
                        $configured = Helpers::getExpenseCategoryOptions();
                        $stored = Expense::query()
                            ->whereNotNull('category')
                            ->where('category', '!=', '')
                            ->distinct()
                            ->pluck('category')
                            ->mapWithKeys(fn (string $key): array => [
                                $key => Helpers::getExpenseCategoryLabel($key) ?? $key,
                            ])
                            ->all();

                        return $configured + $stored;
                    })
                    ->searchable()
                    ->columnSpanFull(),
                TableUi::dateRangeFilter(
                    column: 'date',
                    name: 'expense_date',
                    heading: __('app.fields.expense_date'),
                    fromKey: 'expense_from',
                    toKey: 'expense_until',
                ),
                TableUi::dateRangeFilter(
                    column: 'due_date',
                    name: 'due_date',
                    heading: __('app.fields.due_date'),
                    fromKey: 'due_from',
                    toKey: 'due_until',
                ),
                TableUi::numericRangeFilter(
                    name: 'amount_range',
                    column: 'amount',
                    heading: __('app.fields.amount'),
                    minKey: 'min_amount',
                    maxKey: 'max_amount',
                    prefix: Helpers::getCurrencySymbol(),
                    formatValue: fn (int|float $value): string => Helpers::formatCurrency((float) $value),
                ),
            ])
            ->recordActions([
                ViewAction::make()
                    ->modal()
                    ->url(null)
                    ->modalIcon(null)
                    ->modalAlignment(Alignment::Start)
                    ->modalHeading(fn (Expense $record): HtmlString => new HtmlString(
                        '<span class="inline-flex flex-wrap items-center gap-2.5">'
                            .'<span>'.e($record->name).'</span>'
                            .StatusBadge::render($record->status)
                        .'</span>',
                    ))
                    ->modalCancelAction(false)
                    ->modalWidth(Width::TwoExtraLarge)
                    ->schema(fn ($livewire, Expense $record): array => ExpenseInfolist::configure(
                        Schema::make($livewire)->model($record)->record($record),
                    )->getComponents(withActions: false))
                    ->extraAttributes(['class' => 'hidden'], merge: true),
                ActionGroup::make([
                    ActionGroup::make([
                        self::statusAction(Status::Paid),
                        self::statusAction(Status::Overdue),
                        self::statusAction(Status::Pending),
                        Action::make('reverse_payment')
                            ->label(__('app.actions.reverse_expense_payment'))
                            ->icon('heroicon-o-arrow-uturn-left')
                            ->color('warning')
                            ->authorize('update')
                            ->visible(fn (Expense $record): bool => $record->status === Status::Paid)
                            ->modalIcon(null)
                            ->modalAlignment(Alignment::Start)
                            ->modalHeading(__('app.actions.reverse_expense_payment'))
                            ->modalDescription(__('app.help.reverse_expense_payment'))
                            ->modalSubmitActionLabel(__('app.actions.reverse_expense_payment'))
                            ->schema([
                                TextInput::make('reason')->label(__('app.fields.reason'))->required()->maxLength(255),
                            ])
                            ->action(function (Expense $record, array $data, ?Component $livewire = null): void {
                                $record->reversePayment($data['reason']);
                                $livewire?->dispatch('expenses-changed');
                                Notification::make()->title(__('app.notifications.expense_payment_reversed'))->success()->send();
                            }),
                    ])->dropdown(false),
                    ActionGroup::make([
                        EditAction::make()
                            ->color('gray')
                            ->modalIcon(null)
                            ->modalAlignment(Alignment::Start)
                            ->modalHeading(__('app.actions.edit', ['resource' => __('app.resources.expenses.singular')]))
                            ->modalWidth(Width::FourExtraLarge)
                            ->extraModalWindowAttributes(['class' => 'gymie-mobile-fullscreen-modal'])
                            ->stickyModalHeader()
                            ->stickyModalFooter()
                            ->closeModalByClickingAway(false)
                            ->using(fn (Expense $record, array $data): Expense => $record->applyChanges($data))
                            ->after(fn (?Component $livewire = null) => $livewire?->dispatch('expenses-changed')),
                        self::statusAction(Status::Cancelled)
                            ->label(__('app.actions.cancel_expense'))
                            ->modalHeading(__('app.actions.cancel_expense'))
                            ->modalSubmitActionLabel(__('app.actions.cancel_expense'))
                            ->color('danger'),
                        DeleteAction::make()
                            ->after(fn (?Component $livewire = null) => $livewire?->dispatch('expenses-changed')),
                    ])->dropdown(false),
                ])
                    ->label(__('app.actions.record_actions'))
                    ->icon(Heroicon::OutlinedEllipsisVertical)
                    ->color('gray')
                    ->dropdown(),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make()
                        ->after(fn (?Component $livewire = null) => $livewire?->dispatch('expenses-changed')),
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
                    ->modalIcon(null)
                    ->modalAlignment(Alignment::Start)
                    ->createAnother(false)
                    ->modalWidth(Width::FourExtraLarge)
                    ->extraModalWindowAttributes(['class' => 'gymie-mobile-fullscreen-modal'])
                    ->stickyModalHeader()
                    ->stickyModalFooter()
                    ->closeModalByClickingAway(false)
                    ->after(fn (?Component $livewire = null) => $livewire?->dispatch('expenses-changed'))
                    ->visible(fn () => ! Expense::exists()),
            ]);
    }

    private static function statusAction(Status $targetStatus): Action
    {
        return StatusAction::make('mark_as_'.$targetStatus->value, $targetStatus)
            ->label(__('app.actions.mark_as_status', ['status' => $targetStatus->getLabel()]))
            ->color('gray')
            ->modalIcon(null)
            ->modalAlignment(Alignment::Start)
            ->modalHeading(__('app.actions.mark_as_status', ['status' => $targetStatus->getLabel()]))
            ->modalDescription(fn (Expense $record): string => __('app.ui.confirm_mark_expense_status', [
                'name' => $record->name,
                'status' => $targetStatus->getLabel(),
            ]))
            ->modalSubmitActionLabel(__('app.actions.mark_as_status', ['status' => $targetStatus->getLabel()]))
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
            ->action(function (Expense $record, array $data, ?Component $livewire = null) use ($targetStatus): void {
                $record->applyChanges([...$data, 'status' => $targetStatus]);
                $livewire?->dispatch('expenses-changed');

                Notification::make()
                    ->title(__('app.notifications.expense_marked_as', ['status' => $targetStatus->getLabel()]))
                    ->success()
                    ->send();
            })
            ->visible(fn (Expense $record): bool => $record->status !== $targetStatus && in_array($targetStatus, $record->allowedStatuses(), true));
    }
}
