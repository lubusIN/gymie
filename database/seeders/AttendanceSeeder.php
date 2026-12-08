<?php

namespace Database\Seeders;

use App\Enums\Status;
use App\Models\Attendance;
use App\Models\StaffAttendance;
use App\Models\Subscription;
use App\Models\User;
use App\Support\AppConfig;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Seed recent attendance against subscriptions that were valid in the demo window.
 */
class AttendanceSeeder extends Seeder
{
    public function run(): void
    {
        $timezone = AppConfig::timezone();
        $latestVisit = Carbon::now($timezone)->subHour();
        $windowStart = $latestVisit->copy()->subDays(29)->startOfDay();
        $staff = User::query()->where('status', Status::Active)->orderBy('id')->get();
        $recordedBy = $staff->first();

        if ($recordedBy === null) {
            return;
        }

        Subscription::query()
            ->whereDate('start_date', '<=', $latestVisit->toDateString())
            ->whereDate('end_date', '>=', $windowStart->toDateString())
            ->whereIn('status', [Status::Ongoing, Status::Expiring, Status::Expired, Status::Renewed])
            ->whereHas('member', fn ($query) => $query->where('status', Status::Active))
            ->eachById(function (Subscription $subscription) use ($timezone, $latestVisit, $windowStart, $recordedBy): void {
                $periodStart = Carbon::parse($subscription->start_date->toDateString(), $timezone)
                    ->max($windowStart);
                $periodEnd = Carbon::parse($subscription->end_date->toDateString(), $timezone)
                    ->endOfDay()
                    ->min($latestVisit);

                if ($periodStart->isAfter($periodEnd)) {
                    return;
                }

                $availableDays = $periodStart->copy()->startOfDay()
                    ->diffInDays($periodEnd->copy()->startOfDay()) + 1;
                $visitCount = min(3, (int) $availableDays);

                foreach (range(0, $visitCount - 1) as $dayOffset) {
                    $checkedInAt = $periodEnd->copy()
                        ->subDays($dayOffset)
                        ->setTime(fake()->numberBetween(6, 20), 0)
                        ->max($periodStart)
                        ->min($periodEnd);

                    $alreadySeeded = Attendance::query()
                        ->where('member_id', $subscription->member_id)
                        ->whereDate('visited_on', $checkedInAt->toDateString())
                        ->exists();

                    if ($alreadySeeded) {
                        continue;
                    }

                    Attendance::query()->create([
                        'subscription_id' => $subscription->getKey(),
                        'member_id' => $subscription->member_id,
                        'checked_in_by_id' => $recordedBy->getKey(),
                        'checked_in_at' => $checkedInAt,
                    ]);
                }
            });

        foreach ($staff as $user) {
            for ($day = 1; $day <= 3; $day++) {
                $checkedInAt = $latestVisit->copy()->subDays($day)->setTime(8, fake()->numberBetween(0, 45));

                if (StaffAttendance::query()->whereBelongsTo($user, 'staff')->whereDate('visited_on', $checkedInAt->toDateString())->exists()) {
                    continue;
                }

                StaffAttendance::factory()->for($user, 'staff')->for($recordedBy, 'checkedInBy')->create([
                    'checked_in_at' => $checkedInAt,
                ]);
            }
        }
    }
}
