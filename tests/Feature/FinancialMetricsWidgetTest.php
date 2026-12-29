<?php

use App\Enums\Status;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\Expenses\ExpenseResource;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Subscriptions\SubscriptionResource;
use App\Filament\Widgets\Analytics\CashflowTrendChartWidget;
use App\Filament\Widgets\Analytics\ExpenseCategoriesDoughnutChartWidget;
use App\Filament\Widgets\Analytics\FinancialMetricsWidget;
use App\Filament\Widgets\Analytics\MembershipMetricsWidget;
use App\Filament\Widgets\Analytics\RecentTransactionsTableWidget;
use App\Filament\Widgets\Analytics\TopPlansByCollectedBarChartWidget;
use App\Filament\Widgets\ExpenseOverviewWidget;
use App\Filament\Widgets\InvoiceOverviewWidget;
use App\Helpers\Helpers;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use App\Models\Member;
use App\Models\Subscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $owner = Role::findOrCreate('owner', 'web');
    $owner->givePermissionTo(
        Permission::findOrCreate('ViewAny:Invoice', 'web'),
        Permission::findOrCreate('ViewAny:Expense', 'web'),
        Permission::findOrCreate('ViewAny:Member', 'web'),
        Permission::findOrCreate('ViewAny:Subscription', 'web'),
    );
    $this->actingAs(User::factory()->create()->assignRole($owner));
});

it('rejects direct financial widget requests when an underlying permission is missing', function (string $widget, string $allowedPermission): void {
    $staff = User::factory()->create()->givePermissionTo($allowedPermission);
    $this->actingAs($staff);

    expect($widget::canView())->toBeFalse();
    Livewire::withoutLazyLoading()->test($widget)->assertForbidden();
})->with([
    'financial overview' => [FinancialMetricsWidget::class, 'ViewAny:Invoice'],
    'cashflow' => [CashflowTrendChartWidget::class, 'ViewAny:Expense'],
    'expense categories' => [ExpenseCategoriesDoughnutChartWidget::class, 'ViewAny:Invoice'],
    'recent transactions' => [RecentTransactionsTableWidget::class, 'ViewAny:Expense'],
    'top plans' => [TopPlansByCollectedBarChartWidget::class, 'ViewAny:Expense'],
    'invoice totals' => [InvoiceOverviewWidget::class, 'ViewAny:Expense'],
    'expense totals' => [ExpenseOverviewWidget::class, 'ViewAny:Invoice'],
]);

it('rechecks access when an existing financial widget is hydrated', function (): void {
    $widget = Livewire::withoutLazyLoading()->test(FinancialMetricsWidget::class);
    $this->actingAs(User::factory()->create());

    $widget->call('$refresh')->assertForbidden();
});

afterEach(function (): void {
    CarbonImmutable::setTestNow();
    Helpers::setTestSettingsOverride(null);
});

it('renders the financial metrics in one overview card', function (): void {
    config()->set('app.timezone', 'UTC');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-02-23', 'UTC'));

    Helpers::setTestSettingsOverride([
        'general' => [
            'currency' => 'INR',
        ],
        'charges' => [
            'taxes' => 0,
            'discounts' => [],
        ],
        'subscriptions' => [
            'expiring_days' => 7,
        ],
        'payments' => [
            'provider' => 'stripe',
        ],
    ]);

    Livewire::test(FinancialMetricsWidget::class)
        ->assertSee(__('app.widgets.financial_overview'))
        ->assertSee(__('app.widgets.net_revenue'))
        ->assertSee(__('app.widgets.total_collected'))
        ->assertSee(__('app.widgets.outstanding_payments'))
        ->assertSee(__('app.widgets.profit'))
        ->assertSeeHtml('data-financial-metrics')
        ->assertSeeHtml('data-financial-trend')
        ->assertSee('0%');
});

it('shows a loss and its decline when paid expenses exceed collections', function (): void {
    config()->set('app.timezone', 'UTC');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-02-23', 'UTC'));

    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR'],
        'charges' => ['taxes' => 0, 'discounts' => []],
        'expenses' => ['categories' => ['Rent']],
        'subscriptions' => ['expiring_days' => 7],
        'payments' => ['provider' => 'stripe'],
    ]);

    $invoice = Invoice::factory()->create([
        'date' => '2026-02-18',
        'paid_amount' => 0,
    ]);

    InvoiceTransaction::query()->create([
        'invoice_id' => $invoice->id,
        'type' => 'payment',
        'amount' => 100,
        'occurred_at' => '2026-02-12 10:00:00',
        'payment_method' => 'offline',
        'reference_id' => 'test:previous-payment',
    ]);
    Expense::factory()->create([
        'amount' => 50,
        'date' => '2026-02-12',
        'paid_at' => '2026-02-12 10:00:00',
        'status' => 'paid',
    ]);

    InvoiceTransaction::query()->create([
        'invoice_id' => $invoice->id,
        'type' => 'payment',
        'amount' => 100,
        'occurred_at' => '2026-02-20 10:00:00',
        'payment_method' => 'offline',
        'reference_id' => 'test:current-payment',
    ]);
    Expense::factory()->create([
        'amount' => 150,
        'date' => '2026-02-20',
        'paid_at' => '2026-02-20 10:00:00',
        'status' => 'paid',
    ]);

    Livewire::test(FinancialMetricsWidget::class)
        ->assertSee(__('app.widgets.profit'))
        ->assertSee(Helpers::formatCurrency(-50))
        ->assertSee('-200%');
});

