<?php

use App\Contracts\SettingsRepository;
use App\Helpers\Helpers;
use App\Models\User;
use App\Services\JsonSettingsRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate('View:Settings', 'web');
    Permission::findOrCreate('Update:Settings', 'web');

    $user = User::factory()->create();
    $user->givePermissionTo(['View:Settings', 'Update:Settings']);
    Sanctum::actingAs($user);

    $repository = app(SettingsRepository::class);
    if ($repository instanceof JsonSettingsRepository) {
        $repository->setTestOverride([
            'general' => [
                'gym_name' => 'Initial Gym',
                'gym_email' => 'initial@gymie.test',
                'currency' => 'INR',
                'timezone' => 'UTC',
                'locale' => 'en',
                'financial_year_start' => '2026-04-01',
                'financial_year_end' => '2027-03-31',
            ],
            'member' => [
                'prefix' => 'MEM',
                'last_number' => 10,
            ],
            'invoice' => [
                'prefix' => 'INV',
                'last_number' => 20,
                'name_type' => 'gym_name',
            ],
            'charges' => [
                'admission_fee' => 500,
                'taxes' => 18,
                'discounts' => [5, 10, 15],
            ],
            'expenses' => [
                'categories' => ['Rent', 'Utilities', 'Equipment'],
            ],
            'subscriptions' => [
                'expiring_days' => 7,
            ],
            'payments' => [
                'provider' => 'stripe',
            ],
            'notifications' => [
                'email' => [
                    'enabled' => false,
                ],
            ],
            'setup' => [
                'status' => 'completed',
            ],
        ]);
    }
});

afterEach(function (): void {
    Helpers::setTestSettingsOverride(null);
});

it('reads and updates valid settings via the API while preserving omitted keys', function (): void {
    $this->getJson('/api/v1/settings')
        ->assertSuccessful()
        ->assertJsonStructure(['data']);

    $response = $this->putJson('/api/v1/settings', [
        'general' => [
            'gym_name' => 'Demo Gym',
            'currency' => 'USD',
            'timezone' => 'Asia/Kolkata',
            'locale' => 'fr',
            'gym_email' => 'hello@demogym.test',
        ],
        'member' => [
            'prefix' => 'GYM',
            'last_number' => 25,
        ],
        'invoice' => [
            'prefix' => 'BILL',
            'last_number' => 40,
            'name_type' => 'gym_logo',
        ],
        'subscriptions' => [
            'expiring_days' => 14,
        ],
        'charges' => [
            'admission_fee' => 250,
            'taxes' => 12.5,
        ],
        'notifications' => [
            'email' => [
                'enabled' => true,
            ],
        ],
    ])->assertSuccessful();

    expect($response->json('data.general.gym_name'))->toBe('Demo Gym')
        ->and($response->json('data.general.gym_email'))->toBe('hello@demogym.test')
        ->and($response->json('data.general.currency'))->toBe('USD')
        ->and($response->json('data.general.timezone'))->toBe('Asia/Kolkata')
        ->and($response->json('data.general.locale'))->toBe('fr')
        ->and($response->json('data.general.financial_year_start'))->toBe('2026-04-01')
        ->and($response->json('data.member.last_number'))->toBe(25)
        ->and($response->json('data.invoice.name_type'))->toBe('gym_logo')
        ->and($response->json('data.subscriptions.expiring_days'))->toBe(14)
        ->and($response->json('data.charges.taxes'))->toBe(12.5)
        ->and($response->json('data.charges.discounts'))->toBe([5, 10, 15])
        ->and($response->json('data.notifications.email.enabled'))->toBeTrue()
        ->and($response->json('data.setup.status'))->toBe('completed');
});

it('replaces list settings wholesale and allows intentionally clearing lists', function (): void {
    $replaced = $this->putJson('/api/v1/settings', [
        'charges' => [
            'discounts' => [20],
        ],
        'expenses' => [
            'categories' => ['Maintenance'],
        ],
    ])->assertSuccessful();

    expect($replaced->json('data.charges.discounts'))->toBe([20])
        ->and($replaced->json('data.expenses.categories'))->toBe(['Maintenance'])
        ->and($replaced->json('data.charges.taxes'))->toBe(18);

    $cleared = $this->putJson('/api/v1/settings', [
        'charges' => [
            'discounts' => [],
        ],
        'expenses' => [
            'categories' => [],
        ],
    ])->assertSuccessful();

    expect($cleared->json('data.charges.discounts'))->toBe([])
        ->and($cleared->json('data.expenses.categories'))->toBe([]);
});

it('rejects invalid settings values and leaves stored settings unchanged', function (array $payload, string $expectedErrorKey): void {
    $before = app(SettingsRepository::class)->fresh();

    $this->putJson('/api/v1/settings', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$expectedErrorKey]);

    expect(app(SettingsRepository::class)->fresh())->toBe($before);
})->with([
    'invalid currency' => [['general' => ['currency' => 'INVALID']], 'general.currency'],
    'invalid timezone' => [['general' => ['timezone' => 'Mars/Olympus']], 'general.timezone'],
    'unsupported locale' => [['general' => ['locale' => 'zz']], 'general.locale'],
    'invalid email' => [['general' => ['gym_email' => 'not-an-email']], 'general.gym_email'],
    'negative expiring days' => [['subscriptions' => ['expiring_days' => 0]], 'subscriptions.expiring_days'],
    'taxes above 100' => [['charges' => ['taxes' => 101]], 'charges.taxes'],
    'negative taxes' => [['charges' => ['taxes' => -1]], 'charges.taxes'],
    'discount above 100' => [['charges' => ['discounts' => [10, 120]]], 'charges.discounts.1'],
    'negative discount' => [['charges' => ['discounts' => [-5]]], 'charges.discounts.0'],
    'non-numeric discount' => [['charges' => ['discounts' => ['VIP']]], 'charges.discounts.0'],
    'invalid invoice name type' => [['invoice' => ['name_type' => 'custom_banner']], 'invoice.name_type'],
    'negative last number' => [['member' => ['last_number' => -1]], 'member.last_number'],
]);

it('rejects unsupported nested keys and protected internal or deployment keys without mutating settings', function (array $payload, string $expectedErrorKey): void {
    $before = app(SettingsRepository::class)->fresh();

    $this->putJson('/api/v1/settings', $payload)
        ->assertUnprocessable()
        ->assertJsonValidationErrors([$expectedErrorKey]);

    expect(app(SettingsRepository::class)->fresh())->toBe($before);
})->with([
    'internal setup state' => [['setup' => ['status' => 'pending']], 'setup'],
    'deployment config key' => [['app' => ['debug' => true]], 'app'],
    'unsupported general key' => [['general' => ['unknown_flag' => true]], 'general.unknown_flag'],
    'unsupported notifications channel' => [['notifications' => ['sms' => ['enabled' => true]]], 'notifications.sms'],
    'unsupported notifications email key' => [['notifications' => ['email' => ['from' => 'spoof@example.com']]], 'notifications.email.from'],
]);
