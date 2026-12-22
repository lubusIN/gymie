<?php

use App\Contracts\SettingsRepository;
use App\Filament\Pages\WorkspaceSetup as SetupPage;
use App\Models\User;
use App\Services\JsonSettingsRepository;
use App\Services\WorkspaceSetup;
use App\Support\AppConfig;
use Filament\Auth\Pages\Login;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Livewire\Livewire;
use Nnjeim\World\WorldHelper;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->withoutVite();
    Filament::setCurrentPanel('admin');

    app()->instance(WorldHelper::class, new class extends WorldHelper
    {
        public function __call($function, array $args = []): object
        {
            return (object) [
                'success' => $function === 'currencies',
                'data' => collect([['code' => 'INR', 'name' => 'Indian Rupee']]),
            ];
        }
    });

    $this->settings = new class implements SettingsRepository
    {
        public array $settings = ['invoice' => ['prefix' => 'KEEP']];

        public bool $fail = false;

        public function get(): array
        {
            return $this->settings;
        }

        public function put(array $settings): void
        {
            if ($this->fail) {
                throw new RuntimeException('Storage unavailable');
            }

            $this->settings = $settings;
        }
    };
    app()->instance(SettingsRepository::class, $this->settings);
});

function makeWorkspaceAdministrator(): User
{
    return User::factory()->create()->assignRole(Role::findOrCreate('super_admin', 'web'));
}

function advanceSetup($page)
{
    return $page->call('callSchemaComponentMethod', 'form.workspace-setup', 'nextStep', ['currentStepIndex' => 0]);
}

it('opens setup after a first-time administrator signs in', function (): void {
    $this->artisan('gymie:prepare-workspace-setup')->assertSuccessful();
    $admin = makeWorkspaceAdministrator();

    $login = Livewire::test(Login::class)
        ->fillForm(['email' => $admin->email, 'password' => 'password'])
        ->call('authenticate');

    $login->assertHasNoErrors();
    $this->assertAuthenticatedAs($admin);
    $this->get(route('filament.admin.pages.dashboard'))->assertRedirect(SetupPage::getUrl());
    $this->get(SetupPage::getUrl())->assertOk()->assertSee('Welcome to Gymie')->assertDontSee('class="fi-topbar"', false);
});

it('leaves pre-existing workspaces on the dashboard and does not mark configured settings pending', function (): void {
    $this->settings->settings['general'] = ['gym_name' => 'Established Gym'];
    $this->actingAs(makeWorkspaceAdministrator());

    $this->artisan('gymie:prepare-workspace-setup')->assertSuccessful();

    $this->get(route('filament.admin.pages.dashboard'))->assertOk();
    $this->get(SetupPage::getUrl())->assertRedirect(route('filament.admin.pages.dashboard'));
    expect($this->settings->get())->not->toHaveKey('setup');
});

it('does not redirect or grant setup access to staff without settings permission', function (): void {
    app(WorkspaceSetup::class)->prepare();
    $this->actingAs(User::factory()->create());

    $this->get(route('filament.admin.pages.dashboard'))->assertOk();
    $this->get(SetupPage::getUrl())->assertForbidden();
});

it('allows an active user with the existing settings update permission to open setup', function (): void {
    app(WorkspaceSetup::class)->prepare();
    $permission = Permission::findOrCreate('Update:Settings', 'web');
    $this->actingAs(User::factory()->create()->givePermissionTo($permission));

    $this->get(SetupPage::getUrl())->assertOk()->assertSee('Welcome to Gymie');
});

it('validates the first step and refuses to finish it out of order', function (): void {
    app(WorkspaceSetup::class)->prepare();
    $this->actingAs(makeWorkspaceAdministrator());
    $page = Livewire::test(SetupPage::class);

    advanceSetup($page)->assertHasFormErrors(['general.gym_name' => 'required', 'general.gym_email' => 'required']);
    $page->call('finish')->assertHasErrors(['setup']);

    expect($this->settings->get()['setup'])->toBe(['status' => 'pending']);
});

