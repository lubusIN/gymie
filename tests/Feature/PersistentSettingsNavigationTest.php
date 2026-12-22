<?php

use App\Filament\Pages\Dashboard;
use App\Filament\Pages\Settings;
use App\Helpers\Helpers;
use App\Models\User;
use BezhanSalleh\FilamentShield\Resources\Roles\RoleResource;
use Filament\Facades\Filament;
use Filament\Navigation\NavigationGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['gym_name' => 'Gymie', 'gym_email' => 'hello@gymie.test', 'currency' => 'INR', 'timezone' => 'UTC'],
        'charges' => ['taxes' => 0, 'discounts' => []],
        'subscriptions' => ['expiring_days' => 7],
        'payments' => ['provider' => 'stripe'],
        'notifications' => ['email' => []],
    ]);

    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');
});

afterEach(function (): void {
    Helpers::setTestSettingsOverride(null);
});

it('moves settings out of administration navigation into the persistent sidebar footer with active state', function (): void {
    $dashboardResponse = $this->get(Dashboard::getUrl());
    $dashboardResponse->assertOk();

    $groups = collect(Filament::getNavigation())
        ->filter(fn (mixed $item): bool => $item instanceof NavigationGroup)
        ->keyBy(fn (NavigationGroup $group): string => (string) $group->getLabel());

    $adminGroup = $groups->get(__('app.navigation.groups.administration'));
    expect($adminGroup)->not->toBeNull();

    $adminLabels = collect($adminGroup->getItems())
        ->map(fn ($item): string => (string) $item->getLabel())
        ->all();

    expect($adminLabels)->toBe([
        __('app.resources.users.plural'),
        __('app.resources.staff_leaves.plural'),
        RoleResource::getNavigationLabel(),
    ])->not->toContain(__('app.settings.title'));

    $dashboardHtml = $dashboardResponse->getContent();
    $navEndPos = strpos($dashboardHtml, '</nav>');
    $footerPos = strpos($dashboardHtml, 'data-settings-sidebar-footer');

    expect($navEndPos)->not->toBeFalse()
        ->and($footerPos)->not->toBeFalse()
        ->and($footerPos)->toBeGreaterThan($navEndPos)
        ->and($dashboardHtml)->toContain('fi-sidebar-footer');

    $settingsResponse = $this->get(Settings::getUrl());
    $settingsResponse->assertOk();

    $settingsHtml = $settingsResponse->getContent();
    $footerSnippet = substr($settingsHtml, (int) strpos($settingsHtml, 'data-settings-sidebar-footer'));

    expect($footerSnippet)
        ->toContain('fi-active')
        ->toContain('aria-current="page"')
        ->toContain(__('app.settings.title'));
});

it('hides settings sidebar footer and forbids access when settings is inaccessible', function (): void {
    $viewerRole = Role::findOrCreate('staff_viewer', 'web');
    $viewerRole->syncPermissions([]);

    $user = User::factory()->create()->assignRole($viewerRole);
    $this->actingAs($user);

    expect(Settings::canAccess())->toBeFalse();

    $this->get(Dashboard::getUrl())
        ->assertOk()
        ->assertDontSee('data-settings-sidebar-footer');

    $this->get(Settings::getUrl())
        ->assertForbidden();
});
