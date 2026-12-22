<?php

use App\Enums\Status;
use App\Filament\Resources\Plans\Pages\ListPlans;
use App\Filament\Resources\Plans\PlanResource;
use App\Filament\Resources\Services\Pages\ListServices;
use App\Filament\Resources\Services\ServiceResource;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');
});

it('displays refined plan columns, tabs, duration suffix, price, and default visibility', function (): void {
    $service = Service::factory()->create(['name' => 'Strength']);

    $activePlan = Plan::factory()->for($service)->create([
        'name' => 'Monthly Strength',
        'code' => 'STR30',
        'days' => 30,
        'amount' => 1500,
        'description' => 'Hidden by default description',
        'status' => Status::Active,
    ]);

    $inactivePlan = Plan::factory()->for($service)->create([
        'name' => 'Annual Strength',
        'code' => 'STR365',
        'days' => 365,
        'amount' => 12000,
        'status' => Status::Inactive,
    ]);

    $component = Livewire::test(ListPlans::class)
        ->assertSuccessful()
        ->assertSet('activeTab', 'all')
        ->assertSee('Monthly Strength')
        ->assertSee('STR30')
        ->assertSee('30 days')
        ->assertSee('365 days')
        ->assertSee('Duration')
        ->assertSee('Price')
        ->assertDontSee('Hidden by default description')
        ->assertDontSee('app.fields.')
        ->assertDontSee('app.placeholders.')
        ->assertCanRenderTableColumn('name')
        ->assertCanRenderTableColumn('service.name')
        ->assertCanRenderTableColumn('days')
        ->assertCanRenderTableColumn('amount')
        ->assertCanRenderTableColumn('status')
        ->assertCanNotRenderTableColumn('description')
        ->assertCanNotRenderTableColumn('created_at')
        ->assertCanNotRenderTableColumn('id');

    $tabs = $component->instance()->getTabs();

    expect($tabs['all']->getBadge())->toBe('2')
        ->and($tabs['active']->getBadge())->toBe('1')
        ->and($tabs['inactive']->getBadge())->toBe('1');

    $component
        ->callTableAction('mark_as_inactive', $activePlan)
        ->assertDispatched('plans-changed');

    $activePlan->refresh();
    expect($activePlan->status)->toBe(Status::Inactive);
});

it('supports searching, sorting, and filtering plans by service, duration, and price', function (): void {
    $serviceA = Service::factory()->create(['name' => 'Yoga']);
    $serviceB = Service::factory()->create(['name' => 'CrossFit']);

    $freeTrial = Plan::factory()->for($serviceA)->create([
        'name' => 'Yoga Trial',
        'code' => 'YOG7',
        'days' => 7,
        'amount' => 0,
        'status' => Status::Active,
    ]);

    $monthlyYoga = Plan::factory()->for($serviceA)->create([
        'name' => 'Yoga Monthly',
        'code' => 'YOG30',
        'days' => 30,
        'amount' => 1800,
        'status' => Status::Active,
    ]);

    $crossFit = Plan::factory()->for($serviceB)->create([
        'name' => 'CrossFit Pro',
        'code' => 'CF90',
        'days' => 90,
        'amount' => 4500,
        'status' => Status::Active,
    ]);

    Livewire::test(ListPlans::class)
        ->searchTable('CF90')
        ->assertCanSeeTableRecords([$crossFit])
        ->assertCanNotSeeTableRecords([$freeTrial, $monthlyYoga])
        ->searchTable('')
        ->sortTable('days', 'asc')
        ->assertCanSeeTableRecords([$freeTrial, $monthlyYoga, $crossFit], inOrder: true)
        ->filterTable('service_id', $serviceA->id)
        ->assertCanSeeTableRecords([$freeTrial, $monthlyYoga])
        ->assertCanNotSeeTableRecords([$crossFit])
        ->removeTableFilters()
        ->filterTable('duration', ['min_duration' => 10, 'max_duration' => 60])
        ->assertCanSeeTableRecords([$monthlyYoga])
        ->assertCanNotSeeTableRecords([$freeTrial, $crossFit])
        ->removeTableFilters()
        ->filterTable('price', ['min_price' => 0, 'max_price' => 100])
        ->assertCanSeeTableRecords([$freeTrial])
        ->assertCanNotSeeTableRecords([$monthlyYoga, $crossFit])
        ->filterTable('price', ['min_price' => 99999, 'max_price' => 100000])
        ->assertCanNotSeeTableRecords([$freeTrial, $monthlyYoga, $crossFit])
        ->assertSee('No matching plans');
});

