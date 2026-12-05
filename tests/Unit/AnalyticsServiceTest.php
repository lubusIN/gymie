<?php

use App\Helpers\Helpers;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\Analytics\AnalyticsService;
use App\Support\Analytics\AnalyticsDateRange;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Sequence;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Helpers::setTestSettingsOverride([
        'general' => [
            'currency' => 'INR',
        ],
        'charges' => [
            'taxes' => 0,
            'discounts' => [],
        ],
        'expenses' => [
            'categories' => ['Rent', 'Equipment'],
        ],
        'subscriptions' => [
            'expiring_days' => 7,
        ],
        'payments' => [
            'provider' => 'stripe',
        ],
    ]);
});

afterEach(function (): void {
    Helpers::setTestSettingsOverride(null);
});

it('calculates collected financial and membership metrics within a custom date range', function (): void {
    $range = AnalyticsDateRange::fromFilters([
        'period' => 'custom',
        'startDate' => '2026-02-01',
        'endDate' => '2026-02-28',
    ]);

    $planA = Plan::factory()->create(['name' => 'Plan A']);
    $planB = Plan::factory()->create(['name' => 'Plan B']);

    $memberActive = Member::factory()->create(['created_at' => '2026-02-05 10:00:00']);
    $memberExpired = Member::factory()->create(['created_at' => '2026-01-01 10:00:00']);

    $activeSubscription = Subscription::factory()->create([
        'member_id' => $memberActive->id,
        'plan_id' => $planA->id,
        'start_date' => '2026-01-01',
        'end_date' => '2026-03-01',
    ]);

    $renewalSubscription = Subscription::factory()->create([
        'renewed_from_subscription_id' => $activeSubscription->id,
        'member_id' => $memberActive->id,
        'plan_id' => $planA->id,
        'start_date' => '2026-02-15',
        'end_date' => '2026-03-15',
    ]);

    Subscription::factory()->create([
        'member_id' => $memberExpired->id,
        'plan_id' => $planB->id,
        'start_date' => '2026-01-01',
        'end_date' => '2026-02-10',
    ]);

    $invoicePartial = Invoice::factory()->create([
        'subscription_id' => $activeSubscription->id,
        'date' => '2026-02-10',
        'due_date' => '2026-02-20',
        'discount_amount' => 100,
        'subscription_fee' => 1000,
        'paid_amount' => 0,
    ]);

    InvoiceTransaction::query()->create([
        'invoice_id' => $invoicePartial->id,
        'type' => 'payment',
        'amount' => 600,
        'occurred_at' => '2026-02-12 11:00:00',
        'payment_method' => 'offline',
        'reference_id' => 'test:payment-1',
    ]);

    InvoiceTransaction::query()->create([
        'invoice_id' => $invoicePartial->id,
        'type' => 'refund',
        'amount' => 100,
        'occurred_at' => '2026-02-13 11:00:00',
        'payment_method' => 'offline',
        'reference_id' => 'test:refund-1',
    ]);

    $invoiceOutstanding = Invoice::factory()->create([
        'subscription_id' => $renewalSubscription->id,
        'date' => '2026-02-25',
        'due_date' => '2026-02-27',
        'discount_amount' => 0,
        'subscription_fee' => 200,
        'paid_amount' => 0,
    ]);

    $invoicePartial->refresh();
    $invoiceOutstanding->refresh();

    Expense::factory()->create([
        'amount' => 50,
        'date' => '2026-02-14',
        'paid_at' => '2026-02-14 10:00:00',
        'category' => 'rent',
        'status' => 'paid',
    ]);
    Expense::factory()->create([
        'amount' => 500,
        'date' => '2026-02-14',
        'category' => 'rent',
        'status' => 'pending',
        'paid_at' => null,
    ]);
    Expense::factory()->create([
        'amount' => 900,
        'date' => '2026-02-14',
        'category' => 'rent',
        'status' => 'cancelled',
        'paid_at' => null,
    ]);

    $service = app(AnalyticsService::class);

    $financial = $service->financialMetrics($range);
    expect($financial)
        ->net_revenue->toBe(1000.0)
        ->collected->toBe(500.0)
        ->refunds->toBe(100.0)
        ->discounts->toBe(100.0)
        ->expenses->toBe(50.0)
        ->profit->toBe(450.0);

    $expectedOutstanding = (float) $invoicePartial->due_amount + (float) $invoiceOutstanding->due_amount;
    expect($financial['outstanding'])->toBe($expectedOutstanding);

    expect($service->revenueTrendByDate($range))->toBe([
        '2026-02-10' => 900.0,
        '2026-02-25' => 200.0,
    ]);
    expect($service->collectedTrendByDate($range))->toBe([
        '2026-02-12' => 600.0,
        '2026-02-13' => -100.0,
    ]);
    expect($service->collectedTrendByMonth($range))->toBe([
        '2026-02' => 500.0,
    ]);
    expect($service->expenseTrendByDate($range))->toBe([
        '2026-02-14' => 50.0,
    ]);
    expect($service->expenseTrendByMonth($range))->toBe([
        '2026-02' => 50.0,
    ]);

    $membership = $service->membershipMetrics($range);
    expect($membership)
        ->active_members->toBe(1)
        ->new_signups->toBe(1)
        ->renewals->toBe(1)
        ->expired_not_renewed->toBe(1);

    $topPlans = $service->topPlansByCollected($range, 2);
    expect($topPlans)->toHaveCount(2);
    expect($topPlans->first()['plan_name'])->toBe('Plan A');
    expect($topPlans->first()['collected'])->toBe(500.0);
});

