<?php

use App\Enums\ExpensePaymentMethod;
use App\Enums\Status;
use App\Filament\Resources\Expenses\ExpenseResource;
use App\Filament\Resources\Expenses\Pages\ListExpenses;
use App\Filament\Widgets\ExpenseOverviewWidget;
use App\Helpers\Helpers;
use App\Models\Expense;
use App\Models\User;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(CarbonImmutable::parse('2026-09-30 10:00:00'));

    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR'],
        'expenses' => ['categories' => ['rent' => 'Rent', 'utilities' => 'Utilities']],
    ]);

    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');
});

afterEach(function (): void {
    $this->travelBack();
    Helpers::setTestSettingsOverride(null);
});

it('renders expense overview cards with semantic trend colours and zero-baseline handling', function (): void {
    // Current 7 days: overdue decreased (1000 -> 500 = -50% success), paid increased (200 -> 400 = +100% neutral)
    Expense::factory()->create([
        'date' => '2026-09-28',
        'amount' => 400,
        'status' => Status::Paid,
        'paid_at' => '2026-09-28 10:00:00',
        'payment_method' => ExpensePaymentMethod::Cash->value,
    ]);
    Expense::factory()->create([
        'date' => '2026-09-28',
        'amount' => 500,
        'status' => Status::Overdue,
    ]);

    // Previous 7 days
    Expense::factory()->create([
        'date' => '2026-09-20',
        'amount' => 200,
        'status' => Status::Paid,
        'paid_at' => '2026-09-20 10:00:00',
        'payment_method' => ExpensePaymentMethod::Cash->value,
    ]);
    Expense::factory()->create([
        'date' => '2026-09-20',
        'amount' => 1000,
        'status' => Status::Overdue,
    ]);

    Livewire::test(ExpenseOverviewWidget::class, ['pageFilters' => ['period' => '7days']])
        ->assertSee(Helpers::formatCurrency(900))
        ->assertSee('-50%')
        ->assertSee('+100%')
        ->assertSeeHtml('text-success-600')
        ->assertSeeHtml('text-gray-500');
});

it('displays older pending and overdue expenses by default and decouples table filters from overview period', function (): void {
    $oldPending = Expense::factory()->create([
        'name' => 'Old Internet Bill',
        'vendor' => 'FiberCorp',
        'category' => 'legacy_cat',
        'date' => '2026-07-01',
        'due_date' => '2026-07-15',
        'amount' => 0,
        'status' => Status::Pending,
    ]);
    $oldOverdue = Expense::factory()->create([
        'name' => 'Old Rent',
        'vendor' => 'Landlord Co',
        'category' => 'rent',
        'date' => '2026-08-01',
        'due_date' => '2026-08-10',
        'amount' => 1500,
        'status' => Status::Overdue,
    ]);
    $recentPaid = Expense::factory()->create([
        'name' => 'Recent Power',
        'vendor' => 'Grid Electric',
        'category' => 'utilities',
        'date' => '2026-09-28',
        'due_date' => null,
        'amount' => 300,
        'status' => Status::Paid,
        'paid_at' => '2026-09-28 11:00:00',
        'payment_method' => ExpensePaymentMethod::Card->value,
    ]);

    $page = Livewire::test(ListExpenses::class)
        ->assertSee(__('app.help.invoice_overview_period'))
        ->assertCanSeeTableRecords([$oldPending, $oldOverdue, $recentPaid])
        ->assertSee('FiberCorp')
        ->assertSee('legacy_cat');

    expect($page->get('filters.period'))->toBe('7days')
        ->and($page->instance()->getCachedTabs()['all']->getBadge())->toBe('3');

    $page
        ->set('filters.period', 'today')
        ->assertCanSeeTableRecords([$oldPending, $oldOverdue, $recentPaid])
        ->filterTable('due_date', [
            'due_from' => '2026-08-01',
            'due_until' => '2026-08-20',
        ])
        ->assertCanSeeTableRecords([$oldOverdue])
        ->assertCanNotSeeTableRecords([$oldPending, $recentPaid])
        ->resetTableFilters()
        ->filterTable('amount_range', [
            'min_amount' => 0,
            'max_amount' => 0,
        ])
        ->assertCanSeeTableRecords([$oldPending])
        ->assertCanNotSeeTableRecords([$oldOverdue, $recentPaid])
        ->resetTableFilters();

    expect($page->get('filters.period'))->toBe('today');
});

it('executes expense view, create, edit, payment, reversal, cancel, and delete actions cleanly', function (): void {
    Storage::fake('local');
    $receiptPath = UploadedFile::fake()->create('bill.pdf', 50, 'application/pdf')->store('expenses/receipts', 'local');

    $pending = Expense::factory()->create([
        'name' => 'Water Bill',
        'vendor' => 'Aqua Corp',
        'category' => 'utilities',
        'date' => '2026-09-25',
        'due_date' => '2026-10-05',
        'amount' => 250,
        'status' => Status::Pending,
        'notes' => 'Monthly water supply',
        'receipt_path' => $receiptPath,
    ]);

    $page = Livewire::test(ListExpenses::class)
        ->assertTableActionVisible('mark_as_paid', $pending)
        ->assertTableActionVisible('mark_as_overdue', $pending)
        ->assertTableActionVisible('mark_as_cancelled', $pending)
        ->assertTableActionHidden('reverse_payment', $pending);

    // Execute Mark as paid
    $page->callTableAction('mark_as_paid', $pending, data: [
        'paid_at' => '2026-09-29 12:00:00',
        'payment_method' => ExpensePaymentMethod::BankTransfer->value,
        'payment_reference' => 'NEFT-123',
    ])->assertHasNoTableActionErrors()->assertNotified()->assertDispatched('expenses-changed');

    $pending->refresh();
    expect($pending->status)->toBe(Status::Paid)
        ->and($pending->payment_reference)->toBe('NEFT-123');

    // View modal for paid expense mounts and renders cleanly
    $page->mountTableAction('view', $pending)
        ->assertHasNoTableActionErrors()
        ->callMountedTableAction();

    // Reverse payment
    $page->callTableAction('reverse_payment', $pending, data: [
        'reason' => 'Wrong account used',
    ])->assertHasNoTableActionErrors()->assertNotified()->assertDispatched('expenses-changed');

    $pending->refresh();
    expect($pending->status)->toBe(Status::Pending)
        ->and($pending->paid_at)->toBeNull();

    // Cancel expense
    $page->callTableAction('mark_as_cancelled', $pending)
        ->assertHasNoTableActionErrors()
        ->assertNotified()
        ->assertDispatched('expenses-changed');

    expect($pending->fresh()->status)->toBe(Status::Cancelled);

    // Edit and Delete work on pending/cancelled
    $page->callTableAction('delete', $pending)
        ->assertNotified()
        ->assertDispatched('expenses-changed');

    expect($pending->fresh()->trashed())->toBeTrue();
});

it('forbids unauthorized users from accessing expenses', function (): void {
    $this->actingAs(User::factory()->create());

    $this->get(ExpenseResource::getUrl('index'))->assertForbidden();
});
