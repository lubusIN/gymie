<?php

use App\Enums\Status;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Invoices\InvoiceTransactionService;
use App\Support\Invoices\InvoiceDocument;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->admin = User::factory()->create()->assignRole('super_admin');
    $this->actingAs($this->admin);
    Filament::setCurrentPanel('admin');
    Sanctum::actingAs($this->admin);
});

afterEach(function (): void {
    Helpers::setTestSettingsOverride(null);
});

it('maintains cross-workflow financial parity across subscription creation, renewal, API, and document view', function (
    float $fee,
    float $discountPct,
    ?float $fixedDiscount,
    float $taxRate,
    float $paid,
    float $expectedTax,
    float $expectedDiscount,
    float $expectedTotal,
    float $expectedPaid,
    float $expectedDue,
): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC'],
        'charges' => [
            'taxes' => $taxRate,
            'discounts' => $discountPct > 0 ? [$discountPct] : [],
        ],
        'member' => ['prefix' => 'MEM', 'last_number' => 100],
        'invoice' => ['prefix' => 'INV', 'last_number' => 200],
    ]);

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => $fee, 'days' => 30]);
    $subMember = Member::factory()->create(['status' => Status::Active]);
    $seedPlan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 100, 'days' => 30]);
    Subscription::factory()->create(['member_id' => $subMember->id, 'plan_id' => $seedPlan->id]);

    // 1. Subscription creation modal preview & persistence
    $subForm = Livewire::test(ListSubscriptions::class)
        ->mountAction('create')
        ->set('mountedActions.0.data.member_id', $subMember->id)
        ->set('mountedActions.0.data.plan_id', $plan->id);

    $invKey = array_key_first($subForm->get('mountedActions.0.data.invoices'));
    if ($discountPct > 0) {
        $subForm->set("mountedActions.0.data.invoices.{$invKey}.discount", (string) $discountPct);
    } elseif ($fixedDiscount !== null) {
        $subForm->set("mountedActions.0.data.invoices.{$invKey}.discount_amount", $fixedDiscount);
    }
    if ($paid > 0) {
        $subForm->set("mountedActions.0.data.invoices.{$invKey}.paid_amount", $paid);
    }

    expect((float) $subForm->get("mountedActions.0.data.invoices.{$invKey}.tax"))->toBe($expectedTax)
        ->and((float) $subForm->get("mountedActions.0.data.invoices.{$invKey}.discount_amount"))->toBe($expectedDiscount)
        ->and((float) $subForm->get("mountedActions.0.data.invoices.{$invKey}.total_amount"))->toBe($expectedTotal)
        ->and((float) $subForm->get("mountedActions.0.data.invoices.{$invKey}.due_amount"))->toBe($expectedDue);

    $subForm->set("mountedActions.0.data.invoices.{$invKey}.due_date", now()->addDays(7)->toDateString())
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $persistedSubInv = Invoice::query()->latest('id')->firstOrFail();

    expect((float) $persistedSubInv->tax)->toBe($expectedTax)
        ->and((float) $persistedSubInv->discount_amount)->toBe($expectedDiscount)
        ->and((float) $persistedSubInv->total_amount)->toBe($expectedTotal)
        ->and((float) $persistedSubInv->paid_amount)->toBe($expectedPaid)
        ->and((float) $persistedSubInv->due_amount)->toBe($expectedDue);

    // 2. Renewal modal preview & persistence
    $renMember = Member::factory()->create(['status' => Status::Active]);
    $expiredSub = Subscription::factory()->create([
        'member_id' => $renMember->id,
        'plan_id' => $plan->id,
        'start_date' => now()->subDays(40)->toDateString(),
        'end_date' => now()->subDays(10)->toDateString(),
        'status' => Status::Expired,
    ]);

    $renForm = Livewire::test(ListSubscriptions::class)
        ->mountAction(TestAction::make('renew')->table($expiredSub))
        ->set('mountedActions.0.data.plan_id', $plan->id);

    if ($discountPct > 0) {
        $renForm->set('mountedActions.0.data.discount', (string) $discountPct);
    } elseif ($fixedDiscount !== null) {
        $renForm->set('mountedActions.0.data.discount_amount', $fixedDiscount);
    }
    if ($paid > 0) {
        $renForm->set('mountedActions.0.data.paid_amount', $paid);
    }

    expect((float) $renForm->get('mountedActions.0.data.tax'))->toBe($expectedTax)
        ->and((float) $renForm->get('mountedActions.0.data.discount_amount'))->toBe($expectedDiscount)
        ->and((float) $renForm->get('mountedActions.0.data.total_amount'))->toBe($expectedTotal)
        ->and((float) $renForm->get('mountedActions.0.data.due_amount'))->toBe($expectedDue);

    $renForm->callMountedAction()->assertHasNoActionErrors();
    $persistedRenInv = Invoice::query()->latest('id')->firstOrFail();

    expect((float) $persistedRenInv->tax)->toBe($expectedTax)
        ->and((float) $persistedRenInv->discount_amount)->toBe($expectedDiscount)
        ->and((float) $persistedRenInv->total_amount)->toBe($expectedTotal)
        ->and((float) $persistedRenInv->paid_amount)->toBe($expectedPaid)
        ->and((float) $persistedRenInv->due_amount)->toBe($expectedDue);

    // 3. Invoice API store
    $apiSub = Subscription::factory()->create(['member_id' => $subMember->id, 'plan_id' => $plan->id]);
    $apiPayload = [
        'subscription_id' => $apiSub->id,
        'date' => now()->toDateString(),
        'paid_amount' => $paid,
    ];
    if ($discountPct > 0) {
        $apiPayload['discount'] = $discountPct;
    } elseif ($fixedDiscount !== null) {
        $apiPayload['discount_amount'] = $fixedDiscount;
    }

    $apiResponse = $this->postJson('/api/v1/invoices', $apiPayload)->assertCreated();

    expect((float) $apiResponse->json('data.tax'))->toBe($expectedTax)
        ->and((float) $apiResponse->json('data.discount_amount'))->toBe($expectedDiscount)
        ->and((float) $apiResponse->json('data.total_amount'))->toBe($expectedTotal)
        ->and((float) $apiResponse->json('data.paid_amount'))->toBe($expectedPaid)
        ->and((float) $apiResponse->json('data.due_amount'))->toBe($expectedDue);

    // 4. Document view payload
    $doc = InvoiceDocument::viewData($persistedSubInv);

    expect((float) $doc['invoice']->tax)->toBe($expectedTax)
        ->and((float) $doc['invoice']->total_amount)->toBe($expectedTotal)
        ->and((float) $doc['invoice']->due_amount)->toBe($expectedDue);
})->with([
    '10% discount + 18% tax on 1000' => [1000.00, 10.0, null, 18.0, 0.0, 180.00, 100.00, 1080.00, 0.00, 1080.00],
    '100% discount + 18% tax on 1000' => [1000.00, 100.0, null, 18.0, 0.0, 180.00, 1000.00, 180.00, 0.00, 180.00],
    '12.5% discount + 7.5% tax on 999.99' => [999.99, 12.5, null, 7.5, 0.0, 75.00, 125.00, 949.99, 0.00, 949.99],
    '5% half-cent tax on 100.10' => [100.10, 0.0, null, 5.0, 0.0, 5.01, 0.00, 105.11, 0.00, 105.11],
    '20% tax on 99.60' => [99.60, 0.0, null, 20.0, 0.0, 19.92, 0.00, 119.52, 0.00, 119.52],
    '10% discount + 18% tax + 500 partial payment' => [1000.00, 10.0, null, 18.0, 500.0, 180.00, 100.00, 1080.00, 500.00, 580.00],
    'fixed discount 150 + 18% tax on 1000' => [1000.00, 0.0, 150.0, 18.0, 0.0, 180.00, 150.00, 1030.00, 0.00, 1030.00],
]);

