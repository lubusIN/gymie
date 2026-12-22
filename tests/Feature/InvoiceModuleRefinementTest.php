<?php

use App\Enums\Status;
use App\Filament\Resources\Invoices\InvoiceResource;
use App\Filament\Resources\Invoices\Pages\ListInvoices;
use App\Filament\Resources\Invoices\Pages\ViewInvoice;
use App\Filament\Resources\Invoices\RelationManagers\InvoiceTransactionsRelationManager;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Filament\Resources\Members\RelationManagers\InvoicesRelationManager as MemberInvoicesRelationManager;
use App\Filament\Resources\Subscriptions\Pages\ViewSubscription;
use App\Filament\Resources\Subscriptions\RelationManagers\InvoicesRelationManager as SubscriptionInvoicesRelationManager;
use App\Filament\Widgets\InvoiceOverviewWidget;
use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\InvoiceTransaction;
use App\Models\Member;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Support\Filament\MetricTrend;
use App\Support\Filament\TableUi;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpFoundation\StreamedResponse;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Helpers::setTestSettingsOverride([
        'general' => ['currency' => 'INR'],
        'charges' => ['taxes' => 0, 'discounts' => []],
    ]);

    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');
});

afterEach(function (): void {
    Helpers::setTestSettingsOverride(null);
});

it('applies semantic polarity and omits misleading +100% when previous value is zero', function (): void {
    $zeroBaseline = MetricTrend::percentage(500.0, 0.0, 'positive');
    expect($zeroBaseline['label'])->toBe('')
        ->and($zeroBaseline['icon'])->toBeNull()
        ->and(TableUi::calendarDate(now(), showIcon: false))->toBeString()->not->toContain('<svg');

    $positiveIncrease = MetricTrend::percentage(150.0, 100.0, 'positive');
    expect($positiveIncrease['label'])->toBe('+50%')
        ->and($positiveIncrease['class'])->toContain('text-success-600');

    $negativeIncrease = MetricTrend::percentage(150.0, 100.0, 'negative');
    expect($negativeIncrease['label'])->toBe('+50%')
        ->and($negativeIncrease['class'])->toContain('text-danger-600');

    $negativeDecrease = MetricTrend::percentage(50.0, 100.0, 'negative');
    expect($negativeDecrease['label'])->toBe('-50%')
        ->and($negativeDecrease['class'])->toContain('text-success-600');

    $neutralIncrease = MetricTrend::percentage(150.0, 100.0, 'neutral');
    expect($neutralIncrease['label'])->toBe('+50%')
        ->and($neutralIncrease['class'])->toContain('text-gray-500');
});

it('filters invoices by due date and total range and navigates rows to the view page', function (): void {
    $member = Member::factory()->create(['name' => 'Avery Member', 'code' => 'MEM-501']);
    $plan = Plan::factory()->create(['name' => 'Pro Plan']);
    $subscription = Subscription::factory()->for($member)->for($plan)->create();
    $secondSubscription = Subscription::factory()->for($member)->for($plan)->create();

    $earlySmall = Invoice::query()->create([
        'number' => 'INV-EARLY',
        'subscription_id' => $subscription->getKey(),
        'date' => now()->subDays(2)->toDateString(),
        'due_date' => '2026-10-05',
        'payment_method' => 'cash',
        'status' => Status::Issued->value,
        'subscription_fee' => 1000,
        'paid_amount' => 0,
    ])->refresh();

    $lateLarge = Invoice::query()->create([
        'number' => 'INV-LATE',
        'subscription_id' => $secondSubscription->getKey(),
        'date' => now()->subDay()->toDateString(),
        'due_date' => '2026-10-20',
        'payment_method' => 'cash',
        'status' => Status::Paid->value,
        'subscription_fee' => 5000,
        'paid_amount' => 5000,
    ])->refresh();

    $component = Livewire::test(ListInvoices::class)
        ->assertCanSeeTableRecords([$earlySmall, $lateLarge])
        ->assertSee('Avery Member')
        ->assertSee('MEM-501')
        ->assertSeeHtml(InvoiceResource::getUrl('view', ['record' => $earlySmall]))
        ->assertTableActionDoesNotExist('view');

    expect($component->instance()->getTabs()['all']->getBadge())->toBe('2');

    $component
        ->filterTable('due_date', [
            'due_from' => '2026-10-10',
            'due_until' => '2026-10-25',
        ])
        ->assertCanSeeTableRecords([$lateLarge])
        ->assertCanNotSeeTableRecords([$earlySmall])
        ->resetTableFilters()
        ->filterTable('total_range', [
            'min_total' => 2000,
            'max_total' => 6000,
        ])
        ->assertCanSeeTableRecords([$lateLarge])
        ->assertCanNotSeeTableRecords([$earlySmall]);
});

