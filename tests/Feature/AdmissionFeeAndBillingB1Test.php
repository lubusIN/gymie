<?php

use App\Enums\Status;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Helpers\Helpers;
use App\Models\Enquiry;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Billing\AdmissionFee;
use App\Support\Billing\InvoiceCalculator;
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
    Permission::findOrCreate('Adjust:AdmissionFee', 'web');
    Permission::findOrCreate('Create:Subscription', 'web');
    Permission::findOrCreate('ViewAny:Subscription', 'web');
    Permission::findOrCreate('View:Subscription', 'web');

    $this->admin = User::factory()->create()->assignRole('super_admin');
    $this->actingAs($this->admin);
    Filament::setCurrentPanel('admin');
    Sanctum::actingAs($this->admin);
});

afterEach(function (): void {
    Helpers::setTestSettingsOverride(null);
});

it('matches all mandatory Batch B1 financial acceptance scenarios', function (
    bool $isRenewal,
    float $taxRate,
    float $configuredAdmission,
    ?float $appliedAdmission,
    float $discountPct,
    ?float $fixedDiscount,
    float $expectedAdmission,
    float $expectedDiscount,
    float $expectedTax,
    float $expectedTotal,
): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC'],
        'charges' => [
            'taxes' => $taxRate,
            'admission_fee' => $configuredAdmission,
            'discounts' => $discountPct > 0 ? [$discountPct] : [],
        ],
    ]);

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2000, 'days' => 30]);

    if ($isRenewal) {
        $member = Member::factory()->create(['status' => Status::Active]);
        $expired = Subscription::factory()->create([
            'member_id' => $member->id,
            'plan_id' => $plan->id,
            'start_date' => now()->subDays(40)->toDateString(),
            'end_date' => now()->subDays(10)->toDateString(),
            'status' => Status::Expired,
        ]);

        $response = $this->postJson("/api/v1/subscriptions/{$expired->id}/renew", [
            'plan_id' => $plan->id,
            'start_date' => now()->toDateString(),
            'invoice' => [
                'date' => now()->toDateString(),
                'due_date' => now()->addDays(7)->toDateString(),
                'payment_method' => 'cash',
                'discount' => $discountPct ?: null,
                'discount_amount' => $fixedDiscount,
                'paid_amount' => 0,
            ],
        ])->assertOk();

        $invoiceId = $response->json('data.invoice.id');
    } else {
        $member = Member::factory()->create(['status' => Status::Active]);

        $invoicePayload = [
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'payment_method' => 'cash',
            'discount' => $discountPct ?: null,
            'discount_amount' => $fixedDiscount,
            'paid_amount' => 0,
        ];

        if ($appliedAdmission !== null) {
            $invoicePayload['admission_fee'] = $appliedAdmission;
            if ($appliedAdmission < $configuredAdmission) {
                $invoicePayload['admission_fee_adjustment_reason'] = 'Approved waiver';
            }
        }

        $response = $this->postJson('/api/v1/subscriptions', [
            'member_id' => $member->id,
            'plan_id' => $plan->id,
            'start_date' => now()->toDateString(),
            'invoice' => $invoicePayload,
        ])->assertCreated();

        $invoiceId = $response->json('data.invoices.0.id');
    }

    $invoice = Invoice::findOrFail($invoiceId);

    expect((float) $invoice->admission_fee)->toBe($expectedAdmission)
        ->and((float) $invoice->discount_amount)->toBe($expectedDiscount)
        ->and((float) $invoice->tax)->toBe($expectedTax)
        ->and((float) $invoice->total_amount)->toBe($expectedTotal);

    if ($expectedTotal === 0.0) {
        expect($invoice->status)->toBe(Status::Paid)
            ->and((float) $invoice->paid_amount)->toBe(0.0)
            ->and((float) $invoice->due_amount)->toBe(0.0)
            ->and($invoice->transactions()->count())->toBe(0);
    }
})->with([
    'first enrolment' => [false, 18.0, 500.0, null, 0.0, null, 500.0, 0.0, 450.0, 2950.0],
    'first enrolment, 10% discount' => [false, 18.0, 500.0, null, 10.0, null, 500.0, 200.0, 414.0, 2714.0],
    'first enrolment, fee waived' => [false, 18.0, 500.0, 0.0, 0.0, null, 0.0, 0.0, 360.0, 2360.0],
    'renewal' => [true, 18.0, 500.0, null, 0.0, null, 0.0, 0.0, 360.0, 2360.0],
    'renewal, 10% discount' => [true, 18.0, 500.0, null, 10.0, null, 0.0, 200.0, 324.0, 2124.0],
    'renewal, fixed 500 discount' => [true, 18.0, 500.0, null, 0.0, 500.0, 0.0, 500.0, 270.0, 1770.0],
    'first enrolment, 100% membership discount' => [false, 18.0, 500.0, null, 100.0, null, 500.0, 2000.0, 90.0, 590.0],
    'fully complimentary enrolment' => [false, 18.0, 500.0, 0.0, 100.0, null, 0.0, 2000.0, 0.0, 0.0],
    'admission fee reduced to 250, 10% discount' => [false, 18.0, 500.0, 250.0, 10.0, null, 250.0, 200.0, 369.0, 2419.0],
    'zero tax, first enrolment, 10% discount' => [false, 0.0, 500.0, null, 10.0, null, 500.0, 200.0, 0.0, 2300.0],
    'first enrolment, fixed 500 discount' => [false, 18.0, 500.0, null, 0.0, 500.0, 500.0, 500.0, 360.0, 2360.0],
]);