it('renders the cash flow chart with primary teal, terracotta, straight lines, and theme-aware tooltip options', function (): void {
    $widget = Livewire::withoutLazyLoading()->test(CashflowTrendChartWidget::class);

    $widget->assertSee(__('app.widgets.cashflow'));

    $instance = $widget->instance();
    $dataMethod = new ReflectionMethod($instance, 'getData');
    $data = $dataMethod->invoke($instance);

    $optionsMethod = new ReflectionMethod($instance, 'getOptions');
    $options = (string) $optionsMethod->invoke($instance)->toHtml();

    expect($data['datasets'][0]['label'])->toBe(__('app.analytics.collected'))
        ->and($data['datasets'][0]['borderColor'])->toBe('#0e5c5a')
        ->and($data['datasets'][0]['tension'])->toBe(0.18)
        ->and($data['datasets'][0]['cubicInterpolationMode'])->toBe('monotone')
        ->and($data['datasets'][0]['pointRadius'])->toBe(0)
        ->and($data['datasets'][1]['label'])->toBe(__('app.analytics.expenses'))
        ->and($data['datasets'][1]['borderColor'])->toBe('#C87A4B')
        ->and($data['datasets'][1]['tension'])->toBe(0.18)
        ->and($data['datasets'][1]['cubicInterpolationMode'])->toBe('monotone')
        ->and($data['datasets'][1]['pointRadius'])->toBe(0)
        ->and($options)->toContain("axis: 'x'")
        ->and($options)->toContain('autoSkip: true')
        ->and($options)->toContain('autoSkipPadding: 20')
        ->and($options)->toContain('maxTicksLimit: 8')
        ->and($options)->toContain('minRotation: 0')
        ->and($options)->toContain('maxRotation: 0')
        ->and($options)->toContain('display: false')
        ->and($options)->toContain('gymieCashflowTooltip')
        ->and($options)->toContain('crosshair: true');
});

it('merges existing other category with overflow bucket in total expenses legend', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-02-20 12:00:00', 'UTC'));

    $categories = [
        'rent' => 1000,
        'utilities' => 800,
        'equipment' => 600,
        'marketing' => 400,
        'other' => 300,
        'supplies' => 200,
        'travel' => 100,
    ];

    foreach ($categories as $category => $amount) {
        Expense::factory()->create([
            'category' => $category,
            'amount' => $amount,
            'date' => '2026-02-20',
            'paid_at' => '2026-02-20 10:00:00',
            'status' => 'paid',
        ]);
    }

    $widget = Livewire::withoutLazyLoading()->test(ExpenseCategoriesDoughnutChartWidget::class);
    $html = $widget->html();

    expect(substr_count($html, '>'.__('app.analytics.other').'<'))->toBe(0);

    $viewDataMethod = new ReflectionMethod($widget->instance(), 'getViewData');
    $viewData = $viewDataMethod->invoke($widget->instance());
    $otherSegments = $viewData['segments']->where('label', __('app.analytics.other'));

    expect($otherSegments)->toHaveCount(1)
        ->and($otherSegments->first()['total'])->toBe(600.0)
        ->and($viewData['totalExpense'])->toBe(Helpers::formatCurrency(3400));
});

it('inverts trend colours for expired not renewed memberships', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-02-20 12:00:00', 'UTC'));

    $member = Member::factory()->create();

    // 2 expired in current 7-day period (2026-02-14..2026-02-20), 1 in previous (2026-02-07..2026-02-13)
    Subscription::factory()->count(2)->for($member)->create([
        'start_date' => '2026-01-01',
        'end_date' => '2026-02-18',
    ]);
    Subscription::factory()->for($member)->create([
        'start_date' => '2026-01-01',
        'end_date' => '2026-02-10',
    ]);

    Livewire::test(MembershipMetricsWidget::class)
        ->assertSee(__('app.widgets.expired_not_renewed'))
        ->assertSee('text-danger-600', false);
});