it('validates and clamps renewal discount_amount live and clears stale errors when corrected', function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC'],
        'charges' => ['taxes' => 18, 'discounts' => [10]],
    ]);

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 1000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);
    $expiredSub = Subscription::factory()->create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
        'start_date' => now()->subDays(40)->toDateString(),
        'end_date' => now()->subDays(10)->toDateString(),
        'status' => Status::Expired,
    ]);

    $renForm = Livewire::test(ListSubscriptions::class)
        ->mountAction(TestAction::make('renew')->table($expiredSub))
        ->set('mountedActions.0.data.plan_id', $plan->id);

    // Discount exceeding fee triggers validation error via validateOnly and rejects submission.
    $renForm
        ->set('mountedActions.0.data.discount_amount', 1500)
        ->assertHasErrors(['mountedActions.0.data.discount_amount'])
        ->callMountedAction()
        ->assertHasErrors(['mountedActions.0.data.discount_amount']);

    // Negative discount triggers minValue(0) validation error.
    $renForm
        ->set('mountedActions.0.data.discount_amount', -50)
        ->assertHasErrors(['mountedActions.0.data.discount_amount']);

    // Correcting to a valid discount clears stale errors and updates summary.
    $renForm
        ->set('mountedActions.0.data.discount_amount', 250)
        ->assertHasNoErrors(['mountedActions.0.data.discount_amount'])
        ->assertSet('mountedActions.0.data.discount_amount', 250.0)
        ->assertSet('mountedActions.0.data.total_amount', 930.0);
});

