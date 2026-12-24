<?php

namespace App\Filament\Resources\Expenses\Schemas;

use App\Enums\ExpensePaymentMethod;
use App\Helpers\Helpers;
use App\Models\Expense;
use App\Support\AppConfig;
use Filament\Actions\Action;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Illuminate\Support\Carbon;
use Spatie\Activitylog\Models\Activity;

class ExpenseInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Grid::make([
                    'default' => 1,
                    'sm' => 2,
                ])
                    ->extraAttributes(['class' => 'gymie-adaptive-details'])
                    ->schema([
                        TextEntry::make('category')
                            ->label(__('app.fields.category'))
                            ->formatStateUsing(fn (?string $state): string => Helpers::getExpenseCategoryLabel($state)
                                ?? (filled($state) ? $state : __('app.placeholders.dash'))),
                        TextEntry::make('amount')
                            ->label(__('app.fields.amount'))
                            ->formatStateUsing(fn ($state): string => Helpers::formatCurrency((float) $state))
                            ->weight(FontWeight::SemiBold),
                        TextEntry::make('vendor')
                            ->label(__('app.fields.vendor'))
                            ->columnSpanFull()
                            ->visible(fn (Expense $record): bool => filled($record->vendor)),
                        TextEntry::make('date')
                            ->label(__('app.fields.expense_date'))
                            ->date('d M Y'),
                        TextEntry::make('due_date')
                            ->label(__('app.fields.due_date'))
                            ->date('d M Y')
                            ->placeholder(__('app.placeholders.dash')),
                        TextEntry::make('notes')
                            ->label(__('app.fields.note'))
                            ->extraAttributes(['class' => 'gymie-infolist-stacked break-words'])
                            ->columnSpanFull()
                            ->visible(fn (Expense $record): bool => filled($record->notes)),
                        TextEntry::make('receipt_path')
                            ->label(__('app.fields.receipt'))
                            ->formatStateUsing(fn (Expense $record): string => $record->receiptFilename())
                            ->icon('heroicon-o-paper-clip')
                            ->url(fn (Expense $record): string => route('expenses.receipts.preview', $record))
                            ->openUrlInNewTab()
                            ->suffixActions([
                                Action::make('preview_receipt')
                                    ->label(__('app.actions.view', ['resource' => __('app.fields.receipt')]))
                                    ->icon('heroicon-o-eye')
                                    ->url(fn (Expense $record): string => route('expenses.receipts.preview', $record))
                                    ->openUrlInNewTab(),
                                Action::make('download_receipt')
                                    ->label(__('app.actions.download'))
                                    ->icon('heroicon-o-arrow-down-tray')
                                    ->url(fn (Expense $record): string => route('expenses.receipts.download', $record)),
                            ])
                            ->visible(fn (Expense $record): bool => $record->hasReceipt() && (auth()->user()?->can('view', $record) ?? false))
                            ->columnSpanFull(),
                    ]),
                Section::make(__('app.titles.payment_details'))
                    ->compact()
                    ->extraAttributes(['class' => 'gymie-adaptive-details'], merge: true)
                    ->columns([
                        'default' => 1,
                        'sm' => 2,
                    ])
                    ->visible(fn (Expense $record): bool => self::hasRecordedPayment($record) || self::latestReversal($record) !== null)
                    ->schema([
                        TextEntry::make('paid_at')
                            ->label(__('app.fields.paid_at'))
                            ->dateTime('d M Y, h:i A', AppConfig::timezone())
                            ->placeholder(__('app.placeholders.dash'))
                            ->visible(fn (Expense $record): bool => self::hasRecordedPayment($record)),
                        TextEntry::make('payment_method')
                            ->label(__('app.fields.payment_method'))
                            ->formatStateUsing(fn (?string $state): string => ExpensePaymentMethod::tryFrom((string) $state)?->getLabel() ?? __('app.placeholders.dash'))
                            ->placeholder(__('app.placeholders.dash'))
                            ->visible(fn (Expense $record): bool => self::hasRecordedPayment($record)),
                        TextEntry::make('payment_reference')
                            ->label(__('app.fields.payment_reference'))
                            ->columnSpanFull()
                            ->visible(fn (Expense $record): bool => self::hasRecordedPayment($record) && filled($record->payment_reference)),
                        TextEntry::make('reversed_at')
                            ->label(__('app.fields.reversed_at'))
                            ->state(fn (Expense $record): ?string => self::latestReversal($record)?->created_at
                                ?->copy()
                                ->timezone(AppConfig::timezone())
                                ->format('d M Y, h:i A'))
                            ->placeholder(__('app.placeholders.dash'))
                            ->visible(fn (Expense $record): bool => self::latestReversal($record) !== null),
                        TextEntry::make('reversed_by')
                            ->label(__('app.fields.reversed_by'))
                            ->state(fn (Expense $record): ?string => self::latestReversal($record)?->causer?->name)
                            ->placeholder(__('app.placeholders.dash'))
                            ->visible(fn (Expense $record): bool => self::latestReversal($record) !== null),
                        TextEntry::make('reversal_reason')
                            ->label(__('app.fields.reversal_reason'))
                            ->extraAttributes(['class' => 'gymie-infolist-stacked break-words'])
                            ->state(fn (Expense $record): ?string => self::latestReversal($record)?->getExtraProperty('reason'))
                            ->placeholder(__('app.placeholders.dash'))
                            ->columnSpanFull()
                            ->visible(fn (Expense $record): bool => self::latestReversal($record) !== null),
                        TextEntry::make('prior_payment')
                            ->label(__('app.fields.prior_payment'))
                            ->state(fn (Expense $record): string => self::formatPriorPayment(self::latestReversal($record)))
                            ->columnSpanFull()
                            ->visible(fn (Expense $record): bool => self::latestReversal($record) !== null),
                    ]),
            ]);
    }

    private static function hasRecordedPayment(Expense $record): bool
    {
        return $record->paid_at !== null
            || filled($record->payment_method)
            || filled($record->payment_reference);
    }

    private static function latestReversal(Expense $record): ?Activity
    {
        return Activity::query()
            ->forSubject($record)
            ->forEvent('payment_reversed')
            ->with('causer')
            ->latest('id')
            ->first();
    }

    private static function formatPriorPayment(?Activity $reversal): string
    {
        if (! $reversal) {
            return __('app.placeholders.dash');
        }

        /** @var array{amount?: mixed, paid_at?: mixed, payment_method?: mixed, payment_reference?: mixed} $previous */
        $previous = $reversal->getExtraProperty('previous') ?? [];
        $parts = [];

        if (filled($previous['paid_at'] ?? null)) {
            $parts[] = Carbon::parse((string) $previous['paid_at'], 'UTC')
                ->timezone(AppConfig::timezone())
                ->format('d M Y, h:i A');
        }

        if (filled($previous['payment_method'] ?? null)) {
            $method = ExpensePaymentMethod::tryFrom((string) $previous['payment_method'])?->getLabel()
                ?? (string) $previous['payment_method'];
            $parts[] = $method;
        }

        if (filled($previous['payment_reference'] ?? null)) {
            $parts[] = (string) $previous['payment_reference'];
        }

        return $parts !== [] ? implode(' · ', $parts) : __('app.placeholders.dash');
    }
}
