<?php

use App\Enums\Status;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Filament\Resources\Members\RelationManagers\InvoicesRelationManager;
use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Analytics\AnalyticsService;
use App\Services\Invoices\InvoiceTransactionService;
use App\Support\Billing\AdmissionFee;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::findOrCreate('super_admin', 'web');
    foreach ([
        'ViewAny:Invoice',
        'View:Invoice',
        'Update:Invoice',
        'Delete:Invoice',
        'Restore:Invoice',
        'RestoreAny:Invoice',
        'ForceDelete:Invoice',
        'ForceDeleteAny:Invoice',
        'View:Member',
    ] as $perm) {
        Permission::findOrCreate($perm, 'web');
    }

    $this->admin = User::factory()->create()->assignRole('super_admin');
    $this->actingAs($this->admin);
    Filament::setCurrentPanel('admin');
});

afterEach(function (): void {
    Helpers::setTestSettingsOverride(null);
});

it('excludes soft-deleted invoices from default listing, All tab, status tabs, and member invoice history', function (): void {
    Helpers::setTestSettingsOverride(['general' => ['currency' => 'INR', 'timezone' => 'UTC'], 'charges' => ['taxes' => 0]]);

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 1000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);
    $sub1 = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);
    $sub2 = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);

    $activeInvoice = Invoice::factory()->create([
        'subscription_id' => $sub1->id,
        'number' => 'INV-ACT-1',
        'subscription_fee' => 1000,
        'paid_amount' => 0,
        'due_date' => now()->addDays(10)->toDateString(),
        'status' => Status::Issued->value,
    ]);
    $deletedInvoice = Invoice::factory()->create([
        'subscription_id' => $sub2->id,
        'number' => 'INV-DEL-2',
        'subscription_fee' => 1000,
        'paid_amount' => 0,
        'due_date' => now()->addDays(10)->toDateString(),
        'status' => Status::Issued->value,
    ]);
    $deletedInvoice->deleteQuietly();

    $list = Livewire::test(ListInvoices::class)
        ->assertCanSeeTableRecords([$activeInvoice])
        ->assertCanNotSeeTableRecords([$deletedInvoice]);

    $tabs = $list->instance()->getTabs();
    expect($tabs['all']->getBadge())->toBe('1')
        ->and($tabs['issued']->getBadge())->toBe('1');

    // TrashedFilter 'only' shows deleted invoice and updates tab counts for authorised admin.
    $list->filterTable('trashed', false)
        ->assertCanSeeTableRecords([$deletedInvoice])
        ->assertCanNotSeeTableRecords([$activeInvoice]);

    $trashedTabs = $list->instance()->getTabs();
    expect($trashedTabs['all']->getBadge())->toBe('1')
        ->and($trashedTabs['issued']->getBadge())->toBe('1');

    // Member invoice history excludes deleted invoices by default.
    Livewire::test(InvoicesRelationManager::class, [
        'ownerRecord' => $member,
        'pageClass' => ViewMember::class,
    ])
        ->assertCanSeeTableRecords([$activeInvoice])
        ->assertCanNotSeeTableRecords([$deletedInvoice]);
});

it('restricts deleted invoice visibility, direct URLs, and restoration to authorised users', function (): void {
    $invoice = Invoice::factory()->create(['subscription_fee' => 1000, 'paid_amount' => 0, 'status' => Status::Issued->value]);
    $invoice->deleteQuietly();

    $basicViewer = User::factory()->create();
    $basicViewer->givePermissionTo(['ViewAny:Invoice', 'View:Invoice', 'Update:Invoice']);
    $this->actingAs($basicViewer);

    // Unauthorised user cannot see TrashedFilter or access deleted invoice via direct URL.
    Livewire::test(ListInvoices::class)
        ->assertTableFilterHidden('trashed')
        ->assertCanNotSeeTableRecords([$invoice]);

    $this->get(route('filament.admin.resources.invoices.view', ['record' => $invoice->getKey()]))
        ->assertNotFound();

    // Authorised user can view, cannot edit while trashed, and can restore.
    $this->actingAs($this->admin);
    $this->get(route('filament.admin.resources.invoices.view', ['record' => $invoice->getKey()]))
        ->assertOk();
    $this->get(route('filament.admin.resources.invoices.edit', ['record' => $invoice->getKey()]))
        ->assertForbidden();

    Livewire::test(ListInvoices::class)
        ->filterTable('trashed', false)
        ->callAction(TestAction::make('restore')->table($invoice))
        ->assertHasNoActionErrors();

    expect($invoice->fresh()->trashed())->toBeFalse();
});

