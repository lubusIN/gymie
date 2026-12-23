<?php

use App\Enums\Status;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Filament\Resources\Subscriptions\Pages\ViewSubscription;
use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Analytics\AnalyticsService;
use App\Services\Invoices\InvoiceTransactionService;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        'ViewAny:Subscription',
        'View:Subscription',
        'Update:Subscription',
        'Delete:Subscription',
        'Restore:Subscription',
        'RestoreAny:Subscription',
        'ForceDelete:Subscription',
        'ForceDeleteAny:Subscription',
        'ViewAny:Invoice',
        'View:Invoice',
        'Delete:Invoice',
        'Restore:Invoice',
        'RestoreAny:Invoice',
        'ForceDelete:Invoice',
        'ForceDeleteAny:Invoice',
    ] as $perm) {
        Permission::findOrCreate($perm, 'web');
    }

    $this->admin = User::factory()->create()->assignRole('super_admin');
    $this->manager = User::factory()->create();
    $this->manager->givePermissionTo([
        'ViewAny:Subscription',
        'View:Subscription',
        'Update:Subscription',
        'Delete:Subscription',
        'Restore:Subscription',
        'RestoreAny:Subscription',
        'ForceDelete:Subscription',
        'ForceDeleteAny:Subscription',
        'ViewAny:Invoice',
        'View:Invoice',
        'Delete:Invoice',
        'Restore:Invoice',
        'RestoreAny:Invoice',
        'ForceDelete:Invoice',
        'ForceDeleteAny:Invoice',
    ]);

    $this->actingAs($this->admin);
});

it('blocks soft-delete and force-delete of subscriptions with any associated invoice across statuses and discount states', function (string $scenario): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC'],
        'charges' => ['taxes' => 0, 'admission_fee' => 500],
    ]);

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 1000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);

    $subStatus = match ($scenario) {
        'expired_sub' => Status::Expired,
        'renewed_sub' => Status::Renewed,
        default => Status::Ongoing,
    };

    $subscription = Subscription::factory()->create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
        'status' => $subStatus->value,
    ]);

    $invoiceAttrs = match ($scenario) {
        'complimentary' => ['subscription_fee' => 0, 'admission_fee' => 0, 'discount_amount' => 0],
        'fully_discounted' => ['subscription_fee' => 1000, 'admission_fee' => 0, 'discount_amount' => 1000],
        'waived_admission' => ['subscription_fee' => 1000, 'admission_fee' => 0, 'configured_admission_fee' => 500, 'discount_amount' => 0],
        default => ['subscription_fee' => 1000, 'admission_fee' => 0, 'discount_amount' => 0],
    };

    $invoice = Invoice::factory()->create([
        'subscription_id' => $subscription->id,
        'paid_amount' => 0,
        'due_date' => now()->addDays(10)->toDateString(),
        'status' => Status::Issued->value,
        ...$invoiceAttrs,
    ]);

    $txService = app(InvoiceTransactionService::class);
    if ($scenario === 'partial') {
        $txService->record($invoice, ['type' => 'payment', 'amount' => 400, 'occurred_at' => now()]);
    } elseif ($scenario === 'paid') {
        $txService->record($invoice, ['type' => 'payment', 'amount' => 1000, 'occurred_at' => now()]);
    } elseif ($scenario === 'refunded') {
        $txService->record($invoice, ['type' => 'payment', 'amount' => 1000, 'occurred_at' => now()]);
        $txService->refundPaidBalance($invoice->fresh(), ['occurred_at' => now()]);
    } elseif ($scenario === 'cancelled') {
        $txService->cancelUnpaid($invoice);
    } elseif ($scenario === 'soft_deleted_invoice') {
        $invoice->deleteQuietly();
    } elseif ($scenario === 'soft_deleted_sub_with_payment') {
        $txService->record($invoice, ['type' => 'payment', 'amount' => 500, 'occurred_at' => now()]);
        $subscription->deleteQuietly();
    }

    expect($this->manager->can('delete', $subscription))->toBeFalse()
        ->and($this->manager->can('forceDelete', $subscription))->toBeFalse()
        ->and(fn () => $subscription->delete())->toThrow(ValidationException::class)
        ->and(fn () => $subscription->forceDelete())->toThrow(ValidationException::class);

    Sanctum::actingAs($this->admin);
    if (! $subscription->fresh()->trashed()) {
        $this->deleteJson("/api/v1/subscriptions/{$subscription->id}")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('subscription');
    } else {
        $this->deleteJson("/api/v1/subscriptions/{$subscription->id}/force")
            ->assertUnprocessable()
            ->assertJsonValidationErrors('subscription');
    }

    expect(Subscription::withTrashed()->find($subscription->id))->not->toBeNull()
        ->and(Invoice::withTrashed()->find($invoice->id))->not->toBeNull();
})->with([
    'unpaid',
    'partial',
    'paid',
    'refunded',
    'cancelled',
    'complimentary',
    'fully_discounted',
    'waived_admission',
    'expired_sub',
    'renewed_sub',
    'soft_deleted_invoice',
    'soft_deleted_sub_with_payment',
]);

