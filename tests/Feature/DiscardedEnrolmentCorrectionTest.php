<?php

use App\Enums\CommunicationDeliveryStatus;
use App\Enums\CommunicationTemplateKey;
use App\Enums\Status;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Helpers\Helpers;
use App\Models\CommunicationAutomation;
use App\Models\CommunicationDelivery;
use App\Models\CommunicationTemplate;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Analytics\AnalyticsService;
use App\Services\Communication\CommunicationService;
use App\Services\Email\InvoiceEmailSender;
use App\Services\Invoices\InvoiceTransactionService;
use App\Services\Subscriptions\SubscriptionRenewalService;
use App\Support\Analytics\AnalyticsDateRange;
use App\Support\Billing\AdmissionFee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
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
    $this->unauthorised = User::factory()->create();
    $this->actingAs($this->admin);
});

afterEach(function (): void {
    Helpers::setTestSettingsOverride(null);
});

it('allows expiring upcoming subscriptions only after invoice cancellation without financial activity and prevents scheduled reactivation', function (): void {
    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);

    $upcoming = Subscription::factory()->create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
        'start_date' => now()->addDays(5)->toDateString(),
        'end_date' => now()->addDays(34)->toDateString(),
        'status' => Status::Upcoming->value,
    ]);
    $invoice = Invoice::factory()->create([
        'subscription_id' => $upcoming->id,
        'subscription_fee' => 2000,
        'paid_amount' => 0,
        'due_date' => now()->addDays(5)->toDateString(),
        'status' => Status::Issued->value,
    ]);

    // Uncancelled upcoming subscription cannot be marked expired.
    Livewire::test(ListSubscriptions::class)
        ->assertTableActionHidden('mark_expired', $upcoming);

    expect(fn () => $upcoming->update(['status' => Status::Expired->value]))
        ->toThrow(ValidationException::class);

    Sanctum::actingAs($this->admin);
    $this->patchJson("/api/v1/subscriptions/{$upcoming->id}", ['status' => Status::Expired->value])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('status');

    // Paid upcoming subscription also cannot be marked expired.
    $paidSub = Subscription::factory()->create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
        'start_date' => now()->addDays(10)->toDateString(),
        'end_date' => now()->addDays(39)->toDateString(),
        'status' => Status::Upcoming->value,
    ]);
    $paidInvoice = Invoice::factory()->create([
        'subscription_id' => $paidSub->id,
        'subscription_fee' => 2000,
        'paid_amount' => 0,
        'status' => Status::Issued->value,
    ]);
    app(InvoiceTransactionService::class)->record($paidInvoice, [
        'type' => 'payment',
        'amount' => 500,
        'occurred_at' => now(),
    ]);
    expect(fn () => $paidSub->update(['status' => Status::Expired->value]))
        ->toThrow(ValidationException::class);

    // Cancel the unpaid invoice -> mark_expired becomes visible and succeeds.
    expect(app(InvoiceTransactionService::class)->cancelUnpaid($invoice))->toBeTrue();

    // Unauthorised API user is still rejected.
    Sanctum::actingAs($this->unauthorised);
    $this->patchJson("/api/v1/subscriptions/{$upcoming->id}", ['status' => Status::Expired->value])
        ->assertForbidden();

    $this->actingAs($this->admin);

    Livewire::test(ListSubscriptions::class)
        ->assertTableActionVisible('mark_expired', $upcoming)
        ->callTableAction('mark_expired', $upcoming)
        ->assertHasNoTableActionErrors();

    expect($upcoming->fresh()->status)->toBe(Status::Expired);

    // Scheduled status sync before and after original start_date must NOT reactivate the discarded subscription.
    Artisan::call('gymie:subscriptions');
    expect($upcoming->fresh()->status)->toBe(Status::Expired);

    Carbon::setTestNow(now()->addDays(6));
    try {
        Artisan::call('gymie:subscriptions');
        expect($upcoming->fresh()->status)->toBe(Status::Expired)
            ->and($member->currentSubscriptionAt(now()))->toBeNull();
    } finally {
        Carbon::setTestNow();
    }
});