it('blocks stale Livewire actions, API mutations, and overdue jobs on deleted invoices', function (): void {
    $invoice = Invoice::factory()->create([
        'subscription_fee' => 1000,
        'paid_amount' => 0,
        'due_date' => now()->addDays(5)->toDateString(),
        'status' => Status::Issued->value,
    ]);

    // Mount payment action BEFORE invoice is deleted (simulates stale open modal).
    $livewire = Livewire::test(ViewInvoice::class, ['record' => $invoice->getKey()])
        ->mountAction('add_payment')
        ->set('mountedActions.0.data.amount', 200);

    $invoice->deleteQuietly();

    $livewire->callMountedAction();
    expect($invoice->fresh()->transactions()->count())->toBe(0)
        ->and((float) $invoice->fresh()->paid_amount)->toBe(0.0);

    // API rejects payment/update on deleted invoice (404 via SoftDeletingScope).
    Sanctum::actingAs($this->admin);
    $this->postJson("/api/v1/invoices/{$invoice->id}/transactions", [
        'type' => 'payment',
        'amount' => 200,
    ])->assertNotFound();

    $this->patchJson("/api/v1/invoices/{$invoice->id}", [
        'discount_note' => 'Tamper deleted',
    ])->assertNotFound();

    // Overdue command ignores deleted invoices.
    DB::table('invoices')->where('id', $invoice->id)->update([
        'due_date' => now()->subDays(5)->toDateString(),
    ]);
    Artisan::call('gymie:invoices', ['--mark-overdue' => true]);
    expect($invoice->fresh()->status)->toBe(Status::Issued);
});

it('protects invoices with recorded payments or refunds from soft-delete and force-delete and preserves admission eligibility', function (): void {
    Helpers::setTestSettingsOverride(['general' => ['currency' => 'INR', 'timezone' => 'UTC'], 'charges' => ['taxes' => 0, 'admission_fee' => 500]]);

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 1000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);
    $subscription = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);

    $paidInvoice = Invoice::factory()->create([
        'subscription_id' => $subscription->id,
        'subscription_fee' => 1000,
        'paid_amount' => 500,
        'status' => Status::Partial->value,
    ]);

    $manager = User::factory()->create();
    $manager->givePermissionTo(['ViewAny:Invoice', 'View:Invoice', 'Delete:Invoice', 'ForceDelete:Invoice']);

    expect($manager->can('delete', $paidInvoice))->toBeFalse()
        ->and($manager->can('forceDelete', $paidInvoice))->toBeFalse()
        ->and(fn () => $paidInvoice->delete())->toThrow(ValidationException::class)
        ->and(fn () => $paidInvoice->forceDelete())->toThrow(ValidationException::class);

    // Refunded invoice is also protected from deletion.
    app(InvoiceTransactionService::class)->refundPaidBalance($paidInvoice, ['occurred_at' => now()]);
    $paidInvoice->refresh();

    expect($manager->can('delete', $paidInvoice))->toBeFalse()
        ->and($manager->can('forceDelete', $paidInvoice))->toBeFalse()
        ->and(fn () => $paidInvoice->delete())->toThrow(ValidationException::class)
        ->and(AdmissionFee::isMemberEligible($member))->toBeFalse();

    // Historical soft-deleted unpaid invoice can still be restored cleanly.
    $unpaidSub = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);
    $unpaidInvoice = Invoice::factory()->create([
        'subscription_id' => $unpaidSub->id,
        'subscription_fee' => 1000,
        'paid_amount' => 0,
        'status' => Status::Issued->value,
    ]);

    $unpaidInvoice->deleteQuietly();
    expect($unpaidInvoice->trashed())->toBeTrue()
        ->and((float) app(AnalyticsService::class)->invoiceStatusTotals()['outstanding'])->toBe(0.0);

    $unpaidInvoice->restore();
    expect($unpaidInvoice->fresh()->trashed())->toBeFalse()
        ->and((float) app(AnalyticsService::class)->invoiceStatusTotals()['outstanding'])->toBe(1000.0);
});

it('prevents independent soft-delete and permanent delete of unpaid, complimentary, or discounted invoices linked to subscriptions', function (): void {
    Helpers::setTestSettingsOverride(['general' => ['currency' => 'INR', 'timezone' => 'UTC'], 'charges' => ['taxes' => 0, 'admission_fee' => 500]]);

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 1000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);

    // 1. Complimentary (zero-total) invoice on first enrolment.
    $complimentarySub = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);
    $complimentaryInvoice = Invoice::factory()->create([
        'subscription_id' => $complimentarySub->id,
        'subscription_fee' => 0,
        'admission_fee' => 0,
        'discount_amount' => 0,
        'paid_amount' => 0,
        'due_date' => now()->addDays(10)->toDateString(),
    ]);

    expect(fn () => $complimentaryInvoice->delete())->toThrow(ValidationException::class)
        ->and(fn () => $complimentaryInvoice->forceDelete())->toThrow(ValidationException::class)
        ->and($complimentaryInvoice->fresh()->trashed())->toBeFalse()
        ->and($complimentarySub->fresh()->trashed())->toBeFalse()
        ->and(AdmissionFee::isMemberEligible($member))->toBeFalse();

    // 2. Fully discounted invoice with waived admission fee.
    $discountedSub = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);
    $discountedInvoice = Invoice::factory()->create([
        'subscription_id' => $discountedSub->id,
        'subscription_fee' => 1000,
        'admission_fee' => 0,
        'configured_admission_fee' => 500,
        'discount_amount' => 1000,
        'paid_amount' => 0,
        'due_date' => now()->addDays(10)->toDateString(),
    ]);

    expect(fn () => $discountedInvoice->delete())->toThrow(ValidationException::class)
        ->and(fn () => $discountedInvoice->forceDelete())->toThrow(ValidationException::class)
        ->and($discountedInvoice->fresh()->trashed())->toBeFalse()
        ->and($discountedSub->fresh()->trashed())->toBeFalse()
        ->and(AdmissionFee::isMemberEligible($member))->toBeFalse();
});
