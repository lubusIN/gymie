<?php

return [
    'standalone_enabled' => (bool) env('GYMIE_STANDALONE_PAYMENTS_ENABLED', true),
    'provider' => env('GYMIE_PAYMENT_PROVIDER', 'stripe'),
    'mode' => env('GYMIE_PAYMENT_MODE'),
    'provider_accounts' => [
        'stripe' => env('STRIPE_ACCOUNT_ID'),
        'razorpay' => env('RAZORPAY_ACCOUNT_ID'),
    ],
    'payment_link_ttl_minutes' => (int) env('GYMIE_PAYMENT_LINK_TTL_MINUTES', 10080),
    'checkout_ttl_minutes' => (int) env('GYMIE_PAYMENT_CHECKOUT_TTL_MINUTES', 31),
    'automatic_retry_limit' => (int) env('GYMIE_PAYMENT_AUTOMATIC_RETRY_LIMIT', 10),
];