it('attributes refunds to the period of their invoice for net revenue', function (): void {
    $range = AnalyticsDateRange::fromFilters([
        'period' => 'custom',
        'startDate' => '2026-02-01',
        'endDate' => '2026-02-28',
    ]);

    $olderInvoice = Invoice::factory()->create([
        'date' => '2026-01-15',
        'subscription_fee' => 100,
        'discount_amount' => 0,
        'paid_amount' => 0,
    ]);
    $currentInvoice = Invoice::factory()->create([
        'date' => '2026-02-15',
        'subscription_fee' => 200,
        'discount_amount' => 0,
        'paid_amount' => 0,
    ]);

    InvoiceTransaction::query()->create([
        'invoice_id' => $olderInvoice->id,
        'type' => 'refund',
        'amount' => 50,
        'occurred_at' => '2026-02-16 10:00:00',
        'payment_method' => 'offline',
        'reference_id' => 'test:older-invoice-refund',
    ]);
    InvoiceTransaction::query()->create([
        'invoice_id' => $currentInvoice->id,
        'type' => 'refund',
        'amount' => 20,
        'occurred_at' => '2026-02-17 10:00:00',
        'payment_method' => 'offline',
        'reference_id' => 'test:current-invoice-refund',
    ]);

    $financial = app(AnalyticsService::class)->financialMetrics($range);

    expect($financial)
        ->net_revenue->toBe(180.0)
        ->refunds->toBe(70.0)
        ->collected->toBe(-70.0)
        ->profit->toBe(-70.0);
});

it('excludes cancelled sales and reconciles cash movements across a business day boundary', function (
    string $timezone,
    float $collected,
    float $expenses,
    array $dailyCollections,
    array $dailyExpenses,
): void {
    $this->travelTo(CarbonImmutable::parse('2026-04-01 12:00:00 UTC'));
    $range = AnalyticsDateRange::fromFilters([
        'period' => 'custom',
        'startDate' => '2026-03-07',
        'endDate' => '2026-03-08',
    ], $timezone);
    $invoice = Invoice::factory()->create([
        'date' => '2026-03-08', 'subscription_fee' => 100, 'discount_amount' => 0, 'paid_amount' => 0,
    ]);
    Invoice::factory()->create([
        'date' => '2026-03-07', 'status' => 'cancelled', 'subscription_fee' => 500, 'discount_amount' => 20, 'paid_amount' => 0,
    ]);
    $later = Invoice::factory()->create([
        'date' => '2026-03-25', 'subscription_fee' => 200, 'discount_amount' => 0, 'paid_amount' => 0,
    ]);
    foreach ([
        ['2026-03-07 04:59:59+00:00', 10],
        ['2026-03-07 00:00:00-05:00', 20],
        ['2026-03-08 23:59:59-04:00', 30],
        ['2026-03-09 00:00:00-04:00', 15],
    ] as [$time, $amount]) {
        $invoice->transactions()->create(['type' => 'payment', 'occurred_at' => $time, 'amount' => $amount]);
    }
    Expense::factory()->create(['date' => '2026-03-06', 'paid_at' => '2026-03-08 23:59:59-04:00', 'amount' => 12.75, 'status' => 'paid']);

    $analytics = app(AnalyticsService::class);
    $financial = $analytics->financialMetrics($range);

    expect($financial)->net_revenue->toBe(100.0)->discounts->toBe(0.0)->collected->toBe($collected)
        ->expenses->toBe($expenses)->profit->toBe($collected - $expenses)
        ->outstanding->toBe((float) $later->due_amount + 25.0);
    expect($analytics->collectedTrendByDate($range))->toBe($dailyCollections);
    expect($analytics->collectedTrendByMonth($range))->toBe(['2026-03' => $collected]);
    expect($analytics->expenseTrendByDate($range))->toBe($dailyExpenses);
    expect($analytics->revenueTrendByDate($range))->toBe(['2026-03-08' => 100.0]);
})->with([
    'New York across daylight saving time' => ['America/New_York', 50.0, 12.75, ['2026-03-07' => 20.0, '2026-03-08' => 30.0], ['2026-03-08' => 12.75]],
    'Kolkata with a half-hour offset' => ['Asia/Kolkata', 30.0, 0.0, ['2026-03-07' => 30.0], []],
]);

it('includes every remaining expense category in the other chart segment', function (): void {
    $range = AnalyticsDateRange::fromFilters([
        'period' => 'custom',
        'startDate' => '2026-02-01',
        'endDate' => '2026-02-28',
    ]);

    Expense::factory()
        ->count(55)
        ->sequence(fn (Sequence $sequence): array => [
            'category' => sprintf('Category %02d', $sequence->index + 1),
            'amount' => $sequence->index + 1,
            'date' => '2026-02-14',
            'paid_at' => '2026-02-14 10:00:00',
            'status' => 'paid',
        ])
        ->create();

    $breakdown = app(AnalyticsService::class)
        ->expenseCategoryBreakdownForChart($range, 5);

    expect($breakdown)->toHaveCount(6)
        ->and($breakdown->last())->toBe([
            'category' => 'Other',
            'total' => 1275.0,
        ]);
});
