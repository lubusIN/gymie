<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Filament\Resources\Users\Pages\ViewUser;
use App\Filament\Resources\Users\RelationManagers\StaffActivitiesRelationManager;
use App\Filament\Resources\Users\RelationManagers\StaffAttendancesRelationManager;
use App\Filament\Resources\Users\RelationManagers\StaffLeavesRelationManager;
use App\Models\User;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Livewire as LivewireComponent;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;

class UserInfolist
{
    /**
     * Configure the user "view" infolist schema.
     */
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Tabs::make(__('app.resources.users.singular'))
                    ->key('user_sections')
                    ->contained(false)
                    ->extraAttributes(['class' => 'gymie-enquiry-tabs'])
                    ->persistTabInQueryString()
                    ->tabs([
                        Tab::make(__('app.ui.details'))
                            ->key('details_tab')
                            ->schema([
                                self::staffInformationSection(),
                                self::locationSection(),
                            ]),
                        Tab::make(__('app.resources.attendance.plural'))
                            ->key('attendance_tab')
                            ->visible(fn (User $record): bool => StaffAttendancesRelationManager::canViewForRecord(
                                $record,
                                ViewUser::class,
                            ))
                            ->schema([
                                LivewireComponent::make(
                                    StaffAttendancesRelationManager::class,
                                    fn (User $record): array => [
                                        'ownerRecord' => $record,
                                        'pageClass' => ViewUser::class,
                                    ],
                                )->key('staff_attendances_relation_manager'),
                            ]),
                        Tab::make(__('app.resources.staff_leaves.plural'))
                            ->key('leave_tab')
                            ->visible(fn (User $record): bool => StaffLeavesRelationManager::canViewForRecord(
                                $record,
                                ViewUser::class,
                            ))
                            ->schema([
                                LivewireComponent::make(
                                    StaffLeavesRelationManager::class,
                                    fn (User $record): array => [
                                        'ownerRecord' => $record,
                                        'pageClass' => ViewUser::class,
                                    ],
                                )->key('staff_leaves_relation_manager'),
                            ]),
                        Tab::make(__('app.activity.title'))
                            ->key('activity_tab')
                            ->visible(fn (User $record): bool => StaffActivitiesRelationManager::canViewForRecord(
                                $record,
                                ViewUser::class,
                            ))
                            ->schema([
                                LivewireComponent::make(
                                    StaffActivitiesRelationManager::class,
                                    fn (User $record): array => [
                                        'ownerRecord' => $record,
                                        'pageClass' => ViewUser::class,
                                    ],
                                )->key('staff_activities_relation_manager'),
                            ]),
                    ]),
            ]);
    }

    private static function staffInformationSection(): Section
    {
        return Section::make(__('app.ui.personal_information'))
            ->columns(3)
            ->extraAttributes(['class' => 'gymie-adaptive-details'], merge: true)
            ->schema([
                TextEntry::make('email')->label(__('app.fields.email')),
                TextEntry::make('contact')->label(__('app.fields.contact')),
                TextEntry::make('emergency_contact')
                    ->label(__('app.fields.emergency_contact'))
                    ->placeholder(__('app.placeholders.na')),
                TextEntry::make('gender')
                    ->label(__('app.fields.gender'))
                    ->formatStateUsing(fn (?string $state): string => match ($state) {
                        'male' => __('app.options.gender.male'),
                        'female' => __('app.options.gender.female'),
                        'other' => __('app.options.gender.other'),
                        default => filled($state) ? ucfirst((string) $state) : __('app.placeholders.na'),
                    })
                    ->placeholder(__('app.placeholders.na')),
                TextEntry::make('dob')
                    ->label(__('app.fields.dob'))
                    ->date('d M Y')
                    ->placeholder(__('app.placeholders.na')),
                TextEntry::make('joining_date')
                    ->label(__('app.fields.joining_date'))
                    ->date('d M Y')
                    ->placeholder(__('app.placeholders.na')),
            ]);
    }

    private static function locationSection(): Section
    {
        return Section::make(__('app.ui.location'))
            ->extraAttributes(['class' => 'gymie-adaptive-details'], merge: true)
            ->schema([
                TextEntry::make('address')
                    ->label(__('app.fields.address'))
                    ->extraAttributes(['class' => 'gymie-infolist-stacked'], merge: true),
                Group::make()
                    ->schema([
                        TextEntry::make('country')->label(__('app.fields.country')),
                        TextEntry::make('state')
                            ->label(__('app.fields.state'))
                            ->placeholder(__('app.placeholders.na')),
                        TextEntry::make('city')
                            ->label(__('app.fields.city'))
                            ->placeholder(__('app.placeholders.na')),
                        TextEntry::make('pincode')
                            ->label(__('app.fields.pincode')),
                    ])
                    ->columns(4),
            ]);
    }
}
