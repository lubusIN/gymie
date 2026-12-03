<?php

namespace App\Support\Filament;

use App\Support\AppConfig;
use App\Support\AttendanceAlreadyRecorded;
use Filament\Notifications\Notification;
use Throwable;

final class AttendanceCheckInNotification
{
    public static function duplicate(string $name, AttendanceAlreadyRecorded $exception): void
    {
        $timezone = AppConfig::timezone();
        $original = $exception->checkedInAt->copy()->timezone($timezone);

        Notification::make()
            ->warning()
            ->title(__('app.attendance.already_checked_in'))
            ->body(__(
                $original->isSameDay(now($timezone))
                    ? 'app.attendance.already_checked_in_today'
                    : 'app.attendance.already_checked_in_on_date',
                [
                    'name' => e($name),
                    'time' => $original->translatedFormat(AppConfig::string('app.time_format', 'h:i A')),
                    'date' => $original->translatedFormat('d M Y'),
                ],
            ))
            ->send();
    }

    public static function failed(Throwable $exception): void
    {
        report($exception);

        Notification::make()
            ->danger()
            ->title(__('app.attendance.check_in_error'))
            ->body(__('app.attendance.check_in_error_help'))
            ->send();
    }
}
