<?php

use App\Enums\Status;
use App\Filament\Resources\Enquiries\EnquiryResource;
use App\Filament\Resources\Enquiries\Pages\CreateEnquiry;
use App\Filament\Resources\Members\MemberResource;
use App\Filament\Resources\Members\Pages\CreateMember;
use App\Filament\Resources\Members\Pages\EditMember;
use App\Models\Enquiry;
use App\Models\Member;
use App\Models\User;
use App\Support\Filament\DuplicateContactLink;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    app()->setLocale('en');
    Role::findOrCreate('super_admin', 'web');
    $this->user = User::factory()->create()->assignRole('super_admin');
    $this->actingAs($this->user);
    Filament::setCurrentPanel('admin');
});

it('links to an existing member when an enquiry email or contact matches', function (): void {
    $member = Member::factory()->create([
        'name' => 'Existing Member',
        'email' => 'existing@example.com',
        'contact' => '+91 9000000000',
        'status' => Status::Active,
    ]);

    Livewire::test(CreateEnquiry::class)
        ->set('data.email', 'existing@example.com')
        ->assertSee('This email matches an existing record. Review it before continuing.')
        ->assertSee('Check record')
        ->assertDontSee('Possible duplicate found')
        ->assertDontSee('Existing Member · Member · Active')
        ->assertSee(MemberResource::getUrl('view', ['record' => $member]))
        ->set('data.email', 'different@example.com')
        ->set('data.contact', '+91 9000000000')
        ->assertSee('Check record');
});

it('links to an existing enquiry when a member email matches', function (): void {
    Enquiry::factory()->create([
        'name' => 'Existing Lead',
        'email' => 'lead@example.com',
        'status' => Status::Lead,
    ]);

    Livewire::test(CreateMember::class)
        ->set('data.email', 'lead@example.com')
        ->assertSee('This email matches an existing record. Review it before continuing.')
        ->assertSee('Check record')
        ->assertDontSee('Possible duplicate found')
        ->assertDontSee('Existing Lead · Enquiry · Lead');
});

it('does not flag the source enquiry during member conversion', function (): void {
    $enquiry = Enquiry::factory()->create([
        'email' => 'conversion@example.com',
        'contact' => '+91 9111111111',
        'status' => Status::Lead,
    ]);

    Livewire::withQueryParams(['enquiry_id' => $enquiry->getKey()])
        ->test(CreateMember::class)
        ->assertDontSee('Check record');
});

it('does not flag the member being edited as a duplicate', function (): void {
    $member = Member::factory()->create([
        'email' => 'current@example.com',
        'contact' => '+91 9333333333',
    ]);

    Livewire::test(EditMember::class, ['record' => $member->getRouteKey()])
        ->assertDontSee('Check record');
});

it('allows shared contact details after linking to the existing record', function (): void {
    Enquiry::factory()->create([
        'email' => 'family@example.com',
        'contact' => '+91 9222222222',
    ]);

    $this->postJson('/api/v1/enquiries', [
        'name' => 'Family Member',
        'email' => 'family@example.com',
        'contact' => '+91 9222222222',
    ])->assertSuccessful();

    expect(Enquiry::query()->where('email', 'family@example.com')->count())->toBe(2);
});

it('does not reveal a matching record without permission to view it', function (): void {
    $member = Member::factory()->create([
        'name' => '<script>alert("private")</script>',
        'email' => 'private@example.com',
    ]);

    $permissions = collect(['ViewAny:Enquiry', 'Create:Enquiry'])
        ->map(fn (string $permission): Permission => Permission::findOrCreate($permission, 'web'));
    $restrictedUser = User::factory()->create()->givePermissionTo($permissions);
    $this->actingAs($restrictedUser);

    Livewire::test(CreateEnquiry::class)
        ->set('data.email', 'private@example.com')
        ->assertDontSee('Check record')
        ->assertDontSee(MemberResource::getUrl('view', ['record' => $member]))
        ->assertDontSee('alert("private")');
});

