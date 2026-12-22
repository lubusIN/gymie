<?php

namespace App\Filament\Resources\Expenses\Schemas;

use App\Enums\ExpensePaymentMethod;
use App\Enums\Status;
use App\Helpers\Helpers;
use App\Models\Expense;
use App\Support\AppConfig;
use App\Support\Filament\ExpenseCategorySelect;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\RawJs;

class ExpenseForm
{
    /**
     * @return array<string, string>
     */
    public static function getStatusOptions(?Expense $expense = null): array
    {
        $options = [];
        foreach (($expense ?? new Expense)->allowedStatuses() as $status) {
            $options[$status->value] = $status->getLabel();
        }

        return $options;
    }

    /**
     * Configure the expense form schema.
     */
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Grid::make([
                    'default' => 1,
                    'sm' => 2,
                ])
                    ->schema([
                        TextInput::make('name')
                            ->label(__('app.fields.expense_name'))
                            ->placeholder(__('app.placeholders.expense_name_example'))
                            ->required()
                            ->maxLength(255),
                        ExpenseCategorySelect::make('category')
                            ->placeholder(__('app.placeholders.select_category'))
                            ->required(),
                        TextInput::make('vendor')
                            ->label(__('app.fields.vendor'))
                            ->placeholder(__('app.placeholders.vendor_name'))
                            ->maxLength(255),
                        TextInput::make('amount')
                            ->label(__('app.fields.amount'))
                            ->disabled(fn (?Expense $record): bool => $record?->status === Status::Paid)
                            ->prefix(Helpers::getCurrencySymbol())
                            ->mask(RawJs::make('$money($input)'))
                            ->stripCharacters([','])
                            ->numeric()
                            ->minValue(0)
                            ->required(),
                        DatePicker::make('date')
                            ->label(__('app.fields.expense_date'))
                            ->default(fn (): string => now()->timezone(AppConfig::timezone())->toDateString())
                            ->required(),
                        DatePicker::make('due_date')
                            ->label(__('app.fields.due_date'))
                            ->placeholder(__('app.placeholders.optional_due_date')),
                        Select::make('status')
                            ->label(__('app.fields.status'))
                            ->options(fn (?Expense $record): array => static::getStatusOptions($record))
                            ->disabled(fn (?Expense $record): bool => in_array($record?->status, [Status::Paid, Status::Cancelled], true))
                            ->default(Status::Pending->value)
                            ->live()
                            ->afterStateUpdated(function (Get $get, Set $set, ?string $state): void {
                                if ($state === Status::Paid->value) {
                                    if (blank($get('paid_at'))) {
                                        $set('paid_at', now()->utc()->toDateTimeString());
                                    }

                                    return;
                                }

                                $set('paid_at', null);
                                $set('payment_method', null);
                                $set('payment_reference', null);
                            })
                            ->required(),
                        Textarea::make('notes')
                            ->label(__('app.fields.note'))
                            ->placeholder(__('app.placeholders.optional_note'))
                            ->rows(2),
                        Grid::make([
                            'default' => 1,
                            'sm' => 3,
                        ])
                            ->columnSpanFull()
                            ->visible(fn (Get $get): bool => $get('status') === Status::Paid->value)
                            ->schema([
                                DateTimePicker::make('paid_at')
                                    ->label(__('app.fields.paid_at'))
                                    ->disabled(fn (?Expense $record): bool => $record?->status === Status::Paid)
                                    ->seconds(false)
                                    ->timezone(AppConfig::timezone())
                                    ->required(fn (Get $get): bool => $get('status') === Status::Paid->value),
                                Select::make('payment_method')
                                    ->label(__('app.fields.payment_method'))
                                    ->disabled(fn (?Expense $record): bool => $record?->status === Status::Paid)
                                    ->options(ExpensePaymentMethod::class)
                                    ->required(fn (Get $get): bool => $get('status') === Status::Paid->value),
                                TextInput::make('payment_reference')
                                    ->label(__('app.fields.payment_reference'))
                                    ->disabled(fn (?Expense $record): bool => $record?->status === Status::Paid)
                                    ->placeholder(__('app.placeholders.payment_reference'))
                                    ->maxLength(255),
                            ]),
                        FileUpload::make('receipt_path')
                            ->label(__('app.fields.receipt'))
                            ->disk('local')
                            ->directory('expenses/receipts')
                            ->visibility('private')
                            ->acceptedFileTypes([
                                'application/pdf',
                                'image/jpeg',
                                'image/png',
                                'image/webp',
                            ])
                            ->maxSize(5120)
                            ->preventFilePathTampering()
                            ->previewable(false)
                            ->openable(false)
                            ->downloadable(false)
                            ->columnSpanFull(),
                    ]),
            ]);
    }
}
