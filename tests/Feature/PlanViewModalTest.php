<?php

use App\Enums\Status;
use App\Filament\Resources\Plans\Pages\ListPlans;
use App\Filament\Resources\Plans\Schemas\PlanInfolist;
use App\Models\Plan;
use App\Models\Service;
use App\Models\User;
use Filament\Facades\Filament;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Schema;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');
});

it('displays refined plan view modal heading and two-column infolist without fieldset', function (): void {
    $service = Service::factory()->create(['name' => 'Strength Training']);
    $plan = Plan::factory()->for($service)->create([
        'code' => 'PLN-100',
        'name' => 'Annual Strength',
        'days' => 30,
        'amount' => 2500,
        'description' => 'Full gym floor access',
        'status' => Status::Active,
    ]);

    $component = Livewire::test(ListPlans::class)
        ->assertSuccessful()
        ->assertTableActionVisible('view', $plan);

    $viewAction = $component->instance()->getTable()->getAction('view');
    $headingHtml = (string) $viewAction->record($plan)->getModalHeading();

    expect($headingHtml)->toContain('Annual Strength')
        ->and($headingHtml)->toContain('Active')
        ->and($headingHtml)->not->toContain('View Annual Strength');

    $schema = PlanInfolist::configure(
        Schema::make($component->instance())->model($plan)->record($plan),
    );
    $topComponents = $schema->getComponents(withHidden: true);
    $grid = $topComponents[0] ?? null;

    expect($grid)->toBeInstanceOf(Grid::class)
        ->and($grid->getColumns())->toMatchArray(['default' => 1, 'sm' => 2]);

    $entries = collect($grid->getChildSchema()->getComponents());

    expect($entries->every(fn ($component): bool => $component instanceof TextEntry))->toBeTrue()
        ->and($entries->map(fn (TextEntry $entry): string => $entry->getName())->all())->toBe([
            'code',
            'service.name',
            'days',
            'amount',
            'description',
        ]);

    $daysEntry = $entries->first(fn (TextEntry $entry): bool => $entry->getName() === 'days');
    $amountEntry = $entries->first(fn (TextEntry $entry): bool => $entry->getName() === 'amount');

    expect($daysEntry->getLabel())->toBe('Duration')
        ->and($daysEntry->formatState(30))->toBe('30 days')
        ->and($amountEntry->getLabel())->toBe('Price');
});
