<?php

namespace Database\Factories;

use App\Models\PaymentMerchantConnection;
use App\Models\PaymentWebhookEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaymentWebhookEvent>
 */
class PaymentWebhookEventFactory extends Factory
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
            'provider' => 'stripe',
            'provider_account_id' => 'acct_test_default',
            'mode' => 'test',
            'provider_event_id' => 'evt_'.$this->faker->unique()->numerify('########'),
            'event_type' => 'checkout.session.completed',
            'payload_hash' => hash('sha256', $this->faker->uuid()),
            'payload' => ['raw' => '{"type":"test.event"}'],
            'processing_status' => 'received',
            'processing_attempts' => 0,
            'received_at' => now(),
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (PaymentWebhookEvent $event): void {
            $connection = $event->merchantConnection;

            $event->updateQuietly([
                'provider' => $connection->provider,
                'provider_account_id' => $connection->provider_account_id,
                'mode' => $connection->mode,
            ]);
        });
    }
}
