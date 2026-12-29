<?php

use App\Filament\Pages\Dashboard;
use App\Filament\Widgets\Analytics\CashflowTrendChartWidget;
use App\Filament\Widgets\Analytics\ExpenseCategoriesDoughnutChartWidget;
use App\Filament\Widgets\Analytics\FinancialMetricsWidget;
use App\Filament\Widgets\Analytics\FollowUpsOverviewTableWidget;
use App\Filament\Widgets\Analytics\MembershipMetricsWidget;
use App\Filament\Widgets\Analytics\MembershipOverviewSubscriptionsTableWidget;
use App\Filament\Widgets\Analytics\RecentTransactionsTableWidget;
use App\Filament\Widgets\Analytics\TopMembershipPlansWidget;
use App\Filament\Widgets\AttendanceOverviewWidget;
use App\Models\User;
use Filament\Schemas\Components\Livewire;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

/**
 * Collect Livewire component class names from a schema component tree.
 *
 * @return array<int, string>
 */
function collectLivewireComponentsFromSchema(mixed $component): array
{
    $components = [];

    if ($component instanceof Livewire) {
        $components[] = $component->getComponent();
    }

    if (! is_object($component)) {
        return $components;
    }

    $reflection = new ReflectionObject($component);

    if (! $reflection->hasProperty('childComponents')) {
        return $components;
    }

    $property = $reflection->getProperty('childComponents');
    $property->setAccessible(true);

    /** @var mixed $childComponents */
    $childComponents = $property->getValue($component);

    if (! is_array($childComponents)) {
        return $components;
    }

    foreach ($childComponents as $breakpointSchema) {
        if (! is_array($breakpointSchema)) {
            continue;
        }

        foreach ($breakpointSchema as $childComponent) {
            $components = [
                ...$components,
                ...collectLivewireComponentsFromSchema($childComponent),
            ];
        }
    }

    return $components;
}

it('renders the dashboard grid as 10 columns on md', function (): void {
    $dashboard = new Dashboard;

    expect($dashboard->getColumns())->toBe([
        'default' => 1,
        'md' => 10,
    ]);
});

it('includes membership overview on the dashboard', function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));

    $dashboard = new Dashboard;

    $widgetsComponent = $dashboard->getWidgetsContentComponent();

    $components = collectLivewireComponentsFromSchema($widgetsComponent);

    expect($components)->toContain(MembershipMetricsWidget::class);
    expect($components)->toContain(MembershipOverviewSubscriptionsTableWidget::class);
});

it('keeps attendance overview out of the main dashboard', function (): void {
    $dashboard = new Dashboard;

    $widgetsComponent = $dashboard->getWidgetsContentComponent();

    $components = collectLivewireComponentsFromSchema($widgetsComponent);

    expect($components)->not->toContain(AttendanceOverviewWidget::class);
    expect($components)->not->toContain(RecentTransactionsTableWidget::class);
});

it('positions spending overview next to financial at md', function (): void {
    $financial = new FinancialMetricsWidget;
    $spending = new ExpenseCategoriesDoughnutChartWidget;

    expect($financial->getColumnSpan())->toBe([
        'default' => 1,
        'md' => 5,
    ]);

    expect($spending->getColumnSpan())->toBe([
        'default' => 1,
        'md' => 5,
    ]);

    expect(ExpenseCategoriesDoughnutChartWidget::getSort())->toBeGreaterThan(FinancialMetricsWidget::getSort());
});

it('positions follow-ups next to memberships and popular plans next to cash flow at md', function (): void {
    $membership = new MembershipMetricsWidget;
    $membershipTable = new MembershipOverviewSubscriptionsTableWidget;
    $followUpsTable = new FollowUpsOverviewTableWidget;
    $cashflow = new CashflowTrendChartWidget;
    $popularPlans = new TopMembershipPlansWidget;
    $recentTransactions = new RecentTransactionsTableWidget;

    expect($membership->getColumnSpan())->toBe('full')
        ->and($membershipTable->getColumnSpan())->toBe([
            'default' => 1,
            'md' => 5,
        ])
        ->and($followUpsTable->getColumnSpan())->toBe([
            'default' => 1,
            'md' => 5,
        ])
        ->and($cashflow->getColumnSpan())->toBe([
            'default' => 1,
            'md' => 6,
        ])
        ->and($popularPlans->getColumnSpan())->toBe([
            'default' => 1,
            'md' => 4,
        ])
        ->and(FollowUpsOverviewTableWidget::getSort())->toBeGreaterThan(MembershipOverviewSubscriptionsTableWidget::getSort())
        ->and(TopMembershipPlansWidget::getSort())->toBeGreaterThan(CashflowTrendChartWidget::getSort())
        ->and($recentTransactions->getColumnSpan())->toBe([
            'default' => 1,
            'md' => 2,
        ]);
});