it('reconciles partial payment on total 2714 to balance 714 and keeps zero-total invoices settled without overdue transitions', function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC'],
        'charges' => ['taxes' => 18, 'admission_fee' => 500, 'discounts' => [10, 100]],
    ]);

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);

    $res = $this->postJson('/api/v1/subscriptions', [
        'member_id' => $member->id,
        'plan_id' => $plan->id,
        'start_date' => now()->toDateString(),
        'invoice' => [
            'date' => now()->toDateString(),
            'due_date' => now()->addDays(7)->toDateString(),
            'payment_method' => 'cash',
            'discount' => 10,
            'paid_amount' => 2000,
        ],
    ])->assertCreated();

    $invoice = Invoice::findOrFail($res->json('data.invoices.0.id'));
    expect((float) $invoice->total_amount)->toBe(2714.0)
        ->and((float) $invoice->paid_amount)->toBe(2000.0)
        ->and((float) $invoice->due_amount)->toBe(714.0)
        ->and($invoice->status)->toBe(Status::Partial);

    // Zero-total invoice with past due date must stay Paid and not turn Overdue.
    $compMember = Member::factory()->create(['status' => Status::Active]);
    $compRes = $this->postJson('/api/v1/subscriptions', [
        'member_id' => $compMember->id,
        'plan_id' => $plan->id,
        'start_date' => now()->subDays(10)->toDateString(),
        'invoice' => [
            'date' => now()->subDays(10)->toDateString(),
            'due_date' => now()->subDays(5)->toDateString(),
            'payment_method' => 'cash',
            'discount' => 100,
            'admission_fee' => 0,
            'admission_fee_adjustment_reason' => 'Complimentary',
            'paid_amount' => 0,
        ],
    ])->assertCreated();

    $compInvoice = Invoice::findOrFail($compRes->json('data.invoices.0.id'));
    expect($compInvoice->status)->toBe(Status::Paid);

    Artisan::call('gymie:invoices', ['--mark-overdue' => true]);
    expect($compInvoice->refresh()->status)->toBe(Status::Paid);
});

it('preserves historical v1 invoice calculations after settings and plan price changes while new equivalent v2 invoices use tax after discount', function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC'],
        'charges' => ['taxes' => 18, 'admission_fee' => 0, 'discounts' => [10]],
    ]);

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 1000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);
    $subscription = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);

    // Simulate a pre-B1 historical v1 invoice (tax-before-discount: 1000 - 100 + 180 = 1080).
    $legacyInvoice = Invoice::factory()->create([
        'subscription_id' => $subscription->id,
        'subscription_fee' => 1000,
        'discount' => 10,
        'discount_amount' => 100,
        'tax' => 180,
        'tax_rate' => 18,
        'total_amount' => 1080,
        'due_amount' => 1080,
        'status' => Status::Issued->value,
    ]);
    Invoice::query()->whereKey($legacyInvoice->id)->update([
        'calculation_version' => InvoiceCalculator::CALCULATION_VERSION_LEGACY,
        'tax' => 180,
        'total_amount' => 1080,
        'due_amount' => 1080,
    ]);
    $legacyInvoice->refresh();

    // Update global tax rate, admission fee, and plan price.
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC'],
        'charges' => ['taxes' => 5, 'admission_fee' => 500, 'discounts' => [10]],
    ]);
    $plan->update(['amount' => 2000]);

    Livewire::test(ListInvoices::class)
        ->mountAction(TestAction::make('edit')->table($legacyInvoice))
        ->set('mountedActions.0.data.discount_note', 'Legacy note update')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $legacyInvoice->refresh();
    expect($legacyInvoice->calculationVersion())->toBe(InvoiceCalculator::CALCULATION_VERSION_LEGACY)
        ->and((float) $legacyInvoice->tax)->toBe(180.0)
        ->and((float) $legacyInvoice->total_amount)->toBe(1080.0)
        ->and((float) $legacyInvoice->admission_fee)->toBe(0.0);

    // Newly issued equivalent v2 invoice without admission fee (18% tax, 1000 fee, 100 discount => 1062).
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC'],
        'charges' => ['taxes' => 18, 'admission_fee' => 0, 'discounts' => [10]],
    ]);
    $newSubscription = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);
    $newInvoice = Invoice::create([
        'subscription_id' => $newSubscription->id,
        'date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'payment_method' => 'cash',
        'subscription_fee' => 1000,
        'discount' => 10,
        'discount_amount' => 100,
        'status' => 'issued',
    ])->refresh();

    expect($newInvoice->calculationVersion())->toBe(InvoiceCalculator::CALCULATION_VERSION_TAX_AFTER_DISCOUNT)
        ->and((float) $newInvoice->tax)->toBe(162.0)
        ->and((float) $newInvoice->total_amount)->toBe(1062.0);
});

