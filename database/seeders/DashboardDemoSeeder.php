<?php

namespace Database\Seeders;

use App\Contracts\SettingsRepository;
use App\Enums\Status;
use App\Helpers\Helpers;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Invoices\InvoiceTransactionService;
use App\Services\Subscriptions\SubscriptionRenewalService;
use App\Support\AppConfig;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;

class DashboardDemoSeeder extends Seeder
{
    /**
     * Seed a realistic dataset for the dashboard (dev only).
     *
     * This intentionally creates enough records for charts/tables to look real:
     * - Members: 200+
     * - Subscriptions: ~220 (includes renewals)
     * - Invoices: one per subscription
     * - Invoice transactions: multiple payments + some refunds
     * - Expenses: 150+
     */
    public function run(): void
    {
        $timezone = AppConfig::timezone();
        $faker = fake();

        $this->ensureMinimumCount(Service::class, 8, fn (int $count): Collection => Service::factory()->count($count)->create());
        $this->ensureMinimumCount(Plan::class, 10, fn (int $count): Collection => Plan::factory()->count($count)->create(['status' => Status::Active]));

        $this->ensureMinimumCount(Member::class, 200, function (int $count) use ($faker, $timezone): Collection {
            return Member::factory()
                ->count($count)
                ->state(fn (): array => [
                    'created_at' => CarbonImmutable::instance($faker->dateTimeBetween(now($timezone)->subYear(), now($timezone), $timezone))->utc(),
                ])
                ->create();
        });

        $plans = Plan::query()->where('status', Status::Active)->get();
        if ($plans->isEmpty()) {
            $plans->push(Plan::factory()->create(['status' => Status::Active]));
        }

        $members = Member::query()->orderBy('id')->limit(200)->get();

        $this->withoutInvoiceEmails(function () use ($members, $plans): void {
            $this->seedSubscriptionsForMembers($members, $plans);
            $this->seedInvoicesForSubscriptions($this->subscriptionsNeedingInvoices(), $plans);
        });

        $this->ensureMinimumCount(Expense::class, 150, fn (int $count): Collection => Expense::factory()->count($count)->create());
    }

    /**
     * Ensure a model has at least the given number of rows.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  class-string<TModel>  $modelClass
     * @param  callable(int):Collection<int,TModel>  $factory
     */
    private function ensureMinimumCount(string $modelClass, int $minimum, callable $factory): void
    {
        $current = $modelClass::query()->count();

        if ($current >= $minimum) {
            return;
        }

        $factory($minimum - $current);
    }

    /**
     * Create subscriptions across different date buckets so dashboard widgets have variety.
     *
     * @param  Collection<int, Member>  $members
     * @param  Collection<int, Plan>  $plans
     */
    private function seedSubscriptionsForMembers(Collection $members, Collection $plans): void
    {
        $today = CarbonImmutable::today(AppConfig::timezone());

        $created = 0;

        foreach ($members as $member) {
            if ($member->subscriptions()->exists()) {
                continue;
            }

            $plan = $plans->random();

            $offset = match (true) {
                $created < 20 => -fake()->numberBetween(1, 30),
                $created < 50 => min((int) $plan->days, fake()->numberBetween(0, Helpers::getSubscriptionExpiringDays())),
                $created < 165 => min((int) $plan->days, fake()->numberBetween(10, 180)),
                default => (int) $plan->days + fake()->numberBetween(1, 20),
            };

            Subscription::factory()->for($member)->endingIn($plan, $offset)->create();

            $created++;
        }

        $this->seedRenewals($today, $plans);
    }

