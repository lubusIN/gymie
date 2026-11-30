<?php

namespace Database\Factories;

use App\Models\PaymentMerchantConnection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaymentMerchantConnection>
 */
class PaymentMerchantConnectionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'billing_context' => 'gym_member',
            'provider' => 'stripe',
            'provider_account_id' => 'acct_test_'.$this->faker->unique()->numerify('######'),
            'mode' => 'test',
            'status' => 'active',
            'capabilities' => [
                'one_time_payments' => true,
                'refunds' => false,
            ],
            'credential_reference' => 'config:stripe',
            'webhook_secret_reference' => 'config:stripe-webhook',
            'credentials_version' => 1,
        ];
    }
}
