<?php

namespace Database\Factories;

use App\Enums\ExpensePaymentMethod;
use App\Enums\Status;
use App\Helpers\Helpers;
use App\Models\Expense;
use App\Support\AppConfig;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Carbon;

/**
 * @extends Factory<Expense>
 */
class ExpenseFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        $now = Carbon::now(AppConfig::timezone());
        $today = $now->copy()->startOfDay();
        $date = Carbon::instance($this->faker->dateTimeBetween($today->copy()->subMonths(6), $today, $now->getTimezone()))->startOfDay();

        $status = $this->faker->randomElement([
            Status::Pending->value,
            Status::Paid->value,
            Status::Overdue->value,
            Status::Cancelled->value,
        ]);

        if ($status === Status::Overdue->value) {
            $date = $date->min($today->copy()->subDay());
        }

        $due = $date->copy()->addDays($this->faker->numberBetween(0, 30));
        $due = match ($status) {
            Status::Overdue->value => $due->min($today->copy()->subDay()),
            Status::Pending->value => $this->faker->boolean(60) ? $due->max($today) : null,
            default => $this->faker->boolean(60) ? $due : null,
        };
        $paidAt = $status === Status::Paid->value
            ? $this->faker->dateTimeBetween($date, $now, $now->getTimezone())
            : null;

        $categoryKeys = array_keys(Helpers::getExpenseCategoryOptions());
        $category = $this->faker->randomElement($categoryKeys ?: ['other']);

        return [
            'name' => $this->faker->sentence(3),
            'amount' => $this->faker->randomFloat(2, 10, 5000),
            'date' => $date->toDateString(),
            'due_date' => $due?->toDateString(),
            'paid_at' => $paidAt,
            'category' => $category,
            'status' => $status,
            'vendor' => $this->faker->boolean(75) ? $this->faker->company() : null,
            'payment_method' => $status === Status::Paid->value
                ? $this->faker->randomElement(ExpensePaymentMethod::cases())->value
                : null,
            'payment_reference' => $status === Status::Paid->value && $this->faker->boolean()
                ? $this->faker->bothify('PAY-########')
                : null,
            'notes' => $this->faker->boolean(55) ? $this->faker->sentence(12) : null,
        ];
    }
}
