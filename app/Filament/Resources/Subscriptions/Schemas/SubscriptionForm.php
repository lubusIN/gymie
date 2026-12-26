<?php

namespace App\Filament\Resources\Subscriptions\Schemas;

use App\Filament\Resources\Members\Pages\CreateMember;
use App\Filament\Resources\Members\RelationManagers\SubscriptionsRelationManager;
use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Support\Billing\AdmissionFee;
use App\Support\Billing\PaymentMethod;
use App\Support\Data;
use App\Support\Filament\DiscountSelect;
use Filament\Actions\CreateAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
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
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class SubscriptionForm
{
    public static function configure(Schema $schema, ?Member $fixedMember = null): Schema
    {
        if ($schema->getRecord() === null) {
            $schema->model(Subscription::class);
        }

        return $schema
            ->columns(1)
            ->components([
                Hidden::make('submission_key')
                    ->default(fn (): string => (string) Str::uuid())
                    ->dehydrated(),
                ...self::subscriptionDetailsFields(includeMember: true, fixedMember: $fixedMember),
                self::invoiceSection($fixedMember),
            ]);
    }

    /**
     * @return list<Component>
     */
    public static function subscriptionDetailsFields(bool $includeMember = true, ?Member $fixedMember = null): array
    {
        $memberField = [];

        if ($includeMember) {
            $memberField = $fixedMember instanceof Member
                ? [
                    Hidden::make('member_id')
                        ->default($fixedMember->id)
                        ->dehydrated(),
                    TextEntry::make('member_display')
                        ->label(__('app.fields.member'))
                        ->columnSpan(['default' => 1, 'sm' => 1, 'lg' => 3])
                        ->state("{$fixedMember->code} - {$fixedMember->name}"),
                ]
                : [
                    Select::make('member_id')
                        ->columnSpan(['default' => 1, 'sm' => 1, 'lg' => 3])
                        ->relationship('member', 'name')
                        ->placeholder(__('app.placeholders.select_member'))
                        ->getOptionLabelFromRecordUsing(fn (Member $record): string => "{$record->code} - {$record->name}")
                        ->hiddenOn([SubscriptionsRelationManager::class, CreateMember::class])
                        ->disabled(fn (?Subscription $record): bool => $record instanceof Subscription && $record->exists && $record->hasAssociatedInvoice())
                        ->live()
                        ->afterStateUpdated(function (Get $get, Set $set, mixed $state): void {
                            $member = is_numeric($state) ? Member::find((int) $state) : null;
                            $configuredAdmissionFee = AdmissionFee::applicableForMember($member);
                            $fee = SubscriptionFormSupport::planFee($get);

                            foreach (self::invoiceItems($get) as $invoiceKey => $invoice) {
                                $discountRate = Data::float($invoice['discount'] ?? null);
                                $discount = $discountRate > 0
                                    ? SubscriptionFormSupport::percentageDiscount($fee, $discountRate)
                                    : Data::float($invoice['discount_amount'] ?? null);
                                $paid = PaymentMethod::isOnline(Data::nullableString($invoice['payment_method'] ?? null))
                                    ? 0.0
                                    : Data::float($invoice['paid_amount'] ?? 0);
                                $summary = (new Invoice)->priceSummary($fee, $discount, $paid, $configuredAdmissionFee);
                                $invoiceKey = (string) $invoiceKey;

                                $set("invoices.{$invoiceKey}.configured_admission_fee", $configuredAdmissionFee);
                                $set("invoices.{$invoiceKey}.expected_configured_admission_fee", $configuredAdmissionFee);
                                $set("invoices.{$invoiceKey}.admission_fee", $configuredAdmissionFee);
                                $set("invoices.{$invoiceKey}.admission_fee_adjustment_reason", null);
                                $set("invoices.{$invoiceKey}.subscription_fee", $summary['fee']);
                                $set("invoices.{$invoiceKey}.tax", $summary['tax']);
                                $set("invoices.{$invoiceKey}.discount_amount", $summary['discount_amount']);
                                $set("invoices.{$invoiceKey}.total_amount", $summary['total']);
                                $set("invoices.{$invoiceKey}.paid_amount", $summary['paid']);
                                $set("invoices.{$invoiceKey}.due_amount", $summary['due']);
                            }
                        })
                        ->required(),
                ];
        }

        return [
            Grid::make(['default' => 1, 'sm' => 2, 'lg' => 10])
                ->columnSpanFull()
                ->schema([
                    ...$memberField,
                    Select::make('plan_id')
                        ->columnSpan(fn ($livewire): array => (! $includeMember
                            || $livewire instanceof SubscriptionsRelationManager
                            || $livewire instanceof CreateMember)
                            ? ['default' => 1, 'sm' => 2, 'lg' => 6]
                            : ['default' => 1, 'sm' => 1, 'lg' => 3])
                        ->relationship('plan', 'name')
                        ->placeholder(__('app.placeholders.select_plan'))
                        ->searchable(['code', 'name'])
                        ->disabled(fn (?Subscription $record): bool => $record instanceof Subscription && $record->exists && $record->hasAssociatedInvoice())
                        ->live()
                        ->getOptionLabelFromRecordUsing(fn (Plan $record): string => SubscriptionFormSupport::planOptionLabel($record))
                        ->afterStateUpdated(function (Get $get, Set $set): void {
                            $fee = SubscriptionFormSupport::planFee($get);
                            foreach (self::invoiceItems($get) as $invoiceKey => $invoice) {
                                $discountRate = Data::float($invoice['discount'] ?? null);
                                $discount = $discountRate > 0
                                    ? SubscriptionFormSupport::percentageDiscount($fee, $discountRate)
                                    : Data::float($invoice['discount_amount'] ?? null);
                                $summary = (new Invoice)->priceSummary(
                                    $fee,
                                    $discount,
                                    Data::float($invoice['paid_amount'] ?? 0),
                                    Data::float($invoice['admission_fee'] ?? 0),
                                );
                                $invoiceKey = (string) $invoiceKey;

                                $set("invoices.{$invoiceKey}.subscription_fee", $summary['fee']);
                                $set("invoices.{$invoiceKey}.tax", $summary['tax']);
                                $set("invoices.{$invoiceKey}.discount_amount", $summary['discount_amount']);
                                $set("invoices.{$invoiceKey}.total_amount", $summary['total']);
                                $set("invoices.{$invoiceKey}.paid_amount", $summary['paid']);
                                $set("invoices.{$invoiceKey}.due_amount", $summary['due']);
                            }

                            SubscriptionFormSupport::updateEndDate($get, $set);
                        })
                        ->required(),
                    DatePicker::make('start_date')
                        ->label(__('app.fields.start_date'))
                        ->columnSpan(['default' => 1, 'sm' => 1, 'lg' => 2])
                        ->placeholder(null)
                        ->live()
                        ->required()
                        ->default(now())
                        ->afterStateUpdated(fn (Get $get, Set $set) => SubscriptionFormSupport::updateEndDate($get, $set)),
                    DatePicker::make('end_date')
                        ->label(__('app.fields.end_date'))
                        ->columnSpan(['default' => 1, 'sm' => 1, 'lg' => 2])
                        ->placeholder(null)
                        ->live()
                        ->disabled()
                        ->dehydrated()
                        ->default(fn (Get $get): string => SubscriptionFormSupport::subscriptionEndDate($get))
                        ->afterStateHydrated(fn (Get $get, Set $set) => SubscriptionFormSupport::updateEndDate($get, $set)),
                ]),
        ];
    }

    public static function invoiceSection(?Member $fixedMember = null, bool $isNewMember = false): Section
    {
        $defaultAdmissionFee = static function () use ($fixedMember, $isNewMember): float {
            if ($isNewMember) {
                return Helpers::getAdmissionFee();
            }

            return $fixedMember instanceof Member
                ? AdmissionFee::applicableForMember($fixedMember)
                : 0.0;
        };

        return Section::make(__('app.titles.invoice_details'))
            ->hiddenOn('edit')
            ->columnSpanFull()
            ->schema([
                Repeater::make('invoices')
                    ->relationship('invoices')
                    ->itemLabel('')
                    ->hiddenLabel()
                    ->columnSpanFull()
                    ->minItems(1)
                    ->defaultItems(1)
                    ->maxItems(1)
                    ->addable(false)
                    ->deletable(false)
                    ->columns(['default' => 1, 'lg' => 3])
                    ->extraAttributes(['class' => 'gymie-flat-repeater'])
                    ->mutateRelationshipDataBeforeCreateUsing(
                        fn (array $data): array => SubscriptionFormSupport::applyResolvedAdmissionFee($data, $isNewMember),
                    )
                    ->schema([
                        Group::make()
                            ->columns(['default' => 1, 'sm' => 2])
                            ->columnSpan(['default' => 1, 'lg' => 2])
                            ->schema([
                                Hidden::make('subscription_fee')
                                    ->default(0)
                                    ->dehydrated(),
                                Hidden::make('configured_admission_fee')
                                    ->default($defaultAdmissionFee)
                                    ->dehydrated(false),
                                Hidden::make('expected_configured_admission_fee')
                                    ->default($defaultAdmissionFee)
                                    ->dehydrated(),
                                Hidden::make('tax')
                                    ->default(0)
                                    ->dehydrated(),
                                Hidden::make('total_amount')
                                    ->default(0)
                                    ->dehydrated(),
                                Hidden::make('due_amount')
                                    ->default(0)
                                    ->dehydrated(),
                                TextInput::make('number')
                                    ->label(__('app.fields.invoice_number'))
                                    ->readOnly()
                                    ->disabled()
                                    ->dehydrated(false)
                                    ->default(fn (Get $get) => Helpers::previewLastNumber(
                                        'invoice',
                                        Invoice::class,
                                        SubscriptionFormSupport::stringState($get, 'date'),
                                    )),
                                DatePicker::make('date')
                                    ->label(__('app.fields.date'))
                                    ->placeholder(null)
                                    ->required()
                                    ->live()
                                    ->default(now()),
                                DatePicker::make('due_date')
                                    ->label(__('app.fields.due_date'))
                                    ->placeholder(null)
                                    ->required()
                                    ->live(),
                                DiscountSelect::make('discount')
                                    ->afterStateUpdated(function (Get $get, Set $set): void {
                                        $fee = SubscriptionFormSupport::floatState($get, 'subscription_fee');
                                        $discountPct = SubscriptionFormSupport::floatState($get, 'discount');
                                        $discountAmount = SubscriptionFormSupport::percentageDiscount($fee, $discountPct);

                                        $set('discount_amount', $discountAmount);
                                        SubscriptionFormSupport::recalculateInvoiceSummary($get, $set);
                                    }),
                                TextInput::make('discount_amount')
                                    ->label(__('app.fields.discount_amount'))
                                    ->numeric()
                                    ->debounce(300)
                                    ->default(0)
                                    ->prefix(Helpers::getCurrencySymbol())
                                    ->maxValue(fn (Get $get): float => SubscriptionFormSupport::floatState($get, 'subscription_fee'))
                                    ->afterStateUpdated(function (Get $get, Set $set, $livewire, TextInput $component): void {
                                        $livewire->validateOnly($component->getStatePath());

                                        $fee = SubscriptionFormSupport::floatState($get, 'subscription_fee');
                                        $entered = SubscriptionFormSupport::floatState($get, 'discount_amount');
                                        $set('discount', null);
                                        $set('discount_amount', min(max($entered, 0), $fee));

                                        SubscriptionFormSupport::recalculateInvoiceSummary($get, $set);
                                    }),
                                TextInput::make('paid_amount')
                                    ->label(__('app.fields.paid_amount'))
                                    ->numeric()
                                    ->minValue(0)
                                    ->debounce(300)
                                    ->default(0)
                                    ->prefix(Helpers::getCurrencySymbol())
                                    ->visible(fn (Get $get): bool => ! PaymentMethod::isOnline(SubscriptionFormSupport::stringState($get, 'payment_method')))
                                    ->afterStateUpdated(function (Get $get, Set $set, $livewire, TextInput $component): void {
                                        $livewire->validateOnly($component->getStatePath());
                                        SubscriptionFormSupport::recalculateInvoiceSummary($get, $set);
                                    }),
                                TextInput::make('admission_fee')
                                    ->label(__('app.fields.admission_fee'))
                                    ->numeric()
                                    ->minValue(0)
                                    ->maxValue(fn (Get $get): float => SubscriptionFormSupport::floatState($get, 'configured_admission_fee'))
                                    ->debounce(300)
                                    ->default($defaultAdmissionFee)
                                    ->prefix(Helpers::getCurrencySymbol())
                                    ->visible(fn (Get $get): bool => SubscriptionFormSupport::floatState($get, 'configured_admission_fee') > 0)
                                    ->disabled(fn (): bool => ! AdmissionFee::canAdjust(auth()->user()))
                                    ->dehydrated()
                                    ->helperText(fn (Get $get): ?string => SubscriptionFormSupport::floatState($get, 'admission_fee') < SubscriptionFormSupport::floatState($get, 'configured_admission_fee')
                                        ? __('app.help.admission_fee_configured', ['amount' => Helpers::formatCurrency(SubscriptionFormSupport::floatState($get, 'configured_admission_fee'))])
                                        : null)
                                    ->afterStateUpdated(function (Get $get, Set $set, $livewire, TextInput $component): void {
                                        $livewire->validateOnly($component->getStatePath());

                                        $configured = SubscriptionFormSupport::floatState($get, 'configured_admission_fee');
                                        $entered = SubscriptionFormSupport::floatState($get, 'admission_fee');
                                        $clamped = min(max($entered, 0.0), $configured);
                                        $set('admission_fee', $clamped);

                                        if ($clamped >= $configured) {
                                            $set('admission_fee_adjustment_reason', null);
                                        }

                                        SubscriptionFormSupport::recalculateInvoiceSummary($get, $set, admissionFee: $clamped);
                                    }),
                                Textarea::make('admission_fee_adjustment_reason')
                                    ->label(__('app.fields.admission_fee_adjustment_reason'))
                                    ->placeholder(__('app.placeholders.admission_fee_adjustment_reason'))
                                    ->rows(2)
                                    ->maxLength(500)
                                    ->visible(fn (Get $get): bool => SubscriptionFormSupport::floatState($get, 'configured_admission_fee') > 0
                                        && SubscriptionFormSupport::floatState($get, 'admission_fee') < SubscriptionFormSupport::floatState($get, 'configured_admission_fee'))
                                    ->required(fn (Get $get): bool => SubscriptionFormSupport::floatState($get, 'configured_admission_fee') > 0
                                        && SubscriptionFormSupport::floatState($get, 'admission_fee') < SubscriptionFormSupport::floatState($get, 'configured_admission_fee')),
                                Grid::make(['default' => 1, 'sm' => 2])
                                    ->columnSpanFull()
                                    ->extraAttributes(['class' => 'items-start'])
                                    ->schema([
                                        Textarea::make('discount_note')
                                            ->label(__('app.fields.discount_note'))
                                            ->placeholder(__('app.placeholders.discount_note_example'))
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

                                                SubscriptionFormSupport::recalculateInvoiceSummary($get, $set);
                                            })
                                            ->required(),
                                    ]),
                            ]),
                        SubscriptionFormSupport::summaryFieldset(),
                    ]),
            ]);
    }

    public static function configureCreateAction(CreateAction $action): CreateAction
    {
        return $action
            ->modalHeading(__('app.actions.new', ['resource' => mb_strtolower(__('app.resources.subscriptions.singular'))]))
            ->modalIcon(null)
            ->modalWidth(Width::SixExtraLarge)
            ->extraModalWindowAttributes(['class' => 'gymie-mobile-fullscreen-modal'])
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->closeModalByClickingAway(false)
            ->schema(fn (Schema $schema): Schema => self::configure($schema->model(Subscription::class)))
            ->action(function (CreateAction $action, array $data, Schema $schema, $livewire): void {
                $submissionKey = $data['submission_key'] ?? null;
                unset($data['submission_key']);

                if (is_string($submissionKey) && $submissionKey !== '' && ! Cache::add("subscription_modal_submission:{$submissionKey}", true, now()->addMinutes(5))) {
                    $action->halt();
                }

                try {
                    $subscription = SubscriptionFormSupport::createSubscriptionWithAuthoritativeInvoice($data, $schema);
                } catch (ValidationException $exception) {
                    Notification::make()
                        ->title($exception->getMessage())
                        ->warning()
                        ->send();

                    $action->halt();
                }

                $action->record($subscription);
                $action->sendSuccessNotification();

                if (method_exists($livewire, 'resetCachedTabs')) {
                    $livewire->resetCachedTabs();
                }
            });
    }

    /**
     * @return array<array-key, array<string, mixed>>
     */
    private static function invoiceItems(Get $get): array
    {
        $items = $get('invoices');

        if (! is_array($items)) {
            return [];
        }

        $normalized = [];

        foreach ($items as $key => $item) {
            if (! is_array($item)) {
                continue;
            }

            $normalized[$key] = Data::map($item);
        }

        return $normalized;
    }

    /**
     * Build the compact Edit subscription modal schema without modifying the Create layout.
     *
     * @return list<Component>
     */
    public static function editSchema(): array
    {
        return [
            Select::make('member_id')
                ->label(__('app.fields.member'))
                ->relationship('member', 'name')
                ->placeholder(__('app.placeholders.select_member'))
                ->getOptionLabelFromRecordUsing(fn (Member $record): string => "{$record->code} - {$record->name}")
                ->disabled(fn (?Subscription $record): bool => $record instanceof Subscription && $record->exists && $record->hasAssociatedInvoice())
                ->columnSpanFull()
                ->required(),
            Select::make('plan_id')
                ->label(__('app.fields.plan'))
                ->relationship('plan', 'name')
                ->placeholder(__('app.placeholders.select_plan'))
                ->searchable(['code', 'name'])
                ->disabled(fn (?Subscription $record): bool => $record instanceof Subscription && $record->exists && $record->hasAssociatedInvoice())
                ->live()
                ->getOptionLabelFromRecordUsing(fn (Plan $record): string => SubscriptionFormSupport::planOptionLabel($record))
                ->afterStateUpdated(fn (Get $get, Set $set) => SubscriptionFormSupport::updateEndDate($get, $set))
                ->columnSpanFull()
                ->required(),
            Grid::make(['default' => 1, 'sm' => 2])
                ->columnSpanFull()
                ->schema([
                    DatePicker::make('start_date')
                        ->label(__('app.fields.start_date'))
                        ->live()
                        ->required()
                        ->default(now())
                        ->afterStateUpdated(fn (Get $get, Set $set) => SubscriptionFormSupport::updateEndDate($get, $set)),
                    DatePicker::make('end_date')
                        ->label(__('app.fields.end_date'))
                        ->live()
                        ->disabled()
                        ->dehydrated()
                        ->default(fn (Get $get): string => SubscriptionFormSupport::subscriptionEndDate($get))
                        ->afterStateHydrated(fn (Get $get, Set $set) => SubscriptionFormSupport::updateEndDate($get, $set)),
                ]),
        ];
    }
}
