<?php

namespace App\Filament\Resources\Members\Schemas;

use App\Filament\Resources\Members\Pages\CreateMember;
use App\Filament\Resources\Subscriptions\Schemas\SubscriptionForm;
use App\Helpers\Helpers;
use App\Models\Member;
use App\Support\Filament\DuplicateContactLink;
use App\Support\Filament\LocationSection;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Livewire\Component;

class MemberForm
{
    /**
     * Configure the member form schema.
     */
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Section::make()
                    ->schema([
                        FileUpload::make('photo')
                            ->imageEditor()
                            ->preserveFilenames()
                            ->maxSize(1024 * 1024 * 10)
                            ->disk('public')
                            ->directory('images')
                            ->image()
                            ->placeholder(__('app.placeholders.upload_photo'))
                            ->loadingIndicatorPosition('left')
                            ->panelAspectRatio('6:7')
                            ->panelLayout('integrated')
                            ->removeUploadedFileButtonPosition('right')
                            ->uploadButtonPosition('left')
                            ->uploadProgressIndicatorPosition('left')
                            ->extraFieldWrapperAttributes(['class' => 'gymie-member-photo-field'], merge: true),

                        Grid::make()
                            ->schema([
                                TextInput::make('code')
                                    ->placeholder(__('app.placeholders.member_code'))
                                    ->label(__('app.fields.member_code'))
                                    ->required(fn (?Member $record): bool => $record !== null)
                                    ->readOnly()
                                    ->disabled()
                                    ->dehydrated(fn (?Member $record): bool => $record !== null)
                                    ->default(fn (Get $get) => Helpers::previewLastNumber(
                                        'member',
                                        Member::class,
                                        null,
                                        'code',
                                    )),
                                TextInput::make('name')
                                    ->label(__('app.fields.name'))
                                    ->required()
                                    ->maxLength(255)
                                    ->placeholder(__('app.placeholders.example_full_name'))
                                    ->columnSpan(2),
                                TextInput::make('email')
                                    ->label(__('app.fields.email'))
                                    ->email()
                                    ->live(onBlur: true)
                                    ->maxLength(255)
                                    ->required()
                                    ->placeholder(__('app.placeholders.example_email'))
                                    ->belowContent(fn (Get $get, Component $livewire, ?Member $record): array => DuplicateContactLink::make(
                                        field: 'email',
                                        value: $get->string('email', isNullable: true),
                                        record: $record,
                                        sourceEnquiryId: $livewire instanceof CreateMember ? $livewire->enquiryId : null,
                                    )),
                                Toggle::make('email_communication_enabled')
                                    ->label(__('app.communication.email_communication'))
                                    ->helperText(__('app.communication.email_communication_help'))
                                    ->default(true)
                                    ->inline(false),
                                TextInput::make('contact')
                                    ->label(__('app.fields.contact'))
                                    ->tel()
                                    ->live(onBlur: true)
                                    ->maxLength(20)
                                    ->regex('/^\+?[0-9\s\-\(\)]+$/') // Allows +, digits, spaces, dashes, and parentheses
                                    ->required()
                                    ->hintIcon('heroicon-o-question-mark-circle')
                                    ->hintIconTooltip(__('app.help.phone_format'))
                                    ->belowContent(fn (Get $get, Component $livewire, ?Member $record): array => DuplicateContactLink::make(
                                        field: 'contact',
                                        value: $get->string('contact', isNullable: true),
                                        record: $record,
                                        sourceEnquiryId: $livewire instanceof CreateMember ? $livewire->enquiryId : null,
                                    )),
                                TextInput::make('emergency_contact')
                                    ->label(__('app.fields.emergency_contact'))
                                    ->tel()
                                    ->maxLength(20)
                                    ->regex('/^\+?[0-9\s\-\(\)]+$/') // Allows +, digits, spaces, dashes, and parentheses
                                    ->hintIcon('heroicon-o-question-mark-circle')
                                    ->hintIconTooltip(__('app.help.phone_format')),
                                Radio::make('gender')
                                    ->options([
                                        'male' => __('app.options.gender.male'),
                                        'female' => __('app.options.gender.female'),
                                        'other' => __('app.options.gender.other'),
                                    ])
                                    ->label(__('app.fields.gender'))
                                    ->default('male')
                                    ->inline()
                                    ->inlineLabel(false)
                                    ->required(),
                                DatePicker::make('dob')
                                    ->required()
                                    ->label(__('app.fields.dob'))
                                    ->placeholder(__('app.placeholders.date_example')),
                                TextInput::make('health_issue')
                                    ->label(__('app.fields.health_issues'))
                                    ->maxLength(500)
                                    ->placeholder(__('app.placeholders.health_issues')),
                                Select::make('source')
                                    ->options([
                                        'promotions' => __('app.options.source.promotions'),
                                        'word_of_mouth' => __('app.options.source.word_of_mouth'),
                                        'others' => __('app.options.source.others'),
                                    ])->default('promotions')
                                    ->label(__('app.fields.source'))
                                    ->selectablePlaceholder(false),
                                Select::make('goal')
                                    ->options([
                                        'fitness' => __('app.options.goal.fitness'),
                                        'body_building' => __('app.options.goal.body_building'),
                                        'fatloss' => __('app.options.goal.fatloss'),
                                        'weightgain' => __('app.options.goal.weightgain'),
                                        'others' => __('app.options.goal.others'),
                                    ])->default('fitness')
                                    ->label(__('app.fields.goal'))
                                    ->selectablePlaceholder(false),
                            ])->columns(3)->columnSpan(3),
                    ])->columns(4),
                LocationSection::make(
                    pincodeRequired: true,
                ),
                Repeater::make('subscriptions')
                    ->relationship('subscriptions')
                    ->itemLabel('')
                    ->hiddenLabel()
                    ->visibleOn('create')
                    ->columnSpanFull()
                    ->minItems(1)
                    ->defaultItems(1)
                    ->maxItems(1)
                    ->addable(false)
                    ->deletable(false)
                    ->extraAttributes(['class' => 'gymie-flat-repeater'])
                    ->schema([
                        Section::make(__('app.titles.subscription_details'))
                            ->columnSpanFull()
                            ->schema(SubscriptionForm::subscriptionDetailsFields(includeMember: false)),
                        SubscriptionForm::invoiceSection(isNewMember: true),
                    ]),
            ]);
    }
}
