<?php

namespace Database\Factories;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentMerchantConnection;
use App\Models\PaymentRefund;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaymentRefund>
 */
class PaymentRefundFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'payment_id' => Payment::factory(),
            'invoice_id' => Invoice::factory(),
            'payment_merchant_connection_id' => PaymentMerchantConnection::factory(),
            'provider' => 'stripe',
            'provider_account_id' => 'acct_test_default',
            'mode' => 'test',
            'amount_minor' => $this->faker->numberBetween(100, 100000),
            'currency' => 'INR',
            'status' => PaymentRefund::StatusPending,
            'reason' => $this->faker->sentence(),
        ];
    }
}
