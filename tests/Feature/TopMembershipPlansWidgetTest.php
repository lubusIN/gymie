<?php

use App\Enums\Status;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\Plans\PlanResource;
use App\Filament\Widgets\Analytics\TopMembershipPlansWidget;
use App\Helpers\Helpers;
use App\Models\Member;
use App\Models\Plan;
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
        Permission::findOrCreate('ViewAny:Plan', 'web'),
        Permission::findOrCreate('ViewAny:Subscription', 'web'),
    );
    $this->actingAs(User::factory()->create()->assignRole($owner));
});

it('rejects top membership plans widget requests when plan or subscription permission is missing', function (string $allowedPermission): void {
    $staff = User::factory()->create()->givePermissionTo($allowedPermission);
    $this->actingAs($staff);

    expect(TopMembershipPlansWidget::canView())->toBeFalse();
    Livewire::withoutLazyLoading()->test(TopMembershipPlansWidget::class)->assertForbidden();
})->with([
    'missing subscription permission' => ['ViewAny:Plan'],
    'missing plan permission' => ['ViewAny:Subscription'],
]);

it('displays popular plans ordered by currently active subscriptions with total active count and primary highlight', function (): void {
    Helpers::setTestSettingsOverride([
        'general' => [
            'timezone' => 'Asia/Kolkata',
            'currency' => 'USD',
        ],
    ]);

    try {
        $this->travelTo(CarbonImmutable::parse('2026-12-16 12:00:00', 'Asia/Kolkata'));

        $member = Member::factory()->create();

        $bronze = Plan::factory()->create(['name' => 'Bronze Pass', 'amount' => 250]);
        $silver = Plan::factory()->create(['name' => 'Silver Pass', 'amount' => 100]);
        $gold = Plan::factory()->create(['name' => 'Gold Pass', 'amount' => 50]);
        $platinum = Plan::factory()->create(['name' => 'Platinum Pass', 'amount' => 500]);
        $starter = Plan::factory()->create(['name' => 'Starter Pass', 'amount' => 30]);
        $unpopular = Plan::factory()->create(['name' => 'Annual VIP', 'amount' => 999]);

        // Bronze: 6 active (Ongoing + Expiring)
        Subscription::factory()->count(5)->for($member)->for($bronze)->create([
            'start_date' => '2026-12-01',
            'end_date' => '2027-01-12',
            'status' => Status::Ongoing,
        ]);
        Subscription::factory()->for($member)->for($bronze)->create([
            'start_date' => '2026-12-15',
            'end_date' => '2026-12-16',
            'status' => Status::Expiring,
        ]);

        // Silver: 5 active
        Subscription::factory()->count(5)->for($member)->for($silver)->create([
            'start_date' => '2026-12-13',
            'end_date' => '2027-01-13',
            'status' => Status::Ongoing,
        ]);

        // Gold: 4 active
        Subscription::factory()->count(4)->for($member)->for($gold)->create([
            'start_date' => '2026-12-15',
            'end_date' => '2027-01-15',
            'status' => Status::Expiring,
        ]);

        // Platinum: 3 active
        Subscription::factory()->count(3)->for($member)->for($platinum)->create([
            'start_date' => '2026-12-16',
            'end_date' => '2027-01-16',
            'status' => Status::Ongoing,
        ]);

        // Starter: 2 active
        Subscription::factory()->count(2)->for($member)->for($starter)->create([
            'start_date' => '2026-12-11',
            'end_date' => '2027-01-11',
            'status' => Status::Ongoing,
        ]);

        // Annual VIP: 1 active + excluded statuses/dates (Upcoming, Expired, Renewed, ended yesterday, starts tomorrow)
        Subscription::factory()->for($member)->for($unpopular)->create([
            'start_date' => '2026-12-16',
            'end_date' => '2027-12-16',
            'status' => Status::Ongoing,
        ]);
        Subscription::factory()->for($member)->for($unpopular)->create([
            'start_date' => '2026-12-17',
            'end_date' => '2027-12-17',
            'status' => Status::Upcoming,
        ]);
        Subscription::factory()->for($member)->for($unpopular)->create([
            'start_date' => '2026-11-01',
            'end_date' => '2026-12-15',
            'status' => Status::Expired,
        ]);
        Subscription::factory()->for($member)->for($unpopular)->create([
            'start_date' => '2026-11-01',
            'end_date' => '2026-12-15',
            'status' => Status::Renewed,
        ]);
        Subscription::factory()->for($member)->for($unpopular)->create([
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-15',
            'status' => Status::Ongoing,
        ]);

        // Soft-deleted subscription should also be excluded
        $deleted = Subscription::factory()->for($member)->for($unpopular)->create([
            'start_date' => '2026-12-16',
            'end_date' => '2027-12-16',
            'status' => Status::Ongoing,
        ]);
        $deleted->delete();

        // Total active across all 6 plans = 6 + 5 + 4 + 3 + 2 + 1 = 21
        $component = Livewire::withoutLazyLoading()->test(TopMembershipPlansWidget::class);

        $component
            ->assertSee(__('app.widgets.popular_plans'))
            ->assertSee(__('app.widgets.active_subscriptions_summary', ['count' => 21]))
            ->assertSeeInOrder([
                'Bronze Pass',
                'Silver Pass',
                'Gold Pass',
                'Platinum Pass',
                'Starter Pass',
            ])
            ->assertDontSee('Annual VIP')
            ->assertSee(Helpers::formatCurrency(250))
            ->assertSee(Helpers::formatCurrency(100))
            ->assertSee(Helpers::formatCurrency(50))
            ->assertSee(Helpers::formatCurrency(500))
            ->assertSee(Helpers::formatCurrency(30))
            ->assertSee('bg-primary-600', false)
            ->assertSee('bg-gray-300', false)
            ->assertSee('padding-inline-end: min(max(0.25rem,', false)
            ->assertSee('28.6%')
            ->assertSee(__('app.ui.active_subscriptions_count', ['count' => 6]))
            ->assertSee(__('app.actions.view_plans'))
            ->assertSee(PlanResource::getUrl('index'));
    } finally {
        $this->travelBack();
        Helpers::setTestSettingsOverride(null);
    }
});

it('shows an empty state when no active subscriptions exist and renders on dashboard', function (): void {
    Livewire::withoutLazyLoading()->test(TopMembershipPlansWidget::class)
        ->assertSee(__('app.widgets.popular_plans'))
        ->assertSee(__('app.widgets.active_subscriptions_summary', ['count' => 0]))
        ->assertSee(__('app.widgets.no_active_subscriptions'));

    Livewire::withoutLazyLoading()->test(Dashboard::class)
        ->assertSeeLivewire(TopMembershipPlansWidget::class)
        ->assertSee(__('app.widgets.popular_plans'));
});