it('allows deleting and restoring unlinked subscriptions and prevents partial bulk deletion when mixed with invoiced subscriptions', function (): void {
    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 1000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);

    $unlinked = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);
    $invoiced = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);
    Invoice::factory()->create(['subscription_id' => $invoiced->id, 'subscription_fee' => 1000, 'paid_amount' => 0]);

    // UI hides DeleteAction on invoiced subscription and shows it on unlinked subscription.
    Livewire::test(ListSubscriptions::class)
        ->assertTableActionVisible('delete', $unlinked)
        ->assertTableActionHidden('delete', $invoiced);

    Livewire::test(ViewSubscription::class, ['record' => $invoiced->getKey()])
        ->assertActionHidden('delete');

    // Mixed bulk delete halts cleanly without deleting the unlinked subscription.
    Livewire::test(ListSubscriptions::class)
        ->callTableBulkAction('delete', [$unlinked, $invoiced])
        ->assertNotified(__('app.validation.subscription_has_invoice'));

    expect($unlinked->fresh()->trashed())->toBeFalse()
        ->and($invoiced->fresh()->trashed())->toBeFalse();

    // Unlinked subscription can still be deleted and restored individually.
    expect($this->manager->can('delete', $unlinked))->toBeTrue();
    $unlinked->delete();
    expect($unlinked->fresh()->trashed())->toBeTrue();

    $unlinked->restore();
    expect($unlinked->fresh()->trashed())->toBeFalse();
});

it('blocks soft-delete and force-delete of invoices linked to subscriptions across all subscription states and API endpoints', function (string $subState): void {
    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 1000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);

    $status = match ($subState) {
        'expiring' => Status::Expiring,
        'expired' => Status::Expired,
        'renewed' => Status::Renewed,
        default => Status::Ongoing,
    };

    $subscription = Subscription::factory()->create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
        'status' => $status->value,
    ]);

    $invoice = Invoice::factory()->create([
        'subscription_id' => $subscription->id,
        'subscription_fee' => 1000,
        'paid_amount' => 0,
        'due_date' => now()->addDays(10)->toDateString(),
        'status' => Status::Issued->value,
    ]);

    if ($subState === 'soft_deleted') {
        $subscription->deleteQuietly();
    }

    $baselineOutstanding = (float) app(AnalyticsService::class)->invoiceStatusTotals()['outstanding'];

    expect($this->manager->can('delete', $invoice))->toBeFalse()
        ->and($this->manager->can('forceDelete', $invoice))->toBeFalse()
        ->and(fn () => $invoice->delete())->toThrow(ValidationException::class)
        ->and(fn () => $invoice->forceDelete())->toThrow(ValidationException::class);

    Livewire::test(ListInvoices::class)
        ->assertTableActionHidden('delete', $invoice);

    Sanctum::actingAs($this->admin);
    $this->deleteJson("/api/v1/invoices/{$invoice->id}")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('invoice');

    $invoice->deleteQuietly();
    $this->deleteJson("/api/v1/invoices/{$invoice->id}/force")
        ->assertUnprocessable()
        ->assertJsonValidationErrors('invoice');

    $invoice->restore();
    expect($invoice->fresh()->trashed())->toBeFalse()
        ->and((float) app(AnalyticsService::class)->invoiceStatusTotals()['outstanding'])->toBe($baselineOutstanding);
})->with(['ongoing', 'expiring', 'expired', 'renewed', 'soft_deleted']);

it('enforces restrictive database foreign keys against direct SQL parent deletion', function (): void {
    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 1000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);
    $subscription = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);
    $invoice = Invoice::factory()->create(['subscription_id' => $subscription->id, 'subscription_fee' => 1000, 'paid_amount' => 0]);

    app(InvoiceTransactionService::class)->record($invoice, [
        'type' => 'payment',
        'amount' => 500,
        'occurred_at' => now(),
    ]);

    expect(fn () => DB::table('invoices')->where('id', $invoice->id)->delete())->toThrow(QueryException::class)
        ->and(fn () => DB::table('subscriptions')->where('id', $subscription->id)->delete())->toThrow(QueryException::class)
        ->and(fn () => DB::table('members')->where('id', $member->id)->delete())->toThrow(QueryException::class);

    expect(Member::query()->whereKey($member->id)->exists())->toBeTrue()
        ->and(Subscription::query()->whereKey($subscription->id)->exists())->toBeTrue()
        ->and(Invoice::query()->whereKey($invoice->id)->exists())->toBeTrue()
        ->and($invoice->transactions()->count())->toBe(1);
});