it('enforces admission fee eligibility across cancelled, waived, zero-fee, imported, and enquiry-converted members', function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC'],
        'charges' => ['taxes' => 18, 'admission_fee' => 500],
    ]);

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2000, 'days' => 30]);

    // 1. Cancelled-only enrolment does not consume eligibility.
    $cancelledMember = Member::factory()->create(['status' => Status::Active]);
    $cancelledSub = Subscription::factory()->create(['member_id' => $cancelledMember->id, 'plan_id' => $plan->id]);
    Invoice::factory()->create(['subscription_id' => $cancelledSub->id, 'status' => Status::Cancelled->value]);
    expect(AdmissionFee::isMemberEligible($cancelledMember))->toBeTrue();

    // 2. Rolled-back enrolment does not consume eligibility.
    $rolledBackMember = Member::factory()->create(['status' => Status::Active]);
    try {
        DB::transaction(function () use ($rolledBackMember, $plan): void {
            $sub = Subscription::factory()->create(['member_id' => $rolledBackMember->id, 'plan_id' => $plan->id]);
            Invoice::factory()->create(['subscription_id' => $sub->id, 'status' => Status::Issued->value]);
            throw new RuntimeException('Simulated failure');
        });
    } catch (RuntimeException) {
    }
    expect(AdmissionFee::isMemberEligible($rolledBackMember))->toBeTrue();

    // 3. Waived first admission fee consumes eligibility so a later subscription is not charged again.
    $waivedMember = Member::factory()->create(['status' => Status::Active]);
    $this->postJson('/api/v1/subscriptions', [
        'member_id' => $waivedMember->id,
        'plan_id' => $plan->id,
        'start_date' => now()->toDateString(),
        'invoice' => [
            'payment_method' => 'cash',
            'admission_fee' => 0,
            'admission_fee_adjustment_reason' => 'Opening promo',
        ],
    ])->assertCreated();
    expect(AdmissionFee::isMemberEligible($waivedMember))->toBeFalse();

    // 4. Member enrolled while admission_fee = 0 is not charged later when setting changes to 500.
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC'],
        'charges' => ['taxes' => 18, 'admission_fee' => 0],
    ]);
    $zeroSettingMember = Member::factory()->create(['status' => Status::Active]);
    $this->postJson('/api/v1/subscriptions', [
        'member_id' => $zeroSettingMember->id,
        'plan_id' => $plan->id,
        'start_date' => now()->toDateString(),
        'invoice' => ['payment_method' => 'cash'],
    ])->assertCreated();

    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC'],
        'charges' => ['taxes' => 18, 'admission_fee' => 500],
    ]);
    expect(AdmissionFee::applicableForMember($zeroSettingMember))->toBe(0.0);

    // 5. Enquiry-converted member without prior subscription is eligible.
    $enquiry = Enquiry::factory()->create();
    $convertedMember = Member::factory()->create(['status' => Status::Active]);
    $enquiry->convertTo($convertedMember);
    expect(AdmissionFee::applicableForMember($convertedMember))->toBe(500.0);
});

