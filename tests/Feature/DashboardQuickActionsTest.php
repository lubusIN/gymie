<?php

use App\Enums\Status;
use App\Filament\Pages\Dashboard;
use App\Filament\Resources\Enquiries\EnquiryResource;
use App\Filament\Resources\Members\MemberResource;
use App\Models\Attendance;
use App\Models\Expense;
use App\Models\Invoice;
use App\Models\Member;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $owner = Role::findOrCreate('owner', 'web');
    $owner->givePermissionTo(
        Permission::findOrCreate('Create:Member', 'web'),
        Permission::findOrCreate('Create:Enquiry', 'web'),
        Permission::findOrCreate('Create:Attendance', 'web'),
        Permission::findOrCreate('ViewAny:Invoice', 'web'),
        Permission::findOrCreate('Update:Invoice', 'web'),
        Permission::findOrCreate('Create:Expense', 'web'),
    );

    $this->owner = User::factory()->create()->assignRole($owner);
});

it('shows quick actions dropdown before the date range selector and filters by permission', function (): void {
    $this->actingAs($this->owner);

    Livewire::test(Dashboard::class)
        ->assertSeeInOrder([
            __('app.actions.quick_actions'),
            'filters.period',
        ])
        ->assertActionVisible('new_member')
        ->assertActionVisible('new_enquiry')
        ->assertActionVisible('check_in')
        ->assertActionVisible('record_payment')
        ->assertActionVisible('add_expense')
        ->assertActionHasUrl('new_member', MemberResource::getUrl('create'))
        ->assertActionHasUrl('new_enquiry', EnquiryResource::getUrl('create'));

    $limitedUser = User::factory()->create();
    $limitedUser->givePermissionTo(Permission::findOrCreate('Create:Member', 'web'));
    $this->actingAs($limitedUser);

    Livewire::test(Dashboard::class)
        ->assertSee(__('app.actions.quick_actions'))
        ->assertActionVisible('new_member')
        ->assertActionHidden('new_enquiry')
        ->assertActionHidden('check_in')
        ->assertActionHidden('record_payment')
        ->assertActionHidden('add_expense');

    $viewerOnly = User::factory()->create();
    $this->actingAs($viewerOnly);

    Livewire::test(Dashboard::class)
        ->assertDontSee(__('app.actions.quick_actions'));
});

it('checks in an active member from dashboard quick actions', function (): void {
    $this->actingAs($this->owner);
    $this->travelTo('2026-12-16 10:00:00');

    try {
        $member = Member::factory()->create(['status' => Status::Active]);
        Subscription::factory()->for($member)->create([
            'start_date' => '2026-12-01',
            'end_date' => '2026-12-31',
            'status' => Status::Ongoing,
        ]);

        Livewire::test(Dashboard::class)
            ->callAction('check_in', [
                'member_id' => $member->getKey(),
            ])
            ->assertHasNoActionErrors()
            ->assertNotified(__('app.notifications.member_checked_in'));

        expect(Attendance::query()->whereBelongsTo($member)->count())->toBe(1);
    } finally {
        $this->travelBack();
    }
});

it('records an invoice payment from dashboard quick actions', function (): void {
    $this->actingAs($this->owner);

    $invoice = Invoice::factory()->create([
        'paid_amount' => 0,
        'status' => Status::Issued,
    ]);
    $invoice->refresh();

    $paymentAmount = round((float) $invoice->due_amount / 2, 2);
    $expectedDue = round((float) $invoice->due_amount - $paymentAmount, 2);

    Livewire::test(Dashboard::class)
        ->callAction('record_payment', [
            'submission_key' => (string) Str::uuid(),
            'invoice_id' => $invoice->getKey(),
            'amount' => $paymentAmount,
            'occurred_at' => now()->utc()->toDateTimeString(),
            'payment_method' => 'cash',
            'note' => 'Dashboard quick payment',
        ])
        ->assertHasNoActionErrors()
        ->assertNotified(__('app.notifications.payment_added'));

    $invoice->refresh();

    expect((float) $invoice->paid_amount)->toBe($paymentAmount)
        ->and((float) $invoice->due_amount)->toBe($expectedDue);
});

it('creates an expense from dashboard quick actions', function (): void {
    $this->actingAs($this->owner);

    Livewire::test(Dashboard::class)
        ->callAction('add_expense', [
            'name' => 'Gym mats',
            'category' => 'equipment',
            'amount' => 250,
            'date' => '2026-12-16',
            'status' => Status::Pending->value,
        ])
        ->assertHasNoActionErrors();

    expect(Expense::query()->where('name', 'Gym mats')->exists())->toBeTrue();
});
