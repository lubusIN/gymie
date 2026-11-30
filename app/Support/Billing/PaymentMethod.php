<?php

namespace App\Support\Billing;

/**
 * Payment method normalization + display helpers.
 *
 * The app stores payment method values as strings on invoices/transactions.
 * Raw provider values remain available for reconciliation and reporting, while
 * the generic "online" value represents payments recorded without a provider.
 */
final class PaymentMethod
{
    /**
     * Normalize a raw payment method value to a canonical string.
     */
    public static function normalize(?string $value): string
    {
        $value = strtolower(trim((string) $value));

        return $value;
    }

    /**
     * Determine whether a stored payment method represents an online payment flow.
     */
    public static function isOnline(?string $value): bool
    {
        $value = self::normalize($value);

        return in_array($value, ['online', 'stripe', 'razorpay'], true);
    }

    /** Determine whether the value identifies a supported payment provider. */
    public static function isProvider(?string $value): bool
    {
        return in_array(self::normalize($value), self::providers(), true);
    }

    /** @return list<string> */
    public static function providers(): array
    {
        return ['stripe', 'razorpay'];
    }

    /**
     * Human-friendly channel label for a stored payment method value.
     */
    public static function channelLabel(?string $value): string
    {
        return match (self::normalize($value)) {
            'cash' => __('app.payment_methods.cash'),
            'upi' => __('app.payment_methods.upi'),
            'card' => __('app.payment_methods.card'),
            'bank_transfer' => __('app.payment_methods.bank_transfer'),
            'cheque' => __('app.payment_methods.cheque'),
            'stripe' => __('app.payment_methods.stripe'),
            'razorpay' => __('app.payment_methods.razorpay'),
            'online' => __('app.payment_methods.online'),
            default => __('app.payment_methods.other'),
        };
    }

    /**
     * Default Filament options for selecting a payment method.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        return [
            'cash' => __('app.payment_methods.cash'),
            'online' => __('app.payment_methods.online'),
            'cheque' => __('app.payment_methods.cheque'),
        ];
    }
}
