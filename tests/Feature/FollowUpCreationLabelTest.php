<?php

use App\Filament\Resources\Enquiries\Pages\ListEnquiries;
use App\Filament\Resources\FollowUps\Pages\ListFollowUps;
use App\Models\User;
use Filament\Actions\CreateAction;
use Filament\Facades\Filament;
use Filament\Support\Icons\Heroicon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('uses standardised New label with plus icon and descriptive modal heading for resource list creation', function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');
    app()->setLocale('en');

    $followUpsComponent = Livewire::test(ListFollowUps::class);
    $followUpsHeaderAction = collect($followUpsComponent->instance()->getCachedHeaderActions())
        ->first(fn ($action): bool => $action->getName() === 'create');
    $emptyStateAction = collect($followUpsComponent->instance()->getTable()->getEmptyStateActions())
        ->first(fn ($action): bool => $action->getName() === 'create');

    expect($followUpsHeaderAction)->toBeInstanceOf(CreateAction::class)
        ->and($followUpsHeaderAction->getLabel())->toBe('New')
        ->and($followUpsHeaderAction->getIcon())->toBe(Heroicon::OutlinedPlus)
        ->and($followUpsHeaderAction->getModalHeading())->toBe('Schedule follow-up')
        ->and($emptyStateAction)->toBeNull();

    $enquiriesComponent = Livewire::test(ListEnquiries::class);
    $enquiriesHeaderAction = collect($enquiriesComponent->instance()->getCachedHeaderActions())
        ->first(fn ($action): bool => $action->getName() === 'create');

    expect($enquiriesHeaderAction)->toBeInstanceOf(CreateAction::class)
        ->and($enquiriesHeaderAction->getLabel())->toBe('New')
        ->and($enquiriesHeaderAction->getIcon())->toBe(Heroicon::OutlinedPlus);
});
