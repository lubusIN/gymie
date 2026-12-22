<?php

use App\Filament\Pages\Settings;
use App\Filament\Resources\Enquiries\Pages\ListEnquiries;
use App\Filament\Resources\Members\Pages\ListMembers;
use App\Filament\Resources\Subscriptions\Pages\ListSubscriptions;
use App\Helpers\Helpers;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

uses(RefreshDatabase::class);

it('maintains key and placeholder parity across all supported locales', function (): void {
    $en = Arr::dot(require resource_path('lang/en/app.php'));

    foreach (['fr', 'ar', 'fa'] as $locale) {
        $translated = Arr::dot(require resource_path("lang/{$locale}/app.php"));

        expect(array_diff_key($en, $translated))
            ->toBe([], "Missing keys in {$locale}/app.php")
            ->and(array_diff_key($translated, $en))
            ->toBe([], "Extra stale keys in {$locale}/app.php");

        foreach ($en as $key => $enValue) {
            if (! is_string($enValue)) {
                continue;
            }

            preg_match_all('/:[a-zA-Z_]+/', $enValue, $enParams);
            preg_match_all('/:[a-zA-Z_]+/', (string) $translated[$key], $locParams);

            $expected = array_values(array_unique($enParams[0]));
            $actual = array_values(array_unique($locParams[0]));
            sort($expected);
            sort($actual);

            expect($actual)->toBe($expected, "Placeholder mismatch for app.{$key} in {$locale}");
        }
    }
});

it('resolves all static app translation keys referenced in code and blade views', function (): void {
    $en = Arr::dot(require resource_path('lang/en/app.php'));
    $missing = [];

    foreach ([app_path(), resource_path('views')] as $directory) {
        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory));

        foreach ($iterator as $file) {
            if (! $file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $content = (string) file_get_contents($file->getPathname());

            if (preg_match_all('/(?:__|trans_choice)\(\s*[\'"](app\.[a-zA-Z0-9_.]+)[\'"]/', $content, $matches)) {
                foreach ($matches[1] as $fullKey) {
                    if (str_ends_with($fullKey, '.')) {
                        continue;
                    }

                    $subKey = substr($fullKey, 4);

                    if (! array_key_exists($subKey, $en)) {
                        $missing[] = "{$fullKey} ({$file->getPathname()})";
                    }
                }
            }
        }
    }

    expect($missing)->toBe([]);
});

it('renders representative resource and settings pages without raw translation keys in supported locales', function (string $locale): void {
    Helpers::setTestSettingsOverride([
        'general' => [
            'gym_name' => 'Gymie',
            'gym_email' => 'hello@gymie.test',
            'currency' => 'INR',
            'timezone' => 'UTC',
            'locale' => $locale,
        ],
        'charges' => ['taxes' => 0, 'discounts' => []],
        'subscriptions' => ['expiring_days' => 7],
        'payments' => ['provider' => 'stripe'],
        'notifications' => ['email' => ['enabled' => true]],
    ]);

    Role::findOrCreate('super_admin', 'web');
    $this->actingAs(User::factory()->create()->assignRole('super_admin'));
    Filament::setCurrentPanel('admin');
    app()->setLocale($locale);

    foreach ([ListSubscriptions::class, ListMembers::class, ListEnquiries::class, Settings::class] as $component) {
        $html = Livewire::test($component)->html();

        expect($html)->not->toMatch('/\bapp\.(actions|empty|fields|hints|notifications|placeholders|resources|sections|settings|status|tabs|titles|ui|validation)\.[a-z0-9_]+/');
    }

    Helpers::setTestSettingsOverride(null);
})->with(['en', 'fr', 'ar', 'fa']);
