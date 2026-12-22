<?php

namespace App\Support\Settings;

use App\Helpers\Helpers;
use App\Support\AppConfig;
use Illuminate\Validation\Rule;

/**
 * Shared validation rules and allowed-key definitions for workspace settings.
 */
final class SettingsValidation
{
    /**
     * Top-level settings sections writable via the Settings API.
     *
     * @var list<string>
     */
    public const ALLOWED_SECTIONS = [
        'general',
        'invoice',
        'member',
        'charges',
        'expenses',
        'subscriptions',
        'payments',
        'notifications',
    ];

    /**
     * Allowed nested keys per settings section.
     *
     * @var array<string, list<string>>
     */
    public const ALLOWED_KEYS = [
        'general' => [
            'gym_name',
            'gym_logo',
            'currency',
            'timezone',
            'locale',
            'gym_email',
            'gym_contact',
            'address',
            'country',
            'state',
            'city',
            'zip',
            'financial_year_start',
            'financial_year_end',
        ],
        'member' => [
            'prefix',
            'last_number',
        ],
        'invoice' => [
            'prefix',
            'last_number',
            'name_type',
        ],
        'charges' => [
            'admission_fee',
            'taxes',
            'discounts',
        ],
        'expenses' => [
            'categories',
        ],
        'subscriptions' => [
            'expiring_days',
        ],
        'payments' => [
            'provider',
        ],
        'notifications' => [
            'email',
        ],
    ];

    /**
     * Allowed keys under `notifications.email`.
     *
     * @var list<string>
     */
    public const ALLOWED_NOTIFICATION_EMAIL_KEYS = [
        'enabled',
    ];

    /**
     * @return list<mixed>
     */
    public static function taxesRules(): array
    {
        return ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,6'];
    }

    /**
     * @return list<mixed>
     */
    public static function discountItemRules(): array
    {
        return ['required', 'numeric', 'min:0', 'max:100'];
    }

    /**
     * @return list<mixed>
     */
    public static function expenseCategoryItemRules(): array
    {
        return ['required', 'string', 'max:100'];
    }

    /**
     * @return list<mixed>
     */
    public static function expiringDaysRules(): array
    {
        return ['required', 'integer', 'min:1', 'max:3650'];
    }

    /**
     * @return list<mixed>
     */
    public static function sequenceLastNumberRules(): array
    {
        return ['nullable', 'integer', 'min:0', 'max:9999999999'];
    }

    /**
     * @return list<mixed>
     */
    public static function currencyRules(): array
    {
        $currencies = array_keys(Helpers::getCurrencies());

        if ($currencies !== []) {
            return ['nullable', 'string', Rule::in($currencies)];
        }

        return ['nullable', 'string', 'regex:/^[A-Z]{3}$/'];
    }

    /**
     * @return list<mixed>
     */
    public static function timezoneRules(): array
    {
        return ['nullable', 'string', 'timezone'];
    }

    /**
     * @return list<mixed>
     */
    public static function localeRules(): array
    {
        return ['nullable', 'string', Rule::in(AppConfig::supportedLocales())];
    }

    /**
     * @return list<mixed>
     */
    public static function invoiceNameTypeRules(): array
    {
        return ['nullable', 'string', Rule::in(['gym_name', 'gym_logo'])];
    }

    /**
     * Explicit nested validation rules for `PUT /api/v1/settings`.
     *
     * @return array<string, list<mixed>>
     */
    public static function apiRules(): array
    {
        return [
            'general' => ['sometimes', 'array'],
            'general.gym_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'general.gym_logo' => ['sometimes', 'nullable', 'string', 'max:255'],
            'general.currency' => ['sometimes', ...self::currencyRules()],
            'general.timezone' => ['sometimes', ...self::timezoneRules()],
            'general.locale' => ['sometimes', ...self::localeRules()],
            'general.gym_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'general.gym_contact' => ['sometimes', 'nullable', 'string', 'max:50'],
            'general.address' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'general.country' => ['sometimes', 'nullable', 'string', 'max:100'],
            'general.state' => ['sometimes', 'nullable', 'string', 'max:100'],
            'general.city' => ['sometimes', 'nullable', 'string', 'max:100'],
            'general.zip' => ['sometimes', 'nullable', 'string', 'max:10'],
            'general.financial_year_start' => ['sometimes', 'nullable', 'date'],
            'general.financial_year_end' => ['sometimes', 'nullable', 'date', 'after_or_equal:general.financial_year_start'],

            'member' => ['sometimes', 'array'],
            'member.prefix' => ['sometimes', 'nullable', 'string', 'max:20'],
            'member.last_number' => ['sometimes', ...self::sequenceLastNumberRules()],

            'invoice' => ['sometimes', 'array'],
            'invoice.prefix' => ['sometimes', 'nullable', 'string', 'max:20'],
            'invoice.last_number' => ['sometimes', ...self::sequenceLastNumberRules()],
            'invoice.name_type' => ['sometimes', ...self::invoiceNameTypeRules()],

            'charges' => ['sometimes', 'array'],
            'charges.admission_fee' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'charges.taxes' => ['sometimes', ...self::taxesRules()],
            'charges.discounts' => ['sometimes', 'nullable', 'array'],
            'charges.discounts.*' => self::discountItemRules(),

            'expenses' => ['sometimes', 'array'],
            'expenses.categories' => ['sometimes', 'nullable', 'array'],
            'expenses.categories.*' => self::expenseCategoryItemRules(),

            'subscriptions' => ['sometimes', 'array'],
            'subscriptions.expiring_days' => ['sometimes', ...self::expiringDaysRules()],

            'payments' => ['sometimes', 'array'],
            'payments.provider' => ['sometimes', 'nullable', 'string', 'max:50'],

            'notifications' => ['sometimes', 'array'],
            'notifications.email' => ['sometimes', 'array'],
            'notifications.email.enabled' => ['sometimes', 'boolean'],
        ];
    }
}