it('excludes manually expired and discarded enrolments from active metrics, expired-not-renewed, and renewal eligibility', function (): void {
    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2000, 'days' => 30]);
    $memberDiscarded = Member::factory()->create(['status' => Status::Active]);
    $memberWithReplacement = Member::factory()->create(['status' => Status::Active]);
    $memberLegitExpired = Member::factory()->create(['status' => Status::Active]);

    // 1. Discarded enrolment (expired + cancelled invoice, no replacement).
    $discardedSub = Subscription::factory()->create([
        'member_id' => $memberDiscarded->id,
        'plan_id' => $plan->id,
        'start_date' => now()->subDay()->toDateString(),
        'end_date' => now()->addDays(20)->toDateString(),
        'status' => Status::Ongoing->value,
    ]);
    $discardedInv = Invoice::factory()->create([
        'subscription_id' => $discardedSub->id,
        'subscription_fee' => 2000,
        'paid_amount' => 0,
        'status' => Status::Issued->value,
    ]);
    app(InvoiceTransactionService::class)->cancelUnpaid($discardedInv);
    $discardedSub->update(['status' => Status::Expired->value]);

    // 2. Member with a discarded upcoming enrolment AND a valid active subscription.
    $discardedUpcoming = Subscription::factory()->create([
        'member_id' => $memberWithReplacement->id,
        'plan_id' => $plan->id,
        'start_date' => now()->addDays(5)->toDateString(),
        'end_date' => now()->addDays(34)->toDateString(),
        'status' => Status::Upcoming->value,
    ]);
    $discardedUpcomingInv = Invoice::factory()->create([
        'subscription_id' => $discardedUpcoming->id,
        'subscription_fee' => 2000,
        'paid_amount' => 0,
        'status' => Status::Issued->value,
    ]);
    app(InvoiceTransactionService::class)->cancelUnpaid($discardedUpcomingInv);
    $discardedUpcoming->update(['status' => Status::Expired->value]);

    $validActive = Subscription::factory()->create([
        'member_id' => $memberWithReplacement->id,
        'plan_id' => $plan->id,
        'start_date' => now()->subDays(25)->toDateString(),
        'end_date' => now()->addDays(4)->toDateString(),
        'status' => Status::Expiring->value,
    ]);
    Invoice::factory()->create([
        'subscription_id' => $validActive->id,
        'subscription_fee' => 2000,
        'paid_amount' => 0,
        'status' => Status::Paid->value,
    ]);

    // 3. Legitimate expired subscription (with paid invoice) remains renewable and counted in expired_not_renewed.
    $legitExpired = Subscription::factory()->create([
        'member_id' => $memberLegitExpired->id,
        'plan_id' => $plan->id,
        'start_date' => now()->subDays(35)->toDateString(),
        'end_date' => now()->subDays(5)->toDateString(),
        'status' => Status::Expired->value,
    ]);
    Invoice::factory()->create([
        'subscription_id' => $legitExpired->id,
        'subscription_fee' => 2000,
        'paid_amount' => 0,
        'status' => Status::Paid->value,
    ]);

    $range = AnalyticsDateRange::fromFilters([
        'from' => now()->subDays(40)->toDateString(),
        'to' => now()->addDays(40)->toDateString(),
    ], 'UTC');
    $metrics = app(AnalyticsService::class)->membershipMetrics($range);

    expect($metrics['active_members'])->toBe(1)
        ->and($metrics['expired_not_renewed'])->toBe(1);

    // Discarded enrolment cannot be renewed via UI or service.
    Livewire::test(ListSubscriptions::class)
        ->assertTableActionHidden('renew', $discardedSub)
        ->assertTableActionVisible('renew', $legitExpired)
        ->assertTableActionVisible('renew', $validActive);

    expect(fn () => app(SubscriptionRenewalService::class)->renew($discardedSub, [
        'plan_id' => $plan->id,
        'start_date' => now()->addDays(21)->toDateString(),
    ]))->toThrow(ValidationException::class);

    // Discarded upcoming subscription does NOT block renewing $validActive!
    $renewed = app(SubscriptionRenewalService::class)->renew($validActive, [
        'plan_id' => $plan->id,
        'start_date' => now()->addDays(5)->toDateString(),
    ]);
    expect($renewed['subscription']->exists)->toBeTrue();
});

