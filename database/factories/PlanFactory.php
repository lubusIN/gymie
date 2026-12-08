<?php

namespace Database\Factories;

use App\Helpers\Helpers;
use App\Models\Plan;
use App\Models\Service;
use App\Support\Billing\Currency;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Plan>
 */
class PlanFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'service_id' => Service::query()->inRandomOrder()->value('id') ?? Service::factory(),
            'code' => $this->faker->unique()->numerify('PLN###'),
            'name' => $this->faker->unique()->name(),
            'description' => $this->faker->text(50),
            'days' => $this->faker->numberBetween(1, 365),
            'amount' => $this->faker->randomFloat(Currency::precision(Helpers::getCurrencyCode()), 10, 1000),
            'status' => $this->faker->randomElement(['active', 'inactive']),
        ];
    }
}
