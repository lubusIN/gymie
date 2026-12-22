<?php

use App\Contracts\SequenceRepository;
use App\Contracts\SettingsRepository;
use App\Enums\Status;
use App\Filament\Livewire\LocaleSwitcher;
use App\Filament\Pages\Settings;
use App\Filament\Resources\Members\Pages\CreateMember;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\User;
use App\Services\JsonSettingsRepository;
use App\Services\SettingsUpdater;
use App\Support\Filament\DiscountSelect;
use App\Support\Filament\ExpenseCategorySelect;
use Filament\Actions\Testing\TestAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));

    $repository = app(SettingsRepository::class);
    if ($repository instanceof JsonSettingsRepository) {
        $repository->setTestOverride([
            'general' => [
                'gym_name' => 'Gymie Test',
                'gym_email' => 'hello@gymie.test',
                'financial_year_start' => now()->startOfYear()->toDateString(),
                'financial_year_end' => now()->endOfYear()->toDateString(),
                'date_format' => 'd M Y',
                'timezone' => 'UTC',
                'locale' => 'en',
            ],
            'member' => [
                'prefix' => 'MEM',
                'last_number' => 10,
                'auto_generate' => true,
            ],
            'invoice' => [
                'prefix' => 'INV',
                'last_number' => 20,
                'name_type' => 'gym_name',
            ],
            'charges' => [
                'taxes' => 0,
            ],
            'subscriptions' => [
                'expiring_days' => 7,
            ],
            'expenses' => [],
            'payments' => [],
            'notifications' => [
                'email' => ['enabled' => false],
            ],
        ]);
    }
});

afterEach(function (): void {
    $repository = app(SettingsRepository::class);
    if ($repository instanceof JsonSettingsRepository) {
        $repository->setTestOverride(null);
        $repository->setTestFilePath(null);
    }
});

it('does not consume member or invoice numbers when opening, cancelling, or failing validation on forms', function (): void {
    $settings = app(SettingsRepository::class);
    $member = Member::factory()->create(['code' => 'MEM-10']);
    $service = Service::factory()->create();
    $plan = Plan::factory()->create([
        'service_id' => $service->id,
        'days' => 30,
        'amount' => 1000,
    ]);

    // 1. Opening Member creation form only previews MEM-11 without mutating last_number.
    $memberForm = Livewire::test(CreateMember::class)
        ->assertSet('data.code', 'MEM-11');

    expect(data_get($settings->fresh(), 'member.last_number'))->toBe(10);

    // Validation failure on Member creation does not consume MEM-11.
    $memberForm
        ->fillForm([
            'name' => '',
            'email' => '',
        ])
        ->call('create')
        ->assertHasFormErrors(['name', 'email']);

    expect(data_get($settings->fresh(), 'member.last_number'))->toBe(10);

    // 2. Opening Subscriptions modal and failing validation does not consume INV-21.
    $existingSubscription = Subscription::factory()->create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
        'start_date' => now()->subDays(40)->toDateString(),
        'end_date' => now()->subDays(10)->toDateString(),
        'status' => Status::Expired->value,
    ]);

    $subscriptionModal = Livewire::test(ListSubscriptions::class)
        ->mountAction('create');

    $invoiceKey = array_key_first($subscriptionModal->get('mountedActions.0.data.invoices'));
    expect($subscriptionModal->get("mountedActions.0.data.invoices.{$invoiceKey}.number"))->toBe('INV-21');

    $subscriptionModal
        ->callMountedAction()
        ->assertHasFormErrors(['member_id', 'plan_id']);

    expect(data_get($settings->fresh(), 'invoice.last_number'))->toBe(20);

    // 3. Opening Renewal modal on an expired subscription does not consume INV-21.
    Livewire::test(ListSubscriptions::class)
        ->mountAction(TestAction::make('renew')->table($existingSubscription))
        ->assertActionDataSet(['invoice_number' => 'INV-21'])
        ->unmountAction();

    expect(data_get($settings->fresh(), 'invoice.last_number'))->toBe(20);
});

