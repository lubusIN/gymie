<?php

use App\Enums\CommunicationDeliveryStatus;
use App\Enums\CommunicationRetryHandler;
use App\Enums\CommunicationTemplateKey;
use App\Filament\Resources\CommunicationDeliveries\CommunicationDeliveryResource;
use App\Filament\Resources\CommunicationDeliveries\Pages\ListCommunicationDeliveries;
use App\Filament\Resources\CommunicationTemplates\CommunicationTemplateResource;
use App\Filament\Resources\CommunicationTemplates\Pages\ListCommunicationTemplates;
use App\Jobs\SendCommunicationEmail;
use App\Models\CommunicationDelivery;
use App\Models\CommunicationTemplate;
use App\Models\User;
use App\Services\Communication\CommunicationTemplateRenderer;
use App\Services\Communication\RetryCommunicationDelivery;
use Filament\Facades\Filament;
use Filament\Support\Enums\Width;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Role::findOrCreate('super_admin', 'web');
    $this->user = User::factory()->create()->assignRole('super_admin');
    $this->actingAs($this->user);
    Filament::setCurrentPanel('admin');
});

it('installs the supported system templates', function (): void {
    expect(CommunicationTemplate::query()->count())->toBe(10)
        ->and(CommunicationTemplate::query()->pluck('key')->sort()->values()->all())->toBe([
            CommunicationTemplateKey::EnquiryFollowUp->value,
            CommunicationTemplateKey::InvoiceIssued->value,
            CommunicationTemplateKey::InvoiceOverdue->value,
            CommunicationTemplateKey::MemberInactive->value,
            CommunicationTemplateKey::MemberWelcome->value,
            CommunicationTemplateKey::MembershipExpired->value,
            CommunicationTemplateKey::MembershipExpiring->value,
            CommunicationTemplateKey::MembershipRenewed->value,
            CommunicationTemplateKey::PaymentReceipt->value,
            CommunicationTemplateKey::PaymentReminder->value,
        ]);
});

it('allows system template content to be edited without allowing its deletion', function (): void {
    $template = CommunicationTemplate::query()
        ->where('key', CommunicationTemplateKey::InvoiceIssued->value)
        ->sole();

    Livewire::test(ListCommunicationTemplates::class)
        ->callTableAction('edit', $template, [
            'subject' => 'Your invoice {{ invoice_number }}',
            'body' => 'Hi {{ member_name }}, {{ due }} is due.',
        ])
        ->assertHasNoTableActionErrors();

    expect($template->refresh())
        ->subject->toBe('Your invoice {{ invoice_number }}')
        ->body->toBe('Hi {{ member_name }}, {{ due }} is due.')
        ->isSystem()->toBeTrue()
        ->and(CommunicationTemplateResource::getPages())->not->toHaveKeys(['create', 'edit'])
        ->and(CommunicationDeliveryResource::getPages())->not->toHaveKeys(['create', 'edit'])
        ->and(CommunicationTemplateResource::canDelete($template))->toBeFalse()
        ->and(CommunicationTemplateResource::canForceDelete($template))->toBeFalse()
        ->and(fn () => $template->delete())->toThrow(AuthorizationException::class)
        ->and(fn () => $template->forceDelete())->toThrow(AuthorizationException::class);

    $nonSuperAdmin = User::factory()->create();
    $nonSuperAdmin->givePermissionTo([
        Permission::findOrCreate('Delete:CommunicationTemplate', 'web'),
        Permission::findOrCreate('ForceDelete:CommunicationTemplate', 'web'),
    ]);

    expect(Gate::forUser($nonSuperAdmin)->denies('delete', $template))->toBeTrue()
        ->and(Gate::forUser($nonSuperAdmin)->denies('forceDelete', $template))->toBeTrue();
    $this->assertModelExists($template);
});

