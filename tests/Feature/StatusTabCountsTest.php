<?php

use App\Enums\CommunicationDeliveryStatus;
use App\Enums\Status;
use App\Filament\Resources\CommunicationDeliveries\Pages\ListCommunicationDeliveries;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Filament\Resources\StaffLeaves\Pages\ListStaffLeaves;
use App\Models\CommunicationDelivery;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\StaffLeave;
use App\Models\User;
use App\Support\Filament\TableUi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('computes accurate status tab counts including empty datasets, zero-count tabs, null or unlisted statuses, and soft-deleted records in one query', function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));

    // 1. Empty dataset.
    DB::flushQueryLog();
    DB::enableQueryLog();
    $emptyTabs = TableUi::statusTabs(Member::class, [Status::Active, Status::Inactive]);
    $emptyQueries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($emptyQueries)->toHaveCount(1)
        ->and($emptyTabs['all']->getBadge())->toBe('0')
        ->and($emptyTabs['all']->getBadgeColor())->toBe('primary')
        ->and($emptyTabs[Status::Active->value]->getBadge())->toBe('0')
        ->and($emptyTabs[Status::Inactive->value]->getBadge())->toBe('0');

    // 2. Populated dataset including an unlisted status (Inactive) and a soft-deleted row.
    $active = Member::factory()->create(['status' => Status::Active]);
    Member::factory()->create(['status' => Status::Active]);
    Member::factory()->create(['status' => Status::Inactive]);
    $deleted = Member::factory()->create(['status' => Status::Inactive]);
    $deleted->delete();

    DB::flushQueryLog();
    DB::enableQueryLog();
    // Passing only [Status::Active] verifies `all` still counts all non-deleted rows (3), not just displayed tabs (2).
    $subsetTabs = TableUi::statusTabs(Member::class, [Status::Active]);
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1)
        ->and($subsetTabs['all']->getBadge())->toBe('3')
        ->and($subsetTabs[Status::Active->value]->getBadge())->toBe('2');

    // Verify full tab set on ListMembers including transition and refresh.
    $initialTabs = TableUi::statusTabs(Member::class, [Status::Active, Status::Inactive]);
    expect($initialTabs['all']->getBadge())->toBe('3')
        ->and($initialTabs[Status::Active->value]->getBadge())->toBe('2')
        ->and($initialTabs[Status::Inactive->value]->getBadge())->toBe('1');

    // 3. Status transition and Livewire tab switching + refresh.
    $page = Livewire::test(ListMembers::class)
        ->call('selectTableTab', Status::Active->value)
        ->assertSet('activeTab', Status::Active->value);

    $active->update(['status' => Status::Inactive->value]);
    $page->call('resetCachedTabs');

    $refreshedTabs = $page->instance()->getCachedTabs();
    expect($refreshedTabs['all']->getBadge())->toBe('3')
        ->and($refreshedTabs[Status::Active->value]->getBadge())->toBe('1')
        ->and($refreshedTabs[Status::Inactive->value]->getBadge())->toBe('2');
});

it('uses a single grouped query for CommunicationDelivery status tabs with semantic badge colors', function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));

    CommunicationDelivery::factory()->count(2)->create(['status' => CommunicationDeliveryStatus::Queued]);
    CommunicationDelivery::factory()->create(['status' => CommunicationDeliveryStatus::Sent]);
    CommunicationDelivery::factory()->create(['status' => CommunicationDeliveryStatus::Failed]);

    $page = new ListCommunicationDeliveries;

    DB::flushQueryLog();
    DB::enableQueryLog();
    $tabs = $page->getTabs();
    $queries = DB::getQueryLog();
    DB::disableQueryLog();

    expect($queries)->toHaveCount(1)
        ->and($tabs['all']->getBadge())->toBe('4')
        ->and($tabs['all']->getBadgeColor())->toBe('primary')
        ->and($tabs[CommunicationDeliveryStatus::Queued->value]->getBadge())->toBe('2')
        ->and($tabs[CommunicationDeliveryStatus::Queued->value]->getBadgeColor())->toBe('warning')
        ->and($tabs[CommunicationDeliveryStatus::Sent->value]->getBadge())->toBe('1')
        ->and($tabs[CommunicationDeliveryStatus::Sent->value]->getBadgeColor())->toBe('success')
        ->and($tabs[CommunicationDeliveryStatus::Failed->value]->getBadge())->toBe('1')
        ->and($tabs[CommunicationDeliveryStatus::Failed->value]->getBadgeColor())->toBe('danger')
        ->and($tabs[CommunicationDeliveryStatus::Skipped->value]->getBadge())->toBe('0')
        ->and($tabs[CommunicationDeliveryStatus::Skipped->value]->getBadgeColor())->toBe('gray');
});

it('scopes StaffLeave tab counts to the current user when ViewAny:StaffLeave is absent', function (): void {
    Permission::findOrCreate('ViewAny:StaffLeave', 'web');
    $staffA = User::factory()->create();
    $staffB = User::factory()->create();

    StaffLeave::factory()->create(['staff_id' => $staffA->id, 'status' => Status::Pending]);
    StaffLeave::factory()->count(2)->create(['staff_id' => $staffB->id, 'status' => Status::Approved]);

    $this->actingAs($staffA);
    $selfTabs = (new ListStaffLeaves)->getTabs();

    expect($selfTabs['all']->getBadge())->toBe('1')
        ->and($selfTabs[Status::Pending->value]->getBadge())->toBe('1')
        ->and($selfTabs[Status::Approved->value]->getBadge())->toBe('0');

    $manager = User::factory()->create();
    $manager->givePermissionTo('ViewAny:StaffLeave');
    $this->actingAs($manager);
    $managerTabs = (new ListStaffLeaves)->getTabs();

    expect($managerTabs['all']->getBadge())->toBe('3')
        ->and($managerTabs[Status::Pending->value]->getBadge())->toBe('1')
        ->and($managerTabs[Status::Approved->value]->getBadge())->toBe('2');
});

it('excludes soft-deleted invoices from ListInvoices All and status tab counts by default', function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));

    Invoice::factory()->create([
        'subscription_fee' => 1000,
        'discount_amount' => 0,
        'paid_amount' => 0,
        'due_date' => now()->addDays(7)->toDateString(),
    ]);
    $trashed = Invoice::factory()->create([
        'subscription_fee' => 1000,
        'discount_amount' => 0,
        'paid_amount' => 0,
        'due_date' => now()->addDays(7)->toDateString(),
    ]);
    $trashed->deleteQuietly();

    $tabs = (new ListInvoices)->getTabs();

    expect($tabs['all']->getBadge())->toBe('1')
        ->and($tabs[Status::Issued->value]->getBadge())->toBe('1')
        ->and($tabs[Status::Paid->value]->getBadge())->toBe('0');
});
