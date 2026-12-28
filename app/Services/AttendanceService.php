<?php

namespace App\Services;

use App\Enums\MemberActivityType;
use App\Enums\Status;
use App\Models\Attendance;
use App\Models\Member;
use App\Models\StaffAttendance;
use App\Models\User;
use App\Support\AppConfig;
use App\Support\AttendanceAlreadyRecorded;
use DomainException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AttendanceService
{
    /**
     * Start a visit after validating the member and their access entitlement.
     *
     * @throws DomainException When the member cannot access the gym.
     * @throws ValidationException When today's attendance already exists.
     */
    public function checkIn(
        Member $member,
        ?User $recordedBy,
        Carbon $checkedInAt,
    ): Attendance {
        $checkedInAt = $checkedInAt->copy()->timezone(AppConfig::timezone());

        if ($member->status !== Status::Active) {
            throw new DomainException(__('app.validation.attendance_active_member'));
        }

        $subscription = $member->currentSubscriptionAt($checkedInAt);

        if ($subscription === null) {
            throw new DomainException(__('app.validation.attendance_current_membership_required'));
        }

        try {
            return Attendance::query()->create([
                'member_id' => $member->getKey(),
                'subscription_id' => $subscription->getKey(),
                'checked_in_by_id' => $recordedBy?->getKey(),
                'checked_in_at' => $checkedInAt,
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = Attendance::onWriteConnection()
                ->where('member_id', $member->getKey())
                ->whereDate('visited_on', $checkedInAt->toDateString())
                ->first();

            if ($existing === null) {
                throw $exception;
            }

            throw new AttendanceAlreadyRecorded($existing->checked_in_at, __('app.validation.attendance_already_recorded_today'));
        }
    }

    /**
     * Record an active staff member's attendance for the business day.
     *
     * @throws DomainException When the staff member is inactive.
     * @throws ValidationException When today's attendance already exists.
     */
    public function checkInStaff(
        User $staff,
        User $recordedBy,
        Carbon $checkedInAt,
    ): StaffAttendance {
        $checkedInAt = $checkedInAt->copy()->timezone(AppConfig::timezone());

        if ($staff->status !== Status::Active) {
            throw new DomainException(__('app.validation.attendance_active_staff'));
        }

        try {
            return StaffAttendance::query()->create([
                'staff_id' => $staff->getKey(),
                'checked_in_by_id' => $recordedBy->getKey(),
                'checked_in_at' => $checkedInAt,
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            $existing = StaffAttendance::onWriteConnection()
                ->where('staff_id', $staff->getKey())
                ->whereDate('visited_on', $checkedInAt->toDateString())
                ->first();

            if ($existing === null) {
                throw $exception;
            }

            throw new AttendanceAlreadyRecorded($existing->checked_in_at, __('app.validation.staff_attendance_already_recorded_today'));
        }
    }

    /**
     * Correct an attendance timestamp while preserving the original recorder and business rules.
     *
     * @throws DomainException When the member has no eligible subscription at the corrected time.
     * @throws AttendanceAlreadyRecorded When another visit already exists on the corrected business date.
     */
    public function correct(
        Attendance $attendance,
        Carbon $checkedInAt,
        User $actor,
        string $reason,
    ): Attendance {
        $timezone = AppConfig::timezone();
        $correctedAt = $checkedInAt->copy()->timezone($timezone);

        return DB::transaction(function () use ($attendance, $correctedAt, $actor, $reason, $timezone): Attendance {
            $locked = Attendance::query()->lockForUpdate()->find($attendance->getKey());

            if ($locked === null) {
                throw new DomainException(__('app.attendance.record_unavailable'));
            }

            $locked->loadMissing('member');
            $member = $locked->member;

            $subscription = $member->currentSubscriptionAt($correctedAt);

            if ($subscription === null) {
                throw new DomainException(__('app.validation.attendance_current_membership_required'));
            }

            $previousAt = $locked->checked_in_at?->copy()->timezone($timezone);
            $previousVisitedOn = $locked->visited_on?->toDateString();

            $locked->subscription_id = $subscription->getKey();
            $locked->checked_in_at = $correctedAt;

            try {
                $locked->save();
            } catch (UniqueConstraintViolationException $exception) {
                $existing = Attendance::onWriteConnection()
                    ->where('member_id', $member->getKey())
                    ->whereDate('visited_on', $correctedAt->toDateString())
                    ->whereKeyNot($locked->getKey())
                    ->first();

                if ($existing === null) {
                    throw $exception;
                }

                throw new AttendanceAlreadyRecorded($existing->checked_in_at, __('app.validation.attendance_already_recorded_today'));
            }

            activity(MemberActivityType::LogName)
                ->performedOn($member)
                ->causedBy($actor)
                ->event(MemberActivityType::AttendanceCorrected->value)
                ->withProperties([
                    'attendance_id' => $locked->getKey(),
                    'old_checked_in_at' => $previousAt?->format('d M Y, h:i A'),
                    'new_checked_in_at' => $correctedAt->format('d M Y, h:i A'),
                    'old_visited_on' => $previousVisitedOn,
                    'new_visited_on' => $locked->visited_on->toDateString(),
                    'reason' => trim($reason),
                ])
                ->log(MemberActivityType::AttendanceCorrected->value);

            return $locked;
        });
    }

    /**
     * Delete an erroneously recorded attendance entry and audit the removal atomically.
     */
    public function delete(
        Attendance $attendance,
        User $actor,
        string $reason,
    ): void {
        $timezone = AppConfig::timezone();

        DB::transaction(function () use ($attendance, $actor, $reason, $timezone): void {
            $locked = Attendance::query()->lockForUpdate()->find($attendance->getKey());

            if ($locked === null) {
                return;
            }

            $locked->loadMissing('member');
            $member = $locked->member;
            $recordedAt = $locked->checked_in_at?->copy()->timezone($timezone);
            $visitedOn = $locked->visited_on?->toDateString();
            $attendanceId = $locked->getKey();

            $locked->delete();

            activity(MemberActivityType::LogName)
                ->performedOn($member)
                ->causedBy($actor)
                ->event(MemberActivityType::AttendanceDeleted->value)
                ->withProperties([
                    'attendance_id' => $attendanceId,
                    'checked_in_at' => $recordedAt?->format('d M Y, h:i A'),
                    'visited_on' => $visitedOn,
                    'reason' => trim($reason),
                ])
                ->log(MemberActivityType::AttendanceDeleted->value);
        });
    }
}
