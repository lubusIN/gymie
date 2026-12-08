<?php

namespace Database\Factories;

use App\Models\Enquiry;
use App\Models\Service;
use App\Models\User;
use App\Support\AppConfig;
use Database\Factories\Concerns\WithSynchronizedLocation;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Enquiry>
 */
class EnquiryFactory extends Factory
{
    use WithSynchronizedLocation;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $location = $this->synchronizedLocation();
        $today = now(AppConfig::timezone())->startOfDay();

        return [
            'user_id' => User::factory(),
            'name' => $this->faker->name,
            'email' => $this->faker->unique()->safeEmail,
            'contact' => $location['contact'],
            'date' => $this->faker->dateTimeBetween($today->copy()->subMonths(3), $today, $today->getTimezone())->format('Y-m-d'),
            'gender' => $this->faker->randomElement(['male', 'female', 'other']),
            'dob' => $this->faker->dateTimeBetween($today->copy()->subYears(65), $today->copy()->subYears(18), $today->getTimezone())->format('Y-m-d'),
            'status' => 'lead',
            'lost_reason' => null,
            'converted_at' => null,
            'address' => $location['address'],
            'country' => $location['country'],
            'city' => $location['city'],
            'state' => $location['state'],
            'pincode' => $location['pincode'],
            'interested_in' => Service::inRandomOrder()->limit(rand(1, 5))->pluck('name')->toArray(),
            'source' => $this->faker->randomElement(['promotions', 'word_of_mouth', 'others']),
            'goal' => $this->faker->randomElement(['fitness', 'body_building', 'fatloss', 'weightgain', 'others']),
            'start_by' => $this->faker->dateTimeBetween($today, $today->copy()->addMonth(), $today->getTimezone())->format('Y-m-d'),
        ];
    }
}
