<?php

namespace App\Filament\Resources\Members\Schemas;

use App\Filament\Infolists\Components\ActivityTimelineEntry;
use App\Filament\Resources\Enquiries\EnquiryResource;
use App\Filament\Resources\Members\Pages\ViewMember;
use App\Filament\Resources\Members\RelationManagers\AttendancesRelationManager;
use App\Filament\Resources\Members\RelationManagers\InvoicesRelationManager;
use App\Filament\Resources\Members\RelationManagers\SubscriptionsRelationManager;
use App\Models\Member;
use App\Support\AppConfig;
use Carbon\Carbon;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Livewire as LivewireComponent;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

class MemberInfolist
{
    /**
     * Configure the member "view" infolist schema.
     */
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Tabs::make(__('app.resources.members.singular'))
                    ->key('member_sections')
                    ->contained(false)
                    ->extraAttributes(['class' => 'gymie-enquiry-tabs'])
                    ->persistTabInQueryString()
                    ->tabs([
                        Tab::make('details')
                            ->label(__('app.ui.details'))
                            ->key('details_tab')
                            ->schema([
                                Grid::make(['default' => 1, 'xl' => 12])->schema([
                                    Group::make()
                                        ->columnSpan(['default' => 1, 'xl' => 7])
                                        ->schema([
                                            self::contactDetailsSection(),
                                        ]),
                                    Group::make()
                                        ->columnSpan(['default' => 1, 'xl' => 5])
                                        ->schema([
                                            self::membershipOverviewSection(),
                                            self::fitnessProfileSection(),
                                        ]),
                                ]),
                            ]),
                        Tab::make('subscriptions')
                            ->label(fn (Member $record): string => __('app.ui.subscriptions_tab', ['count' => $record->subscriptions()->count()]))
                            ->key('subscriptions_tab')
                            ->visible(fn (Member $record): bool => SubscriptionsRelationManager::canViewForRecord(
                                $record,
                                ViewMember::class,
                            ))
                            ->schema([
                                LivewireComponent::make(
                                    SubscriptionsRelationManager::class,
                                    fn (Member $record): array => [
                                        'ownerRecord' => $record,
                                        'pageClass' => ViewMember::class,
                                    ],
                                )->key('subscriptions_relation_manager'),
                            ]),
                        Tab::make('invoices')
                            ->label(fn (Member $record): string => __('app.ui.invoices_tab', ['count' => $record->invoices()->count()]))
                            ->key('invoices_tab')
                            ->visible(fn (Member $record): bool => InvoicesRelationManager::canViewForRecord(
                                $record,
                                ViewMember::class,
                            ))
                            ->schema([
                                LivewireComponent::make(
                                    InvoicesRelationManager::class,
                                    fn (Member $record): array => [
                                        'ownerRecord' => $record,
                                        'pageClass' => ViewMember::class,
                                    ],
                                )->key('invoices_relation_manager'),
                            ]),
                        Tab::make('attendance')
                            ->label(__('app.resources.attendance.plural'))
                            ->key('attendance_tab')
                            ->visible(fn (Member $record): bool => AttendancesRelationManager::canViewForRecord(
                                $record,
                                ViewMember::class,
                            ))
                            ->schema([
                                self::attendanceSummarySection(),
                                LivewireComponent::make(
                                    AttendancesRelationManager::class,
                                    fn (Member $record): array => [
                                        'ownerRecord' => $record,
                                        'pageClass' => ViewMember::class,
                                    ],
                                )->key('attendance_relation_manager'),
                            ]),
                        Tab::make('activity')
                            ->label(__('app.activity.title'))
                            ->key('activity_tab')
                            ->schema([
                                Section::make()
                                    ->columns(1)
                                    ->schema([
                                        ActivityTimelineEntry::make('activity_timeline')
                                            ->hiddenLabel(),
                                    ]),
                            ]),
                    ]),
            ]);
    }

    private static function contactDetailsSection(): Section
    {
        return Section::make(__('app.ui.contact_details'))
            ->extraAttributes(['class' => 'gymie-adaptive-details'], merge: true)
            ->schema([
                Grid::make(['default' => 1, 'sm' => 3])
                    ->schema([
                        TextEntry::make('contact')
                            ->label(__('app.fields.phone'))
                            ->placeholder('—'),
                        TextEntry::make('email')
                            ->label(__('app.fields.email'))
                            ->placeholder('—')
                            ->extraAttributes(['class' => 'gymie-infolist-stacked break-words']),
                        TextEntry::make('emergency_contact')
                            ->label(__('app.fields.emergency_contact'))
                            ->placeholder('—'),
                    ]),
                Group::make()
                    ->extraAttributes(['class' => 'border-t border-gray-200 pt-4 dark:border-white/10'])
                    ->schema([
                        TextEntry::make('address')
                            ->label(__('app.fields.address'))
                            ->placeholder('—')
                            ->columnSpanFull()
                            ->extraAttributes(['class' => 'gymie-infolist-stacked break-words']),
                        Grid::make(['default' => 1, 'sm' => 2])
                            ->schema([
                                TextEntry::make('country')
                                    ->label(__('app.fields.country'))
                                    ->placeholder('—'),
                                TextEntry::make('state')
                                    ->label(__('app.fields.state'))
                                    ->placeholder('—'),
                                TextEntry::make('city')
                                    ->label(__('app.fields.city'))
                                    ->placeholder('—'),
                                TextEntry::make('pincode')
                                    ->label(__('app.fields.pincode'))
                                    ->placeholder('—'),
                            ]),
                    ]),
            ]);
    }

    private static function membershipOverviewSection(): Section
    {
        return Section::make(__('app.ui.membership_overview'))
            ->extraAttributes(['class' => 'gymie-adaptive-details'], merge: true)
            ->columns(['default' => 1, 'sm' => 2])
            ->schema([
                TextEntry::make('email_communication_enabled')
                    ->label(__('app.communication.email_communication'))
                    ->badge()
                    ->state(fn (Member $record): string => $record->email_communication_enabled
                        ? __('app.ui.enabled')
                        : __('app.ui.disabled'))
                    ->color(fn (Member $record): string => $record->email_communication_enabled ? 'success' : 'gray'),
                TextEntry::make('source')
                    ->label(__('app.fields.source'))
                    ->formatStateUsing(fn (?string $state): ?string => self::translatedOption('source', $state))
                    ->placeholder('—'),
                TextEntry::make('enquiry_id')
                    ->label(__('app.resources.enquiries.singular'))
                    ->state(fn (Member $record): ?string => $record->enquiry?->name)
                    ->url(fn (Member $record): ?string => ($record->enquiry && (auth()->user()?->can('view', $record->enquiry) ?? false))
                        ? EnquiryResource::getUrl('view', ['record' => $record->enquiry])
                        : null)
                    ->placeholder('—')
                    ->columnSpanFull(),
            ]);
    }

    private static function fitnessProfileSection(): Section
    {
        return Section::make(__('app.ui.fitness_profile'))
            ->extraAttributes(['class' => 'gymie-adaptive-details'], merge: true)
            ->columns(['default' => 1, 'sm' => 3])
            ->schema([
                TextEntry::make('gender')
                    ->label(__('app.fields.gender'))
                    ->formatStateUsing(fn (?string $state): ?string => self::translatedOption('gender', $state))
                    ->placeholder('—'),
                TextEntry::make('dob')
                    ->label(__('app.fields.dob'))
                    ->date('d M Y')
                    ->placeholder('—'),
                TextEntry::make('goal')
                    ->label(__('app.fields.goal'))
                    ->formatStateUsing(fn (?string $state): ?string => self::translatedOption('goal', $state))
                    ->placeholder('—'),
                TextEntry::make('health_issue')
                    ->label(__('app.fields.health_issues'))
                    ->placeholder('—')
                    ->columnSpanFull()
                    ->extraAttributes(['class' => 'gymie-infolist-stacked break-words']),
            ]);
    }

    private static function attendanceSummarySection(): Section
    {
        return Section::make()
            ->extraAttributes(['class' => 'gymie-adaptive-details'], merge: true)
            ->columns(['default' => 1, 'sm' => 3])
            ->schema([
                TextEntry::make('last_visit_summary')
                    ->label(__('app.fields.last_visit'))
                    ->state(function (Member $record): ?string {
                        $latest = $record->attendances()->max('checked_in_at');

                        if (blank($latest)) {
                            return null;
                        }

                        return Carbon::parse($latest)
                            ->timezone(AppConfig::timezone())
                            ->format('d M Y, h:i A');
                    })
                    ->placeholder(__('app.attendance.never_visited')),
                TextEntry::make('visits_30_days_summary')
                    ->label(__('app.fields.visits_last_30_days'))
                    ->state(function (Member $record): int {
                        $cutoff = Carbon::now(AppConfig::timezone())->subDays(29)->toDateString();

                        return $record->attendances()
                            ->where('visited_on', '>=', $cutoff)
                            ->count();
                    })
                    ->numeric(),
                TextEntry::make('total_visits_summary')
                    ->label(__('app.fields.total_visits'))
                    ->state(fn (Member $record): int => $record->attendances()->count())
                    ->numeric(),
            ]);
    }

    private static function translatedOption(string $group, ?string $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        $key = "app.options.{$group}.{$value}";

        return Lang::has($key) ? (string) __($key) : Str::headline($value);
    }
}