it('rejects unauthorized admission fee waivers, missing reasons, and clears stale adjustments on member change', function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC'],
        'charges' => ['taxes' => 18, 'admission_fee' => 500],
    ]);

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2000, 'days' => 30]);
    $eligibleMember = Member::factory()->create(['status' => Status::Active]);
    $existingMember = Member::factory()->create(['status' => Status::Active]);
    Subscription::factory()->create(['member_id' => $existingMember->id, 'plan_id' => $plan->id]);

    // Staff without Adjust:AdmissionFee cannot waive via API.
    $staff = User::factory()->create();
    $staff->givePermissionTo(['Create:Subscription', 'ViewAny:Subscription', 'View:Subscription']);
    Sanctum::actingAs($staff);

    $this->postJson('/api/v1/subscriptions', [
        'member_id' => $eligibleMember->id,
        'plan_id' => $plan->id,
        'start_date' => now()->toDateString(),
        'invoice' => [
            'payment_method' => 'cash',
            'admission_fee' => 0,
            'admission_fee_adjustment_reason' => 'Unauthorized',
        ],
    ])->assertForbidden();

    // Missing reason rejected with 422 even for admin.
    Sanctum::actingAs($this->admin);
    $this->postJson('/api/v1/subscriptions', [
        'member_id' => $eligibleMember->id,
        'plan_id' => $plan->id,
        'start_date' => now()->toDateString(),
        'invoice' => [
            'payment_method' => 'cash',
            'admission_fee' => 250,
        ],
    ])->assertUnprocessable();

    // Changing member in SubscriptionForm clears stale adjustment and recalculates eligibility.
    $form = Livewire::test(ListSubscriptions::class)
        ->mountAction('create')
        ->set('mountedActions.0.data.plan_id', $plan->id)
        ->set('mountedActions.0.data.member_id', $eligibleMember->id);

    $invKey = array_key_first($form->get('mountedActions.0.data.invoices'));
    $form->set("mountedActions.0.data.invoices.{$invKey}.admission_fee", 250)
        ->set("mountedActions.0.data.invoices.{$invKey}.admission_fee_adjustment_reason", 'Temp reason')
        ->set('mountedActions.0.data.member_id', $existingMember->id);

    expect((float) $form->get("mountedActions.0.data.invoices.{$invKey}.admission_fee"))->toBe(0.0)
        ->and($form->get("mountedActions.0.data.invoices.{$invKey}.admission_fee_adjustment_reason"))->toBeNull()
        ->and((float) $form->get("mountedActions.0.data.invoices.{$invKey}.total_amount"))->toBe(2360.0);
});

it('does not re-enable admission fee after refund or soft-deletion of a qualifying subscription and protects internal audit fields in API', function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC'],
        'charges' => ['taxes' => 18, 'admission_fee' => 500],
    ]);

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2000, 'days' => 30]);

    // Refunded qualifying enrolment still consumes eligibility.
    $refundedMember = Member::factory()->create(['status' => Status::Active]);
    $refundedSub = Subscription::factory()->create(['member_id' => $refundedMember->id, 'plan_id' => $plan->id]);
    Invoice::factory()->create(['subscription_id' => $refundedSub->id, 'status' => Status::Refund->value]);
    expect(AdmissionFee::isMemberEligible($refundedMember))->toBeFalse();

    // Historically soft-deleted qualifying subscription still consumes eligibility.
    $deletedSubMember = Member::factory()->create(['status' => Status::Active]);
    $deletedSub = Subscription::factory()->create(['member_id' => $deletedSubMember->id, 'plan_id' => $plan->id]);
    Invoice::factory()->create(['subscription_id' => $deletedSub->id, 'status' => Status::Paid->value]);
    $deletedSub->deleteQuietly();
    expect(AdmissionFee::isMemberEligible($deletedSubMember))->toBeFalse();

    // Negative subscription_fee is rejected rather than settled as a $0 Paid invoice.
    expect(fn () => Invoice::create([
        'subscription_id' => $refundedSub->id,
        'date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'payment_method' => 'cash',
        'subscription_fee' => -100,
        'status' => 'issued',
    ]))->toThrow(ValidationException::class);

    // Internal adjustment metadata is omitted for users without Adjust:AdmissionFee.
    $eligibleMember = Member::factory()->create(['status' => Status::Active]);
    $created = $this->postJson('/api/v1/subscriptions', [
        'member_id' => $eligibleMember->id,
        'plan_id' => $plan->id,
        'start_date' => now()->toDateString(),
        'invoice' => [
            'payment_method' => 'cash',
            'admission_fee' => 250,
            'admission_fee_adjustment_reason' => 'Internal staff promo',
        ],
    ])->assertCreated();

    $invoiceId = $created->json('data.invoices.0.id');

    $viewer = User::factory()->create();
    Permission::findOrCreate('View:Invoice', 'web');
    $viewer->givePermissionTo('View:Invoice');
    $this->actingAs($viewer);
    Sanctum::actingAs($viewer);

    $this->getJson("/api/v1/invoices/{$invoiceId}")
        ->assertOk()
        ->assertJsonMissingPath('data.configured_admission_fee')
        ->assertJsonMissingPath('data.admission_fee_adjustment_reason')
        ->assertJsonMissingPath('data.calculation_version')
        ->assertJsonPath('data.admission_fee', 250);
});