    /**
     * Create renewal subscriptions for a subset of expired subscriptions.
     *
     * @param  Collection<int, Plan>  $plans
     */
    private function seedRenewals(CarbonImmutable $today, Collection $plans): void
    {
        $renewals = app(SubscriptionRenewalService::class);
        $staffUserId = User::query()->where('status', Status::Active)->orderBy('id')->value('id');
        $expiredSubscriptions = Subscription::query()
            ->where('end_date', '<', $today->toDateString())
            ->whereIn('status', [Status::Expired, Status::Renewed])
            ->whereNull('renewed_from_subscription_id')
            ->whereHas('member', fn ($query) => $query->where('status', Status::Active))
            ->with('member')
            ->orderBy('id')
            ->limit(20)
            ->get();

        foreach ($expiredSubscriptions as $expired) {
            $plan = $plans->random();
            $start = CarbonImmutable::parse($expired->end_date->toDateString(), $today->getTimezone())->addDay()
                ->max($today->subDays(min((int) $plan->days, fake()->numberBetween(0, 10))));
            if ($expired->status !== Status::Expired || $expired->renewals()->exists()
                || $expired->member->subscriptions()->whereKeyNot($expired->getKey())->where('end_date', '>=', $start->toDateString())->exists()) {
                continue;
            }

            ['subscription' => $renewal, 'invoice' => $invoice] = $renewals->renew($expired, [
                'plan_id' => $plan->id,
                'start_date' => $start->toDateString(),
                'invoice' => ['due_date' => $start->addDays(7)->toDateString(), 'payment_method' => 'cash'],
            ]);
            if ($renewal->end_date->toDateString() <= $today->addDays(Helpers::getSubscriptionExpiringDays())->toDateString()) {
                $renewal->update(['status' => Status::Expiring]);
            }
            $this->seedTransactionsForInvoice($invoice, $start, $staffUserId);
        }
    }

    /**
     * Subscriptions which don't yet have an invoice.
     *
     * Note: invoice is unique per subscription.
     *
     * @return Collection<int, Subscription>
     */
    private function subscriptionsNeedingInvoices(): Collection
    {
        return Subscription::query()
            ->whereDoesntHave('invoices', fn ($query) => $query->withTrashed())
            ->with(['plan'])
            ->get();
    }

    /**
     * Create one invoice per subscription, plus ledger transactions spread across time.
     *
     * @param  Collection<int, Subscription>  $subscriptions
     * @param  Collection<int, Plan>  $plans
     */
    private function seedInvoicesForSubscriptions(Collection $subscriptions, Collection $plans): void
    {
        $timezone = AppConfig::timezone();
        $faker = fake();
        $staffUserId = User::query()->value('id');
        $nextInvoiceNumber = $this->nextDemoInvoiceSequenceNumber();
        $invoicePrefix = $this->demoInvoicePrefix();

        foreach ($subscriptions as $subscription) {
            $plan = $subscription->plan ?? $plans->random();
            $startDate = CarbonImmutable::parse($subscription->start_date->toDateString(), $timezone)->startOfDay();

            $invoiceDate = $startDate;
            $dueDate = $invoiceDate->addDays(7);

            $grossFee = (float) ($plan->amount ?? 0);
            $discount = $faker->boolean(35) ? $faker->numberBetween(2, 15) : null;

            while (Invoice::withTrashed()->where('number', "{$invoicePrefix}-{$nextInvoiceNumber}")->exists()) {
                $nextInvoiceNumber++;
            }

            $invoice = Invoice::query()->create([
                'number' => "{$invoicePrefix}-{$nextInvoiceNumber}",
                'subscription_id' => $subscription->id,
                'date' => $invoiceDate->toDateString(),
                'due_date' => $dueDate->toDateString(),
                'payment_method' => 'cash',
                'status' => 'issued',
                'subscription_fee' => $grossFee,
                'discount' => $discount,
                'discount_note' => $discount !== null ? 'Promo discount' : null,
                'paid_amount' => 0,
            ]);

            $nextInvoiceNumber++;

            $this->seedTransactionsForInvoice($invoice, $invoiceDate, $staffUserId);
        }
    }

    /**
     * Get a stable invoice prefix for demo seeding.
     */
    private function demoInvoicePrefix(): string
    {
        $rawPrefix = (string) data_get(Helpers::getSettings(), 'invoice.prefix', '');
        $prefix = trim($rawPrefix, '-');

        return filled($prefix) ? $prefix : 'GY';
    }

