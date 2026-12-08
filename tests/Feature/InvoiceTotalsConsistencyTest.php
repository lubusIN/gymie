<?php

use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\Analytics\AnalyticsService;
use App\Services\Invoices\InvoiceTransactionService;
use App\Support\Analytics\AnalyticsDateRange;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Helpers::setTestSettingsOverride([
        'general' => [
            'currency' => 'INR',
        ],
        'charges' => [
            'taxes' => 10,
            'discounts' => [],
        ],
        'subscriptions' => [
            'expiring_days' => 7,
        ],
        'payments' => [
            'provider' => 'stripe',
        ],
        'notifications' => [
            'email' => [],
        ],
    ]);
});

it('snapshots the configured rate and taxes the fee before a fixed discount', function (float $rate, float $tax, float $total): void {
    Helpers::setTestSettingsOverride(['general' => ['currency' => 'INR'], 'charges' => ['taxes' => $rate]]);

    $invoice = Invoice::factory()->create([
        'subscription_fee' => 502.03,
        'discount_amount' => 12.34,
        'paid_amount' => 40.25,
    ])->refresh();

    expect((float) $invoice->tax_rate)->toBe($rate)
        ->and((float) $invoice->tax)->toBe($tax)
        ->and((float) $invoice->discount_amount)->toBe(12.34)
        ->and((float) $invoice->total_amount)->toBe($total)
        ->and((float) $invoice->paid_amount)->toBe(40.25);
})->with([
    '0%' => [0.0, 0.0, 489.69],
    '5%' => [5.0, 25.10, 514.79],
    '12.5%' => [12.5, 62.75, 552.44],
    '18%' => [18.0, 90.37, 580.06],
    '20%' => [20.0, 100.41, 590.10],
]);

it('rounds invoice amounts to the configured currency without double rounding', function (string $currency, float $fee, float $tax): void {
    Helpers::setTestSettingsOverride(['general' => ['currency' => $currency], 'charges' => ['taxes' => 18]]);

    $invoice = Invoice::factory()->create(['subscription_fee' => 10.12495, 'discount_amount' => 0, 'paid_amount' => 0])->refresh();

    expect($invoice->currency)->toBe($currency)
        ->and((float) $invoice->subscription_fee)->toBe($fee)
        ->and((float) $invoice->tax)->toBe($tax);
})->with([
    'JPY, zero decimals' => ['JPY', 10.0, 2.0],
    'INR, two decimals' => ['INR', 10.12, 1.82],
    'BHD, three decimals' => ['BHD', 10.125, 1.823],
    'CLF, four decimals' => ['CLF', 10.1250, 1.8225],
]);

it('reconciles fractional payments and refunds in reporting after settings change', function (): void {
    $this->travelTo(Carbon::parse('2026-03-07 12:00:00', 'UTC'));
    Helpers::setTestSettingsOverride(['general' => ['currency' => 'BHD'], 'charges' => ['taxes' => 12.5]]);
    $invoice = Invoice::factory()->create([
        'date' => '2026-03-07', 'due_date' => '2026-03-08', 'subscription_fee' => 19.995,
        'discount' => 2.5, 'discount_amount' => null, 'paid_amount' => 0,
    ])->refresh();

    Helpers::setTestSettingsOverride(['general' => ['currency' => 'JPY'], 'charges' => ['taxes' => 20]]);
    $invoice->update(['discount_note' => 'Member discount']);
    $transactions = app(InvoiceTransactionService::class);
    $transactions->record($invoice, ['type' => 'payment', 'amount' => 5.003]);
    expect((float) $invoice->refresh()->due_amount)->toBe(16.991);
    expect(fn () => $transactions->record($invoice, ['type' => 'payment', 'amount' => 0.0001]))->toThrow(ValidationException::class);
    $transactions->record($invoice, ['type' => 'payment', 'amount' => 16.991]);
    $transactions->record($invoice, ['type' => 'refund', 'amount' => 1.007]);

    expect($invoice->refresh()->currency)->toBe('BHD')
        ->and((float) $invoice->tax_rate)->toBe(12.5)
        ->and((float) $invoice->tax)->toBe(2.499)
        ->and((float) $invoice->discount_amount)->toBe(0.5)
        ->and((float) $invoice->total_amount)->toBe(21.994)
        ->and((float) $invoice->paid_amount)->toBe(20.987)
        ->and((float) $invoice->due_amount)->toBe(0.0);

    $range = AnalyticsDateRange::fromFilters(['period' => 'custom', 'startDate' => '2026-03-07', 'endDate' => '2026-03-07'], 'UTC');
    $analytics = app(AnalyticsService::class);
    expect($analytics->financialMetrics($range))->toMatchArray([
        'net_revenue' => 20.987, 'collected' => 20.987, 'refunds' => 1.007, 'outstanding' => 0.0, 'profit' => 20.987,
    ])->and($analytics->collectedTrendByDate($range))->toBe(['2026-03-07' => 20.987]);
});

it('preserves unknown historical tax and balances on save and payment', function (): void {
    $invoice = Invoice::factory()->create([
        'subscription_fee' => 502, 'discount_amount' => 0, 'paid_amount' => 51.25,
    ]);
    DB::table('invoices')->where('id', $invoice->id)->update([
        'tax_rate' => null, 'currency' => null, 'tax' => 100, 'total_amount' => 602, 'due_amount' => 550.75,
    ]);
    Helpers::setTestSettingsOverride(['general' => ['currency' => 'JPY'], 'charges' => ['taxes' => 5]]);

    $invoice->refresh()->update(['discount_note' => 'Historical amount verified', 'due_date' => now()->addDays(2)]);

    expect($invoice->refresh()->tax_rate)->toBeNull()
        ->and($invoice->taxLabel())->toBe(__('app.fields.tax'))
        ->and((float) $invoice->total_amount)->toBe(602.0)
        ->and((float) $invoice->due_amount)->toBe(550.75);

    app(InvoiceTransactionService::class)->record($invoice, ['type' => 'payment', 'amount' => 0.75]);

    expect((float) $invoice->refresh()->tax)->toBe(100.0)
        ->and((float) $invoice->paid_amount)->toBe(52.0)
        ->and((float) $invoice->due_amount)->toBe(550.0);
});

afterEach(function (): void {
    Helpers::setTestSettingsOverride(null);
});

it('keeps subscription_fee as gross and computes tax/total from settings', function (): void {
    config()->set('app.timezone', 'UTC');
    Carbon::setTestNow(Carbon::parse('2026-03-02 10:00:00', 'UTC'));

    $member = Member::factory()->create();
    $plan = Plan::factory()->create([
        'amount' => 1000,
        'days' => 30,
    ]);

    $subscription = Subscription::factory()->create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
        'start_date' => '2026-03-01',
        'end_date' => '2026-03-31',
    ]);

    $invoice = Invoice::factory()->create([
        'subscription_id' => $subscription->id,
        'subscription_fee' => 1000,
        'discount_amount' => 100,
        'paid_amount' => 200,
        'date' => '2026-03-01',
        'due_date' => '2026-03-08',
    ])->refresh();

    expect((float) $invoice->subscription_fee)->toBe(1000.0);
    expect((float) $invoice->discount_amount)->toBe(100.0);
    expect((float) $invoice->tax)->toBe(100.0);
    expect((float) $invoice->total_amount)->toBe(1000.0);
    expect((float) $invoice->paid_amount)->toBe(200.0);
    expect((float) $invoice->due_amount)->toBe(800.0);
    expect($invoice->status?->value)->toBe('partial');
});
