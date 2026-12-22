<?php

namespace App\Support\Billing;

use App\Enums\Status;

/**
 * Keep persisted and displayed invoice calculations consistent.
 *
 * Version 1 (legacy): tax applies to the gross membership fee before discount.
 * Version 2 (current): membership discount applies first, then admission fee is added, then tax applies.
 */
final class InvoiceCalculator
{
    public const CALCULATION_VERSION_LEGACY = 1;

    public const CALCULATION_VERSION_TAX_AFTER_DISCOUNT = 2;

    /**
     * Calculate summary values (fee/admission_fee/tax/discount/total/paid/due) for a single invoice.
     *
     * @return array{
     *   fee: float,
     *   admission_fee: float,
     *   tax: float,
     *   discount_amount: float,
     *   total: float,
     *   paid: float,
     *   due: float,
     * }
     */
    public static function summary(
        float $fee,
        float $taxRatePercent,
        float $discountAmount,
        float $paidAmount,
        int $precision = 2,
        ?float $historicalTax = null,
        float $admissionFee = 0.0,
        int $calculationVersion = self::CALCULATION_VERSION_TAX_AFTER_DISCOUNT,
    ): array {
        $fee = max(round($fee, $precision), 0.0);
        $admissionFee = max(round($admissionFee, $precision), 0.0);
        $taxRatePercent = max($taxRatePercent, 0.0);
        $discountAmount = min(max(round($discountAmount, $precision), 0.0), $fee);

        if ($historicalTax !== null) {
            $tax = $historicalTax;
        } elseif ($calculationVersion === self::CALCULATION_VERSION_LEGACY) {
            $tax = round(($fee * $taxRatePercent) / 100, $precision);
        } else {
            $discountedFee = max(round($fee - $discountAmount, $precision), 0.0);
            $taxableAmount = round($discountedFee + $admissionFee, $precision);
            $tax = round(($taxableAmount * $taxRatePercent) / 100, $precision);
        }

        $subtotal = round($fee + $admissionFee, $precision);
        $total = round(max($subtotal - $discountAmount + $tax, 0.0), $precision);
        $paidAmount = min(max(round($paidAmount, $precision), 0.0), $total);
        $due = round(max($total - $paidAmount, 0.0), $precision);

        return [
            'fee' => (float) $fee,
            'admission_fee' => (float) $admissionFee,
            'tax' => (float) $tax,
            'discount_amount' => (float) $discountAmount,
            'total' => (float) $total,
            'paid' => (float) $paidAmount,
            'due' => (float) $due,
        ];
    }

    /** Calculate a percentage discount on the same rounded fee used for tax. */
    public static function percentageDiscount(float $fee, float $percentage, int $precision): float
    {
        return round(round($fee, $precision) * round($percentage, 2) / 100, $precision);
    }

    /**
     * Reconcile an invoice balance against its payment and refund ledger.
     *
     * @return array{paid: float, due: float, status: string}
     */
    public static function ledger(
        float $totalAmount,
        float $paymentsTotal,
        float $refundsTotal,
        ?string $currentStatus,
        bool $isPastDue,
    ): array {
        if ($totalAmount < 0) {
            throw new \InvalidArgumentException('Invoice total cannot be negative.');
        }

        $totalAmount = max($totalAmount, 0.0);
        $paymentsTotal = max($paymentsTotal, 0.0);
        $refundsTotal = min(max($refundsTotal, 0.0), $paymentsTotal);
        $paidAmount = round(min(max($paymentsTotal - $refundsTotal, 0.0), $totalAmount), Currency::STORAGE_PRECISION);
        $dueAmount = round(max($totalAmount - $paidAmount, 0.0), Currency::STORAGE_PRECISION);
        $status = $currentStatus ?? Status::Issued->value;

        if ($status === Status::Cancelled->value) {
            $dueAmount = 0.0;
        } elseif ($refundsTotal > 0) {
            $status = Status::Refund->value;
            $dueAmount = 0.0;
        } elseif ($totalAmount === 0.0) {
            $paidAmount = 0.0;
            $dueAmount = 0.0;
            $status = Status::Paid->value;
        } elseif ($dueAmount <= 0 && $paidAmount > 0) {
            $status = Status::Paid->value;
            $dueAmount = 0.0;
        } elseif ($paidAmount > 0) {
            $status = Status::Partial->value;
        } else {
            $status = Status::Issued->value;
        }

        if ($dueAmount > 0 && $isPastDue) {
            $status = Status::Overdue->value;
        }

        return [
            'paid' => $paidAmount,
            'due' => $dueAmount,
            'status' => $status,
        ];
    }
}
