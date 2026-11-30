<?php

namespace Database\Factories;

use App\Models\InvoicePaymentAttempt;
use App\Models\Payment;
use App\Models\PaymentMerchantConnection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Payment>
 */
class PaymentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'invoice_payment_attempt_id' => InvoicePaymentAttempt::factory(),
            'payment_merchant_connection_id' => PaymentMerchantConnection::factory(),
            'provider' => 'stripe',
            'provider_account_id' => 'acct_test_default',
            'mode' => 'test',
            'provider_payment_id' => 'pi_'.$this->faker->unique()->numerify('########'),
            'amount_minor' => $this->faker->numberBetween(100, 100000),
            'currency' => 'INR',
            'status' => 'captured',
            'payment_method_category' => 'card',
            'captured_at' => now(),
        ];
    }
}
