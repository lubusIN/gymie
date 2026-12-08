<?php

namespace Database\Seeders;

use App\Enums\Status;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use Illuminate\Database\Seeder;

class SubscriptionSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $plans = Plan::query()->where('status', Status::Active)->get();
        if ($plans->isEmpty()) {
            $plans->push(Plan::factory()->create(['status' => Status::Active]));
        }

        foreach (Member::query()->whereDoesntHave('subscriptions')->orderBy('id')->limit(10)->get() as $index => $member) {
            $plan = $plans->random();
            $offset = match ($index % 4) {
                0 => -fake()->numberBetween(1, 20),
                1 => 1,
                2 => min((int) $plan->days, 20),
                default => (int) $plan->days + fake()->numberBetween(1, 10),
            };

            Subscription::factory()->for($member)->endingIn($plan, $offset)->create();
        }
    }
}
