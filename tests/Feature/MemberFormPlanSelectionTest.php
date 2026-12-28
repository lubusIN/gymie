<?php

use App\Contracts\SettingsRepository;
use App\Filament\Resources\Members\Pages\CreateMember;
use App\Filament\Resources\Subscriptions\Pages\CreateSubscription;
use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\User;
use App\Support\Filament\DiscountSelect;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Filament\Support\Enums\Width;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('uses a compact inline discount form', function (): void {
    app()->setLocale('en');

    $select = DiscountSelect::make('discount');
    $schema = Schema::make()->components([$select]);
    $schema->getComponents();
    $action = $select->getCreateOptionAction();
    $form = $select->getCreateOptionActionForm($schema);
    $percentageField = is_array($form) ? $form[0] ?? null : null;

    expect($action?->getModalWidth())->toBe(Width::Small)
        ->and($percentageField)->toBeInstanceOf(TextInput::class)
        ->and($percentageField?->getLabel())->toBe('Discount percent');
});

it('keeps one invoice item when the selected plan changes repeatedly', function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');

    $firstPlan = Plan::factory()->create(['amount' => 100.29]);
    $secondPlan = Plan::factory()->create(['amount' => 250.41]);

    $subscriptionKey = (string) Str::uuid();
    $invoiceKey = (string) Str::uuid();

    $component = Livewire::test(CreateMember::class)
        ->set('data.subscriptions', [
            $subscriptionKey => [
                'start_date' => now()->toDateString(),
                'invoices' => [
                    $invoiceKey => [
                        'discount_amount' => 0,
                        'paid_amount' => 0,
                        'payment_method' => 'cash',
                    ],
                ],
            ],
        ]);
    $subscriptions = $component->get('data.subscriptions');

    expect($subscriptions)->toHaveCount(1);

    $invoiceItems = $subscriptions[$subscriptionKey]['invoices'];

    expect($invoiceItems)->toHaveCount(1);

    foreach ([
        [$firstPlan, 100.29],
        [$secondPlan, 250.41],
        [$firstPlan, 100.29],
    ] as [$plan, $expectedFee]) {
        $component->set("data.subscriptions.{$subscriptionKey}.plan_id", $plan->getKey());

        $invoiceItems = $component->get("data.subscriptions.{$subscriptionKey}.invoices");

        expect($invoiceItems)
            ->toHaveCount(1)
            ->toHaveKey($invoiceKey)
            ->and(data_get($invoiceItems, "{$invoiceKey}.subscription_fee"))->toEqual($expectedFee);
    }
});

it('shows the precise plan price and duration in the member plan selector', function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');
    app()->setLocale('en');

    $plan = Plan::factory()->create([
        'code' => 'MONTHLY',
        'name' => 'Monthly',
        'amount' => 100.25,
        'days' => 30,
    ]);

    $component = Livewire::test(CreateMember::class);
    $planSelect = $component->instance()->form->getComponent(
        fn (Component $field): bool => $field instanceof Select && $field->getName() === 'plan_id',
        withHidden: true,
    );

    expect($planSelect)
        ->toBeInstanceOf(Select::class)
        ->and($planSelect->getOptionLabelFromRecord($plan))
        ->toBe(sprintf('MONTHLY – Monthly (%s100.25 | 30 days)', Helpers::getCurrencySymbol()));
});

