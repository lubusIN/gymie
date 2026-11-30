<?php

namespace Database\Factories;

use App\Models\PaymentOutboxEvent;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaymentOutboxEvent>
 */
class PaymentOutboxEventFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'event_type' => 'payment.captured',
            'aggregate_type' => 'payment',
            'aggregate_id' => $this->faker->numberBetween(1, 100000),
            'idempotency_key' => $this->faker->uuid(),
            'payload' => ['payment_id' => $this->faker->numberBetween(1, 100000)],
            'state' => 'pending',
            'attempts' => 0,
            'available_at' => now(),
        ];
    }
}
