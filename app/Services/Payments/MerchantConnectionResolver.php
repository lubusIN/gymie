<?php

namespace App\Services\Payments;

use App\Models\PaymentMerchantConnection;

final readonly class MerchantConnectionResolver
{
    public function __construct(private OnlinePaymentConfiguration $configuration) {}

    /** Resolve the gym-owned provider account without persisting raw credentials. */
    public function resolve(string $provider): PaymentMerchantConnection
    {
        $accountId = $this->configuration->providerAccountId($provider);
        $mode = $this->configuration->providerMode($provider);

        return PaymentMerchantConnection::query()->firstOrCreate(
            [
                'billing_context' => 'gym_member',
                'provider' => $provider,
                'provider_account_id' => $accountId,
                'mode' => $mode,
            ],
            [
                'status' => 'active',
                'capabilities' => ['one_time_payments' => true],
                'credential_reference' => "config:{$provider}",
                'webhook_secret_reference' => "config:{$provider}-webhook",
            ],
        );
    }
}