it('resumes the saved business draft and completes regional settings without replacing unrelated data', function (): void {
    $this->settings->settings['general'] = ['gym_contact' => '5550123', 'country' => 'India', 'state' => 'Maharashtra'];
    app(WorkspaceSetup::class)->prepare();
    $admin = makeWorkspaceAdministrator();
    $this->actingAs($admin);

    advanceSetup(Livewire::test(SetupPage::class)
        ->set('data.general.gym_name', 'North Gym')
        ->set('data.general.gym_email', 'desk@example.test'))->assertHasNoErrors();

    expect($this->settings->get()['general'])->not->toHaveKey('gym_name');

    $page = Livewire::test(SetupPage::class)->assertSet('resume', true)
        ->assertSet('data.general.gym_name', 'North Gym');
    $page->set('data.general.country', null)->call('finish')->assertHasFormErrors(['general.country' => 'required']);
    $page->call('callSchemaComponentMethod', 'form.workspace-setup', 'previousStep', ['currentStepIndex' => 1])
        ->assertSet('data.general.gym_email', 'desk@example.test')
        ->set('data.general.country', 'India')
        ->set('data.general.timezone', 'Asia/Kolkata')
        ->set('data.general.locale', 'fr')
        ->call('finish')
        ->assertHasNoErrors()
        ->assertRedirect(route('filament.admin.pages.dashboard'));

    expect($this->settings->get()['setup'])->toBe(['status' => 'completed'])
        ->and($this->settings->get()['general'])->toMatchArray([
            'gym_name' => 'North Gym', 'gym_email' => 'desk@example.test', 'gym_contact' => '5550123',
            'country' => 'India', 'state' => 'Maharashtra', 'currency' => 'INR', 'locale' => 'fr',
        ])
        ->and($this->settings->get()['invoice'])->toBe(['prefix' => 'KEEP'])
        ->and(AppConfig::timezone())->toBe('Asia/Kolkata');

    auth()->logout();
    Livewire::test(Login::class)->fillForm(['email' => $admin->email, 'password' => 'password'])->call('authenticate')->assertHasNoErrors();
    $this->get(route('filament.admin.pages.dashboard'))->assertOk();
});

it('keeps setup pending when saving fails and rejects another tab completing a stale draft', function (): void {
    app(WorkspaceSetup::class)->prepare();
    $this->actingAs(makeWorkspaceAdministrator());
    advanceSetup(Livewire::test(SetupPage::class)
        ->set('data.general.gym_name', 'North Gym')
        ->set('data.general.gym_email', 'desk@example.test'))->assertHasNoErrors();

    $first = Livewire::test(SetupPage::class);
    $second = Livewire::test(SetupPage::class);
    $this->settings->fail = true;
    $first->set('data.general.country', 'India')->call('finish')->assertHasErrors(['setup']);
    expect($this->settings->get()['setup']['status'])->toBe('pending');

    $this->settings->fail = false;
    $first->call('finish')->assertHasNoErrors()->assertRedirect();
    $second->set('data.general.gym_name', 'Stale edit')->set('data.general.country', 'India')
        ->call('finish')->assertHasErrors(['setup']);
    expect($this->settings->get()['general']['gym_name'])->toBe('North Gym');
});

it('retains an optional uploaded logo when resuming and completing setup', function (): void {
    Storage::fake('public');
    app(WorkspaceSetup::class)->prepare();
    $this->actingAs(makeWorkspaceAdministrator());

    advanceSetup(Livewire::test(SetupPage::class)
        ->set('data.general.gym_name', 'North Gym')
        ->set('data.general.gym_email', 'desk@example.test')
        ->set('data.general.gym_logo', UploadedFile::fake()->create('logo.png', 100, 'image/png')))
        ->assertHasNoErrors();

    $logo = data_get($this->settings->get(), 'setup.draft.gym_logo');
    expect($logo)->toBeString();
    Storage::disk('public')->assertExists($logo);

    Livewire::test(SetupPage::class)
        ->assertSet('resume', true)
        ->set('data.general.country', 'India')
        ->call('finish')
        ->assertHasNoErrors()
        ->assertRedirect(route('filament.admin.pages.dashboard'));

    expect(data_get($this->settings->get(), 'general.gym_logo'))->toBe($logo);
});

it('refuses setup reset unless the runtime and configured environment are both local', function (string $runtime, string $configured): void {
    app()->instance('env', $runtime);
    config(['app.env' => $configured]);
    $this->settings->settings['setup'] = ['status' => 'completed'];

    $this->artisan('gymie:setup-reset')
        ->expectsOutputToContain('only available in the local environment')
        ->assertFailed();

    expect($this->settings->get()['setup'])->toBe(['status' => 'completed']);
})->with([
    ['production', 'production'],
    ['local', 'production'],
    ['staging', 'local'],
]);

