<?php

use App\Enums\Status;
use App\Filament\Resources\Subscriptions\Pages\EditSubscription;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Invoices\InvoiceTransactionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        'Create:Subscription',
        'Update:Subscription',
        'ViewAny:Invoice',
        'View:Invoice',
        'Update:Invoice',
    ] as $perm) {
        Permission::findOrCreate($perm, 'web');
    }

    $this->admin = User::factory()->create()->assignRole('super_admin');
    $this->staff = User::factory()->create();
    $this->staff->givePermissionTo([
        'ViewAny:Subscription',
        'View:Subscription',
        'Create:Subscription',
        'Update:Subscription',
    ]);

    $this->actingAs($this->admin);
});

it('rejects member and plan reassignment after invoicing across invoice states and API without partial updates', function (string $scenario): void {
    $service = Service::factory()->create();
    $planA = Plan::factory()->create(['service_id' => $service->id, 'amount' => 1000, 'days' => 30]);
    $planB = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2500, 'days' => 60]);
    $memberA = Member::factory()->create(['status' => Status::Active]);
    $memberB = Member::factory()->create(['status' => Status::Active]);

    $subscription = Subscription::factory()->create([
        'member_id' => $memberA->id,
        'plan_id' => $planA->id,
        'start_date' => '2026-06-01',
        'end_date' => '2026-06-30',
        'status' => Status::Ongoing->value,
    ]);

    $invoice = Invoice::factory()->create([
        'subscription_id' => $subscription->id,
        'subscription_fee' => $scenario === 'complimentary' ? 0 : 1000,
        'admission_fee' => 0,
        'discount_amount' => 0,
        'paid_amount' => 0,
        'due_date' => '2026-06-15',
        'status' => Status::Issued->value,
    ]);

    $txService = app(InvoiceTransactionService::class);
    if ($scenario === 'paid') {
        $txService->record($invoice, ['type' => 'payment', 'amount' => 1000, 'occurred_at' => now()]);
    } elseif ($scenario === 'refunded') {
        $txService->record($invoice, ['type' => 'payment', 'amount' => 1000, 'occurred_at' => now()]);
        $txService->refundPaidBalance($invoice->fresh(), ['occurred_at' => now()]);
    } elseif ($scenario === 'cancelled') {
        $txService->cancelUnpaid($invoice);
    } elseif ($scenario === 'soft_deleted') {
        $invoice->deleteQuietly();
    }

    $originalTotal = (string) $invoice->fresh()->total_amount;

    // Model-level rejection (even when triggered by super_admin) does not partially update dates.
    expect(fn () => $subscription->update([
        'member_id' => $memberB->id,
        'plan_id' => $planB->id,
        'start_date' => '2026-07-01',
    ]))->toThrow(ValidationException::class);

    $subscription->refresh();
    expect($subscription->member_id)->toBe($memberA->id)
        ->and($subscription->plan_id)->toBe($planA->id)
        ->and($subscription->start_date->toDateString())->toBe('2026-06-01');

    // API PUT/PATCH rejects reassignment without partial date update.
    Sanctum::actingAs($this->staff);
    $this->patchJson("/api/v1/subscriptions/{$subscription->id}", [
        'member_id' => $memberB->id,
        'start_date' => '2026-07-01',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('member_id');

    $this->putJson("/api/v1/subscriptions/{$subscription->id}", [
        'plan_id' => $planB->id,
        'start_date' => '2026-07-01',
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('plan_id');

    // Super admin API attempt is also rejected.
    Sanctum::actingAs($this->admin);
    $this->patchJson("/api/v1/subscriptions/{$subscription->id}", [
        'member_id' => $memberB->id,
        'plan_id' => $planB->id,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors(['member_id', 'plan_id']);

    // Equivalent unchanged IDs and date-only updates succeed, leaving invoice unchanged.
    $this->patchJson("/api/v1/subscriptions/{$subscription->id}", [
        'member_id' => (string) $memberA->id,
        'plan_id' => (string) $planA->id,
        'start_date' => '2026-06-02',
        'end_date' => '2026-07-01',
    ])->assertOk();

    $subscription->refresh();
    expect($subscription->member_id)->toBe($memberA->id)
        ->and($subscription->plan_id)->toBe($planA->id)
        ->and($subscription->start_date->toDateString())->toBe('2026-06-02')
        ->and((string) $invoice->fresh()->total_amount)->toBe($originalTotal);
})->with(['unpaid', 'paid', 'complimentary', 'refunded', 'cancelled', 'soft_deleted']);

it('disables member and plan fields on Filament edit interfaces for invoiced subscriptions while allowing date edits and uninvoiced edits', function (): void {
    $service = Service::factory()->create();
    $planA = Plan::factory()->create(['service_id' => $service->id, 'amount' => 1000, 'days' => 30]);
    $planB = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2000, 'days' => 60]);
    $memberA = Member::factory()->create(['status' => Status::Active]);
    $memberB = Member::factory()->create(['status' => Status::Active]);

    $invoicedSub = Subscription::factory()->create([
        'member_id' => $memberA->id,
        'plan_id' => $planA->id,
        'start_date' => '2026-06-01',
        'end_date' => '2026-06-30',
        'status' => Status::Ongoing->value,
    ]);
    Invoice::factory()->create([
        'subscription_id' => $invoicedSub->id,
        'subscription_fee' => 1000,
        'paid_amount' => 0,
    ]);

    $uninvoicedSub = Subscription::factory()->create([
        'member_id' => $memberA->id,
        'plan_id' => $planA->id,
        'start_date' => '2026-06-01',
        'end_date' => '2026-06-30',
        'status' => Status::Ongoing->value,
    ]);

    // EditSubscription page: member_id and plan_id disabled for invoiced, enabled for uninvoiced.
    Livewire::test(EditSubscription::class, ['record' => $invoicedSub->getKey()])
        ->assertFormFieldDisabled('member_id')
        ->assertFormFieldDisabled('plan_id')
        ->assertFormFieldEnabled('start_date')
        ->fillForm([
            'start_date' => '2026-06-05',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($invoicedSub->fresh()->start_date->toDateString())->toBe('2026-06-05')
        ->and($invoicedSub->fresh()->member_id)->toBe($memberA->id)
        ->and($invoicedSub->fresh()->plan_id)->toBe($planA->id);

    Livewire::test(EditSubscription::class, ['record' => $uninvoicedSub->getKey()])
        ->assertFormFieldEnabled('member_id')
        ->assertFormFieldEnabled('plan_id')
        ->fillForm([
            'member_id' => $memberB->id,
            'plan_id' => $planB->id,
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($uninvoicedSub->fresh()->member_id)->toBe($memberB->id)
        ->and($uninvoicedSub->fresh()->plan_id)->toBe($planB->id);

    // ListSubscriptions modal: stale edit submission rejected if invoice created after modal opened.
    $staleSub = Subscription::factory()->create([
        'member_id' => $memberA->id,
        'plan_id' => $planA->id,
        'start_date' => '2026-06-01',
        'end_date' => '2026-06-30',
        'status' => Status::Ongoing->value,
    ]);

    $livewire = Livewire::test(ListSubscriptions::class)
        ->mountTableAction('edit', $staleSub)
        ->set('mountedActions.0.data.member_id', $memberB->id)
        ->set('mountedActions.0.data.plan_id', $planB->id)
        ->set('mountedActions.0.data.start_date', '2026-06-10');

    Invoice::factory()->create([
        'subscription_id' => $staleSub->id,
        'subscription_fee' => 1000,
        'paid_amount' => 0,
    ]);

    $livewire->callMountedTableAction();

    expect($staleSub->fresh()->member_id)->toBe($memberA->id)
        ->and($staleSub->fresh()->plan_id)->toBe($planA->id);
});

it('rejects inverse invoice subscription_id reassignment and preserves creation and renewal', function (): void {
    Helpers::setTestSettingsOverride(['general' => ['currency' => 'INR', 'timezone' => 'UTC'], 'charges' => ['taxes' => 0]]);

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 1000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);

    $sub1 = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);
    $sub2 = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);

    $invoice = Invoice::factory()->create([
        'subscription_id' => $sub1->id,
        'subscription_fee' => 1000,
        'paid_amount' => 0,
    ]);

    expect(fn () => $invoice->update(['subscription_id' => $sub2->id]))
        ->toThrow(ValidationException::class)
        ->and($invoice->fresh()->subscription_id)->toBe($sub1->id);
});
