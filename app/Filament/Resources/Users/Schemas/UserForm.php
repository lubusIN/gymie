<?php

namespace App\Filament\Resources\Users\Schemas;

use App\Models\User;
use App\Support\AppConfig;
use App\Support\Filament\LocationSection;
use App\Support\RoleAssignmentGuard;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class UserForm
{
    /**
     * Configure the user form schema.
     */
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->columns(1)
            ->components([
                Grid::make(['default' => 1, 'lg' => 25])
                    ->extraAttributes(['class' => 'gymie-staff-form'])
                    ->schema([
                        Group::make()
                            ->columnSpan(['default' => 1, 'lg' => 18])
                            ->schema([
                                Section::make(__('app.ui.staff_details'))
                                    ->schema([
                                        Grid::make(['default' => 1, 'md' => 2])
                                            ->extraAttributes(['class' => 'gymie-staff-top-row'])
                                            ->schema([
                                                FileUpload::make('photo')
                                                    ->label(__('app.fields.photo'))
                                                    ->imageEditor()
                                                    ->preserveFilenames()
                                                    ->maxSize(10240)
                                                    ->disk('public')
                                                    ->visibility('public')
                                                    ->directory('images')
                                                    ->image()
                                                    ->placeholder(__('app.placeholders.upload_photo'))
                                                    ->loadingIndicatorPosition('left')
                                                    ->panelAspectRatio('1:1')
                                                    ->panelLayout('integrated')
                                                    ->removeUploadedFileButtonPosition('right')
                                                    ->uploadButtonPosition('left')
                                                    ->uploadProgressIndicatorPosition('left')
                                                    ->extraFieldWrapperAttributes(['class' => 'w-[120px]']),
                                                Grid::make(['default' => 1, 'sm' => 2])
                                                    ->schema([
                                                        TextInput::make('name')
                                                            ->label(__('app.fields.name'))
                                                            ->required()
                                                            ->placeholder(__('app.placeholders.example_full_name')),
                                                        TextInput::make('email')
                                                            ->label(__('app.fields.email'))
                                                            ->email()
                                                            ->required()
                                                            ->placeholder(__('app.placeholders.example_email'))
                                                            ->unique(ignorable: fn ($record) => $record)
                                                            ->prefixIcon('heroicon-o-envelope'),
                                                        TextInput::make('contact')
                                                            ->label(__('app.fields.phone_number'))
                                                            ->prefixIcon('heroicon-o-phone')
                                                            ->tel()
                                                            ->maxLength(20)
                                                            ->regex('/^\+?[0-9\s\-\(\)]+$/')
                                                            ->required(),
                                                        TextInput::make('emergency_contact')
                                                            ->label(__('app.fields.emergency_contact'))
                                                            ->prefixIcon('heroicon-o-phone')
                                                            ->tel()
                                                            ->maxLength(20)
                                                            ->regex('/^\+?[0-9\s\-\(\)]+$/'),
                                                    ]),
                                            ]),
                                        Grid::make(['default' => 1, 'sm' => 3])
                                            ->schema([
                                                DatePicker::make('dob')
                                                    ->label(__('app.fields.dob')),
                                                DatePicker::make('joining_date')
                                                    ->label(__('app.fields.joining_date'))
                                                    ->default(fn (string $operation): ?string => $operation === 'create'
                                                        ? now(AppConfig::timezone())->toDateString()
                                                        : null)
                                                    ->maxDate(fn (): string => now(AppConfig::timezone())->toDateString()),
                                                Radio::make('gender')
                                                    ->options([
                                                        'male' => __('app.options.gender.male'),
                                                        'female' => __('app.options.gender.female'),
                                                        'other' => __('app.options.gender.other'),
                                                    ])
                                                    ->label(__('app.fields.gender'))
                                                    ->inline()
                                                    ->inlineLabel(false)
                                                    ->extraAttributes(['class' => 'lg:[&_.fi-fo-radio]:flex-nowrap sm:[&_.fi-fo-radio]:min-h-9 sm:[&_.fi-fo-radio]:items-center']),
                                            ]),
                                    ]),
                                LocationSection::make(
                                    pincodeRequired: false,
                                    addressRequired: false,
                                    countryRequired: false,
                                    sectionColumns: 1,
                                    fieldGroupColumns: ['default' => 1, 'sm' => 2],
                                    countryPreloaded: true,
                                    regionSearchable: true,
                                ),
                            ]),
                        Group::make()
                            ->columnSpan(['default' => 1, 'lg' => 7])
                            ->schema([
                                Section::make(__('app.ui.account_access'))
                                    ->columns(1)
                                    ->schema([
                                        Select::make('role')
                                            ->label(__('app.fields.role'))
                                            ->relationship(
                                                'roles',
                                                'name',
                                                modifyQueryUsing: fn (Builder $query): Builder => RoleAssignmentGuard::scopeAssignableRoles($query, auth()->user()),
                                            )
                                            ->getOptionLabelFromRecordUsing(
                                                fn ($record): string => Str::headline($record->name)
                                            )
                                            ->visible(fn (): bool => RoleAssignmentGuard::canAssignRoles(auth()->user()))
                                            ->dehydrated(fn (): bool => RoleAssignmentGuard::canAssignRoles(auth()->user()))
                                            ->required(fn (): bool => RoleAssignmentGuard::canAssignRoles(auth()->user()))
                                            ->rule(function (): \Closure {
                                                return function (string $attribute, mixed $value, \Closure $fail): void {
                                                    $actor = auth()->user();
                                                    $roleIds = is_array($value) ? $value : (filled($value) ? [$value] : []);

                                                    try {
                                                        RoleAssignmentGuard::validateAssignableRoles($actor, $roleIds, $attribute);
                                                    } catch (ValidationException $exception) {
                                                        $fail($exception->validator->errors()->first($attribute) ?: 'You are not authorized to assign this role.');
                                                    }
                                                };
                                            })
                                            ->saveRelationshipsUsing(function (User $record, mixed $state): void {
                                                $actor = auth()->user();

                                                if (! RoleAssignmentGuard::canAssignRoles($actor)) {
                                                    return;
                                                }

                                                $roleIds = is_array($state) ? $state : (filled($state) ? [$state] : []);
                                                $allowedIds = RoleAssignmentGuard::resolveSyncableRoleIds($actor, $roleIds, 'data.role');
                                                $record->syncRoles($allowedIds);
                                            }),
                                        TextInput::make('password')
                                            ->label(__('app.fields.password'))
                                            ->password()
                                            ->hiddenOn(['view'])
                                            ->dehydrated(fn ($state): bool => filled($state))
                                            ->required(fn (string $operation): bool => $operation === 'create')
                                            ->revealable(),
                                        TextInput::make('password_confirmation')
                                            ->label(__('app.fields.password_confirmation'))
                                            ->password()
                                            ->hiddenOn(['view'])
                                            ->dehydrated(false)
                                            ->revealable()
                                            ->required(fn (Get $get): bool => filled($get('password')))
                                            ->same('password'),
                                    ]),
                            ]),
                    ]),
            ]);
    }
}
