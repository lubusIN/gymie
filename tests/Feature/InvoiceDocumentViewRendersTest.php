<?php

use App\Enums\Status;
use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Support\Invoices\InvoiceDocument;
use App\Support\Invoices\InvoicePdfRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

afterEach(function (): void {
    Helpers::setTestSettingsOverride(null);
});

test('invoice document view renders Inter font faces and zero page margin css', function (): void {
    $invoice = Invoice::factory()->create([
        'total_amount' => 1000,
    ]);

    $html = view('invoices.document', InvoiceDocument::viewData($invoice))->render();

    expect($html)
        ->toContain("font-family: 'Inter'")
        ->toContain('font-weight: 800;')
        ->toContain('@page {')
        ->toContain('margin: 0mm;')
        ->toContain('#103735')
        ->toContain('#0D5C5E')
        ->toContain('#101828')
        ->toContain('#475467');
});

test('invoice pdf renders issued, partially paid, and paid invoices with long details and discounts', function (): void {
    Helpers::setTestSettingsOverride([
        'general' => [
            'gym_name' => 'Ironworks Athletics & Conditioning Club',
            'address' => 'Level 4, Landmark Business Park, MG Road, Sector 14',
            'city' => 'Bengaluru',
            'state' => 'Karnataka',
            'zip' => '560001',
            'country' => 'India',
            'gym_email' => 'billing@ironworksathletics.example.com',
            'gym_contact' => '+91 80 4123 9988',
        ],
    ]);

    $member = Member::factory()->create([
        'name' => 'Aarav Sharma',
        'code' => 'GY-0042',
        'email' => 'aarav@example.com',
        'contact' => '+91 98765 43210',
        'address' => '221B Residency Towers',
        'city' => 'Bengaluru',
        'state' => 'Karnataka',
        'pincode' => '560025',
    ]);
    $plan = Plan::factory()->create([
        'name' => 'Annual Pro',
        'description' => str_repeat('Full access to strength, conditioning, sauna, recovery zone, and group coaching sessions. ', 20),
        'amount' => 1200,
        'days' => 365,
    ]);
    $subscriptions = collect(range(1, 3))->map(fn (): Subscription => Subscription::factory()->create([
        'member_id' => $member->id,
        'plan_id' => $plan->id,
        'start_date' => '2026-01-01',
        'end_date' => '2026-12-31',
    ]));

    $renderer = app(InvoicePdfRenderer::class);

    $issuedWithDiscount = Invoice::factory()->create([
        'subscription_id' => $subscriptions[0]->id,
        'date' => '2026-01-05',
        'due_date' => '2026-01-12',
        'subscription_fee' => 1200,
        'discount_amount' => 200,
        'discount_note' => 'Early bird renewal discount',
        'tax' => 0,
        'total_amount' => 1000,
        'paid_amount' => 0,
        'due_amount' => 1000,
        'status' => Status::Issued,
    ]);

    $issuedHtml = view('invoices.document', InvoiceDocument::viewData($issuedWithDiscount))->render();
    expect($issuedHtml)
        ->toContain(__('app.invoices.pdf.billed_by'))
        ->toContain(__('app.invoices.pdf.billed_to'))
        ->toContain(__('app.invoices.pdf.invoice_date'))
        ->toContain(__('app.fields.due_date'))
        ->toContain(__('app.invoices.pdf.membership_period'))
        ->toContain(__('app.fields.plan'))
        ->toContain(__('app.fields.amount'))
        ->toContain(__('app.invoices.pdf.notes'))
        ->toContain(__('app.invoices.pdf.total_due'))
        ->toContain('05 Jan 2026')
        ->toContain('12 Jan 2026')
        ->toContain('01 Jan 2026 – 31 Dec 2026')
        ->toContain('221B Residency Towers')
        ->toContain('Early bird renewal discount')
        ->toContain('Aarav Sharma');
    expect($renderer->render($issuedWithDiscount))->toStartWith('%PDF');

    $partiallyPaid = Invoice::factory()->create([
        'subscription_id' => $subscriptions[1]->id,
        'date' => '2026-02-01',
        'due_date' => '2026-02-10',
        'subscription_fee' => 1200,
        'discount_amount' => 0,
        'discount_note' => null,
        'tax' => 0,
        'total_amount' => 1200,
        'paid_amount' => 500,
        'due_amount' => 700,
        'status' => Status::Partial,
    ]);

    $partialHtml = view('invoices.document', InvoiceDocument::viewData($partiallyPaid))->render();
    expect($partialHtml)
        ->toContain(__('app.invoices.pdf.amount_paid'))
        ->toContain(__('app.invoices.pdf.total_due'))
        ->not->toContain('<div class="notes-section"');
    expect($renderer->render($partiallyPaid))->toStartWith('%PDF');

    $paid = Invoice::factory()->create([
        'subscription_id' => $subscriptions[2]->id,
        'date' => '2026-03-01',
        'due_date' => '2026-03-08',
        'subscription_fee' => 1200,
        'discount_amount' => 0,
        'tax' => 0,
        'total_amount' => 1200,
        'paid_amount' => 1200,
        'due_amount' => 0,
        'status' => Status::Paid,
    ]);

    $paidHtml = view('invoices.document', InvoiceDocument::viewData($paid))->render();
    expect($paidHtml)->toContain(__('app.invoices.pdf.total_paid'));
    expect($renderer->render($paid))->toStartWith('%PDF');
});

