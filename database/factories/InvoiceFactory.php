<?php

namespace Database\Factories;

use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Support\AppConfig;
use App\Support\Billing\Currency;
use App\Support\Billing\InvoiceCalculator;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Invoice>
 */
class InvoiceFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        // Create or fetch a subscription (and its plan & member)
        $subscription = Subscription::factory();

        // Dates
        $today = now(AppConfig::timezone())->startOfDay();
        $date = $this->faker->dateTimeBetween($today->copy()->subYear(), $today, $today->getTimezone());
        $dueDate = (clone $date)->modify('+30 days');

        // Fee
        $precision = Currency::precision(Helpers::getCurrencyCode());
        $fee = $this->faker->randomFloat($precision, 50, 1000);

        // Discount
        $discountOptions = array_keys(Helpers::getDiscounts());
        $discountPct = $this->faker->randomElement($discountOptions);
        $discountAmount = InvoiceCalculator::percentageDiscount($fee, (float) $discountPct, $precision);

        // Payments (clamped by the model on save)
        $paidAmount = $this->faker->randomFloat($precision, 0, $fee);

        return [
            'number' => $this->faker->unique()->numerify('INV-#####'),
            'subscription_id' => $subscription,
            'date' => $date->format('Y-m-d'),
            'due_date' => $dueDate->format('Y-m-d'),
            'payment_method' => $this->faker->randomElement(['offline', 'stripe']),
            'status' => 'issued',
            'subscription_fee' => $fee,
            'discount' => $discountPct,
            'discount_amount' => $discountAmount,
            'discount_note' => $this->faker->sentence(3),
            'paid_amount' => $paidAmount,
        ];
    }
}
