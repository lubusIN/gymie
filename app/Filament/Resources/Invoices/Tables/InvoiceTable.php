<?php

namespace App\Filament\Resources\Invoices\Tables;

use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Subscriptions\RelationManagers\InvoicesRelationManager;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Support\Billing\InvoiceDisplay;
use App\Support\Filament\TableUi;
use Filament\Actions\Action;
use Filament\Support\Enums\FontWeight;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

final class InvoiceTable
{
    public static function configure(Table $table): Table
    {
        return TableUi::dropdownFilters($table)
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with(['subscription.member', 'subscription.plan']))
            ->defaultSort('date', 'desc')
            ->recordUrl(fn (Invoice $record): ?string => (auth()->user()?->can('view', $record) ?? false)
                ? InvoiceResource::getUrl('view', ['record' => $record])
                : null)
            ->columns([
                TextColumn::make('id')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->hiddenOn(InvoicesRelationManager::class),
                TextColumn::make('number')
                    ->label(__('app.fields.invoice_number'))
                    ->weight(FontWeight::Medium)
                    ->description(fn (Invoice $record): ?string => $record->trashed() ? __('app.status.deleted') : null)
                    ->color(fn (Invoice $record): ?string => $record->trashed() ? 'danger' : null)
                    ->wrap(false)
                    ->searchable(),
                TableUi::identityColumn(
                    'subscription.member.name',
                    __('app.fields.member'),
                    fn (Invoice $record): ?string => $record->subscription?->member?->code,
                )
                    ->searchable(query: function (Builder $query, string $search): Builder {
                        return $query->whereHas('subscription.member', fn (Builder $memberQuery): Builder => $memberQuery
                            ->where('name', 'like', "%{$search}%")
                            ->orWhere('code', 'like', "%{$search}%"));
                    })
                    ->hiddenOn(InvoicesRelationManager::class),
                TextColumn::make('date')
                    ->label(__('app.fields.invoice_date'))
                    ->state(fn (Invoice $record): HtmlString|string => TableUi::calendarDate($record->date))
                    ->sortable(),
                TextColumn::make('due_date')
                    ->label(__('app.fields.due_date'))
                    ->state(fn (Invoice $record): HtmlString|string => TableUi::calendarDate($record->due_date))
                    ->description(fn (Invoice $record): ?string => InvoiceDisplay::overdueAge($record))
                    ->color(fn (Invoice $record): ?string => InvoiceDisplay::overdueAge($record) === null ? null : 'danger')
                    ->sortable(),
                TextColumn::make('total_amount')
                    ->label(__('app.fields.total'))
                    ->formatStateUsing(fn ($state, Invoice $record): string => $record->formatAmount($state))
                    ->weight(FontWeight::Medium)
                    ->sortable()
                    ->wrap(false)
                    ->alignEnd(),
                TextColumn::make('due_amount')
                    ->label(__('app.fields.due'))
                    ->formatStateUsing(fn ($state, Invoice $record): string => $record->formatAmount($state))
                    ->color(fn (Invoice $record): ?string => (float) ($record->due_amount ?? 0) <= 0 ? 'gray' : null)
                    ->sortable()
                    ->wrap(false)
                    ->alignEnd(),
                TextColumn::make('status')
                    ->badge(),
                TextColumn::make('subscription_fee')
                    ->label(__('app.fields.fee'))
                    ->formatStateUsing(fn ($state, Invoice $record): string => $record->formatAmount($state))
                    ->sortable()
                    ->wrap(false)
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('discount_amount')
                    ->label(__('app.fields.discount'))
                    ->formatStateUsing(fn ($state, Invoice $record): string => $record->formatAmount($state))
                    ->sortable()
                    ->wrap(false)
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('paid_amount')
                    ->label(__('app.fields.paid'))
                    ->formatStateUsing(fn ($state, Invoice $record): string => $record->formatAmount($state))
                    ->sortable()
                    ->wrap(false)
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('tax')
                    ->label(__('app.fields.tax'))
                    ->formatStateUsing(fn ($state, Invoice $record): string => $record->formatAmount($state))
                    ->sortable()
                    ->wrap(false)
                    ->alignEnd()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('member')
                    ->label(__('app.fields.member'))
                    ->relationship('subscription.member', 'name')
                    ->searchable(),
                SelectFilter::make('plan')
                    ->label(__('app.fields.plan'))
                    ->relationship('subscription.plan', 'name')
                    ->searchable(),
                TableUi::dateRangeFilter(
                    column: 'date',
                    name: 'invoice_date',
                    heading: __('app.fields.invoice_date'),
                    fromKey: 'invoice_from',
                    toKey: 'invoice_until',
                ),
                TableUi::dateRangeFilter(
                    column: 'due_date',
                    name: 'due_date',
                    heading: __('app.fields.due_date'),
                    fromKey: 'due_from',
                    toKey: 'due_until',
                ),
                TableUi::numericRangeFilter(
                    name: 'total_range',
                    column: 'total_amount',
                    heading: __('app.fields.total'),
                    minKey: 'min_total',
                    maxKey: 'max_total',
                    prefix: Helpers::getCurrencySymbol(),
                    formatValue: fn (int|float $value): string => Helpers::formatCurrency((float) $value),
                ),
                TrashedFilter::make()
                    ->visible(fn (): bool => (auth()->user()?->can('restoreAny', Invoice::class) ?? false)
                        || (auth()->user()?->can('forceDeleteAny', Invoice::class) ?? false)),
            ])
            ->emptyStateIcon(
                ! Subscription::exists()
                    ? 'heroicon-o-ticket'
                    : 'heroicon-o-document-text'
            )
            ->emptyStateHeading(function ($livewire): string {
                if (! Subscription::exists()) {
                    return __('app.empty.no_records', ['records' => __('app.resources.subscriptions.plural')]);
                }

                return TableUi::emptyStateHeading(
                    $livewire,
                    Invoice::class,
                    'invoices',
                    ['partial' => __('app.status.partially_paid')],
                );
            })
            ->emptyStateDescription(function ($livewire): string {
                if (! Subscription::exists()) {
                    return __('app.empty.create_to_get_started', ['resource' => __('app.resources.subscriptions.singular')]);
                }

                return TableUi::emptyStateDescription(
                    $livewire,
                    Invoice::class,
                    'invoices',
                    ['partial' => __('app.status.partially_paid')],
                );
            })
            ->emptyStateActions([
                Action::make('create_subscription')
                    ->label(__('app.actions.new', ['resource' => __('app.resources.subscriptions.singular')]))
                    ->url(fn () => SubscriptionResource::getUrl('index'))
                    ->icon('heroicon-o-plus')
                    ->hidden(fn () => Subscription::exists()),
            ])
            ->recordActions([
                InvoiceTableActions::make(),
            ])
            ->toolbarActions([]);
    }
}