test('invoice pdf renderer positions notes 24pt above footer on single page and preserves natural flow on multipage', function (): void {
    $member = Member::factory()->create();
    $shortPlan = Plan::factory()->create(['description' => 'Standard gym access']);
    $shortSub = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $shortPlan->id]);
    $shortInvoice = Invoice::factory()->create([
        'subscription_id' => $shortSub->id,
        'subscription_fee' => 1000,
        'discount_amount' => 100,
        'discount_note' => 'Member loyalty discount',
        'total_amount' => 900,
        'due_amount' => 900,
    ]);

    $renderer = app(InvoicePdfRenderer::class);
    $method = new ReflectionMethod($renderer, 'calculateNotesMarginTop');

    $shortData = InvoiceDocument::viewData($shortInvoice);
    $shortMargin = $method->invoke($renderer, $shortData);
    expect($shortMargin)->toBeGreaterThan(18.0)
        ->and($renderer->render($shortInvoice))->toStartWith('%PDF');

    $longPlan = Plan::factory()->create([
        'description' => str_repeat('Extended training and recovery program details across multiple lines. ', 30),
    ]);
    $longSub = Subscription::factory()->create(['member_id' => $member->id, 'plan_id' => $longPlan->id]);
    $longInvoice = Invoice::factory()->create([
        'subscription_id' => $longSub->id,
        'subscription_fee' => 1000,
        'discount_amount' => 100,
        'discount_note' => str_repeat('Long discount explanation wrapping across multiple lines. ', 15),
        'total_amount' => 900,
        'due_amount' => 900,
    ]);

    $longData = InvoiceDocument::viewData($longInvoice);
    $longMargin = $method->invoke($renderer, $longData);
    expect($longMargin)->toBe(18.0)
        ->and($renderer->render($longInvoice))->toStartWith('%PDF');
});

test('invoice document sets rtl direction for arabic and persian and ltr for english and french', function (string $locale, string $expectedDir): void {
    $previousLocale = app()->getLocale();
    app()->setLocale($locale);

    try {
        $invoice = Invoice::factory()->create([
            'total_amount' => 1000,
            'due_amount' => 1000,
        ]);

        $html = view('invoices.document', InvoiceDocument::viewData($invoice))->render();

        expect($html)
            ->toContain(sprintf('<html lang="%s" dir="%s">', $locale, $expectedDir))
            ->and(app(InvoicePdfRenderer::class)->render($invoice))
            ->toStartWith('%PDF');
    } finally {
        app()->setLocale($previousLocale);
    }
})->with([
    'english' => ['en', 'ltr'],
    'french' => ['fr', 'ltr'],
    'arabic' => ['ar', 'rtl'],
    'persian' => ['fa', 'rtl'],
]);
