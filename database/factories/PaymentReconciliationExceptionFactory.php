<?php

namespace Database\Factories;

use App\Models\InvoicePaymentAttempt;
use App\Models\PaymentMerchantConnection;
use App\Models\PaymentReconciliationException;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaymentReconciliationException>
 */
class PaymentReconciliationExceptionFactory extends Factory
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
            'invoice_payment_attempt_id' => InvoicePaymentAttempt::factory(),
            'reason_code' => 'provider_payment_mismatch',
            'status' => 'open',
            'evidence' => [],
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (PaymentReconciliationException $exception): void {
            $attempt = $exception->attempt;

            $exception->updateQuietly([
                'payment_merchant_connection_id' => $attempt->payment_merchant_connection_id,
                'invoice_id' => $attempt->invoice_id,
            ]);
        });
    }
}
