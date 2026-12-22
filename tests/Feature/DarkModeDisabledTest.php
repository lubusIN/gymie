<?php

use App\Filament\Pages\Dashboard;
use App\Helpers\Helpers;
use App\Models\User;
use Filament\Enums\ThemeMode;
use Filament\Facades\Filament;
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

it('disables dark mode on the admin panel and forces light mode in the rendered shell', function (): void {
    $panel = Filament::getPanel('admin');

    expect($panel->hasDarkMode())->toBeFalse()
        ->and($panel->getDefaultThemeMode())->toBe(ThemeMode::Light);

    $response = $this->get(Dashboard::getUrl());

    $response->assertOk()
        ->assertSee("localStorage.setItem('filament:theme:mode', 'light')", false)
        ->assertDontSee('fi-theme-switcher', false);
});
