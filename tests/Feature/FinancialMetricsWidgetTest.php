<?php

use App\Filament\Widgets\Analytics\CashflowTrendChartWidget;
use App\Filament\Widgets\Analytics\ExpenseCategoriesDoughnutChartWidget;
use App\Filament\Widgets\Analytics\FinancialMetricsWidget;
use App\Filament\Widgets\Analytics\RecentTransactionsTableWidget;
use App\Filament\Widgets\Analytics\TopPlansByCollectedBarChartWidget;
use App\Filament\Widgets\ExpenseOverviewWidget;
use App\Filament\Widgets\InvoiceOverviewWidget;
use App\Helpers\Helpers;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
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