it('renders refined invoice details, payment summary labels, and payment history table', function (): void {
    $member = Member::factory()->create(['name' => 'Jordan Member', 'code' => 'MEM-777']);
    $plan = Plan::factory()->create(['name' => 'Annual Plan', 'code' => 'ANN-365']);
    $subscription = Subscription::factory()->for($member)->for($plan)->create([
        'start_date' => '2026-10-01',
        'end_date' => '2027-09-30',
        'status' => 'ongoing',
    ]);

    $invoice = Invoice::query()->create([
        'number' => 'INV-777',
        'subscription_id' => $subscription->getKey(),
        'date' => '2026-10-01',
        'due_date' => '2026-10-10',
        'payment_method' => 'cash',
        'status' => Status::Partial->value,
        'subscription_fee' => 4000,
        'discount' => 10,
        'discount_amount' => 400,
        'paid_amount' => 1500,
    ])->refresh();

    InvoiceTransaction::query()->create([
        'invoice_id' => $invoice->getKey(),
        'type' => 'payment',
        'amount' => 1500,
        'occurred_at' => '2026-10-02 10:30:00',
        'payment_method' => 'cash',
        'note' => 'Initial payment',
    ]);

    Livewire::test(ViewInvoice::class, ['record' => $invoice->getRouteKey()])
        ->assertSee(__('app.fields.payment_channel'))
        ->assertSee(__('app.fields.amount_due'))
        ->assertSee('−'.$invoice->formatAmount(400));

    Livewire::test(InvoiceTransactionsRelationManager::class, [
        'ownerRecord' => $invoice,
        'pageClass' => ViewInvoice::class,
    ])
        ->assertSee(__('app.titles.payment_history_heading'))
        ->assertSee('+'.$invoice->formatAmount(1500))
        ->assertSee(__('app.transactions.initial_payment'));
});

it('decouples invoice table records, status tabs, and csv export from the overview reporting period', function (): void {
    $member = Member::factory()->create(['name' => 'Legacy Member']);
    $plan = Plan::factory()->create(['name' => 'Monthly Plan']);
    $sub1 = Subscription::factory()->for($member)->for($plan)->create();
    $sub2 = Subscription::factory()->for($member)->for($plan)->create();
    $sub3 = Subscription::factory()->for($member)->for($plan)->create();

    $oldUnpaid = Invoice::query()->create([
        'number' => 'INV-OLD-UNPAID',
        'subscription_id' => $sub1->getKey(),
        'date' => now()->subDays(45)->toDateString(),
        'due_date' => now()->addDays(5)->toDateString(),
        'payment_method' => 'cash',
        'status' => Status::Issued->value,
        'subscription_fee' => 1200,
        'paid_amount' => 0,
    ])->refresh();

    $oldOverdue = Invoice::query()->create([
        'number' => 'INV-OLD-OVERDUE',
        'subscription_id' => $sub2->getKey(),
        'date' => now()->subDays(30)->toDateString(),
        'due_date' => now()->subDays(10)->toDateString(),
        'payment_method' => 'cash',
        'status' => Status::Overdue->value,
        'subscription_fee' => 2500,
        'paid_amount' => 0,
    ])->refresh();

    $recentPaid = Invoice::query()->create([
        'number' => 'INV-RECENT-PAID',
        'subscription_id' => $sub3->getKey(),
        'date' => now()->subDay()->toDateString(),
        'due_date' => now()->addDays(6)->toDateString(),
        'payment_method' => 'cash',
        'status' => Status::Paid->value,
        'subscription_fee' => 3000,
        'paid_amount' => 3000,
    ])->refresh();

    $page = Livewire::test(ListInvoices::class)
        ->assertSee(__('app.help.invoice_overview_period'))
        ->assertCanSeeTableRecords([$oldUnpaid, $oldOverdue, $recentPaid]);

    expect($page->get('filters.period'))->toBe('7days')
        ->and($page->instance()->getTabs()['all']->getBadge())->toBe('3')
        ->and($page->instance()->getTabs()[Status::Issued->value]->getBadge())->toBe('1')
        ->and($page->instance()->getTabs()[Status::Overdue->value]->getBadge())->toBe('1')
        ->and($page->instance()->getTabs()[Status::Paid->value]->getBadge())->toBe('1');

    // Overview widget defaults to Last 7 days (3000 total), while switching to All includes all 3 (6700).
    Livewire::test(InvoiceOverviewWidget::class, ['pageFilters' => ['period' => '7days']])
        ->assertSee(Helpers::formatCurrency(3000))
        ->assertDontSee(Helpers::formatCurrency(6700));

    Livewire::test(InvoiceOverviewWidget::class, ['pageFilters' => ['period' => 'all']])
        ->assertSee(Helpers::formatCurrency(6700));

    // Changing the overview period on ListInvoices does not hide older records in the table.
    $page
        ->set('filters.period', 'today')
        ->assertCanSeeTableRecords([$oldUnpaid, $oldOverdue, $recentPaid]);

    // Filtering by invoice_date scopes the table & CSV export, and resetting table filters preserves filters.period.
    $page
        ->filterTable('invoice_date', [
            'invoice_from' => now()->subDays(35)->toDateString(),
            'invoice_until' => now()->subDays(25)->toDateString(),
        ])
        ->assertCanSeeTableRecords([$oldOverdue])
        ->assertCanNotSeeTableRecords([$oldUnpaid, $recentPaid]);

    $exportAction = $page->instance()->getAction('export_csv');
    $response = $exportAction->call();
    expect($response)->toBeInstanceOf(StreamedResponse::class);

    ob_start();
    $response->sendContent();
    $csv = (string) ob_get_clean();

    expect($csv)->toContain('INV-OLD-OVERDUE')
        ->not->toContain('INV-OLD-UNPAID')
        ->not->toContain('INV-RECENT-PAID');

    $page
        ->resetTableFilters()
        ->assertCanSeeTableRecords([$oldUnpaid, $oldOverdue, $recentPaid]);

    expect($page->get('filters.period'))->toBe('today');
});

