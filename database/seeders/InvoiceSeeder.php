<?php

namespace Database\Seeders;

use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Subscription;
use App\Support\AppConfig;
use App\Support\Billing\Currency;
use Illuminate\Database\Seeder;

class InvoiceSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        $today = now(AppConfig::timezone())->startOfDay();
        $precision = Currency::precision(Helpers::getCurrencyCode());

        Subscription::query()->with('plan')->whereHas('plan')->whereDoesntHave('invoices', fn ($query) => $query->withTrashed())
            ->orderBy('id')->limit(5)->get()->each(function (Subscription $subscription) use ($today, $precision): void {
                $date = $today->copy()->min($subscription->start_date->toDateString());
                $fee = (float) $subscription->plan->amount;

                Invoice::factory()->for($subscription)->create([
                    'number' => null,
                    'date' => $date->toDateString(),
                    'due_date' => $date->copy()->addDays(7)->toDateString(),
                    'subscription_fee' => $fee,
                    'discount_amount' => null,
                    'paid_amount' => fake()->boolean() ? round($fee / 2, $precision) : 0,
                    'payment_method' => 'cash',
                    'discount_note' => null,
                ]);
            });
    }
}