it('creates and selects a discount without leaving the member form', function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');

    $repository = new class implements SettingsRepository
    {
        /** @var array<string, mixed> */
        public array $settings = [
            'charges' => [
                'discounts' => [10],
            ],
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

    $subscriptionKey = (string) Str::uuid();
    $invoiceKey = (string) Str::uuid();
    $discountPath = "subscriptions.{$subscriptionKey}.invoices.{$invoiceKey}.discount";

    $component = Livewire::test(CreateMember::class)
        ->set('data.subscriptions', [
            $subscriptionKey => [
                'start_date' => now()->toDateString(),
                'invoices' => [
                    $invoiceKey => [
                        'discount_amount' => 0,
                        'paid_amount' => 0,
                        'payment_method' => 'cash',
                    ],
                ],
            ],
        ])
        ->callFormComponentAction($discountPath, 'createOption', [
            'percentage' => 101,
        ])
        ->assertHasFormComponentActionErrors([
            'percentage' => 'max',
        ])
        ->unmountFormComponentAction();

    expect(data_get($repository->settings, 'charges.discounts'))->toBe([10]);

    $component
        ->callFormComponentAction($discountPath, 'createOption', [
            'percentage' => 15,
        ]);

    expect($component->get("data.{$discountPath}"))->toBe('15')
        ->and(data_get($repository->settings, 'charges.discounts'))->toBe([10, 15]);

    $component->callFormComponentAction($discountPath, 'createOption', [
        'percentage' => 15,
    ]);

    expect(data_get($repository->settings, 'charges.discounts'))->toBe([10, 15]);
});

it('consolidates subscription and invoice fields inside one subscription details section on member creation', function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');

    Livewire::test(CreateMember::class)
        ->assertSee(__('app.titles.subscription_details'))
        ->assertDontSee(__('app.titles.invoice_details'));
});

it('shows incomplete placeholders before plan selection and omits invoice details section on standalone subscription creation', function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');

    $plan = Plan::factory()->create(['amount' => 1500]);

    $memberComponent = Livewire::test(CreateMember::class);
    $subscriptions = $memberComponent->get('data.subscriptions');
    $subscriptionKey = (string) array_key_first($subscriptions);

    $memberComponent
        ->assertSee(__('app.placeholders.dash'))
        ->assertDontSee(__('app.invoices.pdf.no_payment_required'))
        ->set("data.subscriptions.{$subscriptionKey}.plan_id", $plan->getKey())
        ->assertSee(Helpers::formatCurrency(1500));

    Livewire::test(CreateSubscription::class)
        ->assertDontSee(__('app.titles.invoice_details'))
        ->assertSee(__('app.placeholders.dash'))
        ->assertDontSee(__('app.invoices.pdf.no_payment_required'));
});

it('adjusts and waives admission fee from the invoice summary action for authorized staff only', function (): void {
    $repository = app(SettingsRepository::class);
    $settings = $repository->get();
    $settings['charges']['admission_fee'] = 500;
    $settings['charges']['taxes'] = 0;
    $repository->put($settings);

    Role::findOrCreate('super_admin', 'web');
    $admin = User::factory()->create()->assignRole('super_admin');
    $this->actingAs($admin);
    Filament::setCurrentPanel('admin');

    $plan = Plan::factory()->create(['amount' => 1000]);

    $component = Livewire::test(CreateMember::class);
    $subscriptions = $component->get('data.subscriptions');
    $subscriptionKey = (string) array_key_first($subscriptions);
    $invoiceKey = (string) array_key_first($subscriptions[$subscriptionKey]['invoices']);
    $summaryPath = "subscriptions.{$subscriptionKey}.invoices.{$invoiceKey}.summary_admission_fee";

    $component
        ->set("data.subscriptions.{$subscriptionKey}.plan_id", $plan->getKey())
        ->assertSee(__('app.actions.adjust_fee'))
        ->assertSee(Helpers::formatCurrency(500))
        ->callFormComponentAction($summaryPath, 'adjust_admission_fee', [
            'admission_fee' => 0,
            'admission_fee_adjustment_reason' => '',
        ])
        ->assertHasFormComponentActionErrors([
            'admission_fee_adjustment_reason' => 'required',
        ])
        ->callFormComponentAction($summaryPath, 'adjust_admission_fee', [
            'admission_fee' => 0,
            'admission_fee_adjustment_reason' => 'Promotional waiver',
        ])
        ->assertHasNoFormComponentActionErrors()
        ->assertSee(__('app.fields.admission_fee'))
        ->assertSee(Helpers::formatCurrency(0));

    expect((float) $component->get("data.subscriptions.{$subscriptionKey}.invoices.{$invoiceKey}.admission_fee"))->toBe(0.0)
        ->and($component->get("data.subscriptions.{$subscriptionKey}.invoices.{$invoiceKey}.admission_fee_adjustment_reason"))->toBe('Promotional waiver')
        ->and((float) $component->get("data.subscriptions.{$subscriptionKey}.invoices.{$invoiceKey}.total_amount"))->toBe(1000.0);

    $staffRole = Role::findOrCreate('front_desk_no_adjust', 'web');
    $staffRole->givePermissionTo([
        Permission::findOrCreate('Create:Member', 'web'),
        Permission::findOrCreate('ViewAny:Member', 'web'),
    ]);
    $staff = User::factory()->create()->assignRole($staffRole);
    $this->actingAs($staff);

    Livewire::test(CreateMember::class)
        ->assertSee(__('app.fields.admission_fee'))
        ->assertDontSee(__('app.actions.adjust_fee'));
});