    /**
     * Determine the next numeric suffix to use for demo invoices.
     */
    private function nextDemoInvoiceSequenceNumber(): int
    {
        $max = Invoice::withTrashed()
            ->pluck('number')
            ->map(function (string $number): int {
                if (preg_match('/(\\d+)$/', $number, $matches) !== 1) {
                    return 0;
                }

                return (int) $matches[1];
            })
            ->max();

        return ((int) $max) + 1;
    }

    /**
     * Seed payment/refund transactions for an invoice so trends look realistic.
     */
    private function seedTransactionsForInvoice(Invoice $invoice, CarbonImmutable $invoiceDate, ?int $staffUserId): void
    {
        $faker = fake();
        $now = CarbonImmutable::now($invoiceDate->getTimezone());
        $precision = $invoice->moneyPrecision();

        $total = max((float) $invoice->total_amount, 0);
        if ($total <= 0 || $invoiceDate->isAfter($now)) {
            return;
        }

        $scenario = $faker->randomElement([
            'paid', 'paid', 'paid', 'paid',
            'partial', 'partial',
            'issued',
            'refund',
        ]);

        if ($scenario === 'issued') {
            return;
        }

        $paymentsTarget = match ($scenario) {
            'paid', 'refund' => $total,
            default => round($total * $faker->randomFloat(2, 0.1, 0.8), $precision),
        };

        $paymentsTarget = min(max($paymentsTarget, 0), $total);

        $paymentsCount = $scenario === 'partial' ? $faker->numberBetween(1, 3) : $faker->numberBetween(1, 2);
        $remaining = $paymentsTarget;
        $transactions = app(InvoiceTransactionService::class);
        $occurredAt = $invoiceDate;
        $latestPayment = $invoiceDate->addDays(30)->min($now);

        for ($i = 0; $i < $paymentsCount; $i++) {
            $amount = $i === $paymentsCount - 1
                ? $remaining
                : round($remaining * $faker->randomFloat(2, 0.2, 0.7), $precision);

            $remaining = round($remaining - $amount, $precision);

            if ($amount <= 0) {
                continue;
            }

            $occurredAt = $occurredAt->setTimestamp($faker->numberBetween($occurredAt->timestamp, $latestPayment->timestamp));

            $transactions->record($invoice, [
                'type' => 'payment',
                'amount' => $amount,
                'occurred_at' => $occurredAt,
                'payment_method' => $invoice->payment_method,
                'note' => $scenario === 'partial' ? 'Partial payment' : 'Payment received',
                'reference_id' => null,
                'created_by' => $staffUserId,
            ]);
        }

        if ($scenario === 'refund') {
            $refundable = (float) $invoice->transactions()->where('type', 'payment')->sum('amount');
            $refundAmount = round($refundable * $faker->randomFloat(2, 0.2, 1.0), $precision);
            $refundAmount = min(max($refundAmount, 0), $refundable);

            if ($refundAmount > 0) {
                $latestRefund = $invoiceDate->addDays(60)->min($now);
                $occurredAt = $occurredAt->setTimestamp($faker->numberBetween($occurredAt->timestamp, $latestRefund->timestamp));

                $transactions->record($invoice, [
                    'type' => 'refund',
                    'amount' => $refundAmount,
                    'occurred_at' => $occurredAt,
                    'payment_method' => $invoice->payment_method,
                    'note' => 'Refund processed',
                    'reference_id' => null,
                    'created_by' => $staffUserId,
                ]);
            }
        }

    }

    /**
     * Disable invoice-related email notifications while demo data is generated.
     */
    private function withoutInvoiceEmails(callable $callback): void
    {
        $settingsRepository = app(SettingsRepository::class);
        $settings = $settingsRepository->get();

        $originalEmailSettings = data_get($settings, 'notifications.email', []);

        data_set($settings, 'notifications.email.enabled', false);
        data_set($settings, 'notifications.email.auto_send_invoice_issued', false);
        data_set($settings, 'notifications.email.auto_send_payment_receipt', false);

        $settingsRepository->put($settings);

        try {
            $callback();
        } finally {
            data_set($settings, 'notifications.email', is_array($originalEmailSettings) ? $originalEmailSettings : []);
            $settingsRepository->put($settings);
        }
    }
}
