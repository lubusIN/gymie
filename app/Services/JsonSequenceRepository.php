<?php

namespace App\Services;

use App\Contracts\SequenceRepository;
use App\Contracts\SettingsRepository;
use App\Support\Data;
use App\Support\Dates\FiscalYear;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * JSON-backed sequence generator (OSS default).
 *
 * Reads prefix / last_number from SettingsRepository and also inspects the DB
 * to avoid collisions within the current fiscal span.
 */
class JsonSequenceRepository implements SequenceRepository
{
    public function __construct(
        protected SettingsRepository $settingsRepository,
    ) {}

    /**
     * Generate the next number for a given entity type.
     *
     * @param  class-string  $modelClass
     */
    public function generate(
        string $type,
        string $modelClass,
        ?string $dateString = null,
        ?string $modelColumn = 'number',
    ): string {
        $date = filled($dateString) ? Carbon::parse($dateString) : Carbon::now();
        [$start, $end] = $this->fiscalSpan($date);
        /** @var Model $model */
        $model = new $modelClass;
        $table = $model->getTable();

        $dateColumn = Schema::hasColumn($table, 'date')
            ? 'date'
            : 'created_at';

        $number = '';

        app(SettingsUpdater::class)->update(function (array $settings) use ($type, $modelClass, $modelColumn, $dateColumn, $start, $end, &$number): array {
            $rawPrefix = data_get($settings, "{$type}.prefix", '');
            $rawSaved = data_get($settings, "{$type}.last_number", '');

            [$prefix, $next, $generated] = $this->resolveNextSequence(
                $modelClass,
                $modelColumn,
                $dateColumn,
                $start,
                $end,
                $rawPrefix,
                $rawSaved,
            );

            $number = $generated;

            return $this->withLastNumber($settings, $type, $prefix, $next);
        }, $this->settingsRepository);

        return $number;
    }

    /**
     * Preview the next identifier without allocating or mutating persistent settings.
     *
     * @param  class-string  $modelClass
     */
    public function preview(
        string $type,
        string $modelClass,
        mixed $rawPrefix = null,
        mixed $rawSaved = null,
        ?string $dateString = null,
        ?string $modelColumn = 'number',
    ): string {
        $date = filled($dateString) ? Carbon::parse($dateString) : Carbon::now();
        [$start, $end] = $this->fiscalSpan($date);
        /** @var Model $model */
        $model = new $modelClass;
        $table = $model->getTable();
        $dateColumn = Schema::hasColumn($table, 'date')
            ? 'date'
            : 'created_at';

        $settings = $this->freshSettings();
        $effectivePrefix = $rawPrefix ?? data_get($settings, "{$type}.prefix", '');
        $effectiveSaved = $rawSaved ?? data_get($settings, "{$type}.last_number", '');

        [, , $number] = $this->resolveNextSequence(
            $modelClass,
            $modelColumn,
            $dateColumn,
            $start,
            $end,
            $effectivePrefix,
            $effectiveSaved,
            Schema::hasTable($table),
        );

        return $number;
    }

    /**
     * @param  class-string  $modelClass
     * @return array{0: string, 1: int, 2: string}
     */
    private function resolveNextSequence(
        string $modelClass,
        ?string $modelColumn,
        string $dateColumn,
        Carbon $start,
        Carbon $end,
        mixed $rawPrefix,
        mixed $rawSaved,
        bool $checkDatabase = true,
    ): array {
        $prefix = trim(Data::string($rawPrefix), '-');
        $prefix = filled($prefix) ? $prefix : 'GY';
        $separator = $prefix !== '' ? '-' : '';
        $match = $prefix.$separator;

        $lastFromDb = $checkDatabase
            ? ($modelClass::query()
                ->whereBetween($dateColumn, [$start->toDateString(), $end->toDateString()])
                ->pluck($modelColumn ?? 'number')
                ->map(
                    fn ($raw) => Str::of(Data::string($raw))
                        ->whenStartsWith($match, fn ($value) => $value->after($match))
                        ->__toString()
                )
                ->map(fn ($value): int => is_numeric($value) ? (int) $value : 0)
                ->max() ?: 0)
            : 0;

        $lastFromSettings = Str::of(Data::string($rawSaved))
            ->whenStartsWith($match, fn ($value) => $value->after($match))
            ->__toString();
        $lastFromSettings = is_numeric($lastFromSettings)
            ? (int) $lastFromSettings
            : 0;

        $next = max($lastFromDb, $lastFromSettings) + 1;
        $number = str($prefix)
            ->when($separator !== '', fn ($value) => $value->append($separator))
            ->append((string) $next)
            ->__toString();

        return [$prefix, $next, $number];
    }

    public function update(
        string $type,
        string $newNumber,
        ?string $date = null,
    ): void {
        $date = filled($date) ? Carbon::parse($date) : Carbon::now();
        [$start, $end] = $this->fiscalSpan($date);

        if (! $date->between($start, $end)) {
            return;
        }

        app(SettingsUpdater::class)->update(function (array $settings) use ($type, $newNumber): array {
            $rawPrefix = data_get($settings, "{$type}.prefix", 'GY');
            $prefix = trim(Data::string($rawPrefix), '-');

            $numericPart = Str::of($newNumber)
                ->match('/(\\d+)$/')
                ->__toString();

            if ($numericPart === '' || ! ctype_digit($numericPart)) {
                return $settings;
            }

            $incoming = (int) $numericPart;
            $rawStored = data_get($settings, "{$type}.last_number", '');
            $storedNumeric = Str::of(Data::string($rawStored))
                ->match('/(\\d+)$/')
                ->__toString();
            $current = ctype_digit($storedNumeric) ? (int) $storedNumeric : 0;

            if ($incoming <= $current) {
                return $settings;
            }

            return $this->withLastNumber($settings, $type, $prefix, $incoming);
        }, $this->settingsRepository);
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<string, mixed>
     */
    private function withLastNumber(array $settings, string $type, string $prefix, int $number): array
    {
        if (! isset($settings[$type]) || ! is_array($settings[$type])) {
            $settings[$type] = [];
        }

        /** @var array<string, mixed> $typeSettings */
        $typeSettings = $settings[$type];
        $typeSettings['last_number'] = $number;
        $typeSettings['prefix'] = $prefix;
        $settings[$type] = $typeSettings;

        return $settings;
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function fiscalSpan(Carbon $date): array
    {
        $generalSettings = data_get($this->settingsRepository->get(), 'general', []);

        return FiscalYear::spanForDate(
            $date,
            is_array($generalSettings) ? $generalSettings : [],
        );
    }

    /**
     * Reload JSON settings after acquiring the lock so a waiting request does
     * not reserve a number from stale request-cached state.
     *
     * @return array<string, mixed>
     */
    private function freshSettings(): array
    {
        if ($this->settingsRepository instanceof JsonSettingsRepository) {
            return $this->settingsRepository->fresh();
        }

        return $this->settingsRepository->get();
    }
}