it('supports no discount, predefined percentage discounts, custom discounts, and clears stale state on switch', function (): void {
    $repository = app(SettingsRepository::class);
    $settings = $repository->get();
    $settings['charges']['discounts'] = [10, 20];
    $settings['charges']['taxes'] = 0;
    $settings['charges']['admission_fee'] = 0;
    $repository->put($settings);

    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');

    $plan = Plan::factory()->create(['amount' => 2000]);

    $component = Livewire::test(CreateMember::class);
    $subscriptions = $component->get('data.subscriptions');
    $subscriptionKey = (string) array_key_first($subscriptions);
    $invoiceKey = (string) array_key_first($subscriptions[$subscriptionKey]['invoices']);
    $discountPath = "subscriptions.{$subscriptionKey}.invoices.{$invoiceKey}.discount";
    $discountAmountPath = "subscriptions.{$subscriptionKey}.invoices.{$invoiceKey}.discount_amount";
    $discountNotePath = "subscriptions.{$subscriptionKey}.invoices.{$invoiceKey}.discount_note";

    // Default: No discount, discount_amount and discount_note hidden, logical field order preserved
    $component
        ->set("data.subscriptions.{$subscriptionKey}.plan_id", $plan->getKey())
        ->assertFormFieldIsHidden($discountAmountPath)
        ->assertFormFieldIsHidden($discountNotePath)
        ->assertSeeInOrder([
            __('app.fields.plan'),
            __('app.fields.start_date'),
            __('app.fields.end_date'),
            __('app.fields.invoice_number'),
            __('app.fields.invoice_date'),
            __('app.fields.invoice_due_date'),
            __('app.fields.discount'),
            __('app.fields.paid_amount'),
            __('app.fields.payment_method'),
        ])
        ->assertSee(Helpers::formatCurrency(2000));

    // Predefined 10% discount: discount_amount and discount_note stay hidden, summary updates to 200 discount / 1800 total
    $component
        ->set("data.{$discountPath}", '10')
        ->assertFormFieldIsHidden($discountAmountPath)
        ->assertFormFieldIsHidden($discountNotePath)
        ->assertSee(Helpers::formatCurrency(200))
        ->assertSee(Helpers::formatCurrency(1800));

    expect((float) $component->get("data.{$discountAmountPath}"))->toBe(200.0)
        ->and((float) $component->get("data.subscriptions.{$subscriptionKey}.invoices.{$invoiceKey}.total_amount"))->toBe(1800.0);

    // Switch to Custom discount: clears stale 200 to 0, reveals discount_amount and discount_note in order
    $component
        ->set("data.{$discountPath}", 'custom')
        ->assertFormFieldIsVisible($discountAmountPath)
        ->assertFormFieldIsVisible($discountNotePath)
        ->assertSeeInOrder([
            __('app.fields.discount'),
            __('app.fields.discount_amount'),
            __('app.fields.discount_note'),
            __('app.fields.paid_amount'),
            __('app.fields.payment_method'),
        ]);

    expect((float) $component->get("data.{$discountAmountPath}"))->toBe(0.0)
        ->and((float) $component->get("data.subscriptions.{$subscriptionKey}.invoices.{$invoiceKey}.total_amount"))->toBe(2000.0);

    // Enter custom discount 350 and note: summary updates without creating reusable setting
    $component
        ->set("data.{$discountAmountPath}", 350)
        ->set("data.{$discountNotePath}", 'Special promo')
        ->assertSee(Helpers::formatCurrency(350))
        ->assertSee(Helpers::formatCurrency(1650));

    expect((float) $component->get("data.subscriptions.{$subscriptionKey}.invoices.{$invoiceKey}.total_amount"))->toBe(1650.0)
        ->and($repository->get()['charges']['discounts'])->toBe([10, 20]);

    // Switch back to No discount: hides discount_amount and discount_note, clears discount_amount and discount_note
    $component
        ->set("data.{$discountPath}", null)
        ->assertFormFieldIsHidden($discountAmountPath)
        ->assertFormFieldIsHidden($discountNotePath);

    expect((float) $component->get("data.{$discountAmountPath}"))->toBe(0.0)
        ->and($component->get("data.{$discountNotePath}"))->toBeNull()
        ->and((float) $component->get("data.subscriptions.{$subscriptionKey}.invoices.{$invoiceKey}.total_amount"))->toBe(2000.0);

    // Switch to Custom discount then predefined 20%: hides discount_amount and discount_note, clears note, and applies 20%
    $component
        ->set("data.{$discountPath}", 'custom')
        ->set("data.{$discountAmountPath}", 350)
        ->set("data.{$discountNotePath}", 'Temporary custom note')
        ->set("data.{$discountPath}", '20')
        ->assertFormFieldIsHidden($discountAmountPath)
        ->assertFormFieldIsHidden($discountNotePath);

    expect((float) $component->get("data.{$discountAmountPath}"))->toBe(400.0)
        ->and($component->get("data.{$discountNotePath}"))->toBeNull()
        ->and((float) $component->get("data.subscriptions.{$subscriptionKey}.invoices.{$invoiceKey}.total_amount"))->toBe(1600.0);
});