it('preserves historical fee, tax rate, tax, currency, and transactions when editing an invoice after global settings change', function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC'],
        'charges' => ['taxes' => 18, 'discounts' => [10]],
    ]);

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 1000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);
    $subscription = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);

    $invoice = Invoice::create([
        'subscription_id' => $subscription->id,
        'date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'payment_method' => 'cash',
        'subscription_fee' => 1000,
        'status' => 'issued',
    ]);

    // Change global tax rate, plan price, and workspace currency.
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'USD', 'timezone' => 'UTC'],
        'charges' => ['taxes' => 5, 'discounts' => [10]],
    ]);
    $plan->update(['amount' => 2000]);

    Livewire::test(ListInvoices::class)
        ->mountAction(TestAction::make('edit')->table($invoice))
        ->set('mountedActions.0.data.discount', '10')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $invoice->refresh();

    // Verify ledger reconciliation preserves historical totals after editing.
    app(InvoiceTransactionService::class)->record($invoice, [
        'type' => 'payment',
        'amount' => 200,
        'payment_method' => 'cash',
    ]);

    $invoice->refresh();

    expect((float) $invoice->subscription_fee)->toBe(1000.0)
        ->and((float) $invoice->tax_rate)->toBe(18.0)
        ->and((float) $invoice->tax)->toBe(180.0)
        ->and($invoice->currency)->toBe('INR')
        ->and((float) $invoice->discount_amount)->toBe(100.0)
        ->and((float) $invoice->total_amount)->toBe(1080.0)
        ->and((float) $invoice->paid_amount)->toBe(200.0)
        ->and((float) $invoice->due_amount)->toBe(880.0)
        ->and($invoice->transactions()->count())->toBe(1);

    $doc = InvoiceDocument::viewData($invoice);
    expect($doc['invoice']->taxLabel())->toBe('Tax (18%)')
        ->and((float) $doc['invoice']->total_amount)->toBe(1080.0)
        ->and((float) $doc['invoice']->due_amount)->toBe(880.0);
});

it('preserves recorded tax and 2-decimal precision on legacy invoices missing tax_rate and currency snapshots', function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'JPY', 'timezone' => 'UTC'],
        'charges' => ['taxes' => 5, 'discounts' => [10]],
    ]);

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 1000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);
    $subscription = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);

    $legacyInvoice = Invoice::create([
        'subscription_id' => $subscription->id,
        'date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'payment_method' => 'cash',
        'subscription_fee' => 1000,
        'status' => 'issued',
    ]);

    DB::table('invoices')->where('id', $legacyInvoice->id)->update([
        'tax_rate' => null,
        'currency' => null,
        'tax' => 180.00,
        'total_amount' => 1180.00,
        'due_amount' => 1180.00,
    ]);

    $legacyInvoice->refresh();
    expect($legacyInvoice->moneyPrecision())->toBe(2);

    Livewire::test(ListInvoices::class)
        ->mountAction(TestAction::make('edit')->table($legacyInvoice))
        ->set('mountedActions.0.data.discount', '10')
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $legacyInvoice->refresh();

    expect($legacyInvoice->tax_rate)->toBeNull()
        ->and((float) $legacyInvoice->tax)->toBe(180.0)
        ->and((float) $legacyInvoice->discount_amount)->toBe(100.0)
        ->and((float) $legacyInvoice->total_amount)->toBe(1080.0)
        ->and((float) $legacyInvoice->due_amount)->toBe(1080.0);
});