it('creates custom templates with an application-generated key', function (): void {
    Livewire::test(ListCommunicationTemplates::class)
        ->callAction('create', [
            'name' => 'Birthday greeting',
            'event' => CommunicationTemplateKey::MemberWelcome->value,
            'subject' => 'Happy birthday {{ member_name }}',
            'body' => 'We hope you have a great day, {{ member_name }}.',
        ])
        ->assertHasNoActionErrors();

    $template = CommunicationTemplate::query()->where('name', 'Birthday greeting')->sole();

    expect($template->key)->toStartWith('custom_')
        ->and($template->channel)->toBe('email')
        ->and($template->isSystem())->toBeFalse()
        ->and($template->event)->toBe(CommunicationTemplateKey::MemberWelcome)
        ->and($template->availableVariables())->toBe(['member_name', 'member_code', 'gym_name']);
});

it('recovers variables for legacy templates without a stored event', function (string $key, array $variables): void {
    $template = CommunicationTemplate::factory()->make([
        'key' => $key,
        'event' => null,
    ]);

    expect($template->availableVariables())->toBe($variables);
})->with([
    'built-in template' => [
        CommunicationTemplateKey::MemberWelcome->value,
        ['member_name', 'member_code', 'gym_name'],
    ],
    'custom template' => [
        'custom_legacy_template',
        [],
    ],
]);

it('rejects unsupported template variables', function (): void {
    $template = CommunicationTemplate::query()
        ->where('key', CommunicationTemplateKey::InvoiceIssued->value)
        ->sole();

    expect(fn () => $template->update([
        'subject' => 'Invoice {{ secret_value }}',
    ]))->toThrow(ValidationException::class, 'Unsupported variables: secret_value');
});

it('renders the template and delivery history workspaces', function (): void {
    $delivery = CommunicationDelivery::factory()->create();

    Livewire::test(ListCommunicationTemplates::class)
        ->assertCanSeeTableRecords(CommunicationTemplate::query()->get());

    Livewire::test(ListCommunicationDeliveries::class)
        ->assertCanSeeTableRecords([$delivery]);
});

it('opens a template row in the view modal instead of the edit page', function (): void {
    $template = CommunicationTemplate::query()->firstOrFail();
    $table = Livewire::test(ListCommunicationTemplates::class)->instance()->getTable();

    expect($table->getRecordAction($template))->toBe('view')
        ->and($table->getRecordUrl($template))->toBeNull();
});

it('previews a template with safe samples and queues a marked test delivery', function (): void {
    config([
        'mail.default' => 'smtp',
        'mail.from.address' => 'notifications@gymie.test',
    ]);
    Queue::fake([SendCommunicationEmail::class]);
    $template = CommunicationTemplate::query()
        ->where('key', CommunicationTemplateKey::MemberWelcome->value)
        ->sole();
    $preview = app(CommunicationTemplateRenderer::class)->render(
        $template,
        $template->eventKey()?->sampleVariables() ?? [],
    );

    expect($preview)
        ->subject->toBe('Welcome to Demo Gym')
        ->body->toContain('Taylor Member')
        ->body->not->toContain('{{');

    Livewire::test(ListCommunicationTemplates::class)
        ->assertTableActionVisible('preview_and_test', $template)
        ->callTableAction('preview_and_test', $template, [
            'recipient' => 'owner@example.com',
        ])
        ->assertHasNoTableActionErrors()
        ->assertNotified(__('app.communication.test_delivery_queued'));

    $delivery = CommunicationDelivery::query()->sole();

    expect($delivery)
        ->is_test->toBeTrue()
        ->recipient->toBe('owner@example.com')
        ->related->toBeNull()
        ->and($delivery->retry_payload['variables'])->toMatchArray([
            'member_name' => 'Taylor Member',
            'member_code' => 'MEM-001',
            'gym_name' => 'Demo Gym',
        ]);

    Livewire::test(ListCommunicationDeliveries::class)
        ->assertSee(__('app.communication.test_delivery'));

    Queue::assertPushed(SendCommunicationEmail::class, fn (SendCommunicationEmail $job): bool => $job->deliveryId === $delivery->getKey());
});

