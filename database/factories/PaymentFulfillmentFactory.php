<?php

namespace Database\Factories;

use App\Models\PaymentAllocation;
use App\Models\PaymentFulfillment;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaymentFulfillment>
 */
class PaymentFulfillmentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'payment_allocation_id' => PaymentAllocation::factory(),
            'subscription_id' => Subscription::factory(),
            'type' => 'subscription_payment',
            'idempotency_key' => $this->faker->uuid(),
            'status' => 'ready',
            'attempts' => 0,
            'available_at' => now(),
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (PaymentFulfillment $fulfillment): void {
            $subscriptionId = $fulfillment->allocation->invoice->subscription_id;

            if ($subscriptionId !== null) {
                $fulfillment->updateQuietly(['subscription_id' => $subscriptionId]);
            }
        });
    }
}
