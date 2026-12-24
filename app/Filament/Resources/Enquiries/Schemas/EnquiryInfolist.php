<?php

namespace App\Filament\Resources\Enquiries\Schemas;

use App\Enums\Status;
use App\Filament\Infolists\Components\ActivityTimelineEntry;
use App\Filament\Resources\Enquiries\Pages\ViewEnquiry;
use App\Filament\Resources\Enquiries\RelationManagers\FollowUpsRelationManager;
use App\Models\Enquiry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Livewire as LivewireComponent;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

class EnquiryInfolist
{
    /**
     * Configure the enquiry activity and details layout.
     */
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->schema([
                Tabs::make(__('app.resources.enquiries.singular'))
                    ->key('enquiry_sections')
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
                                            self::leadDetailsSection(),
                                            self::preferencesSection(),
                                        ]),
                                ]),
                            ]),
                        Tab::make('follow_ups')
                            ->label(fn (Enquiry $record): string => __('app.ui.follow_ups_tab', ['count' => $record->followUps()->count()]))
                            ->key('follow_ups_tab')
                            ->visible(fn (Enquiry $record): bool => FollowUpsRelationManager::canViewForRecord(
                                $record,
                                ViewEnquiry::class,
                            ))
                            ->schema([
                                LivewireComponent::make(
                                    FollowUpsRelationManager::class,
                                    fn (Enquiry $record): array => [
                                        'ownerRecord' => $record,
                                        'pageClass' => ViewEnquiry::class,
                                    ],
                                )->key('follow_ups_relation_manager'),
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

    /**
     * Build the contact details and location fields section.
     */
    private static function contactDetailsSection(): Section
    {
        return Section::make(__('app.ui.contact_details'))
            ->extraAttributes(['class' => 'gymie-adaptive-details'], merge: true)
            ->schema([
                Grid::make(['default' => 1, 'sm' => 3])->schema([
                    TextEntry::make('contact')
                        ->label(__('app.fields.phone'))
                        ->copyable()
                        ->placeholder(__('app.placeholders.na')),
                    TextEntry::make('email')
                        ->label(__('app.fields.email'))
                        ->copyable()
                        ->extraAttributes(['class' => 'min-w-0 break-words'])
                        ->placeholder(__('app.placeholders.na')),
                    TextEntry::make('gender')
                        ->label(__('app.fields.gender'))
                        ->formatStateUsing(fn (?string $state): string => self::optionLabel('gender', $state)),
                ]),
                TextEntry::make('address')
                    ->label(__('app.fields.address'))
                    ->extraAttributes(['class' => 'min-w-0 break-words'])
                    ->extraEntryWrapperAttributes(['class' => 'border-t border-gray-200 pt-4 dark:border-white/10'])
                    ->placeholder(__('app.placeholders.na'))
                    ->columnSpanFull(),
                Grid::make(['default' => 1, 'sm' => 2])->schema([
                    TextEntry::make('country')
                        ->label(__('app.fields.country'))
                        ->placeholder(__('app.placeholders.na')),
                    TextEntry::make('state')
                        ->label(__('app.fields.state'))
                        ->placeholder(__('app.placeholders.na')),
                    TextEntry::make('city')
                        ->label(__('app.fields.city'))
                        ->placeholder(__('app.placeholders.na')),
                    TextEntry::make('pincode')
                        ->label(__('app.fields.pincode'))
                        ->placeholder(__('app.placeholders.na')),
                ]),
            ]);
    }

    /**
     * Build the lead ownership and source section.
     */
    private static function leadDetailsSection(): Section
    {
        return Section::make(__('app.ui.lead_details'))
            ->extraAttributes(['class' => 'gymie-adaptive-details'], merge: true)
            ->columns(['default' => 1, 'sm' => 2])
            ->schema([
                TextEntry::make('user.name')
                    ->label(__('app.fields.lead_owner'))
                    ->weight(FontWeight::Medium)
                    ->placeholder(__('app.activity.unassigned'))
                    ->url(fn (Enquiry $record): ?string => $record->user_id
                        ? route('filament.admin.resources.users.view', $record->user_id)
                        : null),
                TextEntry::make('source')
                    ->label(__('app.fields.source'))
                    ->formatStateUsing(fn (?string $state): string => self::optionLabel('source', $state)),
                TextEntry::make('lost_reason')
                    ->label(__('app.fields.lost_reason'))
                    ->visible(fn (Enquiry $record): bool => $record->status === Status::Lost)
                    ->extraAttributes(['class' => 'gymie-infolist-stacked break-words'])
                    ->columnSpanFull(),
            ]);
    }

    private static function preferencesSection(): Section
    {
        return Section::make(__('app.ui.preferences'))
            ->extraAttributes(['class' => 'gymie-adaptive-details'], merge: true)
            ->columns(['default' => 1, 'sm' => 2])
            ->schema([
                TextEntry::make('interested_in')
                    ->label(__('app.fields.interested_in'))
                    ->badge()
                    ->color('gray')
                    ->placeholder(__('app.placeholders.na'))
                    ->columnSpanFull(),
                TextEntry::make('goal')
                    ->label(__('app.fields.goal'))
                    ->formatStateUsing(fn (?string $state): string => self::optionLabel('goal', $state)),
                TextEntry::make('start_by')
                    ->label(__('app.fields.preferred_start_date'))
                    ->date()
                    ->placeholder(__('app.placeholders.na')),
            ]);
    }

    /**
     * Translate an option value while preserving custom values.
     */
    private static function optionLabel(string $group, ?string $value): string
    {
        if (blank($value)) {
            return __('app.placeholders.na');
        }

        $key = "app.options.{$group}.{$value}";

        return Lang::has($key) ? __($key) : Str::headline($value);
    }
}