it('allocates actual sequential numbers during persistence even when two forms previewed the same number', function (): void {
    $service = Service::factory()->create();
    $plan = Plan::factory()->create([
        'service_id' => $service->id,
        'days' => 30,
        'amount' => 1000,
    ]);

    $memberA = Livewire::test(CreateMember::class)
        ->assertSet('data.code', 'MEM-11');
    $memberB = Livewire::test(CreateMember::class)
        ->assertSet('data.code', 'MEM-11');

    $subKeyA = array_key_first($memberA->get('data.subscriptions'));
    $invKeyA = array_key_first($memberA->get("data.subscriptions.{$subKeyA}.invoices"));

    $memberA
        ->fillForm([
            'name' => 'First Member',
            'email' => 'first@example.com',
            'contact' => '1234567890',
            'dob' => '1995-01-01',
            'address' => '123 Main St',
            'country' => 'India',
            'pincode' => '400001',
            "subscriptions.{$subKeyA}.plan_id" => $plan->id,
            "subscriptions.{$subKeyA}.start_date" => now()->toDateString(),
            "subscriptions.{$subKeyA}.end_date" => now()->addDays(30)->toDateString(),
            "subscriptions.{$subKeyA}.invoices.{$invKeyA}.due_date" => now()->addDays(7)->toDateString(),
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $subKeyB = array_key_first($memberB->get('data.subscriptions'));
    $invKeyB = array_key_first($memberB->get("data.subscriptions.{$subKeyB}.invoices"));

    $memberB
        ->fillForm([
            'name' => 'Second Member',
            'email' => 'second@example.com',
            'contact' => '0987654321',
            'dob' => '1996-02-02',
            'address' => '456 Side St',
            'country' => 'India',
            'pincode' => '400002',
            "subscriptions.{$subKeyB}.plan_id" => $plan->id,
            "subscriptions.{$subKeyB}.start_date" => now()->toDateString(),
            "subscriptions.{$subKeyB}.end_date" => now()->addDays(30)->toDateString(),
            "subscriptions.{$subKeyB}.invoices.{$invKeyB}.due_date" => now()->addDays(7)->toDateString(),
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(Member::query()->where('email', 'first@example.com')->value('code'))->toBe('MEM-11')
        ->and(Member::query()->where('email', 'second@example.com')->value('code'))->toBe('MEM-12')
        ->and(data_get(app(SettingsRepository::class)->fresh(), 'member.last_number'))->toBe(12)
        ->and(Invoice::query()->count())->toBe(2)
        ->and(Invoice::query()->pluck('number')->all())->toEqualCanonicalizing(['INV-21', 'INV-22']);
});

it('prevents stale settings submissions from overwriting updated member and invoice counters while allowing explicit counter edits', function (): void {
    $settingsPage = Livewire::test(Settings::class);

    // Meanwhile, a member and an invoice are created, advancing counters to 11 and 21.
    app(SequenceRepository::class)->generate('member', Member::class, null, 'code');
    app(SequenceRepository::class)->generate('invoice', Invoice::class, now()->toDateString());

    // Admin updates gym name without touching member/invoice last_number.
    $settingsPage
        ->fillForm([
            'general.gym_name' => 'Updated Gym Name',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $fresh = app(SettingsRepository::class)->fresh();

    expect(data_get($fresh, 'general.gym_name'))->toBe('Updated Gym Name')
        ->and((int) data_get($fresh, 'member.last_number'))->toBe(11)
        ->and((int) data_get($fresh, 'invoice.last_number'))->toBe(21);

    // Explicit counter change by admin is respected.
    $settingsPage
        ->fillForm([
            'invoice.last_number' => 500,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect((int) data_get(app(SettingsRepository::class)->fresh(), 'invoice.last_number'))->toBe(500);
});

it('preserves unrelated settings across JSON writers', function (): void {
    $repository = app(SettingsRepository::class);
    $initial = $repository->fresh();
    $initial['setup'] = ['status' => 'completed'];
    $repository->put($initial);

    $settingsPage = Livewire::test(Settings::class);

    // Concurrent locale switch updates general.locale to fr.
    config()->set('app.supported_locales', ['en', 'fr']);
    Livewire::test(LocaleSwitcher::class)->call('setLocale', 'fr');

    // Admin saves Settings form (which does not include general.locale or setup).
    $settingsPage
        ->fillForm([
            'general.gym_name' => 'Concurrent Safe Gym',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $fresh = $repository->fresh();

    expect(data_get($fresh, 'general.gym_name'))->toBe('Concurrent Safe Gym')
        ->and(data_get($fresh, 'general.locale'))->toBe('fr')
        ->and(data_get($fresh, 'setup.status'))->toBe('completed');

    // Subsequent API update preserves Settings form changes while updating subscriptions.
    $this->putJson('/api/v1/settings', [
        'subscriptions' => [
            'expiring_days' => 14,
        ],
    ])->assertOk();

    $afterApi = $repository->fresh();

    expect(data_get($afterApi, 'general.gym_name'))->toBe('Concurrent Safe Gym')
        ->and(data_get($afterApi, 'general.locale'))->toBe('fr')
        ->and(data_get($afterApi, 'setup.status'))->toBe('completed')
        ->and(data_get($afterApi, 'subscriptions.expiring_days'))->toBe(14);
});

it('flushes singleton settings cache before queued jobs run', function (): void {
    $repository = app(SettingsRepository::class);
    expect($repository)->toBeInstanceOf(JsonSettingsRepository::class);

    // Prime singleton cache inside the long-running worker process.
    expect(data_get($repository->get(), 'general.gym_name'))->toBe('Gymie Test');

    // Simulate another process updating persisted settings without touching this worker's instance cache.
    $updated = $repository->get();
    data_set($updated, 'general.gym_name', 'Updated From Web Process');
    $reflection = new ReflectionProperty(JsonSettingsRepository::class, 'testOverride');
    $reflection->setValue(null, $updated);

    // Before Queue::before runs, the singleton still holds stale cached settings.
    expect(data_get($repository->get(), 'general.gym_name'))->toBe('Gymie Test');

    // Dispatch a queued job (sync driver triggers Queue::before).
    $seenGymName = null;
    Queue::before(function () use (&$seenGymName, $repository): void {
        $seenGymName = data_get($repository->get(), 'general.gym_name');
    });

    dispatch(function (): void {});

    expect($seenGymName)->toBe('Updated From Web Process');
});

it('serializes concurrent number generation and settings updates across parallel processes on MySQL', function (): void {
    if (
        getenv('GYMIE_INTEGRITY_MYSQL') !== '1'
        || DB::getDefaultConnection() !== 'mysql'
        || ! str_starts_with((string) config('database.connections.mysql.database'), 'gymie_integrity')
        || ! function_exists('pcntl_fork')
    ) {
        $this->markTestSkipped('Run only against a migrated disposable MySQL database with pcntl.');
    }

    $tempFile = tempnam(sys_get_temp_dir(), 'gymie-settings-');
    expect($tempFile)->not->toBeFalse();

    $lockCacheDir = sys_get_temp_dir().'/gymie-lock-'.uniqid();
    mkdir($lockCacheDir, 0777, true);
    config()->set('cache.default', 'file');
    config()->set('cache.stores.file.path', $lockCacheDir);
    config()->set('cache.stores.file.lock_path', $lockCacheDir);

    $repository = app(JsonSettingsRepository::class);
    $repository->setTestOverride(null);
    $repository->setTestFilePath($tempFile);
    $repository->put([
        'general' => [
            'gym_name' => 'Initial Gym',
            'financial_year_start' => now()->startOfYear()->toDateString(),
            'financial_year_end' => now()->endOfYear()->toDateString(),
            'timezone' => 'UTC',
            'locale' => 'en',
        ],
        'member' => ['prefix' => 'MEM', 'last_number' => 100],
        'invoice' => ['prefix' => 'INV', 'last_number' => 200],
        'charges' => [],
        'expenses' => [],
        'subscriptions' => [],
        'payments' => [],
        'notifications' => ['email' => []],
    ]);

    DB::disconnect();

    $workerCount = 4;
    $workers = [];
    $resultsFile = tempnam(sys_get_temp_dir(), 'gymie-seq-results-');

    try {
        for ($i = 0; $i < $workerCount; $i++) {
            [$parent, $child] = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
            $pid = pcntl_fork();

            if ($pid === 0) {
                fclose($parent);
                if (fread($child, 1) !== '1') {
                    exit(3);
                }
                fclose($child);

                try {
                    if ($i === $workerCount - 1) {
                        app(JsonSettingsRepository::class)->update(function (array $fresh): array {
                            data_set($fresh, 'general.gym_name', 'Parallel Updated Gym');

                            return $fresh;
                        });
                    } else {
                        $generated = app(SequenceRepository::class)->generate('invoice', Invoice::class, now()->toDateString());
                        file_put_contents($resultsFile, $generated.PHP_EOL, FILE_APPEND | LOCK_EX);
                    }
                    exit(0);
                } catch (Throwable) {
                    exit(1);
                }
            }

            expect($pid)->toBeGreaterThan(0);
            fclose($child);
            $workers[$pid] = $parent;
        }

        foreach ($workers as $socket) {
            fwrite($socket, '1');
            fclose($socket);
        }

        foreach (array_keys($workers) as $pid) {
            pcntl_waitpid($pid, $status);
            expect(pcntl_wexitstatus($status))->toBe(0);
        }

        $generatedNumbers = array_values(array_filter(explode(PHP_EOL, (string) file_get_contents($resultsFile))));
        sort($generatedNumbers);

        $finalSettings = $repository->fresh();

        expect($generatedNumbers)->toHaveCount(3)
            ->and(array_unique($generatedNumbers))->toHaveCount(3)
            ->and($generatedNumbers)->toBe(['INV-201', 'INV-202', 'INV-203'])
            ->and((int) data_get($finalSettings, 'invoice.last_number'))->toBe(203)
            ->and(data_get($finalSettings, 'general.gym_name'))->toBe('Parallel Updated Gym');
    } finally {
        $repository->setTestFilePath(null);
        @unlink($tempFile);
        @unlink($resultsFile);
        File::deleteDirectory($lockCacheDir);
    }
});

it('validates percentage bounds on taxes and discounts in the Settings form', function (): void {
    Livewire::test(Settings::class)
        ->fillForm([
            'charges.taxes' => 105,
            'charges.discounts' => ['150'],
        ])
        ->call('save')
        ->assertHasFormErrors([
            'charges.taxes',
            'charges.discounts.0',
        ]);
});

it('preserves edits when two administrators update different fields in the same section', function (): void {
    $adminA = Livewire::test(Settings::class);
    $adminB = Livewire::test(Settings::class);

    // Admin B updates general.gym_email and saves first.
    $adminB
        ->fillForm([
            'general.gym_email' => 'admin-b@gymie.test',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    // Admin A updates general.gym_name without touching general.gym_email and saves later.
    $adminA
        ->fillForm([
            'general.gym_name' => 'Admin A Gym Name',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    $fresh = app(SettingsRepository::class)->fresh();

    expect(data_get($fresh, 'general.gym_name'))->toBe('Admin A Gym Name')
        ->and(data_get($fresh, 'general.gym_email'))->toBe('admin-b@gymie.test');
});

it('preserves intentional manual numbering on Member and Invoice persistence', function (): void {
    $member = Member::factory()->create(['code' => 'MEM-950']);
    $plan = Plan::factory()->create(['service_id' => Service::factory()->create()->id]);
    $subscription = Subscription::factory()->create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
    ]);
    $invoice = Invoice::factory()->create([
        'subscription_id' => $subscription->id,
        'number' => 'INV-950',
        'date' => now()->toDateString(),
    ]);

    $fresh = app(SettingsRepository::class)->fresh();

    expect($member->code)->toBe('MEM-950')
        ->and($invoice->number)->toBe('INV-950')
        ->and((int) data_get($fresh, 'member.last_number'))->toBe(950)
        ->and((int) data_get($fresh, 'invoice.last_number'))->toBe(950);
});

it('uses fresh locked updates when creating inline discounts and expense categories', function (): void {
    $repository = app(JsonSettingsRepository::class);
    $repository->setTestOverride([
        'general' => ['gym_name' => 'Lock Test Gym'],
        'member' => ['prefix' => 'MEM', 'last_number' => 10],
        'invoice' => ['prefix' => 'INV', 'last_number' => 20],
        'charges' => ['discounts' => [5]],
        'expenses' => ['categories' => ['Rent']],
        'subscriptions' => ['expiring_days' => 7],
        'payments' => [],
        'notifications' => ['email' => ['enabled' => false]],
    ]);

    // Prime stale in-memory cache on the singleton repository.
    expect(data_get($repository->get(), 'member.last_number'))->toBe(10);

    // Simulate a concurrent process incrementing member.last_number and adding a discount/category.
    $concurrent = $repository->get();
    data_set($concurrent, 'member.last_number', 15);
    data_set($concurrent, 'charges.discounts', [5, 10]);
    data_set($concurrent, 'expenses.categories', ['Rent', 'Utilities']);
    $reflection = new ReflectionProperty(JsonSettingsRepository::class, 'testOverride');
    $reflection->setValue(null, $concurrent);

    $discountSelect = DiscountSelect::make('discount');
    $storePercentage = new ReflectionMethod($discountSelect, 'storePercentage');
    $storePercentage->invoke($discountSelect, 20);

    $categorySelect = ExpenseCategorySelect::make('category');
    $storeCategory = new ReflectionMethod($categorySelect, 'storeCategory');
    $storeCategory->invoke($categorySelect, 'Equipment');

    $fresh = $repository->fresh();

    expect((int) data_get($fresh, 'member.last_number'))->toBe(15)
        ->and(data_get($fresh, 'charges.discounts'))->toBe([5, 10, 20])
        ->and(data_get($fresh, 'expenses.categories'))->toBe(['Rent', 'Utilities', 'Equipment']);
});

it('releases the write lock and does not persist partial settings when a mutation callback throws', function (): void {
    $updater = app(SettingsUpdater::class);
    $repository = app(JsonSettingsRepository::class);

    expect(fn () => $updater->update(function (array $settings): array {
        data_set($settings, 'general.gym_name', 'Should Not Persist');

        throw new RuntimeException('Simulated mutation failure');
    }))->toThrow(RuntimeException::class, 'Simulated mutation failure');

    expect(data_get($repository->fresh(), 'general.gym_name'))->toBe('Gymie Test');

    // Lock must be released so a subsequent update succeeds immediately.
    $after = $updater->update(function (array $settings): array {
        data_set($settings, 'general.gym_name', 'Recovered After Failure');

        return $settings;
    });

    expect(data_get($after, 'general.gym_name'))->toBe('Recovered After Failure');

    // Verify the same guarantee for custom SettingsRepository doubles.
    $customRepo = new class implements SettingsRepository
    {
        /** @var array<string, mixed> */
        public array $settings = ['general' => ['gym_name' => 'Custom Initial']];

        public function get(): array
        {
            return $this->settings;
        }

        public function put(array $settings): void
        {
            $this->settings = $settings;
        }
    };

    expect(fn () => $updater->update(function (array $settings): array {
        data_set($settings, 'general.gym_name', 'Custom Should Not Persist');

        throw new RuntimeException('Custom failure');
    }, $customRepo))->toThrow(RuntimeException::class, 'Custom failure');

    expect(data_get($customRepo->get(), 'general.gym_name'))->toBe('Custom Initial');

    $customAfter = $updater->update(function (array $settings): array {
        data_set($settings, 'general.gym_name', 'Custom Recovered');

        return $settings;
    }, $customRepo);

    expect(data_get($customAfter, 'general.gym_name'))->toBe('Custom Recovered');
});
