<?php

namespace App\Filament\Resources\Subscriptions\Schemas;

use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Support\Billing\AdmissionFee;
use App\Support\Billing\Currency;
use App\Support\Billing\InvoiceBreakdown;
use App\Support\Billing\InvoiceCalculator;
use App\Support\Billing\PaymentMethod;
use App\Support\Data;
use App\Support\Filament\DiscountSelect;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\Size;
use Filament\Support\Enums\TextSize;
use Filament\Support\Enums\Width;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class SubscriptionFormSupport
{
    /** @var array<string, mixed>|null */
    private static ?array $pendingAdmissionResolution = null;

    private function __construct() {}

    public static function planOptionLabel(Plan $plan): string
    {
        $days = Data::int($plan->days);

        return sprintf(
            '%s – %s (%s | %d %s)',
            $plan->code,
            $plan->name,
            Helpers::formatCurrency((float) $plan->amount),
            $days,
            $days === 1 ? __('app.units.day') : __('app.units.days'),
        );
    }

    public static function recalculateInvoiceSummary(
        Get $get,
        Set $set,
        ?float $fee = null,
        ?float $admissionFee = null,
    ): void {
        $fee ??= self::floatState($get, 'subscription_fee');
        $admissionFee ??= self::floatState($get, 'admission_fee');

        $discountAmount = self::floatState($get, 'discount_amount');
        $paid = self::floatState($get, 'paid_amount');

        if (PaymentMethod::isOnline(self::stringState($get, 'payment_method'))) {
            $paid = 0;
        }

        $summary = (new Invoice)->priceSummary($fee, $discountAmount, $paid, $admissionFee);

        $set('subscription_fee', $summary['fee']);
        $set('admission_fee', $summary['admission_fee']);
        $set('tax', $summary['tax']);
        $set('discount_amount', $summary['discount_amount']);
        $set('total_amount', $summary['total']);
        $set('paid_amount', $summary['paid']);
        $set('due_amount', $summary['due']);
    }

    /**
     * Persist a subscription and its invoice inside a member row lock with authoritative admission fees.
     *
     * @param  array<string, mixed>  $data
     */
    public static function createSubscriptionWithAuthoritativeInvoice(array $data, Schema $schema, ?Member $fixedMember = null): Subscription
    {
        return DB::transaction(function () use ($data, $schema, $fixedMember): Subscription {
            $memberId = $fixedMember instanceof Member ? $fixedMember->id : Data::int($data['member_id'] ?? null);
            $lockedMember = Member::query()->lockForUpdate()->findOrFail($memberId);

            $authoritativeConfigured = AdmissionFee::applicableForMember($lockedMember);
            $rawState = $schema->getRawState();
            $invoices = is_array($rawState['invoices'] ?? null) ? $rawState['invoices'] : [];
            $resolved = AdmissionFee::resolveForInvoice(
                configuredFee: $authoritativeConfigured,
                requestedFee: null,
                reason: null,
                actor: auth()->user(),
            );

            foreach ($invoices as $invoiceItem) {
                if (! is_array($invoiceItem)) {
                    continue;
                }

                $expectedConfigured = $invoiceItem['expected_configured_admission_fee'] ?? null;

                if ($expectedConfigured !== null && abs($authoritativeConfigured - Data::float($expectedConfigured)) > 0.0001) {
                    throw ValidationException::withMessages([
                        'admission_fee' => __('app.validation.admission_fee_changed'),
                    ]);
                }

                $resolved = AdmissionFee::resolveForInvoice(
                    configuredFee: $authoritativeConfigured,
                    requestedFee: $invoiceItem['admission_fee'] ?? null,
                    reason: Data::nullableString($invoiceItem['admission_fee_adjustment_reason'] ?? null),
                    actor: auth()->user(),
                );
            }

            $subscriptionPayload = Arr::except($data, ['invoices']);
            $subscriptionPayload['member_id'] = $lockedMember->id;
            $subscription = Subscription::create($subscriptionPayload);

            self::$pendingAdmissionResolution = $resolved;

            try {
                $schema->model($subscription)->saveRelationships();
            } finally {
                self::$pendingAdmissionResolution = null;
            }

            return $subscription;
        });
    }

    /**
     * Apply the pre-resolved admission fee attributes to a repeater-created invoice.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function applyResolvedAdmissionFee(array $data, bool $isNewMember = false): array
    {
        if (self::$pendingAdmissionResolution !== null) {
            return [
                ...Arr::except($data, ['expected_configured_admission_fee', 'configured_admission_fee']),
                ...self::$pendingAdmissionResolution,
            ];
        }

        if (! $isNewMember) {
            return $data;
        }

        $configured = Helpers::getAdmissionFee();
        $resolved = AdmissionFee::resolveForInvoice(
            configuredFee: $configured,
            requestedFee: $data['admission_fee'] ?? null,
            reason: Data::nullableString($data['admission_fee_adjustment_reason'] ?? null),
            actor: auth()->user(),
        );

        return [
            ...Arr::except($data, ['expected_configured_admission_fee', 'configured_admission_fee']),
            ...$resolved,
        ];
    }

    public static function stringState(Get $get, string $path): ?string
    {
        return Data::nullableString($get($path));
    }

    public static function intState(Get $get, string $path): ?int
    {
        $value = $get($path);

        return is_numeric($value) ? (int) $value : null;
    }

    public static function floatState(Get $get, string $path): float
    {
        return Data::float($get($path));
    }

    public static function subscriptionEndDate(Get $get): string
    {
        return Helpers::calculateSubscriptionEndDate(
            self::stringState($get, 'start_date'),
            self::intState($get, 'plan_id'),
        );
    }

    public static function updateEndDate(Get $get, Set $set): void
    {
        $set('end_date', self::subscriptionEndDate($get));
    }

    public static function planFee(Get $get): float
    {
        $planId = self::intState($get, 'plan_id');
        $plan = $planId !== null ? Plan::find($planId) : null;

        return Data::float($plan?->amount);
    }

    public static function percentageDiscount(float $fee, float $rate): float
    {
        return InvoiceCalculator::percentageDiscount($fee, $rate, Currency::precision(Helpers::getCurrencyCode()));
    }

    public static function previewBreakdown(Get $get): InvoiceBreakdown
    {
        $paid = PaymentMethod::isOnline(self::stringState($get, 'payment_method'))
            ? 0.0
            : self::floatState($get, 'paid_amount');

        return InvoiceBreakdown::fromPreview(
            membershipFee: self::floatState($get, 'subscription_fee'),
            admissionFee: self::floatState($get, 'admission_fee'),
            discountAmount: self::floatState($get, 'discount_amount'),
            discountRate: self::floatState($get, 'discount') ?: null,
            taxRate: Helpers::getTaxRate(),
            taxAmount: self::floatState($get, 'tax'),
            totalAmount: self::floatState($get, 'total_amount'),
            paidAmount: $paid,
            dueAmount: self::floatState($get, 'due_amount'),
        );
    }

    /**
     * Build the shared read-only financial breakdown fieldset used in subscription and renewal modals.
     */
    public static function summaryFieldset(bool $allowAdmissionFeeAdjustment = false): Fieldset
    {
        return Fieldset::make(__('app.titles.summary'))
            ->columns(1)
            ->columnSpan(['default' => 1, 'lg' => 1])
            ->extraAttributes(['class' => 'gymie-payment-summary bg-gray-50/75 dark:bg-white/5'])
            ->schema([
                TextEntry::make('summary_subscription_fee')
                    ->label(__('app.fields.membership_fee'))
                    ->inlineLabel()
                    ->alignEnd()
                    ->state(fn (Get $get): string => self::hasSelectedPlan($get, $allowAdmissionFeeAdjustment)
                        ? Helpers::formatCurrency(self::floatState($get, 'subscription_fee'))
                        : __('app.placeholders.dash')),
                TextEntry::make('summary_admission_fee')
                    ->label(__('app.fields.admission_fee'))
                    ->inlineLabel()
                    ->alignEnd()
                    ->visible(fn (Get $get): bool => self::previewBreakdown($get)->showAdmissionFee()
                        || ($allowAdmissionFeeAdjustment && self::floatState($get, 'configured_admission_fee') > 0))
                    ->helperText(function (Get $get) use ($allowAdmissionFeeAdjustment): ?string {
                        if (! $allowAdmissionFeeAdjustment) {
                            return null;
                        }

                        $configured = self::floatState($get, 'configured_admission_fee');
                        $applied = self::floatState($get, 'admission_fee');

                        if ($configured <= 0 || $applied >= $configured) {
                            return null;
                        }

                        return __('app.help.admission_fee_configured', [
                            'amount' => Helpers::formatCurrency($configured),
                        ]);
                    })
                    ->belowLabel(
                        Action::make('adjust_admission_fee')
                            ->label(__('app.actions.adjust_fee'))
                            ->link()
                            ->color('gray')
                            ->size(Size::Small)
                            ->visible(fn (Get $get): bool => $allowAdmissionFeeAdjustment
                                && self::floatState($get, 'configured_admission_fee') > 0
                                && AdmissionFee::canAdjust(auth()->user()))
                            ->authorize(fn (): bool => AdmissionFee::canAdjust(auth()->user()))
                            ->modalHeading(__('app.fields.admission_fee_adjustment'))
                            ->modalWidth(Width::Small)
                            ->modalSubmitActionLabel(__('app.actions.save_changes'))
                            ->fillForm(fn (Get $get): array => [
                                'configured_admission_fee' => self::floatState($get, 'configured_admission_fee'),
                                'admission_fee' => self::floatState($get, 'admission_fee'),
                                'admission_fee_adjustment_reason' => self::stringState($get, 'admission_fee_adjustment_reason') ?: null,
                            ])
                            ->schema([
                                Hidden::make('configured_admission_fee')
                                    ->dehydrated(false),
                                TextInput::make('admission_fee')
                                    ->label(__('app.fields.admission_fee'))
                                    ->numeric()
                                    ->minValue(0)
                                    ->maxValue(fn (Get $get): float => self::floatState($get, 'configured_admission_fee'))
                                    ->prefix(Helpers::getCurrencySymbol())
                                    ->helperText(fn (Get $get): string => __('app.help.admission_fee_configured', [
                                        'amount' => Helpers::formatCurrency(self::floatState($get, 'configured_admission_fee')),
                                    ]))
                                    ->live()
                                    ->required(),
                                Textarea::make('admission_fee_adjustment_reason')
                                    ->label(__('app.fields.admission_fee_adjustment_reason'))
                                    ->placeholder(__('app.placeholders.admission_fee_adjustment_reason'))
                                    ->rows(2)
                                    ->maxLength(500)
                                    ->visible(fn (Get $get): bool => self::floatState($get, 'admission_fee') < self::floatState($get, 'configured_admission_fee'))
                                    ->required(fn (Get $get): bool => self::floatState($get, 'admission_fee') < self::floatState($get, 'configured_admission_fee')),
                            ])
                            ->action(function (array $data, Get $get, Set $set): void {
                                $configured = self::floatState($get, 'configured_admission_fee');
                                $entered = Data::float($data['admission_fee'] ?? 0);
                                $clamped = min(max($entered, 0.0), $configured);
                                $reason = $clamped < $configured
                                    ? Data::nullableString($data['admission_fee_adjustment_reason'] ?? null)
                                    : null;

                                $set('admission_fee', $clamped);
                                $set('admission_fee_adjustment_reason', $reason);
                                self::recalculateInvoiceSummary($get, $set, admissionFee: $clamped);
                            }),
                    )
                    ->state(fn (Get $get): string => Helpers::formatCurrency(self::floatState($get, 'admission_fee'))),
                TextEntry::make('summary_subtotal')
                    ->label(__('app.invoices.pdf.subtotal'))
                    ->inlineLabel()
                    ->alignEnd()
                    ->visible(fn (Get $get): bool => self::hasSelectedPlan($get, $allowAdmissionFeeAdjustment)
                        && self::previewBreakdown($get)->showSubtotal())
                    ->state(fn (Get $get): string => Helpers::formatCurrency(self::previewBreakdown($get)->subtotal)),
                TextEntry::make('summary_discount')
                    ->label(fn (Get $get): string => self::previewBreakdown($get)->discountLabel())
                    ->inlineLabel()
                    ->alignEnd()
                    ->color('gray')
                    ->visible(fn (Get $get): bool => self::hasSelectedPlan($get, $allowAdmissionFeeAdjustment)
                        && self::previewBreakdown($get)->showDiscount())
                    ->state(fn (Get $get): string => '−'.Helpers::formatCurrency(self::floatState($get, 'discount_amount'))),
                TextEntry::make('summary_taxable_amount')
                    ->label(__('app.fields.taxable_amount'))
                    ->inlineLabel()
                    ->alignEnd()
                    ->visible(fn (Get $get): bool => self::hasSelectedPlan($get, $allowAdmissionFeeAdjustment)
                        && self::previewBreakdown($get)->showTaxableAmount())
                    ->state(fn (Get $get): string => Helpers::formatCurrency(self::previewBreakdown($get)->taxableAmount)),
                TextEntry::make('summary_tax')
                    ->label(fn (Get $get): string => self::previewBreakdown($get)->taxLabel())
                    ->inlineLabel()
                    ->alignEnd()
                    ->visible(fn (Get $get): bool => self::hasSelectedPlan($get, $allowAdmissionFeeAdjustment)
                        && self::previewBreakdown($get)->showTax())
                    ->state(fn (Get $get): string => Helpers::formatCurrency(self::floatState($get, 'tax'))),
                TextEntry::make('summary_total_amount')
                    ->label(__('app.fields.total'))
                    ->inlineLabel()
                    ->alignEnd()
                    ->weight(FontWeight::SemiBold)
                    ->extraEntryWrapperAttributes(['class' => 'gymie-payment-summary-settlement'])
                    ->state(fn (Get $get): string => self::hasSelectedPlan($get, $allowAdmissionFeeAdjustment)
                        ? Helpers::formatCurrency(self::floatState($get, 'total_amount'))
                        : __('app.placeholders.dash')),
                TextEntry::make('summary_paid_amount')
                    ->label(__('app.invoices.pdf.amount_paid'))
                    ->inlineLabel()
                    ->alignEnd()
                    ->visible(fn (Get $get): bool => self::hasSelectedPlan($get, $allowAdmissionFeeAdjustment)
                        && self::previewBreakdown($get)->showPaidAmount())
                    ->state(fn (Get $get): string => Helpers::formatCurrency(self::previewBreakdown($get)->paidAmount)),
                TextEntry::make('summary_due_amount')
                    ->label(__('app.fields.amount_due'))
                    ->inlineLabel()
                    ->alignEnd()
                    ->weight(FontWeight::Bold)
                    ->size(TextSize::Large)
                    ->color('primary')
                    ->helperText(fn (Get $get): ?string => self::hasSelectedPlan($get, $allowAdmissionFeeAdjustment)
                        && self::previewBreakdown($get)->isComplimentary()
                        ? __('app.invoices.pdf.no_payment_required')
                        : null)
                    ->extraEntryWrapperAttributes(['class' => 'gymie-payment-summary-settlement'])
                    ->state(fn (Get $get): string => self::hasSelectedPlan($get, $allowAdmissionFeeAdjustment)
                        ? Helpers::formatCurrency(self::floatState($get, 'due_amount'))
                        : __('app.placeholders.dash')),
            ]);
    }

    /**
     * Build the shared discount dropdown, conditional custom amount, and discount note fields.
     *
     * @param  Closure(Get): float  $resolveFee
     * @param  Closure(Get, Set): void  $recalculateSummary
     * @return list<Component>
     */
    public static function discountFields(
        Closure $resolveFee,
        Closure $recalculateSummary,
        string $notePlaceholder,
    ): array {
        return [
            DiscountSelect::make('discount')
                ->placeholder(__('app.placeholders.no_discount'))
                ->options(fn (): array => Helpers::getDiscounts() + [
                    'custom' => __('app.options.custom_discount'),
                ])
                ->dehydrateStateUsing(
                    fn (mixed $state): ?float => ($state === 'custom' || blank($state)) ? null : Data::float($state),
                )
                ->afterStateUpdated(function (Get $get, Set $set, mixed $state) use ($resolveFee, $recalculateSummary): void {
                    if ($state !== 'custom') {
                        $set('discount_note', null);
                    }

                    if ($state === 'custom' || blank($state)) {
                        $set('discount_amount', 0);
                    } else {
                        $fee = $resolveFee($get);
                        $discountPct = self::floatState($get, 'discount');
                        $discountAmount = self::percentageDiscount($fee, $discountPct);
                        $set('discount_amount', $discountAmount);
                    }

                    $recalculateSummary($get, $set);
                }),
            TextInput::make('discount_amount')
                ->label(__('app.fields.discount_amount'))
                ->numeric()
                ->minValue(0)
                ->debounce(300)
                ->default(0)
                ->prefix(Helpers::getCurrencySymbol())
                ->visible(fn (Get $get): bool => $get('discount') === 'custom')
                ->dehydratedWhenHidden()
                ->maxValue(fn (Get $get): float => $resolveFee($get))
                ->afterStateUpdated(function (Get $get, Set $set, $livewire, TextInput $component) use ($resolveFee, $recalculateSummary): void {
                    $livewire->validateOnly($component->getStatePath());

                    $fee = $resolveFee($get);
                    $entered = self::floatState($get, 'discount_amount');
                    $set('discount_amount', min(max($entered, 0), $fee));

                    $recalculateSummary($get, $set);
                }),
            Textarea::make('discount_note')
                ->label(__('app.fields.discount_note'))
                ->placeholder($notePlaceholder)
                ->rows(2)
                ->visible(fn (Get $get): bool => $get('discount') === 'custom'),
        ];
    }

    private static function hasSelectedPlan(Get $get, bool $nestedInvoice = false): bool
    {
        return filled($get($nestedInvoice ? '../../plan_id' : 'plan_id'));
    }
}
