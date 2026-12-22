<?php

namespace App\Support\Billing;

use App\Enums\Status;
use App\Helpers\Helpers;
use App\Models\Member;
use App\Models\User;
use App\Support\Data;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Determine admission fee eligibility and validate authorised reductions or waivers.
 */
final class AdmissionFee
{
    private function __construct() {}

    public static function canAdjust(?Authenticatable $user): bool
    {
        return $user instanceof User
            && ($user->hasRole(config('filament-shield.super_admin.name', 'super_admin')) || $user->can('Adjust:AdmissionFee'));
    }

    /**
     * Determine whether a member has no prior qualifying enrolment.
     */
    public static function isMemberEligible(?Member $member): bool
    {
        if (! $member instanceof Member) {
            return false;
        }

        $hasQualifyingEnrolment = $member->subscriptions()
            ->withTrashed()
            ->where(function ($query): void {
                $query->whereHas('invoices', function ($invoiceQuery): void {
                    $invoiceQuery->withTrashed()
                        ->where('status', '!=', Status::Cancelled->value);
                })->orWhere(function ($noInvoiceQuery): void {
                    $noInvoiceQuery->whereNull('deleted_at')
                        ->whereDoesntHave('invoices');
                });
            })
            ->exists();

        return ! $hasQualifyingEnrolment;
    }

    /**
     * Return the applicable configured admission fee for a subscription enrolment.
     */
    public static function applicableForMember(?Member $member, bool $isRenewal = false): float
    {
        if ($isRenewal) {
            return 0.0;
        }

        $configured = Helpers::getAdmissionFee();

        if ($configured <= 0) {
            return 0.0;
        }

        return self::isMemberEligible($member) ? $configured : 0.0;
    }

    /**
     * Validate and resolve the authoritative admission fee and adjustment metadata.
     *
     * @return array{
     *     configured_admission_fee: float,
     *     admission_fee: float,
     *     admission_fee_adjusted_by: int|null,
     *     admission_fee_adjusted_at: Carbon|null,
     *     admission_fee_adjustment_reason: string|null,
     * }
     *
     * @throws AuthorizationException|ValidationException
     */
    public static function resolveForInvoice(
        float $configuredFee,
        mixed $requestedFee,
        ?string $reason,
        ?Authenticatable $actor,
        ?int $precision = null,
    ): array {
        $precision ??= Currency::precision(Helpers::getCurrencyCode());
        $configuredFee = max(round($configuredFee, $precision), 0.0);

        if ($configuredFee <= 0) {
            if ($requestedFee !== null && $requestedFee !== '' && Data::float($requestedFee) > 0) {
                throw ValidationException::withMessages([
                    'admission_fee' => __('app.validation.admission_fee_exceeds_configured'),
                ]);
            }

            return [
                'configured_admission_fee' => 0.0,
                'admission_fee' => 0.0,
                'admission_fee_adjusted_by' => null,
                'admission_fee_adjusted_at' => null,
                'admission_fee_adjustment_reason' => null,
            ];
        }

        if ($requestedFee === null || $requestedFee === '') {
            return [
                'configured_admission_fee' => $configuredFee,
                'admission_fee' => $configuredFee,
                'admission_fee_adjusted_by' => null,
                'admission_fee_adjusted_at' => null,
                'admission_fee_adjustment_reason' => null,
            ];
        }

        $applied = round(Data::float($requestedFee), $precision);

        if ($applied < 0) {
            throw ValidationException::withMessages([
                'admission_fee' => __('app.validation.admission_fee_non_negative'),
            ]);
        }

        if ($applied > $configuredFee) {
            throw ValidationException::withMessages([
                'admission_fee' => __('app.validation.admission_fee_exceeds_configured'),
            ]);
        }

        if ($applied < $configuredFee) {
            if (! self::canAdjust($actor)) {
                throw new AuthorizationException(__('app.validation.admission_fee_unauthorized'));
            }

            $trimmedReason = trim((string) $reason);

            if ($trimmedReason === '') {
                throw ValidationException::withMessages([
                    'admission_fee_adjustment_reason' => __('app.validation.admission_fee_reason_required'),
                ]);
            }

            return [
                'configured_admission_fee' => $configuredFee,
                'admission_fee' => $applied,
                'admission_fee_adjusted_by' => is_numeric($actor?->getAuthIdentifier()) ? (int) $actor->getAuthIdentifier() : null,
                'admission_fee_adjusted_at' => now(),
                'admission_fee_adjustment_reason' => $trimmedReason,
            ];
        }

        return [
            'configured_admission_fee' => $configuredFee,
            'admission_fee' => $configuredFee,
            'admission_fee_adjusted_by' => null,
            'admission_fee_adjusted_at' => null,
            'admission_fee_adjustment_reason' => null,
        ];
    }
}
