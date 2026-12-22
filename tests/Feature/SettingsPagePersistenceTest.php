<?php

use App\Contracts\SettingsRepository;
use App\Filament\Pages\Settings;
use App\Helpers\Helpers;
use App\Mail\TestEmail;
use App\Models\User;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
});

it('targets the save action while the form processes files', function (): void {
    Livewire::test(Settings::class)
        ->assertSeeHtml('x-data="filamentFormButton"')
        ->assertSeeHtml('wire:target="save"');
});

it('reveals email delivery details when email communication is enabled', function (): void {
    Livewire::test(Settings::class)
        ->assertSchemaComponentHidden('email_delivery_settings')
        ->fillForm([
            'notifications.email.enabled' => true,
        ])
        ->assertSchemaComponentVisible('email_delivery_settings')
        ->assertSee(__('app.settings.fields.email_delivery_status'))
        ->assertSee(__('app.settings.fields.email_sender_address'))
        ->assertSee(__('app.settings.fields.email_reply_to_address'));
});

it('persists settings via the settings repository when saving', function (): void {
    $repository = new class implements SettingsRepository
    {
        /**
         * @var array<string, mixed>
         */
        public array $lastPut = [];

        public function get(): array
        {
            return [
                'general' => [],
                'invoice' => [],
                'member' => [],
                'charges' => [],
                'expenses' => [],
                'subscriptions' => [],
                'payments' => [],
                'notifications' => [
                    'email' => [],
                ],
            ];
        }

        public function put(array $settings): void
        {
            $this->lastPut = $settings;
        }
    };

    app()->instance(SettingsRepository::class, $repository);

    Livewire::test(Settings::class)
        ->fillForm([
            'general' => [
                'financial_year_start' => '2026-04-15',
                'financial_year_end' => null,
                'gym_logo' => ['images/logo.png'],
            ],
            'invoice' => [],
            'member' => [],
            'charges' => [
                'discounts' => [],
            ],
            'expenses' => [
                'categories' => [],
            ],
            'subscriptions' => [
                'expiring_days' => 7,
            ],
            'payments' => [],
            'notifications' => [
                'email' => [],
            ],
        ])
        ->call('save');

    expect($repository->lastPut)
        ->toHaveKey('general')
        ->and($repository->lastPut['general']['financial_year_start'])->toBe('2026-04-01')
        ->and($repository->lastPut['general']['financial_year_end'])->toBe('2027-03-31')
        ->and($repository->lastPut['general']['gym_logo'])->toBe('images/logo.png');
});

it('validates the Filament form before persisting settings', function (): void {
    $repository = new class implements SettingsRepository
    {
        /** @var array<string, mixed> */
        public array $lastPut = [];

        public function get(): array
        {
            return [
                'general' => [],
                'invoice' => [],
                'member' => [],
                'charges' => [],
                'expenses' => [],
                'subscriptions' => [],
                'payments' => [],
                'notifications' => ['email' => []],
            ];
        }

        public function put(array $settings): void
        {
            $this->lastPut = $settings;
        }
    };

    app()->instance(SettingsRepository::class, $repository);

    Livewire::test(Settings::class)
        ->fillForm([
            'subscriptions' => [
                'expiring_days' => null,
            ],
        ])
        ->call('save')
        ->assertHasFormErrors([
            'subscriptions.expiring_days' => 'required',
        ]);

    expect($repository->lastPut)->toBe([]);
});

