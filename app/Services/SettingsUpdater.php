<?php

namespace App\Services;

use App\Contracts\SettingsRepository;
use Closure;
use Illuminate\Support\Facades\Cache;

/**
 * Coordinates atomic read-modify-write updates across settings repositories.
 */
final class SettingsUpdater
{
    public function __construct(
        private readonly SettingsRepository $settingsRepository,
    ) {}

    /**
     * Mutate settings under the shared write lock using fresh repository state.
     *
     * @param  Closure(array<string, mixed>): array<string, mixed>  $mutator
     * @return array<string, mixed>
     */
    public function update(Closure $mutator, ?SettingsRepository $repository = null): array
    {
        $target = $repository ?? $this->settingsRepository;

        if ($target instanceof JsonSettingsRepository) {
            return $target->update($mutator);
        }

        return Cache::lock(JsonSettingsRepository::WRITE_LOCK_KEY, 15)
            ->block(5, static function () use ($target, $mutator): array {
                $fresh = method_exists($target, 'fresh')
                    ? $target->fresh()
                    : $target->get();
                $updated = $mutator($fresh);
                $target->put($updated);

                return $target->get();
            });
    }
}
