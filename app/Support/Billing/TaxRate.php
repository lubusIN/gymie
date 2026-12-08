<?php

namespace App\Support\Billing;

/**
 * Tax helpers.
 */
final class TaxRate
{
    /**
     * Resolve the tax rate percentage from settings.
     *
     * @param  array<string, mixed>  $settings
     */
    public static function fromSettings(array $settings): float
    {
        $charges = is_array($settings['charges'] ?? null) ? $settings['charges'] : [];
        $taxRate = $charges['taxes'] ?? 0.0;

        return is_numeric($taxRate) && is_finite((float) $taxRate)
            ? round(max(0.0, (float) $taxRate), 6)
            : 0.0;
    }

    /** Label unknown historical tax without guessing the original rate. */
    public static function label(float|string|null $rate): string
    {
        return $rate === null
            ? __('app.fields.tax')
            : __('app.fields.tax_with_rate', ['rate' => rtrim(rtrim(number_format((float) $rate, 6, '.', ''), '0'), '.')]);
    }
}