it('suppresses obsolete membership expiration emails and skips cancelled invoice-issued deliveries', function (): void {
    Mail::fake();
    Queue::fake();

    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC'],
        'notifications' => [
            'email' => ['enabled' => true],
            'automation' => [
                CommunicationTemplateKey::InvoiceIssued->value => true,
                CommunicationTemplateKey::MembershipExpired->value => true,
            ],
        ],
    ]);

    $issuedTemplate = CommunicationTemplate::query()
        ->where('key', CommunicationTemplateKey::InvoiceIssued->value)
        ->firstOrFail();
    $expiredTemplate = CommunicationTemplate::query()
        ->where('key', CommunicationTemplateKey::MembershipExpired->value)
        ->firstOrFail();
    CommunicationAutomation::query()->updateOrCreate(
        ['event' => CommunicationTemplateKey::InvoiceIssued->value],
        ['communication_template_id' => $issuedTemplate->id, 'is_enabled' => true],
    );
    CommunicationAutomation::query()->updateOrCreate(
        ['event' => CommunicationTemplateKey::MembershipExpired->value],
        ['communication_template_id' => $expiredTemplate->id, 'is_enabled' => true],
    );

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active, 'email' => 'member@example.com']);

    // 1. Discarded enrolment: queued InvoiceIssued + manual expiration -> no MembershipExpired queued, InvoiceIssued skipped on send/retry.
    $discardedSub = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id, 'status' => Status::Ongoing->value]);
    $cancelledInv = Invoice::factory()->create([
        'subscription_id' => $discardedSub->id,
        'subscription_fee' => 2000,
        'paid_amount' => 0,
        'status' => Status::Issued->value,
    ]);

    $queuedInvoiceDelivery = CommunicationDelivery::query()
        ->where('related_type', Invoice::class)
        ->where('related_id', $cancelledInv->id)
        ->firstOrFail();

    app(InvoiceTransactionService::class)->cancelUnpaid($cancelledInv);
    $discardedSub->update(['status' => Status::Expired->value]);

    expect(CommunicationDelivery::query()
        ->where('related_type', Subscription::class)
        ->where('related_id', $discardedSub->id)
        ->where('communication_template_id', $expiredTemplate->id)
        ->exists())->toBeFalse();

    // Pending InvoiceIssued delivery is skipped when processed (and on retry).
    app(InvoiceEmailSender::class)->sendInvoiceIssuedEmail(
        invoiceId: $cancelledInv->id,
        toEmail: 'member@example.com',
        deliveryId: $queuedInvoiceDelivery->id,
        attemptVersion: (int) $queuedInvoiceDelivery->attempt_version,
    );
    expect($queuedInvoiceDelivery->fresh()->status)->toBe(CommunicationDeliveryStatus::Skipped);
    Mail::assertNothingSent();

    // 2. Legitimate expiration (paid invoice) still queues MembershipExpired, and already-sent history is preserved.
    $legitSub = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id, 'status' => Status::Ongoing->value]);
    $paidInv = Invoice::factory()->create([
        'subscription_id' => $legitSub->id,
        'subscription_fee' => 2000,
        'paid_amount' => 0,
        'status' => Status::Paid->value,
    ]);
    $sentDelivery = CommunicationDelivery::query()
        ->where('related_type', Invoice::class)
        ->where('related_id', $paidInv->id)
        ->firstOrFail();
    $sentDelivery->update(['status' => CommunicationDeliveryStatus::Sent->value, 'sent_at' => now()]);

    $legitSub->update(['status' => Status::Expired->value]);

    expect(CommunicationDelivery::query()
        ->where('related_type', Subscription::class)
        ->where('related_id', $legitSub->id)
        ->where('communication_template_id', $expiredTemplate->id)
        ->exists())->toBeTrue()
        ->and($sentDelivery->fresh()->status)->toBe(CommunicationDeliveryStatus::Sent);

    // 3. Pending MembershipExpired delivery on a discarded subscription is skipped by CommunicationService::send().
    $obsoleteExpiredDelivery = CommunicationDelivery::factory()->create([
        'communication_template_id' => $expiredTemplate->id,
        'related_type' => Subscription::class,
        'related_id' => $discardedSub->id,
        'recipient' => 'member@example.com',
        'status' => CommunicationDeliveryStatus::Queued->value,
        'attempt_version' => 1,
    ]);
    app(CommunicationService::class)->send($obsoleteExpiredDelivery->id, [], 1);
    expect($obsoleteExpiredDelivery->fresh()->status)->toBe(CommunicationDeliveryStatus::Skipped);
    Mail::assertNothingSent();
});