it('leaves the saved setup draft intact when reset is declined', function (): void {
    app()->instance('env', 'local');
    config(['app.env' => 'local']);
    $draft = ['status' => 'pending', 'draft' => ['gym_name' => 'Draft Gym']];
    $this->settings->settings['setup'] = $draft;

    $this->artisan('gymie:setup-reset')
        ->expectsConfirmation('Reset the setup wizard and discard its draft? Saved settings and logos will be kept.', 'no')
        ->expectsOutputToContain('Setup was not changed.')
        ->assertSuccessful();

    expect($this->settings->get()['setup'])->toBe($draft);
});

it('reopens setup without changing saved settings, uploaded logos, or database records', function (): void {
    app()->instance('env', 'local');
    config(['app.env' => 'local']);
    Storage::fake('public');
    Storage::disk('public')->put('images/gym-logo.png', 'saved logo');
    $existing = [
        'general' => [
            'gym_name' => 'Established Gym', 'gym_email' => 'desk@example.test', 'gym_logo' => 'images/gym-logo.png',
            'country' => 'India', 'locale' => 'en', 'currency' => 'INR', 'timezone' => 'Asia/Kolkata',
        ],
        'invoice' => ['prefix' => 'KEEP'],
    ];
    $this->settings->settings = $existing + ['setup' => ['status' => 'completed']];
    $this->expectsDatabaseQueryCount(0);

    $this->artisan('gymie:setup-reset')
        ->expectsConfirmation('Reset the setup wizard and discard its draft? Saved settings and logos will be kept.', 'yes')
        ->expectsOutputToContain('Reopen the dashboard as an administrator')
        ->assertSuccessful();

    $settings = $this->settings->get();
    expect($settings['setup'])->toHaveKey('status', 'pending')->not->toHaveKey('draft');
    expect(Arr::except($settings, 'setup'))->toBe($existing);
    Storage::disk('public')->assertExists('images/gym-logo.png');
});

it('rejects stale wizard sessions after repeating setup reset with the same settings', function (): void {
    app()->instance('env', 'local');
    config(['app.env' => 'local']);
    $this->actingAs(makeWorkspaceAdministrator());
    app(WorkspaceSetup::class)->prepare();

    advanceSetup(Livewire::test(SetupPage::class)
        ->set('data.general.gym_name', 'North Gym')
        ->set('data.general.gym_email', 'desk@example.test'))->assertHasNoErrors();
    $stale = Livewire::test(SetupPage::class)->assertSet('resume', true);

    foreach (range(1, 2) as $attempt) {
        $this->artisan('gymie:setup-reset')
            ->expectsConfirmation('Reset the setup wizard and discard its draft? Saved settings and logos will be kept.', 'yes')
            ->assertSuccessful();

        $fresh = Livewire::test(SetupPage::class)->assertSet('resume', false);
        advanceSetup($fresh->set('data.general.gym_name', 'North Gym')
            ->set('data.general.gym_email', 'desk@example.test'))->assertHasNoErrors();
    }

    $stale->set('data.general.country', 'India')->call('finish')->assertHasErrors(['setup']);
    $fresh->set('data.general.country', 'India')->call('finish')->assertHasNoErrors()->assertRedirect();
    expect($this->settings->get()['general']['gym_name'])->toBe('North Gym');
});

it('does not reset setup while another operation holds the setup lock', function (): void {
    app()->instance('env', 'local');
    config(['app.env' => 'local']);
    $this->settings->settings['setup'] = ['status' => 'completed'];
    $lock = Cache::lock(JsonSettingsRepository::WRITE_LOCK_KEY, 30);
    expect($lock->get())->toBeTrue();
    Sleep::fake(syncWithCarbon: true);

    try {
        $this->artisan('gymie:setup-reset')
            ->expectsConfirmation('Reset the setup wizard and discard its draft? Saved settings and logos will be kept.', 'yes')
            ->expectsOutputToContain('Another setup change is in progress.')
            ->assertFailed();
    } finally {
        Sleep::fake(false);
        $lock->release();
    }

    expect($this->settings->get()['setup'])->toBe(['status' => 'completed']);
});