it('validates invalid duration and price filter ranges on plans', function (): void {
    $service = Service::factory()->create(['name' => 'Cardio']);
    Plan::factory()->for($service)->create(['days' => 30, 'amount' => 1500]);

    Livewire::test(ListPlans::class)
        ->set('tableDeferredFilters.duration.min_duration', 60)
        ->set('tableDeferredFilters.duration.max_duration', 30)
        ->call('applyTableFilters')
        ->assertHasErrors(['tableDeferredFilters.duration.min_duration'])
        ->set('tableDeferredFilters.duration.min_duration', null)
        ->set('tableDeferredFilters.duration.max_duration', null)
        ->set('tableDeferredFilters.price.min_price', 5000)
        ->set('tableDeferredFilters.price.max_price', 1000)
        ->call('applyTableFilters')
        ->assertHasErrors(['tableDeferredFilters.price.min_price']);
});

it('creates and edits plans with refined form and allows optional service description', function (): void {
    $service = Service::factory()->create(['name' => 'Boxing']);
    Plan::factory()->for($service)->create();

    Livewire::test(ListPlans::class)
        ->callAction('create', data: [
            'name' => 'Boxing 30',
            'code' => 'BOX30',
            'service_id' => $service->id,
            'days' => 30,
            'amount' => 2200,
            'description' => 'Includes gloves',
        ])
        ->assertHasNoActionErrors();

    $plan = Plan::query()->where('code', 'BOX30')->first();

    expect($plan)->not->toBeNull()
        ->and($plan->name)->toBe('Boxing 30')
        ->and((int) $plan->days)->toBe(30)
        ->and((float) $plan->amount)->toBe(2200.0);

    Livewire::test(ListPlans::class)
        ->callTableAction('edit', $plan, data: [
            'name' => 'Boxing 30 Updated',
            'code' => 'BOX30',
            'service_id' => $service->id,
            'days' => 45,
            'amount' => 2500,
            'description' => 'Updated notes',
        ])
        ->assertHasNoTableActionErrors();

    expect($plan->refresh()->name)->toBe('Boxing 30 Updated')
        ->and((int) $plan->days)->toBe(45);

    Livewire::test(ListServices::class)
        ->callAction('create', data: [
            'name' => 'Sauna',
            'description' => null,
        ])
        ->assertHasNoActionErrors();

    expect(Service::query()->where('name', 'Sauna')->exists())->toBeTrue();
});

it('displays service plan counts, filtered navigation, and contextual add plan creation', function (): void {
    $withPlans = Service::factory()->create(['name' => 'Personal Training']);
    $withoutPlans = Service::factory()->create(['name' => 'Pilates']);

    $planA = Plan::factory()->for($withPlans)->create(['name' => 'PT 10', 'code' => 'PT10', 'status' => Status::Active]);
    $planB = Plan::factory()->for($withPlans)->create(['name' => 'PT 20', 'code' => 'PT20', 'status' => Status::Inactive]);

    $expectedFilteredUrl = PlanResource::getUrl('index', [
        'filters' => [
            'service_id' => [
                'value' => $withPlans->id,
            ],
        ],
    ]);

    Livewire::test(ListServices::class)
        ->assertSuccessful()
        ->assertTableActionDoesNotExist('view')
        ->assertSee('2 plans')
        ->assertSee('Add plan')
        ->assertSeeHtml(e($expectedFilteredUrl))
        ->assertDontSeeHtml('<div class="fi-ta-text-item"></div>')
        ->assertTableActionVisible('view_plans', $withPlans)
        ->assertTableActionHidden('view_plans', $withoutPlans)
        ->assertTableActionVisible('add_plan', $withoutPlans)
        ->mountTableAction('add_plan', $withoutPlans)
        ->assertSet('mountedActions.0.data.service_id', $withoutPlans->id)
        ->set('mountedActions.0.data.name', 'Pilates Monthly')
        ->set('mountedActions.0.data.code', 'PIL30')
        ->set('mountedActions.0.data.days', 30)
        ->set('mountedActions.0.data.amount', 3000)
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors()
        ->assertSee('1 plan');

    $createdPlan = Plan::query()->where('code', 'PIL30')->first();

    expect($createdPlan)->not->toBeNull()
        ->and($createdPlan->service_id)->toBe($withoutPlans->id)
        ->and($createdPlan->status)->toBe(Status::Active);

    Livewire::withQueryParams([
        'filters' => [
            'service_id' => [
                'value' => $withPlans->id,
            ],
        ],
    ])
        ->test(ListPlans::class)
        ->assertCanSeeTableRecords([$planA, $planB])
        ->assertCanNotSeeTableRecords([$createdPlan]);
});

