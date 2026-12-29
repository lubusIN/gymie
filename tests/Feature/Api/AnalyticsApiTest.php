<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

it('returns analytics payloads', function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $user = User::factory()->create();
    foreach (['ViewAny:Analytics', 'ViewAny:Invoice', 'ViewAny:Expense', 'ViewAny:Member', 'ViewAny:Subscription'] as $permission) {
        $user->givePermissionTo(Permission::findOrCreate($permission, 'web'));
    }
    Sanctum::actingAs($user);

    $this->getJson('/api/v1/analytics/financial')
        ->assertSuccessful()
        ->assertJsonStructure([
            'data' => [
                'range' => ['start', 'end'],
                'metrics' => ['net_revenue', 'collected', 'refunds', 'discounts', 'outstanding', 'expenses', 'profit'],
            ],
        ]);

    $this->getJson('/api/v1/analytics/membership')
        ->assertSuccessful()
        ->assertJsonStructure([
            'data' => [
                'range' => ['start', 'end'],
                'metrics' => ['active_members', 'new_signups', 'renewals', 'expired_not_renewed'],
            ],
        ]);

    $this->getJson('/api/v1/analytics/cashflow-trend')
        ->assertSuccessful()
        ->assertJsonStructure([
            'data' => [
                'grouping',
                'labels',
                'series' => ['collected', 'expenses'],
            ],
        ]);
});

it('does not expose financial analytics through the analytics permission alone', function (string $endpoint): void {
    $user = User::factory()->create()->givePermissionTo(Permission::findOrCreate('ViewAny:Analytics', 'web'));
    Sanctum::actingAs($user);

    $this->getJson("/api/v1/analytics/{$endpoint}")->assertForbidden();
})->with(['financial', 'membership', 'cashflow-trend', 'expense-categories', 'top-plans', 'recent-transactions']);

it('requires both member and subscription view permissions for membership analytics', function (string $grantedPermission): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    $user = User::factory()->create();
    $user->givePermissionTo(Permission::findOrCreate('ViewAny:Analytics', 'web'));
    $user->givePermissionTo(Permission::findOrCreate($grantedPermission, 'web'));
    Sanctum::actingAs($user);

    $this->getJson('/api/v1/analytics/membership')->assertForbidden();
})->with(['ViewAny:Member', 'ViewAny:Subscription']);
