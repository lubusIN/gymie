<?php

namespace Database\Factories;

use App\Models\Invoice;
use App\Models\PaymentIntent;
use App\Models\PaymentMerchantConnection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaymentIntent>
 */
class PaymentIntentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'payment_merchant_connection_id' => PaymentMerchantConnection::factory(),
            'invoice_id' => Invoice::factory(),
            'amount_minor' => $this->faker->numberBetween(100, 100000),
            'currency' => 'INR',
            'invoice_snapshot_hash' => hash('sha256', $this->faker->uuid()),
            'idempotency_key' => $this->faker->uuid(),
            'checkout_scope' => 'invoice',
            'status' => 'created',
            'expires_at' => now()->addMinutes(30),
        ];
    }
}
