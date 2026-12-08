<?php

namespace App\Models\Concerns;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Support\Carbon;

trait NormalizesAttendanceTime
{
    /** Store the instant in UTC before the model derives its workspace date. */
    protected function checkedInAt(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value): ?Carbon => $value === null ? null : Carbon::parse($value, 'UTC'),
            set: fn (DateTimeInterface|string|int|null $value): ?string => $value === null
                ? null
                : (is_int($value) ? Carbon::createFromTimestamp($value) : Carbon::parse($value, 'UTC'))
                    ->utc()->format($this->getDateFormat()),
        )->withoutObjectCaching();
    }
}
