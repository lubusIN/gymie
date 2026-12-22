<?php

namespace App\Filament\Resources\Subscriptions\Schemas;

use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Plan;
use App\Support\Billing\Currency;
use App\Support\Billing\InvoiceCalculator;
use App\Support\Billing\PaymentMethod;
use App\Support\Billing\TaxRate;
use App\Support\Data;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Fieldset;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;

final class SubscriptionFormSupport
{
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
    ): void {
        $fee ??= self::floatState($get, 'subscription_fee');

        $discountAmount = self::floatState($get, 'discount_amount');
        $paid = self::floatState($get, 'paid_amount');

        if (PaymentMethod::isOnline(self::stringState($get, 'payment_method'))) {
            $paid = 0;
        }

        $summary = (new Invoice)->priceSummary($fee, $discountAmount, $paid);

        $set('subscription_fee', $summary['fee']);
        $set('tax', $summary['tax']);
        $set('discount_amount', $summary['discount_amount']);
        $set('total_amount', $summary['total']);
        $set('paid_amount', $summary['paid']);
        $set('due_amount', $summary['due']);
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

    /**
     * Build the shared read-only financial breakdown fieldset used in subscription and renewal modals.
     */
    public static function summaryFieldset(): Fieldset
    {
        return Fieldset::make(__('app.titles.summary'))
            ->columns(1)
            ->columnSpan(['default' => 1, 'lg' => 1])
            ->extraAttributes(['class' => 'gymie-payment-summary bg-gray-50/75 dark:bg-white/5'])
            ->schema([
                TextEntry::make('summary_subscription_fee')
                    ->label(__('app.fields.subscription_fee'))
                    ->inlineLabel()
                    ->alignEnd()
                    ->state(fn (Get $get): string => Helpers::formatCurrency(self::floatState($get, 'subscription_fee'))),
                TextEntry::make('summary_discount')
                    ->label(__('app.fields.discount'))
                    ->inlineLabel()
                    ->alignEnd()
                    ->state(fn (Get $get): string => Helpers::formatCurrency(self::floatState($get, 'discount_amount'))),
                TextEntry::make('summary_tax')
                    ->label(fn (): string => TaxRate::label(Helpers::getTaxRate()))
                    ->inlineLabel()
                    ->alignEnd()
                    ->state(fn (Get $get): string => Helpers::formatCurrency(self::floatState($get, 'tax'))),
                TextEntry::make('summary_total_amount')
                    ->label(__('app.fields.total_amount'))
                    ->inlineLabel()
                    ->alignEnd()
                    ->weight(FontWeight::SemiBold)
                    ->extraEntryWrapperAttributes(['class' => 'gymie-payment-summary-settlement'])
                    ->state(fn (Get $get): string => Helpers::formatCurrency(self::floatState($get, 'total_amount'))),
                TextEntry::make('summary_paid_amount')
                    ->label(__('app.fields.paid_amount'))
                    ->inlineLabel()
                    ->alignEnd()
                    ->state(fn (Get $get): string => Helpers::formatCurrency(
                        PaymentMethod::isOnline(self::stringState($get, 'payment_method'))
                            ? 0.0
                            : self::floatState($get, 'paid_amount')
                    )),
                TextEntry::make('summary_due_amount')
                    ->label(__('app.fields.due_amount'))
                    ->inlineLabel()
                    ->alignEnd()
                    ->weight(FontWeight::Bold)
                    ->size(TextSize::Large)
                    ->color('primary')
                    ->extraEntryWrapperAttributes(['class' => 'gymie-payment-summary-settlement'])
                    ->state(fn (Get $get): string => Helpers::formatCurrency(self::floatState($get, 'due_amount'))),
            ]);
    }
}
