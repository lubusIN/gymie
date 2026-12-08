<?php

use App\Helpers\Helpers;
use App\Mail\InvoiceIssuedMail;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Invoices\InvoiceDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

uses(RefreshDatabase::class);

afterEach(function (): void {
    Helpers::setTestSettingsOverride(null);
});

/**
 * @return array{user: User, invoice: Invoice}
 */
function makeInvoiceWithViewer(float $taxRate = 0, float $fee = 1000): array
{
    Helpers::setTestSettingsOverride([
        'general' => [
            'gym_name' => 'Demo Gym',
            'currency' => 'INR',
        ],
        'charges' => [
            'taxes' => $taxRate,
            'discounts' => [],
        ],
        'subscriptions' => [
            'expiring_days' => 7,
        ],
    ]);

    app(PermissionRegistrar::class)->forgetCachedPermissions();
    Permission::findOrCreate('View:Invoice', 'web');

    $user = User::factory()->create();
    $user->givePermissionTo('View:Invoice');

    $member = Member::factory()->create();
    $plan = Plan::factory()->create([
        'amount' => 1000,
        'days' => 30,
    ]);

    $subscription = Subscription::factory()->create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
        'start_date' => '2026-02-01',
        'end_date' => '2026-03-01',
    ]);

    $invoice = Invoice::factory()->create([
        'subscription_id' => $subscription->id,
        'date' => '2026-02-20',
        'due_date' => '2026-02-27',
        'subscription_fee' => $fee,
        'discount_amount' => 0,
        'paid_amount' => 0,
    ]);

    return [
        'user' => $user,
        'invoice' => $invoice,
    ];
}

it('uses the recorded tax and total in the PDF, invoice email and API', function (): void {
    ['user' => $user, 'invoice' => $invoice] = makeInvoiceWithViewer(20, 502.03);
    Helpers::setTestSettingsOverride(['general' => ['currency' => 'USD'], 'charges' => ['taxes' => 5]]);
    $document = view('invoices.document', InvoiceDocument::viewData($invoice))->render();
    $mail = new InvoiceIssuedMail($invoice, 'Invoice issued', 'Your invoice is ready.', 'billing@example.com', 'Demo Gym', '', '', 'Member', null, '');

    expect($document)->toContain('Tax (20%)', '100.41', '602.44')->not->toContain('19.92%', 'Tax (5%)');
    expect($mail->render())->toContain('Tax (20%)', '100.41', '602.44');

    $pdf = $this->actingAs($user)->get(route('invoices.preview', $invoice))->assertOk();
    expect($pdf->getContent())->toStartWith('%PDF');

    Sanctum::actingAs($user);
    $this->getJson("/api/v1/invoices/{$invoice->id}")->assertOk()
        ->assertJsonPath('data.currency', 'INR')
        ->assertJsonPath('data.tax_rate', 20)
        ->assertJsonPath('data.tax', 100.41)
        ->assertJsonPath('data.total_amount', 602.44);
});

it('forbids invoice preview when the user lacks permission', function (): void {
    Helpers::setTestSettingsOverride([
        'general' => [
            'currency' => 'INR',
        ],
        'charges' => [
            'taxes' => 0,
            'discounts' => [],
        ],
    ]);

    $user = User::factory()->create();

    $member = Member::factory()->create();
    $plan = Plan::factory()->create();
    $subscription = Subscription::factory()->create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
    ]);
    $invoice = Invoice::factory()->create([
        'subscription_id' => $subscription->id,
        'subscription_fee' => 1000,
        'discount_amount' => 0,
        'paid_amount' => 0,
    ]);

    $this
        ->actingAs($user)
        ->get(route('invoices.preview', $invoice))
        ->assertForbidden();
});

it('renders invoice preview when the user has permission', function (): void {
    ['user' => $user, 'invoice' => $invoice] = makeInvoiceWithViewer();

    $response = $this
        ->actingAs($user)
        ->get(route('invoices.preview', $invoice))
        ->assertOk();

    expect((string) $response->headers->get('content-type'))->toContain('application/pdf');
});

it('downloads the invoice as a PDF when the user has permission', function (): void {
    ['user' => $user, 'invoice' => $invoice] = makeInvoiceWithViewer();

    $response = $this
        ->actingAs($user)
        ->get(route('invoices.download', $invoice))
        ->assertOk();

    expect((string) $response->headers->get('content-type'))->toContain('application/pdf');
});

it('shows a friendly error state when the invoice is missing required data', function (): void {
    ['user' => $user, 'invoice' => $invoice] = makeInvoiceWithViewer();

    $invoice->update([
        'subscription_fee' => 0,
        'discount_amount' => 0,
        'tax' => 0,
        'total_amount' => 0,
        'due_amount' => 0,
        'paid_amount' => 0,
    ]);

    $this
        ->actingAs($user)
        ->get(route('invoices.preview', $invoice))
        ->assertOk()
        ->assertSee(__('app.invoices.error.heading'));

    $this
        ->actingAs($user)
        ->get(route('invoices.download', $invoice))
        ->assertStatus(422)
        ->assertSee(__('app.invoices.error.heading'));
});