it('respects permissions and deletion restrictions for plans and services', function (): void {
    $service = Service::factory()->create(['name' => 'Zumba']);
    $plan = Plan::factory()->for($service)->create();
    $member = Member::factory()->create(['status' => Status::Active]);
    Subscription::factory()->for($member)->for($plan)->create();

    Livewire::test(ListPlans::class)
        ->assertTableActionExists('delete', record: $plan);

    $serviceOnlyRole = Role::findOrCreate('service-only');
    $serviceOnlyRole->givePermissionTo([
        Permission::findOrCreate('ViewAny:Service'),
        Permission::findOrCreate('View:Service'),
    ]);

    $restrictedUser = User::factory()->create();
    $restrictedUser->assignRole($serviceOnlyRole);
    $this->actingAs($restrictedUser);

    Livewire::test(ListServices::class)
        ->assertSuccessful()
        ->assertTableColumnHidden('plans_count')
        ->assertTableActionHidden('add_plan', $service)
        ->assertTableActionHidden('view_plans', $service);
});

it('consolidates plans and services under plans sidebar navigation with permission-aware tabs', function (): void {
    $plansUrl = PlanResource::getUrl('index');
    $servicesUrl = ServiceResource::getUrl('index');

    $this->get($plansUrl)
        ->assertSuccessful()
        ->assertSee('Plans &amp; Services', escape: false)
        ->assertSee('gymie-enquiry-tabs')
        ->assertSee($servicesUrl);

    $this->get($servicesUrl)
        ->assertSuccessful()
        ->assertSee('Plans &amp; Services', escape: false)
        ->assertSee('gymie-enquiry-tabs')
        ->assertSee($plansUrl);

    $membershipsGroup = collect(Filament::getNavigation())
        ->first(fn ($group): bool => $group->getLabel() === __('app.navigation.groups.memberships'));
    $labels = collect($membershipsGroup->getItems())->map(fn ($item): string => $item->getLabel())->all();

    expect($labels)->toBe([
        __('app.resources.members.plural'),
        __('app.resources.subscriptions.plural'),
        __('app.ui.plans_and_services'),
    ]);

    $adminGroup = collect(Filament::getNavigation())
        ->first(fn ($group): bool => $group->getLabel() === __('app.navigation.groups.administration'));
    $adminLabels = collect($adminGroup->getItems())->map(fn ($item): string => $item->getLabel())->all();

    expect($adminLabels)->toBe([
        __('app.resources.users.plural'),
        __('app.resources.staff_leaves.plural'),
        __('filament-shield::filament-shield.nav.role.label'),
    ]);

    $serviceOnlyRole = Role::findOrCreate('nav-service-only');
    $serviceOnlyRole->givePermissionTo([
        Permission::findOrCreate('ViewAny:Service'),
    ]);
    $serviceOnlyUser = User::factory()->create();
    $serviceOnlyUser->assignRole($serviceOnlyRole);
    $this->actingAs($serviceOnlyUser);

    $serviceOnlyGroup = collect(Filament::getNavigation())
        ->first(fn ($group): bool => $group->getLabel() === __('app.navigation.groups.memberships'));
    $plansNavItem = collect($serviceOnlyGroup->getItems())
        ->first(fn ($item): bool => $item->getLabel() === __('app.ui.plans_and_services'));

    expect($plansNavItem)->not->toBeNull()
        ->and($plansNavItem->getUrl())->toBe($servicesUrl);

    $this->get($servicesUrl)
        ->assertSuccessful()
        ->assertDontSee('gymie-enquiry-tabs');

    $this->get($plansUrl)->assertForbidden();

    $noneRole = Role::findOrCreate('nav-none');
    $noneUser = User::factory()->create();
    $noneUser->assignRole($noneRole);
    $this->actingAs($noneUser);

    $noneGroup = collect(Filament::getNavigation())
        ->first(fn ($group): bool => $group->getLabel() === __('app.navigation.groups.memberships'));
    $noneLabels = collect($noneGroup?->getItems() ?? [])->map(fn ($item): string => $item->getLabel())->all();

    expect($noneLabels)->not->toContain(__('app.ui.plans_and_services'))
        ->and($noneLabels)->not->toContain(__('app.resources.plans.plural'))
        ->and($noneLabels)->not->toContain(__('app.resources.services.plural'));
    $this->get($plansUrl)->assertForbidden();
    $this->get($servicesUrl)->assertForbidden();
});
