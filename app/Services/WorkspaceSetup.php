<?php

namespace App\Services;

use App\Contracts\SettingsRepository;
use App\Enums\Status;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

final class WorkspaceSetup
{
    private const LOCK_KEY = JsonSettingsRepository::WRITE_LOCK_KEY;

    private const BUSINESS_FIELDS = ['gym_name', 'gym_email', 'gym_logo'];

    private const PREFERENCES = ['country', 'currency', 'timezone', 'locale'];

    public function __construct(private readonly SettingsRepository $settings) {}

    public function mayComplete(?Authenticatable $user): bool
    {
        return $user instanceof User
            && $user->status === Status::Active
            && ($user->hasRole(config('filament-shield.super_admin.name', 'super_admin')) || $user->can('Update:Settings'));
    }

    public function pending(): bool
    {
        return data_get($this->settings->get(), 'setup.status') === 'pending';
    }

    /** Explicitly enable setup for a new, unconfigured workspace. Legacy settings have no marker. */
    public function prepare(): bool
    {
        return Cache::lock(self::LOCK_KEY, 30)->block(5, function (): bool {
            $settings = $this->freshSettings();

            if (isset($settings['setup']) || filled(data_get($settings, 'general.gym_name')) || filled(data_get($settings, 'general.gym_email'))) {
                return false;
            }

            $settings['setup'] = ['status' => 'pending'];
            $this->settings->put($settings);

            return true;
        });
    }

    public function resetForDevelopment(): void
    {
        Cache::lock(self::LOCK_KEY, 30)->block(5, function (): void {
            $settings = $this->freshSettings();
            $settings['setup'] = [
                'status' => 'pending',
                // A new generation invalidates old wizard revisions even if the settings have not changed.
                'generation' => (string) Str::uuid(),
            ];

            $this->settings->put($settings);
        });
    }

    /** @return array{general: array<string,mixed>, resume: bool, revision: string} */
    public function draft(): array
    {
        $settings = $this->settings->get();
        $draft = (array) data_get($settings, 'setup.draft', []);

        return [
            'general' => array_replace($this->preferencesAndBusiness($settings), $draft),
            'resume' => $draft !== [],
            'revision' => $this->revision($settings),
        ];
    }

    /** @param Closure(): array<string, mixed> $readForm */
    public function checkpoint(string $revision, Closure $readForm): string
    {
        return $this->update($revision, function (array $settings) use ($readForm): array {
            $settings['setup']['draft'] = $this->business($readForm());

            return $settings;
        });
    }

    /** @param Closure(): array<string, mixed> $readForm */
    public function complete(string $revision, Closure $readForm): void
    {
        $this->update($revision, function (array $settings) use ($readForm): array {
            if (blank(data_get($settings, 'setup.draft'))) {
                throw ValidationException::withMessages(['setup' => __('app.setup.finish_business_first')]);
            }

            $general = $readForm();
            $preferences = Arr::only($general, self::PREFERENCES);

            if ($preferences['country'] !== data_get($settings, 'general.country')) {
                $preferences += ['state' => null, 'city' => null];
            }

            $settings['general'] = array_replace((array) ($settings['general'] ?? []), $this->business($general), $preferences);
            $settings['setup'] = ['status' => 'completed'];

            return $settings;
        });
    }

    /** @param Closure(array<string, mixed>): array<string, mixed> $change */
    private function update(string $revision, Closure $change): string
    {
        try {
            return Cache::lock(self::LOCK_KEY, 30)->block(5, function () use ($revision, $change): string {
                $settings = $this->freshSettings();

                if (data_get($settings, 'setup.status') !== 'pending' || $this->revision($settings) !== $revision) {
                    throw ValidationException::withMessages(['setup' => __('app.setup.changed')]);
                }

                $settings = $change($settings);

                try {
                    // Persist the business settings and completion marker in the same write.
                    $this->settings->put($settings);
                } catch (Throwable $exception) {
                    report($exception);

                    throw ValidationException::withMessages(['setup' => __('app.setup.save_failed')]);
                }

                return $this->revision($settings);
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['setup' => __('app.setup.save_in_progress')]);
        }
    }

    /** @param array<string, mixed> $settings */
    private function revision(array $settings): string
    {
        return hash('sha256', serialize([$this->preferencesAndBusiness($settings), $settings['setup'] ?? null]));
    }

    /** @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function preferencesAndBusiness(array $settings): array
    {
        return Arr::only((array) ($settings['general'] ?? []), [...self::BUSINESS_FIELDS, ...self::PREFERENCES]);
    }

    /** @param array<string, mixed> $general
     * @return array<string, mixed>
     */
    private function business(array $general): array
    {
        return Arr::only($general, self::BUSINESS_FIELDS);
    }

    /** @return array<string, mixed> */
    private function freshSettings(): array
    {
        return $this->settings instanceof JsonSettingsRepository ? $this->settings->fresh() : $this->settings->get();
    }
}