it('does not queue a test delivery when outbound mail is unavailable', function (): void {
    config(['mail.default' => 'log']);
    Queue::fake([SendCommunicationEmail::class]);
    $template = CommunicationTemplate::query()->firstOrFail();

    Livewire::test(ListCommunicationTemplates::class)
        ->callTableAction('preview_and_test', $template, [
            'recipient' => 'owner@example.com',
        ])
        ->assertNotified(__('app.notifications.failed'));

    expect(CommunicationDelivery::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('validates the test recipient before queueing a template', function (): void {
    config([
        'mail.default' => 'smtp',
        'mail.from.address' => 'notifications@gymie.test',
    ]);
    Queue::fake([SendCommunicationEmail::class]);
    $template = CommunicationTemplate::query()->firstOrFail();

    Livewire::test(ListCommunicationTemplates::class)
        ->callTableAction('preview_and_test', $template, [
            'recipient' => 'not-an-email',
        ])
        ->assertHasTableActionErrors(['recipient' => 'email']);

    expect(CommunicationDelivery::query()->count())->toBe(0);
    Queue::assertNothingPushed();
});

it('opens a delivery row in a view modal without exposing a view page', function (): void {
    $delivery = CommunicationDelivery::factory()->create();
    $table = Livewire::test(ListCommunicationDeliveries::class)->instance()->getTable();

    expect($table->getRecordAction($delivery))->toBe('view')
        ->and($table->getRecordUrl($delivery))->toBeNull()
        ->and(CommunicationDeliveryResource::getPages())->not->toHaveKey('view');
});

it('allows deleting only non-queued test deliveries while blocking real, queued, and bulk deletions', function (): void {
    $queuedTest = CommunicationDelivery::factory()->create([
        'status' => CommunicationDeliveryStatus::Queued,
        'is_test' => true,
    ]);
    $sentTest = CommunicationDelivery::factory()->create([
        'status' => CommunicationDeliveryStatus::Sent,
        'is_test' => true,
        'sent_at' => now(),
    ]);
    $failedTest = CommunicationDelivery::factory()->create([
        'status' => CommunicationDeliveryStatus::Failed,
        'is_test' => true,
        'failed_at' => now(),
    ]);
    $skippedTest = CommunicationDelivery::factory()->create([
        'status' => CommunicationDeliveryStatus::Skipped,
        'is_test' => true,
    ]);
    $sentReal = CommunicationDelivery::factory()->create([
        'status' => CommunicationDeliveryStatus::Sent,
        'is_test' => false,
        'sent_at' => now(),
    ]);
    $failedReal = CommunicationDelivery::factory()->create([
        'status' => CommunicationDeliveryStatus::Failed,
        'is_test' => false,
        'failed_at' => now(),
    ]);

    $authorizedUser = User::factory()->create();
    $authorizedUser->givePermissionTo([
        Permission::findOrCreate('ViewAny:CommunicationDelivery', 'web'),
        Permission::findOrCreate('Delete:CommunicationDelivery', 'web'),
        Permission::findOrCreate('DeleteAny:CommunicationDelivery', 'web'),
        Permission::findOrCreate('ForceDelete:CommunicationDelivery', 'web'),
        Permission::findOrCreate('ForceDeleteAny:CommunicationDelivery', 'web'),
    ]);

    $listTest = Livewire::test(ListCommunicationDeliveries::class)
        ->assertTableActionHidden('delete', $queuedTest)
        ->assertTableActionHidden('delete', $sentReal)
        ->assertTableActionHidden('delete', $failedReal)
        ->assertTableActionVisible('delete', $sentTest)
        ->assertTableActionVisible('delete', $failedTest)
        ->assertTableActionVisible('delete', $skippedTest)
        ->callTableAction('delete', $sentTest)
        ->assertHasNoTableActionErrors();

    expect($listTest->instance()->getTable()->getToolbarActions())->toBeEmpty();

    $this->assertModelMissing($sentTest);

    expect(CommunicationDeliveryResource::canDelete($queuedTest))->toBeFalse()
        ->and(CommunicationDeliveryResource::canDelete($sentReal))->toBeFalse()
        ->and(CommunicationDeliveryResource::canDelete($failedReal))->toBeFalse()
        ->and(CommunicationDeliveryResource::canDelete($failedTest))->toBeTrue()
        ->and(CommunicationDeliveryResource::canDelete($skippedTest))->toBeTrue()
        ->and(CommunicationDeliveryResource::canDeleteAny())->toBeFalse()
        ->and(CommunicationDeliveryResource::canForceDelete($failedTest))->toBeFalse()
        ->and(CommunicationDeliveryResource::canForceDeleteAny())->toBeFalse()
        ->and(Gate::forUser($authorizedUser)->denies('delete', $queuedTest))->toBeTrue()
        ->and(Gate::forUser($authorizedUser)->denies('delete', $sentReal))->toBeTrue()
        ->and(Gate::forUser($authorizedUser)->allows('delete', $failedTest))->toBeTrue()
        ->and(Gate::forUser($authorizedUser)->denies('deleteAny', CommunicationDelivery::class))->toBeTrue()
        ->and(Gate::forUser($authorizedUser)->denies('forceDelete', $failedTest))->toBeTrue()
        ->and(Gate::forUser($authorizedUser)->denies('forceDeleteAny', CommunicationDelivery::class))->toBeTrue();

    expect(fn () => $queuedTest->delete())->toThrow(AuthorizationException::class)
        ->and(fn () => $sentReal->delete())->toThrow(AuthorizationException::class);

    $this->assertModelExists($queuedTest);
    $this->assertModelExists($sentReal);
    $this->assertModelExists($failedReal);
});

it('validates template variables case-insensitively while enforcing the allowlist', function (): void {
    $template = CommunicationTemplate::factory()->custom()->create([
        'event' => CommunicationTemplateKey::MemberWelcome,
        'subject' => 'Welcome {{ MEMBER_NAME }}',
        'body' => 'Hello {{ Member_Name }} at {{ Gym_Name }}',
    ]);

    expect($template->fresh()->subject)->toBe('Welcome {{ MEMBER_NAME }}');

    expect(fn () => CommunicationTemplate::factory()->custom()->create([
        'event' => CommunicationTemplateKey::MemberWelcome,
        'subject' => 'Welcome {{ Unknown_Var }}',
        'body' => 'Hello {{ Member_Name }}',
    ]))->toThrow(ValidationException::class);
});

it('counts only sent non-test deliveries in sent_count while preserving deliveries_count', function (): void {
    $template = CommunicationTemplate::query()
        ->where('key', CommunicationTemplateKey::MemberWelcome->value)
        ->sole();

    CommunicationDelivery::factory()->create([
        'communication_template_id' => $template->id,
        'status' => CommunicationDeliveryStatus::Sent,
        'is_test' => false,
        'sent_at' => now(),
    ]);
    CommunicationDelivery::factory()->create([
        'communication_template_id' => $template->id,
        'status' => CommunicationDeliveryStatus::Sent,
        'is_test' => true,
        'sent_at' => now(),
    ]);
    CommunicationDelivery::factory()->create([
        'communication_template_id' => $template->id,
        'status' => CommunicationDeliveryStatus::Failed,
        'is_test' => false,
        'failed_at' => now(),
    ]);
    CommunicationDelivery::factory()->create([
        'communication_template_id' => $template->id,
        'status' => CommunicationDeliveryStatus::Queued,
        'is_test' => false,
    ]);

    $queried = CommunicationTemplateResource::getEloquentQuery()->findOrFail($template->id);

    expect((int) $queried->sent_count)->toBe(1)
        ->and((int) $queried->deliveries_count)->toBe(4)
        ->and($queried->deliveries()->count())->toBe(4);
});

it('explains in retry confirmation that retrying uses the current template', function (): void {
    expect(__('app.communication.retry_confirmation'))
        ->toContain('current template');
});

it('shows retry only for authorized failed deliveries with retry context', function (): void {
    config([
        'mail.default' => 'smtp',
        'mail.from.address' => 'notifications@gymie.test',
    ]);
    Queue::fake([SendCommunicationEmail::class]);
    $failedDelivery = CommunicationDelivery::factory()->create([
        'status' => CommunicationDeliveryStatus::Failed,
        'failed_at' => now(),
        'retry_payload' => [
            'handler' => CommunicationRetryHandler::Communication->value,
            'variables' => [],
        ],
    ]);
    $queuedDelivery = CommunicationDelivery::factory()->create();

    Livewire::test(ListCommunicationDeliveries::class)
        ->assertTableActionVisible('retry', $failedDelivery)
        ->assertTableActionHidden('retry', $queuedDelivery)
        ->callTableAction('retry', $failedDelivery)
        ->assertHasNoTableActionErrors();

    expect($failedDelivery->refresh()->status)->toBe(CommunicationDeliveryStatus::Queued);
    Queue::assertPushed(SendCommunicationEmail::class);
});

it('protects templates and delivery history with dedicated permissions', function (): void {
    $defaultTemplate = CommunicationTemplate::query()
        ->where('key', CommunicationTemplateKey::MemberWelcome->value)
        ->sole();
    $customTemplate = CommunicationTemplate::factory()->custom()->create();
    $delivery = CommunicationDelivery::factory()->create([
        'status' => CommunicationDeliveryStatus::Failed,
        'failed_at' => now(),
        'retry_payload' => [
            'handler' => CommunicationRetryHandler::Communication->value,
            'variables' => [],
        ],
    ]);
    $viewer = User::factory()->create();
    $this->actingAs($viewer);

    $this->get(CommunicationTemplateResource::getUrl())->assertForbidden();
    $this->get(CommunicationDeliveryResource::getUrl())->assertForbidden();

    $viewer->givePermissionTo([
        Permission::findOrCreate('ViewAny:CommunicationTemplate', 'web'),
        Permission::findOrCreate('ViewAny:CommunicationDelivery', 'web'),
    ]);

    $this->get(CommunicationTemplateResource::getUrl())->assertSuccessful();
    $this->get(CommunicationDeliveryResource::getUrl())->assertSuccessful();

    Livewire::test(ListCommunicationTemplates::class)
        ->assertTableActionHidden('preview_and_test', $defaultTemplate)
        ->assertTableActionHidden('delivery_settings', $defaultTemplate)
        ->assertTableActionHidden('use_for_event', $customTemplate);

    $testDelivery = CommunicationDelivery::factory()->create([
        'status' => CommunicationDeliveryStatus::Sent,
        'is_test' => true,
        'sent_at' => now(),
    ]);

    Livewire::test(ListCommunicationDeliveries::class)
        ->assertTableActionHidden('retry', $delivery)
        ->assertTableActionHidden('delete', $delivery)
        ->assertTableActionHidden('delete', $testDelivery);
});

it('filters templates by usage tabs and table filters', function (): void {
    $custom = CommunicationTemplate::factory()->custom()->create([
        'event' => CommunicationTemplateKey::MemberWelcome,
        'name' => 'Custom Welcome',
    ]);
    $systemWelcome = CommunicationTemplate::query()
        ->where('key', CommunicationTemplateKey::MemberWelcome->value)
        ->sole();

    $templateList = Livewire::test(ListCommunicationTemplates::class)
        ->assertSeeHtml('data-table-tabs')
        ->set('activeTab', 'in_use')
        ->assertCanSeeTableRecords([$systemWelcome])
        ->assertCanNotSeeTableRecords([$custom])
        ->set('activeTab', 'available')
        ->assertCanSeeTableRecords([$custom])
        ->assertCanNotSeeTableRecords([$systemWelcome]);

    $templateTabs = $templateList->instance()->getCachedTabs();
    expect($templateTabs['all']->getBadgeColor($templateTabs['all']->getBadge()))->toBe('primary')
        ->and($templateTabs['in_use']->getBadgeColor($templateTabs['in_use']->getBadge()))->toBe('success')
        ->and($templateTabs['available']->getBadgeColor($templateTabs['available']->getBadge()))->toBe('gray');

    Livewire::test(ListCommunicationTemplates::class)
        ->filterTable('template_type', 'custom')
        ->assertCanSeeTableRecords([$custom])
        ->assertCanNotSeeTableRecords([$systemWelcome]);
});

it('renders new and edit template modals with clickable variables and without channel field', function (): void {
    $template = CommunicationTemplate::factory()->custom()->create([
        'event' => CommunicationTemplateKey::MemberWelcome,
    ]);

    $createTest = Livewire::test(ListCommunicationTemplates::class)
        ->mountAction('create')
        ->set('mountedActions.0.data.subject', 'Existing subject')
        ->set('mountedActions.0.data.body', 'Existing body')
        ->set('mountedActions.0.data.event', CommunicationTemplateKey::MemberWelcome->value);

    expect($createTest->instance()->getMountedAction()->getModalHeading())->toBe('New template')
        ->and($createTest->instance()->getMountedAction()->getModalWidth())->toBe(Width::ThreeExtraLarge)
        ->and($createTest->get('mountedActions.0.data.subject'))->toBe('Existing subject')
        ->and($createTest->get('mountedActions.0.data.body'))->toBe('Existing body');

    $editTest = Livewire::test(ListCommunicationTemplates::class)
        ->mountTableAction('edit', $template);

    expect($editTest->instance()->getMountedAction()->getModalHeading())->toBe('Edit template')
        ->and($editTest->instance()->getMountedAction()->getModalWidth())->toBe(Width::ThreeExtraLarge);

    $pickerHtml = view('filament.communication.variable-picker', [
        'variables' => CommunicationTemplateKey::MemberWelcome->variables(),
    ])->render();

    expect($pickerHtml)
        ->toContain('{{ member_name }}')
        ->toContain('Click a variable to insert it into the subject or message.');
});

it('filters delivery history by status tabs and delivery type', function (): void {
    $sentDelivery = CommunicationDelivery::factory()->create([
        'status' => CommunicationDeliveryStatus::Sent,
        'is_test' => false,
        'sent_at' => now(),
    ]);
    $testDelivery = CommunicationDelivery::factory()->create([
        'status' => CommunicationDeliveryStatus::Failed,
        'is_test' => true,
        'failed_at' => now(),
    ]);

    $deliveryList = Livewire::test(ListCommunicationDeliveries::class)
        ->assertSee('Delivery history')
        ->assertSeeHtml('data-table-tabs')
        ->set('activeTab', CommunicationDeliveryStatus::Sent->value)
        ->assertCanSeeTableRecords([$sentDelivery])
        ->assertCanNotSeeTableRecords([$testDelivery])
        ->set('activeTab', 'all')
        ->filterTable('delivery_type', 'test')
        ->assertCanSeeTableRecords([$testDelivery])
        ->assertCanNotSeeTableRecords([$sentDelivery]);

    $deliveryTabs = $deliveryList->instance()->getCachedTabs();
    expect($deliveryTabs['all']->getBadgeColor($deliveryTabs['all']->getBadge()))->toBe('primary')
        ->and($deliveryTabs[CommunicationDeliveryStatus::Queued->value]->getBadgeColor(0))->toBe('warning')
        ->and($deliveryTabs[CommunicationDeliveryStatus::Sent->value]->getBadgeColor($deliveryTabs[CommunicationDeliveryStatus::Sent->value]->getBadge()))->toBe('success')
        ->and($deliveryTabs[CommunicationDeliveryStatus::Failed->value]->getBadgeColor($deliveryTabs[CommunicationDeliveryStatus::Failed->value]->getBadge()))->toBe('danger')
        ->and($deliveryTabs[CommunicationDeliveryStatus::Skipped->value]->getBadgeColor(0))->toBe('gray');
});

it('links template sent count to filtered delivery history when positive and authorized', function (): void {
    $templateWithSent = CommunicationTemplate::query()
        ->where('key', CommunicationTemplateKey::MemberWelcome->value)
        ->sole();
    $templateWithoutSent = CommunicationTemplate::query()
        ->where('key', CommunicationTemplateKey::InvoiceIssued->value)
        ->sole();

    CommunicationDelivery::factory()->create([
        'communication_template_id' => $templateWithSent->id,
        'status' => CommunicationDeliveryStatus::Sent,
        'is_test' => false,
        'sent_at' => now(),
    ]);

    $table = Livewire::test(ListCommunicationTemplates::class)->instance()->getTable();
    $sentColumn = $table->getColumn('sent_count');

    $queriedWithSent = CommunicationTemplateResource::getEloquentQuery()->findOrFail($templateWithSent->id);
    $queriedWithoutSent = CommunicationTemplateResource::getEloquentQuery()->findOrFail($templateWithoutSent->id);

    $url = $sentColumn->record($queriedWithSent)->getUrl();
    expect($url)->toContain('tab=sent')
        ->toContain('communication_template_id')
        ->toContain('delivery_type')
        ->and($sentColumn->record($queriedWithoutSent)->getUrl())->toBeNull();
});

it('flags only deliveries queued for more than 60 minutes as stale and clears on manual retry', function (): void {
    config([
        'mail.default' => 'smtp',
        'mail.from.address' => 'notifications@gymie.test',
    ]);
    Queue::fake([SendCommunicationEmail::class]);

    $now = now()->startOfSecond();
    $this->travelTo($now);

    $freshQueued = CommunicationDelivery::factory()->create([
        'status' => CommunicationDeliveryStatus::Queued,
        'queued_at' => $now->copy()->subMinutes(60),
    ]);
    $staleQueued = CommunicationDelivery::factory()->create([
        'status' => CommunicationDeliveryStatus::Queued,
        'queued_at' => $now->copy()->subMinutes(61),
    ]);
    $missingTimestamp = CommunicationDelivery::factory()->create([
        'status' => CommunicationDeliveryStatus::Queued,
        'queued_at' => null,
    ]);
    $oldSent = CommunicationDelivery::factory()->create([
        'status' => CommunicationDeliveryStatus::Sent,
        'queued_at' => $now->copy()->subHours(3),
        'sent_at' => $now->copy()->subHours(2),
    ]);
    $oldFailed = CommunicationDelivery::factory()->create([
        'status' => CommunicationDeliveryStatus::Failed,
        'queued_at' => $now->copy()->subHours(3),
        'failed_at' => $now->copy()->subHours(2),
        'retry_payload' => [
            'handler' => CommunicationRetryHandler::Communication->value,
            'variables' => [],
        ],
    ]);
    $oldSkipped = CommunicationDelivery::factory()->create([
        'status' => CommunicationDeliveryStatus::Skipped,
        'queued_at' => $now->copy()->subHours(3),
    ]);

    expect($freshQueued->isStaleQueued($now))->toBeFalse()
        ->and($staleQueued->isStaleQueued($now))->toBeTrue()
        ->and($missingTimestamp->isStaleQueued($now))->toBeFalse()
        ->and($oldSent->isStaleQueued($now))->toBeFalse()
        ->and($oldFailed->isStaleQueued($now))->toBeFalse()
        ->and($oldSkipped->isStaleQueued($now))->toBeFalse();

    $warning = __('app.communication.stale_queued_warning');

    $table = Livewire::test(ListCommunicationDeliveries::class)->instance()->getTable();
    $statusColumn = $table->getColumn('status');

    $staleStatusHtml = (string) $statusColumn->record($staleQueued)->getState();
    $freshStatusHtml = (string) $statusColumn->record($freshQueued)->getState();

    expect($staleStatusHtml)
        ->toContain($warning)
        ->toContain('inline-flex items-center gap-2 whitespace-nowrap')
        ->toContain('fi-badge fi-size-sm')
        ->toContain('fi-icon fi-size-sm')
        ->toContain('<svg')
        ->not->toContain('<button')
        ->and($freshStatusHtml)
        ->toContain('fi-badge fi-size-sm')
        ->not->toContain($warning)
        ->not->toContain('<svg');

    $staleModalHtml = view('filament.communication.delivery-view-modal', [
        'recipient' => 'stale@example.com',
        'sentBy' => 'System',
        'deliveryType' => 'Standard',
        'relatedLabel' => '—',
        'isStaleQueued' => true,
    ])->render();

    $freshModalHtml = view('filament.communication.delivery-view-modal', [
        'recipient' => 'fresh@example.com',
        'sentBy' => 'System',
        'deliveryType' => 'Standard',
        'relatedLabel' => '—',
        'isStaleQueued' => false,
    ])->render();

    expect($staleModalHtml)->toContain($warning)
        ->and($freshModalHtml)->not->toContain($warning);

    app(RetryCommunicationDelivery::class)->handle($oldFailed);

    expect($oldFailed->refresh()->status)->toBe(CommunicationDeliveryStatus::Queued)
        ->and($oldFailed->isStaleQueued())->toBeFalse();
});
