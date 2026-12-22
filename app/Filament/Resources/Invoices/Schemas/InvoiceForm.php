<?php

namespace App\Filament\Resources\Invoices\Schemas;

use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Support\Billing\Currency;
use App\Support\Billing\InvoiceCalculator;
use App\Support\Billing\PaymentMethod;
use App\Support\Billing\TaxRate;
use App\Support\Data;
use App\Support\Filament\DiscountSelect;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;

class InvoiceForm
{
    /**
     * Configure the invoice form schema.
     */
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components(self::editSchema());
    }

    /**
     * Build the edit invoice schema shared by the modal action and direct edit page.
     *
     * @return list<Component>
     */
    public static function editSchema(): array
    {
        return [
            Hidden::make('subscription_fee')
                ->default(fn (?Invoice $record): float => (float) ($record?->subscription_fee ?? 0))
                ->dehydrated(false),
            Hidden::make('tax')
                ->default(fn (?Invoice $record): float => (float) ($record?->tax ?? 0))
                ->dehydrated(false),
            Hidden::make('total_amount')
                ->default(fn (?Invoice $record): float => (float) ($record?->total_amount ?? 0))
                ->dehydrated(false),
            Hidden::make('paid_amount')
                ->default(fn (?Invoice $record): float => (float) ($record?->paid_amount ?? 0))
                ->dehydrated(false),
            Hidden::make('due_amount')
                ->default(fn (?Invoice $record): float => (float) ($record?->due_amount ?? 0))
                ->dehydrated(false),
            Section::make()
                ->compact()
                ->columns(['default' => 1, 'md' => 3])
                ->columnSpanFull()
                ->schema([
                    TextEntry::make('context_member')
                        ->label(__('app.fields.member'))
                        ->state(fn (?Invoice $record): string => $record?->subscription?->member?->name ?? __('app.placeholders.dash'))
                        ->helperText(fn (?Invoice $record): ?string => $record?->subscription?->member?->code),
                    TextEntry::make('context_plan')
                        ->label(__('app.fields.plan'))
                        ->state(fn (?Invoice $record): string => $record?->subscription?->plan?->name ?? __('app.placeholders.dash'))
                        ->helperText(fn (?Invoice $record): ?string => $record?->subscription?->plan?->code),
                    TextEntry::make('context_membership_period')
                        ->label(__('app.fields.membership_period'))
                        ->state(function (?Invoice $record): string {
                            $startDate = $record?->subscription?->start_date;
                            $endDate = $record?->subscription?->end_date;

                            if ($startDate === null || $endDate === null) {
                                return __('app.placeholders.dash');
                            }

                            return $startDate->format('d M Y').' – '.$endDate->format('d M Y');
                        }),
                ]),
            Grid::make([
                'default' => 1,
                'lg' => 3,
            ])
                ->columnSpanFull()
                ->schema([
                    Group::make()
                        ->columns(2)
                        ->columnSpan(['default' => 1, 'lg' => 2])
                        ->schema([
                            DatePicker::make('date')
                                ->label(__('app.fields.invoice_date'))
                                ->required()
                                ->live()
                                ->default(now()),
                            DatePicker::make('due_date')
                                ->label(__('app.fields.due_date'))
                                ->required()
                                ->live(),
                            DiscountSelect::make('discount')
                                ->live()
                                ->afterStateUpdated(function (Get $get, Set $set, ?Invoice $record): void {
                                    $fee = $record !== null ? (float) $record->subscription_fee : Data::float($get('subscription_fee'));
                                    $discountAmount = InvoiceCalculator::percentageDiscount(
                                        $fee,
                                        Data::float($get('discount')),
                                        ($record ?? new Invoice)->moneyPrecision(),
                                    );

                                    $set('discount_amount', $discountAmount);
                                    self::recalculateInvoiceSummary($get, $set, $record, $fee);
                                }),
                            TextInput::make('discount_amount')
                                ->label(__('app.fields.discount_amount'))
                                ->numeric()
                                ->debounce(300)
                                ->default(0)
                                ->prefix(fn (?Invoice $record): string => Currency::symbol(($record ?? new Invoice)->currencyCode()))
                                ->maxValue(fn (Get $get, ?Invoice $record): float => $record !== null ? (float) $record->subscription_fee : Data::float($get('subscription_fee')))
                                ->afterStateUpdated(function (Get $get, Set $set, $livewire, TextInput $component, ?Invoice $record): void {
                                    $livewire->validateOnly($component->getStatePath());

                                    $fee = $record !== null ? (float) $record->subscription_fee : Data::float($get('subscription_fee'));
                                    $discountAmount = min(
                                        max(Data::float($get('discount_amount')), 0),
                                        $fee,
                                    );

                                    $set('discount', null);
                                    $set('discount_amount', $discountAmount);
                                    self::recalculateInvoiceSummary($get, $set, $record);
                                }),
                            Textarea::make('discount_note')
                                ->label(__('app.fields.discount_note'))
                                ->placeholder(__('app.placeholders.discount_note_example'))
                                ->columnSpanFull(),
                            Radio::make('payment_method')
                                ->label(__('app.fields.payment_channel'))
                                ->options(fn (?Invoice $record): array => ($record && filled($record->payment_method) && ! array_key_exists($record->payment_method, PaymentMethod::options()))
                                    ? [...PaymentMethod::options(), $record->payment_method => PaymentMethod::channelLabel($record->payment_method)]
                                    : PaymentMethod::options())
                                ->default('cash')
                                ->inline()
                                ->inlineLabel(false)
                                ->required()
                                ->columnSpanFull(),
                        ]),
                    Section::make(__('app.titles.payment_summary'))
                        ->columns(1)
                        ->inlineLabel()
                        ->columnSpan(1)
                        ->extraAttributes(['class' => 'gymie-payment-summary'])
                        ->schema([
                            TextEntry::make('summary_fee')
                                ->label(__('app.fields.fee'))
                                ->state(fn (Get $get, ?Invoice $record): string => ($record ?? new Invoice)->formatAmount(Data::float($get('subscription_fee'))))
                                ->alignEnd(),
                            TextEntry::make('summary_admission_fee')
                                ->label(__('app.fields.admission_fee'))
                                ->state(fn (?Invoice $record): string => ($record ?? new Invoice)->formatAmount((float) ($record?->admission_fee ?? 0)))
                                ->alignEnd()
                                ->visible(fn (?Invoice $record): bool => (float) ($record?->admission_fee ?? 0) > 0),
                            TextEntry::make('summary_tax')
                                ->label(fn (?Invoice $record): string => $record?->taxLabel() ?? TaxRate::label(Helpers::getTaxRate()))
                                ->state(fn (Get $get, ?Invoice $record): string => ($record ?? new Invoice)->formatAmount(Data::float($get('tax'))))
                                ->alignEnd()
                                ->visible(fn (Get $get, ?Invoice $record): bool => $record?->tax_rate !== null || Data::float($get('tax')) > 0),
                            TextEntry::make('summary_discount')
                                ->label(fn (Get $get): string => Data::float($get('discount')) > 0
                                    ? __('app.fields.discount_with_rate', ['rate' => Data::float($get('discount'))])
                                    : __('app.fields.discount'))
                                ->state(fn (Get $get, ?Invoice $record): string => '−'.($record ?? new Invoice)->formatAmount(Data::float($get('discount_amount'))))
                                ->alignEnd()
                                ->color('gray')
                                ->visible(fn (Get $get): bool => Data::float($get('discount_amount')) > 0),
                            TextEntry::make('summary_total')
                                ->label(__('app.fields.total'))
                                ->state(fn (Get $get, ?Invoice $record): string => ($record ?? new Invoice)->formatAmount(Data::float($get('total_amount'))))
                                ->alignEnd()
                                ->weight(FontWeight::SemiBold)
                                ->size(TextSize::Large)
                                ->extraEntryWrapperAttributes(['class' => 'gymie-payment-summary-settlement']),
                        ]),
                ]),
        ];
    }

    /**
     * Recalculate all derived invoice amount fields.
     */
    private static function recalculateInvoiceSummary(Get $get, Set $set, ?Invoice $record, ?float $fee = null): void
    {
        $summary = ($record ?? new Invoice)->priceSummary(
            $fee ?? Data::float($get('subscription_fee')),
            Data::float($get('discount_amount')),
            Data::float($get('paid_amount')),
        );

        $set('subscription_fee', $summary['fee']);
        $set('tax', $summary['tax']);
        $set('discount_amount', $summary['discount_amount']);
        $set('total_amount', $summary['total']);
        $set('paid_amount', $summary['paid']);
        $set('due_amount', $summary['due']);
    }
}
