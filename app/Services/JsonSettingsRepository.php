<?php

namespace App\Services;

use App\Contracts\SettingsRepository;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

/**
 * JSON-backed settings repository (OSS default).
 *
 * Settings are stored under `storage/data/settingsData.json`.
 * Other installations can override this binding to store settings elsewhere.
 */
class JsonSettingsRepository implements SettingsRepository
{
    public const WRITE_LOCK_KEY = 'gymie:settings-write';

    private const SETTINGS_PATH = 'data/settingsData.json';

    private const EXAMPLE_SETTINGS_PATH = 'data/settingsData.json.example';

    /**
     * @var array<string, mixed>|null
     */
    private ?array $cachedSettings = null;

    /**
     * @var array<string, mixed>|null
     */
    protected static ?array $testOverride = null;

    protected static ?string $testFilePath = null;

    /**
     * @param  array<string, mixed>|null  $override
     */
    public function setTestOverride(?array $override): void
    {
        static::$testOverride = $override;
        $this->cachedSettings = null;
    }

    public function setTestFilePath(?string $path): void
    {
        static::$testFilePath = $path;
        $this->cachedSettings = null;
    }

    public function get(): array
    {
        if ($this->cachedSettings !== null) {
            return $this->cachedSettings;
        }

        if (static::$testFilePath !== null) {
            if (! File::exists(static::$testFilePath)) {
                $this->initializeFile(static::$testFilePath);
            }

            return $this->cachedSettings = $this->normalize($this->read(static::$testFilePath));
        }

        if (static::$testOverride !== null) {
            return $this->cachedSettings = $this->normalize(static::$testOverride);
        }

        if (app()->runningUnitTests()) {
            $exampleFilePath = storage_path(self::EXAMPLE_SETTINGS_PATH);
            $settings = File::exists($exampleFilePath)
                ? $this->read($exampleFilePath)
                : [];

            return $this->cachedSettings = $this->normalize($settings);
        }

        $filePath = storage_path(self::SETTINGS_PATH);

        if (! File::exists($filePath)) {
            $this->initializeFile($filePath);
        }

        return $this->cachedSettings = $this->normalize($this->read($filePath));
    }

    /**
     * Reload settings from their backing store, bypassing the request cache.
     *
     * @return array<string, mixed>
     */
    public function fresh(): array
    {
        $this->cachedSettings = null;

        return $this->get();
    }

    public function flushCache(): void
    {
        $this->cachedSettings = null;
    }

    /**
     * Atomically update settings under a shared write lock using fresh state.
     *
     * @param  Closure(array<string, mixed>): array<string, mixed>  $mutator
     * @return array<string, mixed>
     */
    public function update(Closure $mutator): array
    {
        /** @var array<string, mixed> */
        return Cache::lock(self::WRITE_LOCK_KEY, 15)->block(5, function () use ($mutator): array {
            $fresh = $this->fresh();
            $updated = $mutator($fresh);
            $this->put($updated);

            return $this->cachedSettings ?? $this->fresh();
        });
    }

    public function put(array $settings): void
    {
        $normalized = $this->normalize($settings);

        if (static::$testFilePath === null && app()->runningUnitTests()) {
            static::$testOverride = $normalized;
            $this->cachedSettings = $normalized;

            return;
        }

        $filePath = static::$testFilePath ?? storage_path(self::SETTINGS_PATH);

        File::ensureDirectoryExists(dirname($filePath));
        File::replace(
            $filePath,
            json_encode($normalized, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR),
        );

        $this->cachedSettings = $normalized;
    }

    private function initializeFile(string $filePath): void
    {
        $exampleFilePath = storage_path(self::EXAMPLE_SETTINGS_PATH);
        File::ensureDirectoryExists(dirname($filePath));

        if (File::exists($exampleFilePath)) {
            File::copy($exampleFilePath, $filePath);

            return;
        }

        File::put($filePath, json_encode([
            'general' => [],
            'invoice' => [],
            'member' => [],
            'charges' => [],
            'expenses' => [],
            'subscriptions' => [],
        ], JSON_PRETTY_PRINT));
    }

    /**
     * @return array<string, mixed>
     */
    private function read(string $filePath): array
    {
        $settings = json_decode(File::get($filePath), true);

        return is_array($settings) ? $settings : [];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function normalize(array $settings): array
    {
        foreach ([
            'general',
            'invoice',
            'member',
            'charges',
            'expenses',
            'subscriptions',
            'payments',
            'notifications',
        ] as $key) {
            if (! array_key_exists($key, $settings) || ! is_array($settings[$key])) {
                $settings[$key] = [];
            }
        }

        /** @var array<string, mixed> $general */
        $general = $settings['general'];
        if (
            ! array_key_exists('locale', $general) ||
            (! is_string($general['locale']) && $general['locale'] !== null)
        ) {
            $general['locale'] = null;
        }
        $settings['general'] = $general;

        /** @var array<string, mixed> $charges */
        $charges = $settings['charges'];
        if (! isset($charges['discounts']) || ! is_array($charges['discounts'])) {
            $charges['discounts'] = [];
        }
        $settings['charges'] = $charges;

        /** @var array<string, mixed> $expenses */
        $expenses = $settings['expenses'];
        if (! isset($expenses['categories']) || ! is_array($expenses['categories'])) {
            $expenses['categories'] = [];
        }
        $settings['expenses'] = $expenses;

        /** @var array<string, mixed> $subscriptions */
        $subscriptions = $settings['subscriptions'];
        $expiringDays = $subscriptions['expiring_days'] ?? null;
        $subscriptions['expiring_days'] = is_numeric($expiringDays) && (int) $expiringDays >= 1
            ? (int) $expiringDays
            : 7;
        $settings['subscriptions'] = $subscriptions;

        /** @var array<string, mixed> $notifications */
        $notifications = $settings['notifications'];
        if (
            ! array_key_exists('email', $notifications) ||
            ! is_array($notifications['email'])
        ) {
            $notifications['email'] = [];
        }
        $settings['notifications'] = $notifications;

        /** @var array<string, mixed> $emailSettings */
        $emailSettings = $settings['notifications']['email'];

        foreach ([
            'enabled' => false,
        ] as $key => $default) {
            if (! array_key_exists($key, $emailSettings)) {
                $emailSettings[$key] = $default;
            }
        }
        $settings['notifications']['email'] = $emailSettings;

        /** @var array<string, mixed> $payments */
        $payments = $settings['payments'];
        if (
            ! array_key_exists('provider', $payments) ||
            ! is_string($payments['provider']) ||
            trim($payments['provider']) === ''
        ) {
            $payments['provider'] = 'stripe';
        }
        $settings['payments'] = $payments;

        return $settings;
    }
}