it('renders dashboard rows in the expected order', function (): void {
    $owner = Role::findByName('owner', 'web');
    $owner->givePermissionTo(
        Permission::findOrCreate('ViewAny:Plan', 'web'),
        Permission::findOrCreate('ViewAny:Subscription', 'web'),
        Permission::findOrCreate('ViewAny:FollowUp', 'web'),
    );

    Livewire::withoutLazyLoading()->test(Dashboard::class)
        ->assertSeeInOrder([
            __('app.widgets.active_members'),
            __('app.widgets.financial_overview'),
            __('app.widgets.total_expense'),
            __('app.navigation.groups.memberships'),
            __('app.resources.follow_ups.plural'),
            __('app.widgets.cashflow'),
            __('app.widgets.popular_plans'),
        ]);
});

it('avoids misleading percentage calculations when previous period profit is negative or zero', function (): void {
    config()->set('app.timezone', 'UTC');
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-02-23', 'UTC'));

    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'USD'],
    ]);

    try {
        // Previous period: net profit = -100
        Expense::factory()->create([
            'amount' => 100,
            'date' => '2026-02-12',
            'paid_at' => '2026-02-12 10:00:00',
            'status' => 'paid',
        ]);

        // Current period: collected = 50 -> net profit = +50 (delta +150)
        $invoice = Invoice::factory()->create([
            'date' => '2026-02-20',
            'paid_amount' => 50,
            'total_amount' => 120,
            'status' => 'partial',
        ]);
        InvoiceTransaction::query()->create([
            'invoice_id' => $invoice->id,
            'type' => 'payment',
            'amount' => 50,
            'occurred_at' => '2026-02-20 10:00:00',
            'payment_method' => 'offline',
            'reference_id' => 'test:neg-prev-payment',
        ]);

        Livewire::test(FinancialMetricsWidget::class)
            ->assertSee(__('app.widgets.current_balance'))
            ->assertSee('+'.Helpers::formatCurrency(200))
            ->assertDontSee('+200%');
    } finally {
        CarbonImmutable::setTestNow();
        Helpers::setTestSettingsOverride(null);
    }
});

it('links dashboard metric cards and rows to matching filtered resource pages when authorized', function (): void {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-02-23', 'UTC'));

    $owner = Role::findByName('owner', 'web');
    $owner->givePermissionTo(
        Permission::findOrCreate('ViewAny:Member', 'web'),
        Permission::findOrCreate('ViewAny:Subscription', 'web'),
    );

    $filters = [
        'period' => 'custom',
        'startDate' => '2026-02-01',
        'endDate' => '2026-02-15',
    ];

    $expectedActiveMembersUrl = MemberResource::getUrl('index', ['tab' => Status::Active->value]);
    $expectedNewMembersUrl = MemberResource::getUrl('index', [
        'filters' => ['date' => ['date_from' => '2026-02-01', 'date_to' => '2026-02-15']],
    ]);
    $expectedRenewalsUrl = SubscriptionResource::getUrl('index', [
        'filters' => [
            'is_renewal' => ['value' => true],
            'start_date' => ['start_from' => '2026-02-01', 'start_to' => '2026-02-15'],
        ],
    ]);
    $expectedExpiredUrl = SubscriptionResource::getUrl('index', [
        'tab' => Status::Expired->value,
        'filters' => ['end_date' => ['end_from' => '2026-02-01', 'end_to' => '2026-02-15']],
    ]);
    $expectedExpensesUrl = ExpenseResource::getUrl('index', [
        'tab' => Status::Paid->value,
        'filters' => ['expense_date' => ['expense_from' => '2026-02-01', 'expense_until' => '2026-02-15']],
    ]);

    Livewire::test(MembershipMetricsWidget::class, ['pageFilters' => $filters])
        ->assertSee($expectedActiveMembersUrl)
        ->assertSee($expectedNewMembersUrl)
        ->assertSee($expectedRenewalsUrl)
        ->assertSee($expectedExpiredUrl);

    Livewire::withoutLazyLoading()->test(FinancialMetricsWidget::class, ['pageFilters' => $filters])
        ->assertDontSee(InvoiceResource::getUrl('index'));

    Livewire::withoutLazyLoading()->test(ExpenseCategoriesDoughnutChartWidget::class, ['pageFilters' => $filters])
        ->assertSee($expectedExpensesUrl);

    // Unauthorized viewer should not receive member/subscription drill-down links on MembershipMetricsWidget
    $viewer = User::factory()->create();
    $this->actingAs($viewer);

    Livewire::test(MembershipMetricsWidget::class, ['pageFilters' => $filters])
        ->assertDontSee($expectedActiveMembersUrl)
        ->assertDontSee($expectedNewMembersUrl)
        ->assertDontSee($expectedRenewalsUrl)
        ->assertDontSee($expectedExpiredUrl);
});
