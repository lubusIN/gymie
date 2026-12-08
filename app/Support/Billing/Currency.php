<?php

namespace App\Support\Billing;

use App\Support\Data;
use Illuminate\Support\Number;
use NumberFormatter;

/**
 * Currency helpers for formatting and symbol resolution.
 */
final class Currency
{
    public const STORAGE_PRECISION = 4;

    /** Resolve the currency's minor units without rounding legacy records on read. */
    public static function precision(string $currencyCode): int
    {
        static $precisions = [];

        if (isset($precisions[$currencyCode])) {
            return $precisions[$currencyCode];
        }

        $formatter = new NumberFormatter('en'."@currency={$currencyCode}", NumberFormatter::CURRENCY);

        return $precisions[$currencyCode] = min((int) $formatter->getAttribute(NumberFormatter::FRACTION_DIGITS), self::STORAGE_PRECISION);
    }

    /**
     * Resolve a currency code from settings.
     *
     * @param  array<string, mixed>  $settings
     */
    public static function codeFromSettings(array $settings, string $defaultCode = 'INR'): string
    {
        $general = is_array($settings['general'] ?? null) ? $settings['general'] : [];
        $currency = $general['currency'] ?? null;

        return filled($currency) ? Data::string($currency, $defaultCode) : $defaultCode;
    }

    /**
     * Format a currency value using the app's configured formatting.
     */
    public static function format(?float $value, string $currencyCode): string
    {
        $value = round($value ?? 0, self::STORAGE_PRECISION);
        $precision = self::precision($currencyCode);

        while ($precision < self::STORAGE_PRECISION && round($value, $precision) !== $value) {
            $precision++;
        }

        return (string) Number::currency($value, $currencyCode, null, $precision);
    }

    /**
     * Resolve a currency symbol for a currency code.
     */
    public static function symbol(string $currencyCode): string
    {
        $formatter = new NumberFormatter('en'."@currency={$currencyCode}", NumberFormatter::CURRENCY);

        return $formatter->getSymbol(NumberFormatter::CURRENCY_SYMBOL) ?: '';
    }
}
