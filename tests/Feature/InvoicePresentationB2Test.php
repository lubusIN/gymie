<?php

use App\Enums\Status;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Helpers\Helpers;
use App\Mail\InvoiceIssuedMail;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Service;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Billing\InvoiceBreakdown;
use App\Support\Billing\InvoiceCalculator;
use App\Support\Invoices\InvoiceDocument;
use App\Support\Invoices\InvoicePdfRenderer;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::findOrCreate('super_admin', 'web');
    Permission::findOrCreate('Adjust:AdmissionFee', 'web');
    Permission::findOrCreate('View:Invoice', 'web');
    Permission::findOrCreate('ViewAny:Invoice', 'web');

    $this->admin = User::factory()->create()->assignRole('super_admin');
    $this->actingAs($this->admin);
    Filament::setCurrentPanel('admin');
});

afterEach(function (): void {
    Helpers::setTestSettingsOverride(null);
});

it('presents Example A new enrolment breakdown consistently across infolist, HTML document, PDF, and email without exposing internal audit info', function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC', 'gym_name' => 'Gymie Test'],
        'charges' => ['taxes' => 18, 'admission_fee' => 500, 'discounts' => [10]],
    ]);

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'name' => 'Pro Monthly', 'amount' => 2000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);
    $subscription = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);

    $invoice = Invoice::create([
        'subscription_id' => $subscription->id,
        'date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'payment_method' => 'cash',
        'subscription_fee' => 2000,
        'configured_admission_fee' => 500,
        'admission_fee' => 500,
        'discount' => 10,
        'discount_amount' => 200,
        'paid_amount' => 2000,
        'status' => 'issued',
    ])->refresh();

    $breakdown = InvoiceBreakdown::fromInvoice($invoice);
    expect($breakdown->subtotal)->toBe(2500.0)
        ->and($breakdown->taxableAmount)->toBe(2300.0)
        ->and($breakdown->taxAmount)->toBe(414.0)
        ->and($breakdown->totalAmount)->toBe(2714.0)
        ->and($breakdown->paidAmount)->toBe(2000.0)
        ->and($breakdown->dueAmount)->toBe(714.0)
        ->and($breakdown->showAdmissionFee())->toBeTrue()
        ->and($breakdown->showSubtotal())->toBeTrue()
        ->and($breakdown->showTaxableAmount())->toBeTrue();

    // Infolist view
    Livewire::test(ViewInvoice::class, ['record' => $invoice->getRouteKey()])
        ->assertSee('Membership fee')
        ->assertSee('Admission fee')
        ->assertSee('Subtotal')
        ->assertSee('Membership discount (10%)')
        ->assertSee('Taxable amount')
        ->assertSee('Tax (18%)')
        ->assertSee('2,714.00')
        ->assertSee('714.00');

    // Customer-facing HTML & PDF
    $html = view('invoices.document', InvoiceDocument::viewData($invoice))->render();
    expect($html)
        ->toContain('Admission fee')
        ->toContain('Subtotal')
        ->toContain('Membership discount (10%)')
        ->toContain('Taxable amount')
        ->toContain('Tax (18%)')
        ->toContain('2,714.00')
        ->toContain('714.00');

    $pdfBytes = app(InvoicePdfRenderer::class)->render($invoice);
    expect(str_starts_with($pdfBytes, '%PDF-'))->toBeTrue();

    // Customer-facing email
    $mailHtml = (new InvoiceIssuedMail(
        invoice: $invoice,
        subjectLine: 'Invoice ready',
        messageBody: 'Your invoice is ready.',
        fromAddress: 'billing@example.com',
        gymName: 'Gymie Test',
        gymEmail: 'billing@example.com',
        gymContact: '1234567890',
        memberName: $member->name,
        note: null,
        pdfBytes: $pdfBytes,
    ))->render();
    expect($mailHtml)
        ->toContain('Membership fee')
        ->toContain('Admission fee')
        ->toContain('Taxable amount')
        ->toContain('2,714.00')
        ->toContain('714.00');
});