it('completes the full wrong-plan correction workflow across current, upcoming, and complimentary scenarios', function (string $scenario): void {
    Mail::fake();
    Queue::fake();

    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC'],
        'charges' => ['taxes' => 18, 'admission_fee' => 500],
        'notifications' => [
            'email' => ['enabled' => true],
            'automation' => [
                CommunicationTemplateKey::InvoiceIssued->value => true,
                CommunicationTemplateKey::MembershipExpired->value => true,
            ],
        ],
    ]);

    $issuedTemplate = CommunicationTemplate::query()
        ->where('key', CommunicationTemplateKey::InvoiceIssued->value)
        ->firstOrFail();
    $expiredTemplate = CommunicationTemplate::query()
        ->where('key', CommunicationTemplateKey::MembershipExpired->value)
        ->firstOrFail();
    CommunicationAutomation::query()->updateOrCreate(
        ['event' => CommunicationTemplateKey::InvoiceIssued->value],
        ['communication_template_id' => $issuedTemplate->id, 'is_enabled' => true],
    );
    CommunicationAutomation::query()->updateOrCreate(
        ['event' => CommunicationTemplateKey::MembershipExpired->value],
        ['communication_template_id' => $expiredTemplate->id, 'is_enabled' => true],
    );

    $service = Service::factory()->create();
    $wrongPlan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2000, 'days' => 30]);
    $rightPlan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 3000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active, 'email' => 'alex@example.com']);

    $isUpcoming = $scenario === 'upcoming';
    $isComplimentary = $scenario === 'complimentary';

    $wrongSub = Subscription::factory()->create([
        'member_id' => $member->id,
        'plan_id' => $wrongPlan->id,
        'start_date' => $isUpcoming ? now()->addDays(5)->toDateString() : now()->toDateString(),
        'end_date' => $isUpcoming ? now()->addDays(34)->toDateString() : now()->addDays(29)->toDateString(),
        'status' => $isUpcoming ? Status::Upcoming->value : Status::Ongoing->value,
    ]);

    $wrongInv = Invoice::create([
        'subscription_id' => $wrongSub->id,
        'date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'subscription_fee' => 2000,
        'discount_amount' => $isComplimentary ? 2000 : 0,
        'configured_admission_fee' => 500,
        'admission_fee' => $isComplimentary ? 0 : 500,
        'paid_amount' => 0,
        'status' => Status::Issued->value,
    ]);

    expect((float) $wrongInv->total_amount)->toBe($isComplimentary ? 0.0 : 2950.0);

    // 1. Cancel wrong invoice.
    expect(app(InvoiceTransactionService::class)->cancelUnpaid($wrongInv))->toBeTrue();
    // 2. Mark wrong subscription expired.
    $wrongSub->update(['status' => Status::Expired->value]);
    // 3. Create replacement subscription with correct plan.
    $admissionFee = AdmissionFee::applicableForMember($member);
    expect($admissionFee)->toBe(500.0);

    $rightSub = Subscription::factory()->create([
        'member_id' => $member->id,
        'plan_id' => $rightPlan->id,
        'start_date' => now()->toDateString(),
        'end_date' => now()->addDays(29)->toDateString(),
        'status' => Status::Ongoing->value,
    ]);
    $rightInv = Invoice::create([
        'subscription_id' => $rightSub->id,
        'date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'subscription_fee' => 3000,
        'configured_admission_fee' => $admissionFee,
        'admission_fee' => $admissionFee,
        'paid_amount' => 0,
        'status' => Status::Issued->value,
    ]);

    $analytics = app(AnalyticsService::class);
    $range = AnalyticsDateRange::fromFilters([
        'from' => now()->subDay()->toDateString(),
        'to' => now()->toDateString(),
    ], 'UTC');

    expect($wrongSub->fresh()->status)->toBe(Status::Expired)
        ->and($wrongInv->fresh()->status)->toBe(Status::Cancelled)
        ->and((float) $rightInv->admission_fee)->toBe(500.0)
        ->and($member->currentSubscriptionAt(now())?->id)->toBe($rightSub->id)
        ->and((float) $analytics->invoiceStatusTotals($range)['outstanding'])->toBe((float) $rightInv->total_amount)
        ->and($analytics->membershipMetrics($range)['active_members'])->toBe(1)
        ->and($analytics->membershipMetrics($range)['expired_not_renewed'])->toBe(0)
        ->and($wrongSub->fresh()->isDiscardedEnrolment())->toBeTrue();

    // No MembershipExpired email queued for the discarded enrolment.
    expect(CommunicationDelivery::query()
        ->where('related_type', Subscription::class)
        ->where('related_id', $wrongSub->id)
        ->exists())->toBeFalse();
})->with(['current', 'upcoming', 'complimentary']);
