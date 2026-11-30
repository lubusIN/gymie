<?php

namespace Database\Factories;

use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentAllocation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<PaymentAllocation>
 */
class PaymentAllocationFactory extends Factory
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
            'amount_minor' => $this->faker->numberBetween(100, 100000),
            'allocated_by' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (PaymentAllocation $allocation): void {
            $allocation->updateQuietly([
                'invoice_id' => $allocation->payment->attempt->invoice_id,
                'amount_minor' => $allocation->payment->amount_minor,
            ]);
        });
    }
}