it('forbids unauthorized users from viewing the invoices list page', function (): void {
    $this->actingAs(User::factory()->create());

    $this->get(InvoiceResource::getUrl('index'))->assertForbidden();
});

it('executes email receipt and shared invoice actions cleanly across list, view, and relation managers', function (): void {
    Mail::fake();
    Queue::fake();

    config([
        'mail.default' => 'smtp',
        'mail.from.address' => 'notifications@gymie.test',
    ]);

    $member = Member::factory()->create([
        'name' => 'Receipt Member',
        'email' => 'receipt@example.com',
    ]);
    $plan = Plan::factory()->create(['amount' => 1000]);
    $paidSubscription = Subscription::factory()->for($member)->for($plan)->create();
    $unpaidSubscription = Subscription::factory()->for($member)->for($plan)->create();

    $paidInvoice = Invoice::query()->create([
        'number' => 'INV-RCPT-1',
        'subscription_id' => $paidSubscription->getKey(),
        'date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'payment_method' => 'cash',
        'status' => Status::Paid->value,
        'subscription_fee' => 1000,
        'paid_amount' => 1000,
    ])->refresh();

    $unpaidInvoice = Invoice::query()->create([
        'number' => 'INV-UNPAID-1',
        'subscription_id' => $unpaidSubscription->getKey(),
        'date' => now()->toDateString(),
        'due_date' => now()->addDays(7)->toDateString(),
        'payment_method' => 'cash',
        'status' => Status::Issued->value,
        'subscription_fee' => 1000,
        'paid_amount' => 0,
    ])->refresh();

    // 1. ViewInvoice: email_receipt, email_invoice, preview_invoice, download_invoice
    Livewire::test(ViewInvoice::class, ['record' => $paidInvoice->getRouteKey()])
        ->mountAction('email_receipt')
        ->assertActionMounted('email_receipt')
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified()
        ->mountAction('email_invoice')
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified()
        ->assertActionHasUrl('preview_invoice', route('invoices.preview', $paidInvoice))
        ->assertActionHasUrl('download_invoice', route('invoices.download', $paidInvoice));

    // 2. ListInvoices: email_receipt & email_invoice on paid invoice; send_payment_reminder, email_invoice_unpaid, add_payment, cancel_invoice on unpaid
    Livewire::test(ListInvoices::class)
        ->mountTableAction('email_receipt', $paidInvoice)
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors()
        ->assertNotified()
        ->mountTableAction('send_payment_reminder', $unpaidInvoice)
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors()
        ->assertNotified()
        ->mountTableAction('email_invoice_unpaid', $unpaidInvoice)
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors()
        ->assertNotified();

    // 3. MemberInvoicesRelationManager: email_receipt + add_payment + refund
    Livewire::test(MemberInvoicesRelationManager::class, [
        'ownerRecord' => $member,
        'pageClass' => ViewMember::class,
    ])
        ->mountTableAction('email_receipt', $paidInvoice)
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors()
        ->assertNotified()
        ->callTableAction('add_payment', $unpaidInvoice, data: [
            'amount' => 400,
            'occurred_at' => now()->toDateTimeString(),
            'payment_method' => 'cash',
        ])
        ->assertHasNoTableActionErrors()
        ->assertNotified();

    expect($unpaidInvoice->fresh()->paid_amount)->toBe('400.0000');

    // 4. SubscriptionInvoicesRelationManager: email_receipt + refund on paid invoice
    Livewire::test(SubscriptionInvoicesRelationManager::class, [
        'ownerRecord' => $paidSubscription,
        'pageClass' => ViewSubscription::class,
    ])
        ->mountTableAction('email_receipt', $paidInvoice)
        ->callMountedTableAction()
        ->assertHasNoTableActionErrors()
        ->assertNotified()
        ->callTableAction('refund', $paidInvoice, data: [
            'occurred_at' => now()->toDateTimeString(),
        ])
        ->assertHasNoTableActionErrors()
        ->assertNotified();

    expect($paidInvoice->fresh()->status)->toBe(Status::Refund);
});
