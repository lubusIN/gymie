<?php

namespace Database\Factories;

use App\Models\Enquiry;
use App\Models\FollowUp;
use App\Models\User;
use App\Support\AppConfig;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<FollowUp>
 */
class FollowUpFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $today = now(AppConfig::timezone())->startOfDay();
        $done = $this->faker->boolean(40);

        return [
            'enquiry_id' => Enquiry::factory(),
            'user_id' => User::factory(),
            'schedule_date' => $today->addDays($done ? -$this->faker->numberBetween(0, 7) : $this->faker->numberBetween(1, 30))->toDateString(),
            'method' => $this->faker->randomElement(['call', 'email', 'in_person', 'whatsapp', 'other']),
            'outcome' => $done ? $this->faker->sentence() : null,
            'status' => $done ? 'done' : 'pending',
        ];
    }
}
