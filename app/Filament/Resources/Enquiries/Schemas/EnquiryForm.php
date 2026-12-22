<?php

namespace App\Filament\Resources\Enquiries\Schemas;

use App\Enums\Status;
use App\Filament\Resources\FollowUps\Schemas\FollowUpForm;
use App\Helpers\Helpers;
use App\Models\Enquiry;
use App\Models\FollowUp;
use App\Models\Service;
use App\Support\AppConfig;
use App\Support\Filament\DuplicateContactLink;
use App\Support\Filament\LocationSection;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;

class EnquiryForm
{
    /**
     * Configure the enquiry form schema.
     */
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Grid::make(['default' => 1, 'lg' => 20])
                    ->schema([
                        Group::make()
                            ->columnSpan(['default' => 1, 'lg' => 13])
                            ->schema([
                                Section::make(__('app.ui.contact_details'))
                                    ->columns(['default' => 1, 'sm' => 2])
                                    ->schema([
                                        TextInput::make('name')
                                            ->label(__('app.fields.full_name'))
                                            ->required()
                                            ->maxLength(255)
                                            ->placeholder(__('app.placeholders.example_full_name')),
                                        TextInput::make('contact')
                                            ->label(__('app.fields.phone'))
                                            ->tel()
                                            ->maxLength(20)
                                            ->regex('/^\+?[0-9\s\-\(\)]+$/')
                                            ->required()
                                            ->live(onBlur: true)
                                            ->belowContent(fn (Get $get, ?Enquiry $record): array => DuplicateContactLink::make(
                                                field: 'contact',
                                                value: $get->string('contact', isNullable: true),
                                                record: $record,
                                            )),
                                        TextInput::make('email')
                                            ->label(__('app.fields.email'))
                                            ->email()
                                            ->live(onBlur: true)
                                            ->placeholder(__('app.placeholders.example_email'))
                                            ->belowContent(fn (Get $get, ?Enquiry $record): array => DuplicateContactLink::make(
                                                field: 'email',
                                                value: $get->string('email', isNullable: true),
                                                record: $record,
                                            )),
                                        Radio::make('gender')
                                            ->options([
                                                'male' => __('app.options.gender.male'),
                                                'female' => __('app.options.gender.female'),
                                                'other' => __('app.options.gender.other'),
                                            ])
                                            ->label(__('app.fields.gender'))
                                            ->inline()
                                            ->inlineLabel(false),
                                    ]),
                                Section::make(__('app.ui.preferences'))
                                    ->columns(['default' => 1, 'sm' => 2])
                                    ->schema([
                                        Select::make('interested_in')
                                            ->label(__('app.fields.interested_in'))
                                            ->multiple()
                                            ->searchable()
                                            ->placeholder(__('app.placeholders.select_services'))
                                            ->options(fn (): array => Service::pluck('name', 'name')->toArray())
                                            ->columnSpanFull(),
                                        Select::make('goal')
                                            ->label(__('app.fields.goal'))
                                            ->options([
                                                'fitness' => __('app.options.goal.fitness'),
                                                'body_building' => __('app.options.goal.body_building'),
                                                'fatloss' => __('app.options.goal.fatloss'),
                                                'weightgain' => __('app.options.goal.weightgain'),
                                                'others' => __('app.options.goal.others'),
                                            ]),
                                        DatePicker::make('start_by')
                                            ->label(__('app.fields.start_by'))
                                            ->placeholder(__('app.placeholders.select_date'))
                                            ->minDate(fn (): string => now(AppConfig::timezone())->toDateString()),
                                    ]),
                                Section::make(__('app.ui.location'))
                                    ->columns(['default' => 1, 'sm' => 2])
                                    ->schema([
                                        TextInput::make('address')
                                            ->label(__('app.fields.address'))
                                            ->columnSpanFull(),
                                        LocationSection::country()
                                            ->live()
                                            ->afterStateUpdated(function (Set $set): void {
                                                $set('state', null);
                                                $set('city', null);
                                            }),
                                        LocationSection::state(searchable: true)
                                            ->afterStateUpdated(fn (Set $set) => $set('city', null))
                                            ->options(function (Get $get, ?Enquiry $record): array {
                                                $states = Helpers::getStates($get->string('country', isNullable: true));

                                                if ($record?->country === $get('country') && filled($record->state)) {
                                                    $states[$record->state] ??= $record->state;
                                                }

                                                return $states;
                                            }),
                                        LocationSection::city(searchable: true)
                                            ->options(function (Get $get, ?Enquiry $record): array {
                                                $cities = Helpers::getCities($get->string('state', isNullable: true));

                                                if ($record?->state === $get('state') && filled($record->city)) {
                                                    $cities[$record->city] ??= $record->city;
                                                }

                                                return $cities;
                                            }),
                                        TextInput::make('pincode')
                                            ->label(__('app.fields.pincode')),
                                    ]),
                            ]),
                        Group::make()
                            ->columnSpan(['default' => 1, 'lg' => 7])
                            ->schema([
                                Section::make(__('app.ui.lead_info'))
                                    ->schema([
                                        Select::make('user_id')
                                            ->label(__('app.fields.lead_owner'))
                                            ->placeholder(__('app.placeholders.select_assignee'))
                                            ->relationship('user', 'name')
                                            ->required()
                                            ->default(fn (): ?int => auth()->user()?->can('update', new Enquiry) ? auth()->id() : null),
                                        DatePicker::make('date')
                                            ->label(__('app.fields.date'))
                                            ->default(fn (): string => now(AppConfig::timezone())->toDateString()),
                                        Select::make('source')
                                            ->label(__('app.fields.lead_source'))
                                            ->options([
                                                'promotions' => __('app.options.source.promotions'),
                                                'word_of_mouth' => __('app.options.source.word_of_mouth'),
                                                'others' => __('app.options.source.others'),
                                            ]),
                                    ]),
                                Section::make(__('app.ui.follow_up'))
                                    ->visible(fn (?Enquiry $record): bool => (auth()->user()?->can('create', FollowUp::class) ?? false)
                                        && ($record === null || (
                                            in_array($record->status, [Status::Lead, Status::FollowUpScheduled], true)
                                            && ! $record->followUps()->where('status', Status::Pending->value)->exists()
                                        )))
                                    ->schema([
                                        Select::make('follow_up_method')
                                            ->label(__('app.fields.method'))
                                            ->options(FollowUpForm::methodOptions())
                                            ->default('call')
                                            ->required(fn (Get $get): bool => filled($get('follow_up_date'))),
                                        DatePicker::make('follow_up_date')
                                            ->label(__('app.fields.schedule_date'))
                                            ->placeholder(__('app.placeholders.select_date'))
                                            ->helperText(__('app.help.enquiry_optional_follow_up'))
                                            ->minDate(fn (): string => now(AppConfig::timezone())->toDateString()),
                                    ]),
                            ]),
                    ]),
            ]);
    }
}