it('persists predefined and custom discounts accurately on standalone subscription creation without storing custom as percentage', function (): void {
    $repository = app(SettingsRepository::class);
    $settings = $repository->get();
    $settings['charges']['discounts'] = [15];
    $settings['charges']['taxes'] = 0;
    $settings['charges']['admission_fee'] = 0;
    $repository->put($settings);

    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');

    $member = Member::factory()->create();
    $plan = Plan::factory()->create(['amount' => 2000]);

    $component = Livewire::test(CreateSubscription::class);
    $invoiceKey = (string) array_key_first($component->get('data.invoices'));
    $discountPath = "invoices.{$invoiceKey}.discount";
    $discountAmountPath = "invoices.{$invoiceKey}.discount_amount";

    $component
        ->fillForm([
            'member_id' => $member->getKey(),
            'plan_id' => $plan->getKey(),
            'start_date' => now()->toDateString(),
        ])
        ->set("data.{$discountPath}", 'custom')
        ->assertFormFieldIsVisible($discountAmountPath)
        ->set("data.invoices.{$invoiceKey}.due_date", now()->toDateString())
        ->set("data.{$discountAmountPath}", 250)
        ->call('create')
        ->assertHasNoFormErrors();

    $customInvoice = Invoice::query()->latest('id')->firstOrFail();

    expect($customInvoice->discount)->toBeNull()
        ->and((float) $customInvoice->discount_amount)->toBe(250.0)
        ->and((float) $customInvoice->total_amount)->toBe(1750.0);

    // Predefined 15% discount on a second subscription
    $secondMember = Member::factory()->create();
    $secondComponent = Livewire::test(CreateSubscription::class);
    $secondInvoiceKey = (string) array_key_first($secondComponent->get('data.invoices'));

    $secondComponent
        ->fillForm([
            'member_id' => $secondMember->getKey(),
            'plan_id' => $plan->getKey(),
            'start_date' => now()->toDateString(),
        ])
        ->set("data.invoices.{$secondInvoiceKey}.discount", '15')
        ->set("data.invoices.{$secondInvoiceKey}.due_date", now()->toDateString())
        ->assertFormFieldIsHidden("invoices.{$secondInvoiceKey}.discount_amount")
        ->call('create')
        ->assertHasNoFormErrors();

    $percentInvoice = Invoice::query()->latest('id')->firstOrFail();

    expect((float) $percentInvoice->discount)->toBe(15.0)
        ->and((float) $percentInvoice->discount_amount)->toBe(300.0)
        ->and((float) $percentInvoice->total_amount)->toBe(1700.0);
});
