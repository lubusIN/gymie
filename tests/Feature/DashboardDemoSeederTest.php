<?php

use App\Contracts\SettingsRepository;
use App\Enums\Status;
use App\Helpers\Helpers;
use App\Jobs\SendInvoiceIssuedEmail;
use App\Jobs\SendInvoicePaymentReceiptEmail;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\Analytics\AnalyticsService;
use App\Support\Analytics\AnalyticsDateRange;
use Database\Seeders\DashboardDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

test('dashboard demo seeder creates enough data for analytics widgets', function (): void {
    $this->seed(DashboardDemoSeeder::class);

    expect(Member::query()->count())->toBeGreaterThanOrEqual(200);
    expect(Subscription::query()->count())->toBeGreaterThanOrEqual(200);
    expect(Invoice::query()->count())->toBeGreaterThanOrEqual(200);
    expect(InvoiceTransaction::query()->count())->toBeGreaterThan(0);
    expect(Expense::query()->count())->toBeGreaterThanOrEqual(150);
});

it('seeds chronological ledger entries and matching dashboard figures without duplicating demo data', function (): void {
    $this->travelTo(now('Asia/Kolkata')->setDate(2026, 3, 9)->setTime(0, 30));
    Helpers::setTestSettingsOverride(['general' => ['currency' => 'BHD', 'timezone' => 'Asia/Kolkata'], 'charges' => ['taxes' => 12.5]]);

    try {
        $this->seed(DashboardDemoSeeder::class);
        $counts = [Subscription::count(), Invoice::count(), InvoiceTransaction::count(), Expense::count()];
        $this->seed(DashboardDemoSeeder::class);

        expect([Subscription::count(), Invoice::count(), InvoiceTransaction::count(), Expense::count()])->toBe($counts);
        expect(InvoiceTransaction::where('occurred_at', '>', now()->utc())->exists())->toBeFalse();
        expect(Expense::query()->where('status', Status::Paid)->where(fn ($query) => $query->whereNull('paid_at')->orWhereNull('payment_method'))->exists())->toBeFalse();
        expect(Expense::query()->where('status', Status::Overdue)->where(fn ($query) => $query->whereNull('due_date')->orWhereDate('due_date', '>=', '2026-03-09'))->exists())->toBeFalse();

        $netCollected = 0.0;
        foreach (Invoice::query()->with(['transactions', 'subscription.plan'])->get() as $invoice) {
            $payments = $invoice->transactions->where('type', 'payment');
            $refunds = $invoice->transactions->where('type', 'refund');
            $net = round($payments->sum('amount') - $refunds->sum('amount'), 3);
            $netCollected += $net;
            expect((float) $invoice->tax_rate)->toBe(12.5)
                ->and($invoice->currency)->toBe('BHD')
                ->and((float) $invoice->subscription_fee)->toBe((float) $invoice->subscription->plan->amount)
                ->and((float) $invoice->total_amount)->toBe(round((float) $invoice->subscription_fee + (float) $invoice->tax - (float) $invoice->discount_amount, 3))
                ->and((float) $invoice->paid_amount)->toBe($net)
                ->and((float) $invoice->due_amount)->toBe($refunds->isNotEmpty() ? 0.0 : round((float) $invoice->total_amount - $net, 3));

            foreach ($refunds as $refund) {
                expect($refund->occurred_at->gte($payments->max('occurred_at')))->toBeTrue();
            }
        }

        $range = AnalyticsDateRange::fromFilters(['period' => 'custom', 'startDate' => '2025-01-01', 'endDate' => '2026-03-09'], 'Asia/Kolkata');
        $metrics = app(AnalyticsService::class)->financialMetrics($range);
        $expenses = (float) Expense::query()->where('status', Status::Paid)->sum('amount');
        expect($metrics['collected'])->toBe(round($netCollected, 3))
            ->and($metrics['profit'])->toBe(round($netCollected - $expenses, 3));
    } finally {
        Helpers::setTestSettingsOverride(null);
    }
});

test('dashboard demo seeder avoids invoice number collisions with trashed invoices', function (): void {
    $plan = Plan::factory()->create([
        'amount' => 100,
        'days' => 30,
    ]);

    $subscriptionA = Subscription::factory()
        ->for(Member::factory())
        ->for($plan)
        ->create();

    $subscriptionB = Subscription::factory()
        ->for(Member::factory())
        ->for($plan)
        ->create();

    $trashedInvoice = Invoice::query()->create([
        'number' => 'GY-1',
        'subscription_id' => $subscriptionB->id,
        'date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'payment_method' => 'offline',
        'status' => 'issued',
        'subscription_fee' => 100,
        'discount_amount' => 0,
        'paid_amount' => 0,
    ]);

    $trashedInvoice->deleteQuietly();

    $seeder = new DashboardDemoSeeder;

    $method = new ReflectionMethod($seeder, 'seedInvoicesForSubscriptions');
    $method->setAccessible(true);
    $method->invoke($seeder, new Collection([$subscriptionA]), new Collection([$plan]));

    $invoiceA = Invoice::query()->where('subscription_id', $subscriptionA->id)->firstOrFail();

    expect((string) $invoiceA->number)->not->toBe('GY-1');
});

test('dashboard demo seeder does not queue invoice emails', function (): void {
    Queue::fake();

    $settingsRepository = app(SettingsRepository::class);
    $settings = $settingsRepository->get();

    data_set($settings, 'notifications.email.enabled', true);
    data_set($settings, 'notifications.email.auto_send_invoice_issued', true);
    data_set($settings, 'notifications.email.auto_send_payment_receipt', true);

    $settingsRepository->put($settings);

    $this->seed(DashboardDemoSeeder::class);

    Queue::assertNotPushed(SendInvoiceIssuedEmail::class);
    Queue::assertNotPushed(SendInvoicePaymentReceiptEmail::class);
});
