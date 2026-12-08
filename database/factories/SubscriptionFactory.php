<?php

namespace Database\Factories;

use App\Helpers\Helpers;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Support\AppConfig;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Subscription>
 */
class SubscriptionFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $timezone = AppConfig::timezone();
        $today = CarbonImmutable::today($timezone);
        $expiringEnd = $today->addDays(Helpers::getSubscriptionExpiringDays());

        $bucket = $this->faker->randomElement(['expired', 'expiring', 'ongoing', 'upcoming']);

        [$startDate, $endDate] = match ($bucket) {
            'expired' => [
                $today->subDays($this->faker->numberBetween(45, 240)),
                $today->subDays($this->faker->numberBetween(1, 30)),
            ],
            'expiring' => [
                $today->subDays($this->faker->numberBetween(5, 120)),
                CarbonImmutable::instance($this->faker->dateTimeBetween($today->toDateString(), $expiringEnd->toDateString(), $timezone))->startOfDay(),
            ],
            'upcoming' => [
                $today->addDays($this->faker->numberBetween(1, 30)),
                $today->addDays($this->faker->numberBetween(45, 365)),
            ],
            default => [
                $today->subDays($this->faker->numberBetween(10, 180)),
                $today->addDays($this->faker->numberBetween(10, 365)),
            ],
        };

        $status = match (true) {
            $startDate->greaterThan($today) => 'upcoming',
            $endDate->lessThan($today) => 'expired',
            $endDate->lessThanOrEqualTo($expiringEnd) => 'expiring',
            default => 'ongoing',
        };

        return [
            'member_id' => Member::query()->inRandomOrder()->value('id') ?? Member::factory(),
            'plan_id' => Plan::query()->inRandomOrder()->value('id') ?? Plan::factory(),
            'start_date' => $startDate->toDateString(),
            'end_date' => $endDate->toDateString(),
            'status' => $status,
        ];
    }

    public function current(): static
    {
        $today = CarbonImmutable::today(AppConfig::timezone());

        return $this->state(fn (): array => [
            'start_date' => $today->subMonth()->toDateString(),
            'end_date' => $today->addMonth()->toDateString(),
            'status' => 'ongoing',
        ]);
    }

    /** Build a demo enrollment with dates that match its plan duration. */
    public function endingIn(Plan $plan, int $daysFromToday): static
    {
        $today = CarbonImmutable::today(AppConfig::timezone());
        $end = $today->addDays($daysFromToday);
        $start = $end->subDays((int) $plan->days);

        return $this->for($plan)->state([
            'start_date' => $start->toDateString(),
            'end_date' => $end->toDateString(),
            'status' => match (true) {
                $start->isAfter($today) => 'upcoming',
                $end->isBefore($today) => 'expired',
                $daysFromToday <= Helpers::getSubscriptionExpiringDays() => 'expiring',
                default => 'ongoing',
            },
        ]);
    }
}
