<?php

namespace App\Filament\Livewire;

use App\Contracts\SettingsRepository;
use App\Services\SettingsUpdater;
use App\Support\AppConfig;
use Filament\Notifications\Notification;
use Illuminate\Contracts\View\View;
use Livewire\Component;

class LocaleSwitcher extends Component
{
    public string $locale = 'en';

    /**
     * @var array<string, string>
     */
    private const LOCALE_FLAGS = [
        'en' => '🇺🇸',
        'fr' => '🇫🇷',
        'ar' => '🇸🇦',
        'fa' => '🇮🇷',
    ];

    public function mount(): void
    {
        $this->locale = AppConfig::string('app.locale', 'en');
    }

    /**
     * @return array<string, array{label: string, flag: string}>
     */
    public function getOptionsProperty(): array
    {
        $options = [];

        foreach (AppConfig::supportedLocales() as $locale) {
            $options[$locale] = [
                'label' => (string) __("app.locales.{$locale}"),
                'flag' => self::LOCALE_FLAGS[$locale] ?? '🏳️',
            ];
        }

        return $options;
    }

    public function getCurrentFlagProperty(): string
    {
        return self::LOCALE_FLAGS[$this->locale] ?? '🏳️';
    }

    public function setLocale(string $locale): mixed
    {
        $options = $this->getOptionsProperty();

        if (! array_key_exists($locale, $options)) {
            return null;
        }

        app(SettingsUpdater::class)->update(
            static function (array $settings) use ($locale): array {
                data_set($settings, 'general.locale', $locale);

                return $settings;
            },
            app(SettingsRepository::class),
        );

        $this->locale = $locale;

        app()->setLocale($locale);

        Notification::make()
            ->title(__('app.notifications.language_updated'))
            ->success()
            ->send();

        $referer = request()->headers->get('referer');
        $redirectTo = is_string($referer) && $referer !== '' ? $referer : url('/');

        return redirect()->to($redirectTo);
    }

    public function render(): View
    {
        return view('filament.components.locale-switcher');
    }
}