it('shows saved settings when the page is mounted again', function (): void {
    $repository = new class implements SettingsRepository
    {
        /** @var array<string, mixed> */
        public array $settings = [
            'general' => [],
            'invoice' => [],
            'member' => [],
            'charges' => ['discounts' => []],
            'expenses' => ['categories' => []],
            'subscriptions' => ['expiring_days' => 7],
            'payments' => [],
            'notifications' => ['email' => []],
        ];

        public function get(): array
        {
            return $this->settings;
        }

        public function put(array $settings): void
        {
            $this->settings = $settings;
        }
    };

    app()->instance(SettingsRepository::class, $repository);

    Livewire::test(Settings::class)
        ->fillForm([
            'general.gym_name' => 'Reloaded Gym',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    Livewire::test(Settings::class)
        ->assertFormSet([
            'general.gym_name' => 'Reloaded Gym',
        ]);
});

it('stores and reloads the gym logo', function (): void {
    Storage::fake('public');

    $repository = new class implements SettingsRepository
    {
        /** @var array<string, mixed> */
        public array $settings = [
            'general' => [],
            'invoice' => [],
            'member' => [],
            'charges' => ['discounts' => []],
            'expenses' => ['categories' => []],
            'subscriptions' => ['expiring_days' => 7],
            'payments' => [],
            'notifications' => ['email' => []],
        ];

        public function get(): array
        {
            return $this->settings;
        }

        public function put(array $settings): void
        {
            $this->settings = $settings;
        }
    };

    app()->instance(SettingsRepository::class, $repository);

    $component = Livewire::test(Settings::class)
        ->set('data.general.gym_logo', UploadedFile::fake()->create('gym-logo.png', 100, 'image/png'));

    $component->call('save')
        ->assertHasNoFormErrors();

    $logoPath = data_get($repository->settings, 'general.gym_logo');

    expect($logoPath)->toBeString()
        ->and($component->get('data.general.gym_logo'))->toBeArray();
    Storage::disk('public')->assertExists($logoPath);

    $reloadedComponent = Livewire::test(Settings::class)
        ->assertFormSet([
            'general.gym_logo' => $logoPath,
        ]);

    expect($reloadedComponent->get('data.general.gym_logo'))->toBeArray();
});

it('sends a test email from settings using the gym identity', function (): void {
    config([
        'mail.default' => 'smtp',
        'mail.from.address' => 'notifications@gymie.test',
    ]);

    $repository = new class implements SettingsRepository
    {
        public function get(): array
        {
            return [
                'general' => [
                    'gym_name' => 'Demo Gym',
                    'gym_email' => 'gym@example.com',
                    'gym_contact' => '9999999999',
                ],
                'invoice' => [],
                'member' => [],
                'charges' => ['discounts' => []],
                'expenses' => ['categories' => []],
                'subscriptions' => ['expiring_days' => 7],
                'payments' => [],
                'notifications' => ['email' => ['enabled' => true]],
            ];
        }

        public function put(array $settings): void {}
    };

    app()->instance(SettingsRepository::class, $repository);
    Mail::fake();

    Livewire::test(Settings::class)
        ->callAction(
            TestAction::make('sendTestEmail')->schemaComponent('email_delivery_settings'),
            ['recipient' => 'owner@example.com'],
        )
        ->assertHasNoActionErrors()
        ->assertNotified();

    Mail::assertSent(TestEmail::class, function (TestEmail $mail): bool {
        return $mail->hasTo('owner@example.com')
            && $mail->hasFrom('notifications@gymie.test', 'Demo Gym')
            && $mail->hasReplyTo('gym@example.com', 'Demo Gym');
    });
});

it('organizes settings into four tabs, previews member and invoice numbers without allocating, and preserves all tab values on save', function (): void {
    $repository = new class implements SettingsRepository
    {
        /** @var array<string, mixed> */
        public array $settings = [
            'general' => [
                'gym_name' => 'Alpha Gym',
                'gym_email' => 'alpha@gymie.test',
                'locale' => 'fr',
                'financial_year_start' => '2026-04-01',
                'financial_year_end' => '2027-03-31',
            ],
            'invoice' => [
                'prefix' => 'INV',
                'last_number' => 41,
                'name_type' => 'gym_logo',
            ],
            'member' => [
                'prefix' => 'MEM',
                'last_number' => 9,
            ],
            'charges' => [
                'admission_fee' => 500,
                'taxes' => 18,
                'discounts' => ['10', '20'],
            ],
            'expenses' => [
                'categories' => ['Rent', 'Utilities'],
            ],
            'subscriptions' => [
                'expiring_days' => 14,
            ],
            'payments' => [],
            'notifications' => ['email' => ['enabled' => false]],
        ];

        public function get(): array
        {
            return $this->settings;
        }

        public function put(array $settings): void
        {
            $this->settings = $settings;
        }
    };

    app()->instance(SettingsRepository::class, $repository);

    Livewire::test(Settings::class)
        ->assertSee(__('app.settings.tabs.general'))
        ->assertSee(__('app.settings.tabs.memberships'))
        ->assertSee(__('app.settings.tabs.billing'))
        ->assertSee(__('app.settings.tabs.communication'))
        ->assertDontSee(__('app.settings.tabs.gym_info'))
        ->assertDontSee(__('app.setup.language'))
        ->assertDontSee(__('app.settings.hints.gym_profile'))
        ->assertSee('Next member code preview: MEM-10')
        ->assertSee('Next invoice number preview: INV-42')
        ->assertSeeHtml('wire:dirty')
        ->fillForm([
            'member.prefix' => 'GYM',
            'member.last_number' => 99,
            'invoice.prefix' => 'BILL',
            'invoice.last_number' => 199,
        ])
        ->assertSee('Next member code preview: GYM-100')
        ->assertSee('Next invoice number preview: BILL-200')
        ->assertSet('data.charges.admission_fee', 500)
        ->assertSet('data.subscriptions.expiring_days', 14);

    // Previewing must not mutate the persisted repository sequences.
    expect($repository->settings['member']['last_number'])->toBe(9)
        ->and($repository->settings['invoice']['last_number'])->toBe(41);

    Livewire::test(Settings::class)
        ->fillForm([
            'general.gym_name' => 'Alpha Gym Updated',
            'subscriptions.expiring_days' => 10,
            'invoice.name_type' => 'gym_name',
        ])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified();

    expect($repository->settings['general']['gym_name'])->toBe('Alpha Gym Updated')
        ->and($repository->settings['general']['locale'])->toBe('fr')
        ->and($repository->settings['subscriptions']['expiring_days'])->toEqual(10)
        ->and($repository->settings['invoice']['name_type'])->toBe('gym_name')
        ->and($repository->settings['charges']['taxes'])->toEqual(18)
        ->and($repository->settings['expenses']['categories'])->toBe('Rent,Utilities');
});

it('forbids unauthorized staff from accessing or mutating settings', function (): void {
    $staff = User::factory()->create();
    $this->actingAs($staff);

    expect(Settings::canAccess())->toBeFalse()
        ->and(Settings::canUpdate())->toBeFalse();

    $this->get(Settings::getUrl())->assertForbidden();

    Livewire::test(Settings::class)->assertForbidden();
});

it('enforces read-only access for users with View:Settings only and blocks direct mutations', function (): void {
    Mail::fake();
    $viewPermission = Permission::findOrCreate('View:Settings', 'web');
    $viewer = User::factory()->create()->givePermissionTo($viewPermission);
    $this->actingAs($viewer);

    expect(Settings::canAccess())->toBeTrue()
        ->and(Settings::canUpdate())->toBeFalse();

    $this->get(Settings::getUrl())
        ->assertOk()
        ->assertDontSee(__('app.settings.actions.save_settings'));

    Helpers::setTestSettingsOverride([
        'general' => ['gym_name' => 'Demo Gym', 'gym_email' => 'gym@example.com'],
        'notifications' => ['email' => ['enabled' => true]],
    ]);

    try {
        Livewire::test(Settings::class)
            ->assertOk()
            ->assertFormComponentExists('general.gym_name', fn ($field): bool => $field->isDisabled())
            ->assertDontSee(__('app.settings.actions.save_settings'))
            ->assertDontSee(__('app.settings.actions.send_test_email'));

        Livewire::test(Settings::class)
            ->call('save')
            ->assertForbidden();

        Livewire::test(Settings::class)
            ->call('mountAction', 'sendTestEmail', [], [
                'schemaComponent' => 'form.email_delivery_settings',
            ])
            ->assertSet('mountedActions', []);
    } finally {
        Helpers::setTestSettingsOverride(null);
    }

    Mail::assertNothingSent();
});

it('allows authorized administrators with View:Settings and Update:Settings to save and send test emails', function (): void {
    Mail::fake();
    config([
        'mail.default' => 'smtp',
        'mail.from.address' => 'notifications@gymie.test',
    ]);

    $viewPermission = Permission::findOrCreate('View:Settings', 'web');
    $updatePermission = Permission::findOrCreate('Update:Settings', 'web');
    $admin = User::factory()->create()->givePermissionTo([$viewPermission, $updatePermission]);
    $this->actingAs($admin);

    expect(Settings::canAccess())->toBeTrue()
        ->and(Settings::canUpdate())->toBeTrue();

    Livewire::test(Settings::class)
        ->assertOk()
        ->assertSee(__('app.settings.actions.save_settings'))
        ->fillForm(['general.gym_name' => 'Authorized Gym'])
        ->call('save')
        ->assertHasNoFormErrors()
        ->assertNotified();

    expect(app(SettingsRepository::class)->get()['general']['gym_name'])->toBe('Authorized Gym');
});

it('enforces permission revocation on an already-open settings page', function (): void {
    Mail::fake();
    $viewPermission = Permission::findOrCreate('View:Settings', 'web');
    $updatePermission = Permission::findOrCreate('Update:Settings', 'web');
    $admin = User::factory()->create()->givePermissionTo([$viewPermission, $updatePermission]);
    $this->actingAs($admin);

    Helpers::setTestSettingsOverride([
        'general' => ['gym_name' => 'Demo Gym', 'gym_email' => 'gym@example.com'],
        'notifications' => ['email' => ['enabled' => true]],
    ]);

    try {
        $saveComponent = Livewire::test(Settings::class)->assertOk();

        // Revoke Update:Settings while the page is open.
        $admin->revokePermissionTo($updatePermission);
        $admin->unsetRelation('permissions');

        $saveComponent->call('save')->assertForbidden();

        $actionComponent = Livewire::test(Settings::class)->assertOk();
        $actionComponent->call('mountAction', 'sendTestEmail', [], [
            'schemaComponent' => 'form.email_delivery_settings',
        ])->assertSet('mountedActions', []);

        // Revoke View:Settings while the page is open.
        $viewComponent = Livewire::test(Settings::class)->assertOk();
        $admin->revokePermissionTo($viewPermission);
        $admin->unsetRelation('permissions');

        $viewComponent->call('$refresh')->assertForbidden();
    } finally {
        Helpers::setTestSettingsOverride(null);
    }
    Mail::assertNothingSent();
});
