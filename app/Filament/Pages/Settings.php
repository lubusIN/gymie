<?php

namespace App\Filament\Pages;

use App\Contracts\SettingsRepository;
use App\Filament\Schemas\SettingsForm;
use App\Models\User;
use App\Services\SettingsUpdater;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Schema;
use Livewire\Attributes\Locked;
use Throwable;

/**
 * @property-read Schema $form
 */
class Settings extends Page implements HasForms
{
    use InteractsWithForms;

    /** @var string|null Page title */
    protected static ?string $title = null;

    /** @var string View file for the settings page */
    protected string $view = 'filament.pages.settings';

    /** @var array<string, mixed>|null Stores the settings data */
    public ?array $data = [];

    #[Locked]
    public ?string $initialMemberLastNumber = null;

    #[Locked]
    public ?string $initialInvoiceLastNumber = null;

    /** @var array<string, mixed> */
    #[Locked]
    public array $initialData = [];

    public static function canAccess(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User
            && ($user->hasRole(config('filament-shield.super_admin.name', 'super_admin')) || $user->can('View:Settings'));
    }

    public static function canUpdate(): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User
            && ($user->hasRole(config('filament-shield.super_admin.name', 'super_admin')) || $user->can('Update:Settings'));
    }

    public function hydrate(): void
    {
        abort_unless(static::canAccess(), 403);
    }

    /**
     * Mount the page and load settings from the storage.
     */
    public function mount(SettingsRepository $settingsRepository): void
    {
        abort_unless(static::canAccess(), 403);

        $settings = $settingsRepository->get();
        $this->data = $settings;
        $this->recordInitialState($settings);
        $this->form->fill($settings);
        $this->initialData = $this->normalizeComparableState($this->form->getRawState());
    }

    public function getTitle(): string
    {
        return __('app.settings.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('app.settings.title');
    }

    /**
     * Configures a form instance by setting its schema and state path.
     *
     * @param  Schema  $schema  The form instance to configure.
     * @return Schema The configured form instance.
     */
    public function form(Schema $schema): Schema
    {
        return SettingsForm::configure($schema)
            ->disabled(fn (): bool => ! static::canUpdate())
            ->statePath('data');
    }

    /**
     * Persist the current settings.
     */
    public function save(SettingsRepository $settingsRepository): void
    {
        abort_unless(static::canUpdate(), 403);

        $settings = $this->form->getState();
        $general = is_array($settings['general'] ?? null) ? $settings['general'] : [];

        if (! empty($general['financial_year_start']) && is_string($general['financial_year_start'])) {
            $start = Carbon::parse($general['financial_year_start'])
                ->startOfMonth();

            $general['financial_year_start'] = $start->toDateString();
            $general['financial_year_end'] = $start->copy()->addYear()->subDay()->toDateString();
        }

        if (! empty($general['financial_year_end']) && is_string($general['financial_year_end'])) {
            $general['financial_year_end'] =
                Carbon::parse($general['financial_year_end'])
                    ->toDateString();
        }

        $gymLogo = $general['gym_logo'] ?? null;
        if (is_array($gymLogo)) {
            $general['gym_logo'] = $gymLogo[0] ?? null;
        }

        $settings['general'] = $general;

        $mergeSettings = function (array $fresh) use ($settings): array {
            $merged = $this->mergeChangedFields($fresh, $settings, $this->initialData);

            $merged['member'] = $this->mergeCounterSection(
                is_array($fresh['member'] ?? null) ? $fresh['member'] : [],
                is_array($merged['member'] ?? null) ? $merged['member'] : [],
                $this->initialMemberLastNumber,
            );
            $merged['invoice'] = $this->mergeCounterSection(
                is_array($fresh['invoice'] ?? null) ? $fresh['invoice'] : [],
                is_array($merged['invoice'] ?? null) ? $merged['invoice'] : [],
                $this->initialInvoiceLastNumber,
            );

            return array_replace($fresh, $merged);
        };

        try {
            $saved = app(SettingsUpdater::class)->update($mergeSettings, $settingsRepository);

            $this->recordInitialState($saved);
            $this->form->fill($saved);
            $this->initialData = $this->normalizeComparableState($this->form->getRawState());
        } catch (Throwable $exception) {
            report($exception);

            Notification::make()
                ->title(__('app.notifications.failed'))
                ->body(__('app.notifications.failed_settings_save'))
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('app.notifications.success'))
            ->body(__('app.notifications.success_settings_save'))
            ->success()
            ->send();
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function recordInitialState(array $settings): void
    {
        $memberLastNumber = data_get($settings, 'member.last_number');
        $invoiceLastNumber = data_get($settings, 'invoice.last_number');

        $this->initialMemberLastNumber = is_scalar($memberLastNumber) ? (string) $memberLastNumber : null;
        $this->initialInvoiceLastNumber = is_scalar($invoiceLastNumber) ? (string) $invoiceLastNumber : null;
    }

    /**
     * Normalize Livewire form state so FileUpload arrays compare cleanly with dehydrated state.
     *
     * @param  array<string, mixed>  $state
     * @return array<string, mixed>
     */
    private function normalizeComparableState(array $state): array
    {
        if (isset($state['general']) && is_array($state['general']) && array_key_exists('gym_logo', $state['general'])) {
            $logo = $state['general']['gym_logo'];
            $state['general']['gym_logo'] = is_array($logo) ? (array_values($logo)[0] ?? null) : $logo;
        }

        return $state;
    }

    /**
     * Merge only fields that changed since mount() onto fresh settings so concurrent edits to other fields are preserved.
     *
     * @param  array<string, mixed>  $fresh
     * @param  array<string, mixed>  $submitted
     * @param  array<string, mixed>  $initial
     * @return array<string, mixed>
     */
    private function mergeChangedFields(array $fresh, array $submitted, array $initial): array
    {
        $result = $fresh;

        foreach ($submitted as $key => $value) {
            $hasInitial = array_key_exists($key, $initial);
            $initialValue = $hasInitial ? $initial[$key] : null;
            $hasFresh = array_key_exists($key, $fresh);
            $freshValue = $hasFresh ? $fresh[$key] : null;

            if (
                is_array($value)
                && ! array_is_list($value)
                && is_array($freshValue)
                && is_array($initialValue)
            ) {
                $result[$key] = $this->mergeChangedFields($freshValue, $value, $initialValue);

                continue;
            }

            if ($hasInitial && $hasFresh && $this->valuesMatch($value, $initialValue)) {
                $result[$key] = $freshValue;

                continue;
            }

            $result[$key] = $value;
        }

        return $result;
    }

    private function valuesMatch(mixed $submitted, mixed $initial): bool
    {
        if (is_bool($submitted) || is_bool($initial)) {
            return (bool) $submitted === (bool) $initial;
        }

        if ($submitted === null || $initial === null) {
            return $submitted === $initial;
        }

        if (is_scalar($submitted) && is_scalar($initial)) {
            return (string) $submitted === (string) $initial;
        }

        return $submitted === $initial;
    }

    /**
     * Preserve concurrent counter increments when the form value was not explicitly changed.
     *
     * @param  array<string, mixed>  $freshSection
     * @param  array<string, mixed>  $submittedSection
     * @return array<string, mixed>
     */
    private function mergeCounterSection(
        array $freshSection,
        array $submittedSection,
        ?string $initialLastNumber,
    ): array {
        $merged = array_replace($freshSection, $submittedSection);
        $submittedRaw = $submittedSection['last_number'] ?? null;
        $submittedValue = is_scalar($submittedRaw) ? (string) $submittedRaw : null;

        if ($submittedValue === $initialLastNumber && array_key_exists('last_number', $freshSection)) {
            $merged['last_number'] = $freshSection['last_number'];
        }

        return $merged;
    }
}
