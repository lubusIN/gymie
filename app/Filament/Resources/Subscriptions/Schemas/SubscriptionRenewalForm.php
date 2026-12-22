<?php

namespace App\Filament\Resources\Subscriptions\Schemas;

use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\Subscriptions\SubscriptionRenewalService;
use App\Support\AppConfig;
use App\Support\Billing\PaymentMethod;
use App\Support\Data;
use App\Support\Filament\DiscountSelect;
use Carbon\Carbon;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Validation\ValidationException;

final class SubscriptionRenewalForm
{
    /**
     * @return array<int, Component>
     */
    public static function schema(Subscription $record): array
    {
        $today = Carbon::today(AppConfig::timezone())->toDateString();
        $defaultStartDate = max(
            $today,
            $record->end_date?->copy()->addDay()->toDateString() ?? $today,
        );

        $record->loadMissing('member');
        $member = $record->member;

        return [
            Grid::make(['default' => 1, 'sm' => 2, 'lg' => 10])
                ->columnSpanFull()
                ->schema([
                    ...($member instanceof Member ? [
                        TextEntry::make('member_display')
                            ->label(__('app.fields.member'))
                            ->columnSpan(['default' => 1, 'sm' => 1, 'lg' => 3])
                            ->state("{$member->code} - {$member->name}"),
                    ] : []),
                    Select::make('plan_id')
                        ->label(__('app.fields.plan'))
                        ->options(fn (): array => Plan::query()
                            ->orderBy('name')
                            ->get()
                            ->mapWithKeys(fn (Plan $plan): array => [
                                $plan->id => SubscriptionFormSupport::planOptionLabel($plan),
                            ])
                            ->all())
                        ->default($record->plan_id)
                        ->live()
                        ->afterStateUpdated(function (Get $get, Set $set): void {
                            SubscriptionFormSupport::updateEndDate($get, $set);

                            $fee = SubscriptionFormSupport::planFee($get);
                            $discountPct = SubscriptionFormSupport::floatState($get, 'discount');
                            if ($discountPct > 0) {
                                $set('discount_amount', SubscriptionFormSupport::percentageDiscount($fee, $discountPct));
                            }

                            self::recalculateInvoiceSummary($get, $set);
                        })
                        ->required()
                        ->columnSpan($member instanceof Member
                            ? ['default' => 1, 'sm' => 1, 'lg' => 3]
                            : ['default' => 1, 'sm' => 2, 'lg' => 6]),
                    DatePicker::make('start_date')
                        ->label(__('app.fields.start_date'))
                        ->columnSpan(['default' => 1, 'sm' => 1, 'lg' => 2])
                        ->placeholder(null)
                        ->default($defaultStartDate)
                        ->live()
                        ->afterStateUpdated(function (Get $get, Set $set): void {
                            SubscriptionFormSupport::updateEndDate($get, $set);

                            self::recalculateInvoiceSummary($get, $set);
                        })
                        ->required(),
                    DatePicker::make('end_date')
                        ->label(__('app.fields.end_date'))
                        ->columnSpan(['default' => 1, 'sm' => 1, 'lg' => 2])
                        ->placeholder(null)
                        ->disabled()
                        ->dehydrated()
                        ->default(fn (Get $get): string => SubscriptionFormSupport::subscriptionEndDate($get))
                        ->required(),
                ]),
            Section::make(__('app.titles.invoice_details'))
                ->columns(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Group::make()
                        ->columns(['default' => 1, 'sm' => 2])
                        ->columnSpan(['default' => 1, 'lg' => 2])
                        ->schema([
                            Hidden::make('subscription_fee')
                                ->default(fn (Get $get): float => SubscriptionFormSupport::planFee($get))
                                ->dehydrated(),
                            Hidden::make('tax')
                                ->default(0)
                                ->dehydrated(),
                            Hidden::make('total_amount')
                                ->default(0)
                                ->dehydrated(),
                            Hidden::make('due_amount')
                                ->default(0)
                                ->dehydrated()
                                ->afterStateHydrated(fn (Get $get, Set $set) => self::recalculateInvoiceSummary($get, $set)),
                            TextInput::make('invoice_number')
                                ->label(__('app.fields.invoice_number'))
                                ->readOnly()
                                ->disabled()
                                ->dehydrated(false)
                                ->default(fn (Get $get) => Helpers::previewLastNumber(
                                    'invoice',
                                    Invoice::class,
                                    SubscriptionFormSupport::stringState($get, 'invoice_date'),
                                )),
                            DatePicker::make('invoice_date')
                                ->label(__('app.fields.invoice_date'))
                                ->placeholder(null)
                                ->default($today)
                                ->live()
                                ->afterStateUpdated(function (Get $get, Set $set, ?string $state): void {
                                    $set('invoice_number', Helpers::previewLastNumber(
                                        'invoice',
                                        Invoice::class,
                                        $state,
                                    ));

                                    if (blank($get('invoice_due_date'))) {
                                        $set('invoice_due_date', $state);
                                    }
                                })
                                ->required(),
                            DatePicker::make('invoice_due_date')
                                ->label(__('app.fields.due_date'))
                                ->placeholder(null)
                                ->default($today)
                                ->required(),
                            DiscountSelect::make('discount')
                                ->afterStateUpdated(function (Get $get, Set $set): void {
                                    $fee = SubscriptionFormSupport::planFee($get);
                                    $discountPct = SubscriptionFormSupport::floatState($get, 'discount');
                                    $discountAmount = SubscriptionFormSupport::percentageDiscount($fee, $discountPct);
                                    $set('discount_amount', $discountAmount);

                                    self::recalculateInvoiceSummary($get, $set);
                                }),
                            TextInput::make('discount_amount')
                                ->label(__('app.fields.discount_amount'))
                                ->numeric()
                                ->minValue(0)
                                ->maxValue(fn (Get $get): float => SubscriptionFormSupport::planFee($get))
                                ->debounce(300)
                                ->default(0)
                                ->prefix(Helpers::getCurrencySymbol())
                                ->afterStateUpdated(function (Get $get, Set $set, $livewire, TextInput $component): void {
                                    $livewire->validateOnly($component->getStatePath());

                                    $fee = SubscriptionFormSupport::planFee($get);
                                    $entered = SubscriptionFormSupport::floatState($get, 'discount_amount');
                                    $set('discount', null);
                                    $set('discount_amount', min(max($entered, 0), $fee));

                                    self::recalculateInvoiceSummary($get, $set);
                                }),
                            TextInput::make('paid_amount')
                                ->label(__('app.fields.paid_amount'))
                                ->numeric()
                                ->minValue(0)
                                ->debounce(300)
                                ->default(0)
                                ->prefix(Helpers::getCurrencySymbol())
                                ->visible(fn (Get $get): bool => ! PaymentMethod::isOnline(SubscriptionFormSupport::stringState($get, 'payment_method')))
                                ->afterStateUpdated(function (Get $get, Set $set): void {
                                    self::recalculateInvoiceSummary($get, $set);
                                }),
                            Grid::make(['default' => 1, 'sm' => 2])
                                ->columnSpanFull()
                                ->extraAttributes(['class' => 'items-start'])
                                ->schema([
                                    Textarea::make('discount_note')
                                        ->label(__('app.fields.discount_note'))
                                        ->placeholder(__('app.placeholders.discount_note_renewal_example'))
                                        ->rows(2)
                                        ->visible(fn (Get $get): bool => SubscriptionFormSupport::floatState($get, 'discount') > 0
                                            || SubscriptionFormSupport::floatState($get, 'discount_amount') > 0),
                                    Radio::make('payment_method')
                                        ->label(__('app.fields.payment_method'))
                                        ->options(PaymentMethod::options())
                                        ->default('cash')
                                        ->inline()
                                        ->inlineLabel(false)
                                        ->live()
                                        ->afterStateUpdated(function (Get $get, Set $set, ?string $state): void {
                                            if (PaymentMethod::isOnline($state)) {
                                                $set('paid_amount', 0);
                                            }

                                            self::recalculateInvoiceSummary($get, $set);
                                        })
                                        ->required(),
                                ]),
                        ]),
                    SubscriptionFormSupport::summaryFieldset(),
                ]),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function handle(
        SubscriptionRenewalService $subscriptionRenewalService,
        Subscription $record,
        array $data,
    ): void {
        try {
            $result = $subscriptionRenewalService->renew($record, [
                'plan_id' => Data::int($data['plan_id'] ?? null),
                'start_date' => Data::string($data['start_date'] ?? null),
                'end_date' => Data::nullableString($data['end_date'] ?? null),
                'invoice' => [
                    'number' => null,
                    'date' => Data::nullableString($data['invoice_date'] ?? null),
                    'due_date' => Data::nullableString($data['invoice_due_date'] ?? null),
                    'payment_method' => Data::nullableString($data['payment_method'] ?? null),
                    'discount' => Data::float($data['discount'] ?? 0),
                    'discount_amount' => Data::float($data['discount_amount'] ?? 0),
                    'discount_note' => Data::nullableString($data['discount_note'] ?? null),
                    'paid_amount' => Data::float($data['paid_amount'] ?? 0),
                ],
            ]);
        } catch (ValidationException $exception) {
            Notification::make()->title($exception->getMessage())->warning()->send();

            return;
        }

        Notification::make()
            ->title(__('app.notifications.subscription_renewed_title'))
            ->body(__('app.notifications.subscription_renewed_body', [
                'invoice_number' => (string) $result['invoice']->number,
            ]))
            ->success()
            ->send();
    }

    private static function recalculateInvoiceSummary(Get $get, Set $set): void
    {
        SubscriptionFormSupport::recalculateInvoiceSummary(
            $get,
            $set,
            SubscriptionFormSupport::planFee($get),
        );
    }
}
