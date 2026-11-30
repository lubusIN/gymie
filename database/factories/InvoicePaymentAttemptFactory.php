<?php

namespace Database\Factories;

use App\Models\Invoice;
use App\Models\InvoicePaymentAttempt;
use App\Models\PaymentIntent;
use App\Models\PaymentMerchantConnection;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<InvoicePaymentAttempt>
 */
class InvoicePaymentAttemptFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'public_id' => $this->faker->uuid(),
            'payment_intent_id' => PaymentIntent::factory(),
            'payment_merchant_connection_id' => PaymentMerchantConnection::factory(),
            'invoice_id' => Invoice::factory(),
            'provider' => 'stripe',
            'provider_account_id' => 'acct_test_default',
            'mode' => 'test',
            'status' => InvoicePaymentAttempt::StatusPending,
            'amount_minor' => $this->faker->numberBetween(100, 100000),
            'currency' => 'INR',
            'provider_request_key' => $this->faker->uuid(),
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (InvoicePaymentAttempt $attempt): void {
            $attempt->paymentIntent()->update([
                'payment_merchant_connection_id' => $attempt->payment_merchant_connection_id,
                'invoice_id' => $attempt->invoice_id,
                'amount_minor' => $attempt->amount_minor,
                'currency' => $attempt->currency,
            ]);
        });
    }
}