it('presents Example D complimentary membership cleanly and renders PDF without payment rows', function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC', 'gym_name' => 'Gymie Test'],
        'charges' => ['taxes' => 18, 'admission_fee' => 0, 'discounts' => [100]],
    ]);

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 2000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);
    $subscription = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);

    $invoice = Invoice::create([
        'subscription_id' => $subscription->id,
        'date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'payment_method' => 'cash',
        'subscription_fee' => 2000,
        'configured_admission_fee' => 500,
        'admission_fee' => 0,
        'admission_fee_adjusted_by' => $this->admin->id,
        'admission_fee_adjusted_at' => now(),
        'admission_fee_adjustment_reason' => 'VIP secret waiver',
        'discount' => 100,
        'discount_amount' => 2000,
        'paid_amount' => 0,
        'status' => 'issued',
    ])->refresh();

    expect(InvoiceDocument::canRender($invoice))->toBeTrue();

    $html = view('invoices.document', InvoiceDocument::viewData($invoice))->render();
    expect($html)
        ->toContain('Membership discount (100%)')
        ->toContain('No payment required.')
        ->not->toContain('Admission fee')
        ->not->toContain('VIP secret waiver')
        ->not->toContain('Taxable amount');

    $pdfBytes = app(InvoicePdfRenderer::class)->render($invoice);
    expect(str_starts_with($pdfBytes, '%PDF-'))->toBeTrue();

    $mailHtml = (new InvoiceIssuedMail(
        invoice: $invoice,
        subjectLine: 'Complimentary invoice',
        messageBody: 'Complimentary invoice.',
        fromAddress: 'billing@example.com',
        gymName: 'Gymie Test',
        gymEmail: 'billing@example.com',
        gymContact: '1234567890',
        memberName: $member->name,
        note: null,
        pdfBytes: $pdfBytes,
    ))->render();
    expect($mailHtml)
        ->toContain('No payment required.')
        ->not->toContain('VIP secret waiver');

    // Authorised staff sees internal adjustment on ViewInvoice, while non-Adjust staff does not.
    Livewire::test(ViewInvoice::class, ['record' => $invoice->getRouteKey()])
        ->assertSee('VIP secret waiver');

    $viewer = User::factory()->create();
    $viewer->givePermissionTo(['View:Invoice', 'ViewAny:Invoice']);
    $this->actingAs($viewer);

    Livewire::test(ViewInvoice::class, ['record' => $invoice->getRouteKey()])
        ->assertDontSee('VIP secret waiver');
});

it('presents Example E historical V1 invoice with gross tax basis and never shows discounted taxable amount', function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR', 'timezone' => 'UTC', 'gym_name' => 'Gymie Test'],
        'charges' => ['taxes' => 5, 'admission_fee' => 500],
    ]);

    $service = Service::factory()->create();
    $plan = Plan::factory()->create(['service_id' => $service->id, 'amount' => 1000, 'days' => 30]);
    $member = Member::factory()->create(['status' => Status::Active]);
    $subscription = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $plan->id]);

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
        'tax_rate' => 18,
        'tax' => 180,
        'total_amount' => 1080,
        'due_amount' => 1080,
    ]);
    $legacyInvoice->refresh();

    $breakdown = InvoiceBreakdown::fromInvoice($legacyInvoice);
    expect($breakdown->showTaxableAmount())->toBeFalse()
        ->and($breakdown->taxLabel())->toContain('18% on')
        ->and($breakdown->taxLabel())->toContain('1,000.00');

    $html = view('invoices.document', InvoiceDocument::viewData($legacyInvoice))->render();
    expect($html)
        ->toContain('18% on')
        ->toContain('1,080.00')
        ->not->toContain('Taxable amount')
        ->not->toContain('900.00');
});