it('matches normalized phone formats without cross-matching different international prefixes', function (): void {
    $member = Member::factory()->create([
        'contact' => '+91 98765-43210',
        'status' => Status::Active,
    ]);

    Livewire::test(CreateEnquiry::class)
        ->set('data.contact', '+919876543210')
        ->assertSee('Check record')
        ->assertSee(MemberResource::getUrl('view', ['record' => $member]))
        ->set('data.contact', '+1 9876543210')
        ->assertDontSee('Check record')
        ->set('data.contact', '9876543210')
        ->assertDontSee('Check record');

    $localEnquiry = Enquiry::factory()->create([
        'contact' => '(987) 654-3210',
        'status' => Status::Lead,
    ]);

    Livewire::test(CreateMember::class)
        ->set('data.contact', '9876543210')
        ->assertSee('Check record')
        ->assertSee(EnquiryResource::getUrl('view', ['record' => $localEnquiry]));
});

it('matches email addresses case-insensitively and ignores empty or punctuation-only values', function (): void {
    $member = Member::factory()->create([
        'email' => '  alex@example.com  ',
        'contact' => null,
        'status' => Status::Active,
    ]);

    Enquiry::factory()->create([
        'email' => null,
        'contact' => '',
        'status' => Status::Lead,
    ]);

    Livewire::test(CreateEnquiry::class)
        ->set('data.email', '  Alex@Example.COM  ')
        ->assertSee('Check record')
        ->assertSee(MemberResource::getUrl('view', ['record' => $member]))
        ->set('data.email', '   ')
        ->set('data.contact', ' + - ( ) ')
        ->assertDontSee('Check record');
});

it('ignores converted enquiries with an active member and still flags a different matching member during conversion', function (): void {
    $convertedEnquiry = Enquiry::factory()->create([
        'email' => 'converted@example.com',
        'contact' => '+91 9444444444',
        'status' => Status::Member,
    ]);
    Member::factory()->create([
        'enquiry_id' => $convertedEnquiry->getKey(),
        'email' => 'updated-after-conversion@example.com',
        'status' => Status::Active,
    ]);

    expect(DuplicateContactLink::make('email', 'converted@example.com'))->toBe([]);

    $sourceEnquiry = Enquiry::factory()->create([
        'email' => 'source@example.com',
        'contact' => '+91 9555555555',
        'status' => Status::Lead,
    ]);

    $otherMember = Member::factory()->create([
        'email' => 'other@example.com',
        'status' => Status::Active,
    ]);

    Livewire::withQueryParams(['enquiry_id' => $sourceEnquiry->getKey()])
        ->test(CreateMember::class)
        ->assertDontSee('Check record')
        ->set('data.email', 'OTHER@example.com')
        ->assertSee('Check record')
        ->assertSee(MemberResource::getUrl('view', ['record' => $otherMember]))
        ->assertDontSee(EnquiryResource::getUrl('view', ['record' => $convertedEnquiry]));
});

it('skips unauthorized table queries and short-circuits enquiry queries when a member matches', function (): void {
    Member::factory()->create([
        'email' => 'match@example.com',
        'status' => Status::Active,
    ]);

    DB::flushQueryLog();
    DB::enableQueryLog();

    DuplicateContactLink::make('email', 'match@example.com');
    $authorizedTableQueries = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $query): bool => str_contains($query, 'members') || str_contains($query, 'enquiries'))
        ->values()
        ->all();

    DB::disableQueryLog();

    expect($authorizedTableQueries)->toHaveCount(1)
        ->and($authorizedTableQueries[0])->toContain('members');

    $permissions = collect(['ViewAny:Enquiry', 'Create:Enquiry'])
        ->map(fn (string $permission): Permission => Permission::findOrCreate($permission, 'web'));
    $restrictedUser = User::factory()->create()->givePermissionTo($permissions);
    $this->actingAs($restrictedUser);

    DB::flushQueryLog();
    DB::enableQueryLog();

    $result = DuplicateContactLink::make('email', 'match@example.com');
    $restrictedTableQueries = collect(DB::getQueryLog())
        ->pluck('query')
        ->filter(fn (string $query): bool => str_contains($query, 'members') || str_contains($query, 'enquiries'))
        ->values()
        ->all();

    DB::disableQueryLog();

    expect($result)->toBe([])
        ->and($restrictedTableQueries)->toBe([]);
});
