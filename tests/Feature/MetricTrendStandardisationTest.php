<?php

use App\Enums\Status;
use App\Filament\Widgets\ExpenseOverviewWidget;
use App\Filament\Widgets\InvoiceOverviewWidget;
use App\Helpers\Helpers;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Filament\MetricTrend;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'USD', 'timezone' => 'UTC'],
    ]);

    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    Helpers::setTestSettingsOverride(null);
});

it('computes arrow direction from numeric change and colour from metric business meaning', function (): void {
    $higherUp = MetricTrend::percentage(150.0, 100.0, MetricTrend::HIGHER_IS_BETTER);
    $higherDown = MetricTrend::percentage(80.0, 100.0, 'higher_is_better');

    expect($higherUp)->toMatchArray([
        'label' => '+50%',
        'icon' => 'heroicon-o-arrow-trending-up',
        'color' => 'success',
    ])->and($higherUp['class'])->toContain('text-success-600')
        ->and($higherDown)->toMatchArray([
            'label' => '-20%',
            'icon' => 'heroicon-o-arrow-trending-down',
            'color' => 'danger',
        ])->and($higherDown['class'])->toContain('text-danger-600');

    $lowerUp = MetricTrend::percentage(150.0, 100.0, MetricTrend::LOWER_IS_BETTER);
    $lowerDown = MetricTrend::percentage(75.0, 100.0, 'lower_is_better');

    expect($lowerUp)->toMatchArray([
        'label' => '+50%',
        'icon' => 'heroicon-o-arrow-trending-up',
        'color' => 'danger',
    ])->and($lowerUp['class'])->toContain('text-danger-600')
        ->and($lowerDown)->toMatchArray([
            'label' => '-25%',
            'icon' => 'heroicon-o-arrow-trending-down',
            'color' => 'success',
        ])->and($lowerDown['class'])->toContain('text-success-600');

    $neutralUp = MetricTrend::percentage(150.0, 100.0, MetricTrend::NEUTRAL);
    $neutralDown = MetricTrend::percentage(75.0, 100.0, MetricTrend::NEUTRAL);

    expect($neutralUp)->toMatchArray([
        'label' => '+50%',
        'icon' => 'heroicon-o-arrow-trending-up',
        'color' => 'gray',
    ])->and($neutralUp['class'])->toContain('text-gray-500')
        ->and($neutralDown)->toMatchArray([
            'label' => '-25%',
            'icon' => 'heroicon-o-arrow-trending-down',
            'color' => 'gray',
        ])->and($neutralDown['class'])->toContain('text-gray-500');
});

it('handles unchanged, zero, negative, and unavailable comparison baselines without misleading percentages', function (): void {
    $unchanged = MetricTrend::delta(100.0, 100.0, MetricTrend::HIGHER_IS_BETTER);
    $unavailable = MetricTrend::delta(100.0, null, MetricTrend::HIGHER_IS_BETTER);
    $zeroWithoutFallback = MetricTrend::percentage(100.0, 0.0, MetricTrend::HIGHER_IS_BETTER);
    $negativeWithoutFallback = MetricTrend::percentage(50.0, -100.0, MetricTrend::HIGHER_IS_BETTER);
    $negativeWithFallback = MetricTrend::delta(
        50.0,
        -100.0,
        MetricTrend::HIGHER_IS_BETTER,
        fn (float $change): string => ($change > 0 ? '+' : '-').Helpers::formatCurrency(abs($change)),
    );

    expect($unchanged)->toMatchArray([
        'label' => '0%',
        'icon' => 'heroicon-o-minus',
        'color' => 'gray',
    ])->and($unavailable)->toMatchArray([
        'label' => '',
        'icon' => null,
        'color' => 'gray',
    ])->and($zeroWithoutFallback)->toMatchArray([
        'label' => '',
        'icon' => null,
        'color' => 'gray',
    ])->and($negativeWithoutFallback)->toMatchArray([
        'label' => '',
        'icon' => null,
        'color' => 'gray',
    ])->and($negativeWithFallback)->toMatchArray([
        'label' => '+'.Helpers::formatCurrency(150.0),
        'icon' => 'heroicon-o-arrow-trending-up',
        'color' => 'success',
    ]);
});

it('applies lower-is-better polarity to outstanding invoices and neutral polarity to total invoiced', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-02-23 12:00:00', 'UTC'));

    $member = Member::factory()->create();
    $plan = Plan::factory()->create();
    $subscription = Subscription::factory()->for($member)->for($plan)->create();
    $secondSubscription = Subscription::factory()->for($member)->for($plan)->create();

    // Previous 7 days (Feb 10 - Feb 16): 200 total, 200 outstanding
    Invoice::factory()->create([
        'subscription_id' => $subscription->id,
        'date' => '2026-02-12',
        'due_date' => '2026-02-28',
        'subscription_fee' => 200,
        'total_amount' => 200,
        'paid_amount' => 0,
        'status' => Status::Issued->value,
    ]);

    // Current 7 days (Feb 17 - Feb 23): 100 total (-50% neutral), 100 outstanding (-50% favourable)
    Invoice::factory()->create([
        'subscription_id' => $secondSubscription->id,
        'date' => '2026-02-20',
        'due_date' => '2026-02-28',
        'subscription_fee' => 100,
        'total_amount' => 100,
        'paid_amount' => 0,
        'status' => Status::Issued->value,
    ]);

    Livewire::test(InvoiceOverviewWidget::class, ['pageFilters' => ['period' => '7days']])
        ->assertSee('-50%')
        ->assertSee('text-gray-500', false)
        ->assertSee('text-success-600', false)
        ->assertSee('title="'.__('app.widgets.vs_previous_period', ['count' => Helpers::formatCurrency(200)]).'"', false);
});

it('applies lower-is-better polarity to total and pending expenses and neutral polarity to paid expenses', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-02-23 12:00:00', 'UTC'));

    // Previous 7 days (Feb 10 - Feb 16): 200 pending, 100 paid (300 total)
    Expense::factory()->create([
        'amount' => 200,
        'date' => '2026-02-12',
        'status' => Status::Pending->value,
    ]);
    Expense::factory()->create([
        'amount' => 100,
        'date' => '2026-02-12',
        'paid_at' => '2026-02-12 10:00:00',
        'status' => Status::Paid->value,
    ]);

    // Current 7 days (Feb 17 - Feb 23): 100 pending (-50% favourable), 200 paid (+100% neutral), 300 total (0% neutral)
    Expense::factory()->create([
        'amount' => 100,
        'date' => '2026-02-20',
        'status' => Status::Pending->value,
    ]);
    Expense::factory()->create([
        'amount' => 200,
        'date' => '2026-02-20',
        'paid_at' => '2026-02-20 10:00:00',
        'status' => Status::Paid->value,
    ]);

    Livewire::test(ExpenseOverviewWidget::class, ['pageFilters' => ['period' => '7days']])
        ->assertSee('-50%')
        ->assertSee('+100%')
        ->assertSee('text-success-600', false)
        ->assertSee('text-gray-500', false);
});
