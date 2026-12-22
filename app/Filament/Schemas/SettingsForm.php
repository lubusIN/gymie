<?php

namespace App\Filament\Schemas;

use App\Filament\Pages\Settings;
use App\Filament\Resources\CommunicationTemplates\CommunicationTemplateResource;
use App\Helpers\Helpers;
use App\Models\Invoice;
use App\Models\Member;
use App\Services\Communication\EmailDeliveryContext;
use App\Services\Email\InvoiceEmailService;
use App\Services\JsonSequenceRepository;
use App\Support\AppConfig;
use App\Support\Data;
use App\Support\Filament\LocationSection;
use App\Support\Settings\SettingsValidation;
use Carbon\Carbon;
use Closure;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontWeight;
use Filament\Support\Enums\TextSize;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Throwable;

final class SettingsForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make(__('app.settings.title'))
                    ->contained(false)
                    ->extraAttributes(['class' => 'gymie-enquiry-tabs'])
                    ->tabs([
                        self::generalTab(),
                        self::membershipsTab(),
                        self::billingTab(),
                        self::communicationTab(),
                    ]),
            ]);
    }

    private static function generalTab(): Tab
    {
        return Tab::make(__('app.settings.tabs.general'))
            ->icon(Heroicon::OutlinedBriefcase)
            ->schema([
                self::horizontalSectionList([
                    self::horizontalSettingsSection(
                        heading: __('app.settings.sections.gym_profile'),
                        schema: [
                            self::businessName(),
                            self::businessLogo(),
                        ],
                    ),
                    self::horizontalSettingsSection(
                        heading: __('app.settings.sections.regional_preferences'),
                        schema: [
                            self::currency(),
                            self::timezone(),
                        ],
                    ),
                    self::horizontalSettingsSection(
                        heading: __('app.settings.sections.contact_information'),
                        schema: [
                            self::businessEmail()
                                ->belowLabel(self::inlineHelperText(__('app.settings.hints.gym_email_reply_to')))
                                ->prefixIcon(Heroicon::OutlinedEnvelope),
                            TextInput::make('general.gym_contact')
                                ->tel()
                                ->prefixIcon(Heroicon::OutlinedPhone)
                                ->label(__('app.settings.fields.contact_no'))
                                ->maxLength(50),
                        ],
                    ),
                    self::horizontalSettingsSection(
                        heading: __('app.settings.sections.address'),
                        schema: [
                            Textarea::make('general.address')
                                ->label(__('app.settings.fields.address'))
                                ->maxLength(1000),
                            self::country()
                                ->placeholder(__('app.settings.placeholders.select_country'))
                                ->live()
                                ->afterStateUpdated(function (Set $set): void {
                                    $set('general.state', null);
                                    $set('general.city', null);
                                }),
                            Select::make('general.state')
                                ->label(__('app.settings.fields.state'))
                                ->placeholder(__('app.settings.placeholders.select_state'))
                                ->options(fn (Get $get): array => Helpers::getStates($get('general.country')))
                                ->live(),
                            Select::make('general.city')
                                ->label(__('app.settings.fields.city'))
                                ->placeholder(__('app.settings.placeholders.select_city'))
                                ->options(fn (Get $get): array => Helpers::getCities($get('general.state'))),
                            TextInput::make('general.zip')
                                ->label(__('app.settings.fields.zip'))
                                ->placeholder(__('app.settings.placeholders.enter_postal_code'))
                                ->maxLength(10),
                        ],
                    ),
                ]),
            ]);
    }

    private static function membershipsTab(): Tab
    {
        return Tab::make(__('app.settings.tabs.memberships'))
            ->icon(Heroicon::OutlinedUserGroup)
            ->schema([
                self::horizontalSectionList([
                    self::horizontalSettingsSection(
                        heading: __('app.settings.sections.member_numbering'),
                        schema: [
                            TextInput::make('member.prefix')
                                ->label(__('app.settings.fields.member_code_prefix'))
                                ->placeholder(__('app.settings.placeholders.prefix'))
                                ->maxLength(20)
                                ->live(onBlur: true),
                            TextInput::make('member.last_number')
                                ->label(__('app.settings.fields.last_number'))
                                ->numeric()
                                ->minValue(0)
                                ->maxLength(10)
                                ->live(onBlur: true)
                                ->helperText(self::sequencePreviewHelper(
                                    translationKey: 'app.settings.hints.member_number_preview',
                                    type: 'member',
                                    modelClass: Member::class,
                                    modelColumn: 'code',
                                    prefixField: 'member.prefix',
                                    lastNumberField: 'member.last_number',
                                )),
                        ],
                    ),
                    self::horizontalSettingsSection(
                        heading: __('app.settings.sections.subscription_preferences'),
                        schema: [
                            TextInput::make('subscriptions.expiring_days')
                                ->label(__('app.settings.fields.expiring_days'))
                                ->integer()
                                ->minValue(1)
                                ->maxValue(3650)
                                ->default(7)
                                ->suffix(__('app.units.days'))
                                ->belowLabel(self::inlineHelperText(__('app.settings.hints.expiring_soon_threshold')))
                                ->required(),
                        ],
                    ),
                ]),
            ]);
    }

    private static function billingTab(): Tab
    {
        return Tab::make(__('app.settings.tabs.billing'))
            ->icon(Heroicon::OutlinedDocumentText)
            ->schema([
                self::horizontalSectionList([
                    self::horizontalSettingsSection(
                        heading: __('app.settings.sections.invoice_settings'),
                        schema: [
                            TextInput::make('invoice.prefix')
                                ->label(__('app.settings.fields.invoice_prefix'))
                                ->placeholder(__('app.settings.placeholders.prefix'))
                                ->maxLength(20)
                                ->live(onBlur: true),
                            TextInput::make('invoice.last_number')
                                ->label(__('app.settings.fields.last_number'))
                                ->numeric()
                                ->minValue(0)
                                ->maxLength(10)
                                ->live(onBlur: true)
                                ->helperText(self::sequencePreviewHelper(
                                    translationKey: 'app.settings.hints.invoice_number_preview',
                                    type: 'invoice',
                                    modelClass: Invoice::class,
                                    modelColumn: 'number',
                                    prefixField: 'invoice.prefix',
                                    lastNumberField: 'invoice.last_number',
                                )),
                            Radio::make('invoice.name_type')
                                ->label(__('app.settings.fields.name_type'))
                                ->options([
                                    'gym_name' => __('app.settings.options.name_type.gym_name'),
                                    'gym_logo' => __('app.settings.options.name_type.gym_logo'),
                                ])
                                ->inline()
                                ->belowLabel(self::inlineHelperText(__('app.settings.hints.invoice_branding'))),
                        ],
                    ),
                    self::horizontalSettingsSection(
                        heading: __('app.settings.sections.charges_and_discounts'),
                        schema: [
                            TextInput::make('charges.admission_fee')
                                ->label(__('app.settings.fields.admission_fee'))
                                ->numeric()
                                ->minValue(0)
                                ->prefix(fn (Get $get): string => Data::string($get('general.currency')) ?: Helpers::getCurrencyCode()),
                            TextInput::make('charges.taxes')
                                ->label(__('app.settings.fields.taxes'))
                                ->numeric()
                                ->minValue(0)
                                ->maxValue(100)
                                ->rule('decimal:0,6')
                                ->suffix('%'),
                            TagsInput::make('charges.discounts')
                                ->label(__('app.settings.fields.discount_percent_available'))
                                ->helperText(__('app.settings.hints.press_enter_to_add'))
                                ->placeholder(__('app.settings.hints.type_discount'))
                                ->nestedRecursiveRules(SettingsValidation::discountItemRules())
                                ->separator(','),
                        ],
                    ),
                    self::horizontalSettingsSection(
                        heading: __('app.settings.sections.financial_year'),
                        schema: [
                            DatePicker::make('general.financial_year_start')
                                ->label(__('app.settings.fields.financial_year_start'))
                                ->belowLabel(self::inlineHelperText(__('app.settings.hints.financial_year_start')))
                                ->live()
                                ->afterStateUpdated(function (?string $state, Set $set): void {
                                    if (blank($state)) {
                                        $set('general.financial_year_end', null);

                                        return;
                                    }

                                    $start = Carbon::parse($state)->startOfMonth();

                                    $set('general.financial_year_start', $start->toDateString());
                                    $set('general.financial_year_end', $start->copy()->addYear()->subDay()->toDateString());
                                }),
                            DatePicker::make('general.financial_year_end')
                                ->label(__('app.settings.fields.financial_year_end'))
                                ->belowLabel(self::inlineHelperText(__('app.settings.hints.financial_year_end')))
                                ->readOnly(),
                        ],
                    ),
                    self::horizontalSettingsSection(
                        heading: __('app.settings.sections.expense_categories'),
                        schema: [
                            TagsInput::make('expenses.categories')
                                ->label(__('app.settings.fields.categories'))
                                ->helperText(__('app.settings.hints.press_enter_to_add'))
                                ->placeholder(__('app.settings.hints.type_category'))
                                ->nestedRecursiveRules(SettingsValidation::expenseCategoryItemRules())
                                ->separator(','),
                        ],
                    ),
                ]),
            ]);
    }

    private static function communicationTab(): Tab
    {
        return Tab::make(__('app.settings.tabs.communication'))
            ->icon(Heroicon::OutlinedEnvelope)
            ->schema([
                self::horizontalSectionList([
                    self::horizontalSettingsSection(
                        heading: __('app.settings.sections.email'),
                        schema: [
                            Toggle::make('notifications.email.enabled')
                                ->label(__('app.settings.fields.email_enabled'))
                                ->belowLabel(self::inlineHelperText(__('app.settings.hints.email_enabled')))
                                ->default(false)
                                ->live(),
                        ],
                    ),
                    self::horizontalSettingsSection(
                        heading: __('app.settings.sections.email_delivery'),
                        key: 'email_delivery_settings',
                        visible: fn (Get $get): bool => (bool) $get('notifications.email.enabled'),
                        schema: [
                            TextEntry::make('email_delivery_status')
                                ->label(__('app.settings.fields.email_delivery_status'))
                                ->state(fn (): string => app(EmailDeliveryContext::class)->isDeliveryConfigured()
                                    ? __('app.settings.options.email_delivery.configured')
                                    : __('app.settings.options.email_delivery.not_configured'))
                                ->badge()
                                ->color(fn (): string => app(EmailDeliveryContext::class)->isDeliveryConfigured()
                                    ? 'success'
                                    : 'danger'),
                            TextEntry::make('email_sender_address')
                                ->label(__('app.settings.fields.email_sender_address'))
                                ->state(fn (): string => filter_var(config('mail.from.address'), FILTER_VALIDATE_EMAIL)
                                    ? (string) config('mail.from.address')
                                    : __('app.placeholders.na')),
                            TextEntry::make('email_reply_to_address')
                                ->label(__('app.settings.fields.email_reply_to_address'))
                                ->state(fn (Get $get): string => filled($get('general.gym_email'))
                                    ? (string) $get('general.gym_email')
                                    : __('app.placeholders.na')),
                            Actions::make([
                                self::sendTestEmailAction(),
                                Action::make('manage_communication_templates')
                                    ->label(__('app.settings.actions.manage_communication_templates'))
                                    ->icon(Heroicon::OutlinedEnvelope)
                                    ->outlined()
                                    ->color('gray')
                                    ->url(CommunicationTemplateResource::getUrl('index'))
                                    ->visible(fn (): bool => CommunicationTemplateResource::canViewAny()),
                            ]),
                        ],
                    ),
                ]),
            ]);
    }

    /**
     * Group Settings sections with consistent vertical spacing and dividers.
     *
     * @param  list<Component>  $sections
     */
    /**
     * Stack Settings section groups with consistent vertical spacing.
     *
     * @param  list<Component>  $sections
     */
    private static function horizontalSectionList(array $sections): Group
    {
        return Group::make($sections)
            ->extraAttributes([
                'class' => 'flex flex-col gap-6',
            ]);
    }

    /**
     * Render a Settings section with an external heading above a white bordered horizontal-row card.
     *
     * @param  list<Component>  $schema
     */
    private static function horizontalSettingsSection(
        string $heading,
        array $schema,
        ?string $key = null,
        ?Closure $visible = null,
    ): Group {
        $section = Section::make()
            ->columns(1)
            ->extraAttributes(['class' => 'gymie-settings-card'])
            ->schema(array_map(
                fn (Component $component): Component => method_exists($component, 'inlineLabel')
                    && (! method_exists($component, 'isLabelHidden') || ! $component->isLabelHidden())
                    ? $component->inlineLabel()
                    : $component,
                $schema,
            ));

        if ($key !== null) {
            $section->key($key);
        }

        $group = Group::make([
            Text::make($heading)
                ->size(TextSize::Small)
                ->weight(FontWeight::Medium),
            $section,
        ])->extraAttributes(['class' => 'gymie-settings-section-group']);

        if ($visible !== null) {
            $group->visible($visible);
        }

        return $group;
    }

    private static function inlineHelperText(string $text): Text
    {
        return Text::make($text)
            ->size(TextSize::Small)
            ->color('gray');
    }

    private static function sendTestEmailAction(): Action
    {
        return Action::make('sendTestEmail')
            ->label(__('app.settings.actions.send_test_email'))
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->outlined()
            ->color('gray')
            ->modalDescription(__('app.settings.hints.test_email'))
            ->modalWidth(Width::Small)
            ->schema([
                TextInput::make('recipient')
                    ->label(__('app.settings.fields.test_email_recipient'))
                    ->default(function (Get $get): ?string {
                        $email = $get('general.gym_email');

                        return is_string($email) && $email !== '' ? $email : null;
                    })
                    ->email()
                    ->required(),
            ])
            ->authorize(fn (): bool => Settings::canUpdate())
            ->visible(fn (): bool => Settings::canUpdate())
            ->action(function (array $data, InvoiceEmailService $emailService): void {
                abort_unless(Settings::canUpdate(), 403);

                $recipient = is_string($data['recipient'] ?? null) ? $data['recipient'] : '';

                if (! $emailService->isMailDeliveryConfigured()) {
                    Notification::make()
                        ->title(__('app.notifications.failed'))
                        ->body(__('app.notifications.mail_not_configured'))
                        ->danger()
                        ->send();

                    return;
                }

                try {
                    $emailService->sendTestEmail($recipient);
                } catch (Throwable $exception) {
                    report($exception);

                    Notification::make()
                        ->title(__('app.notifications.failed'))
                        ->body(__('app.notifications.test_email_failed'))
                        ->danger()
                        ->send();

                    return;
                }

                Notification::make()
                    ->title(__('app.notifications.test_email_sent'))
                    ->body(__('app.notifications.test_email_sent_body', ['email' => $recipient]))
                    ->success()
                    ->send();
            });
    }

    /**
     * @param  class-string  $modelClass
     * @return Closure(Get): string
     */
    private static function sequencePreviewHelper(
        string $translationKey,
        string $type,
        string $modelClass,
        string $modelColumn,
        string $prefixField,
        string $lastNumberField,
    ): Closure {
        return fn (Get $get): string => __($translationKey, [
            'number' => app(JsonSequenceRepository::class)->preview(
                type: $type,
                modelClass: $modelClass,
                rawPrefix: $get($prefixField),
                rawSaved: $get($lastNumberField),
                modelColumn: $modelColumn,
            ),
        ]);
    }

    public static function businessName(): TextInput
    {
        return TextInput::make('general.gym_name')
            ->label(__('app.settings.fields.gym_name'))
            ->maxLength(255);
    }

    public static function businessEmail(): TextInput
    {
        return TextInput::make('general.gym_email')
            ->label(__('app.settings.fields.email_address'))
            ->email()
            ->maxLength(255);
    }

    public static function businessLogo(): FileUpload
    {
        return FileUpload::make('general.gym_logo')
            ->label(__('app.settings.fields.gym_logo'))
            ->disk('public')
            ->directory('images')
            ->imageEditor()
            ->imagePreviewHeight('120')
            ->deletable()
            ->visibility('public')
            ->image()
            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp'])
            ->maxSize(2048);
    }

    public static function country(): Select
    {
        return LocationSection::country('general.country')->label(__('app.settings.fields.country'));
    }

    public static function currency(): Select
    {
        return Select::make('general.currency')
            ->label(__('app.settings.fields.currency'))
            ->placeholder(__('app.settings.placeholders.select_currency'))
            ->options(fn (): array => collect(Helpers::getCurrencies())
                ->mapWithKeys(fn (string $name, string $code): array => [$code => "{$name} ({$code})"])
                ->all());
    }

    public static function timezone(): Select
    {
        return Select::make('general.timezone')
            ->label(__('app.setup.timezone'))
            ->placeholder(__('app.settings.placeholders.select_timezone'))
            ->options(fn (): array => array_combine(timezone_identifiers_list(), timezone_identifiers_list()))
            ->rule('timezone');
    }

    public static function language(): Select
    {
        return Select::make('general.locale')
            ->label(__('app.setup.language'))
            ->placeholder(__('app.settings.placeholders.select_language'))
            ->options(fn (): array => collect(AppConfig::supportedLocales())
                ->mapWithKeys(fn (string $locale): array => [$locale => __("app.locales.{$locale}")])
                ->all());
    }
}
