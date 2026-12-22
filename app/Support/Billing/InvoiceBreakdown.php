<?php

namespace App\Support\Billing;

use App\Enums\Status;
use App\Helpers\Helpers;
use App\Models\Invoice;

/**
 * Shared read-only financial breakdown presenter for forms, infolists, PDFs, and emails.
 */
final class InvoiceBreakdown
{
    public function __construct(
        public readonly float $membershipFee,
        public readonly float $admissionFee,
        public readonly float $subtotal,
        public readonly float $discountAmount,
        public readonly ?float $discountRate,
        public readonly float $taxableAmount,
        public readonly ?float $taxRate,
        public readonly float $taxAmount,
        public readonly float $totalAmount,
        public readonly float $paidAmount,
        public readonly float $dueAmount,
        public readonly string $currency,
        public readonly int $precision,
        public readonly int $calculationVersion,
        public readonly ?string $status,
    ) {}

    public static function fromInvoice(Invoice $invoice): self
    {
        $precision = $invoice->moneyPrecision();
        $currency = $invoice->currencyCode();
        $fee = max(round((float) ($invoice->subscription_fee ?? 0), $precision), 0.0);
        $admission = max(round((float) ($invoice->admission_fee ?? 0), $precision), 0.0);
        $discountAmount = max(round((float) ($invoice->discount_amount ?? 0), $precision), 0.0);
        $discountRate = $invoice->discount !== null && (float) $invoice->discount > 0
            ? (float) $invoice->discount
            : null;
        $taxRate = $invoice->tax_rate !== null ? (float) $invoice->tax_rate : null;
        $taxAmount = max(round((float) ($invoice->tax ?? 0), $precision), 0.0);
        $totalAmount = max(round((float) ($invoice->total_amount ?? 0), $precision), 0.0);
        $paidAmount = max(round((float) ($invoice->paid_amount ?? 0), $precision), 0.0);
        $dueAmount = max(round((float) ($invoice->due_amount ?? 0), $precision), 0.0);
        $version = $invoice->calculationVersion();
        $subtotal = round($fee + $admission, $precision);
        $taxableAmount = $version === InvoiceCalculator::CALCULATION_VERSION_LEGACY
            ? $fee
            : round(max($fee - $discountAmount, 0.0) + $admission, $precision);

        return new self(
            membershipFee: $fee,
            admissionFee: $admission,
            subtotal: $subtotal,
            discountAmount: $discountAmount,
            discountRate: $discountRate,
            taxableAmount: $taxableAmount,
            taxRate: $taxRate,
            taxAmount: $taxAmount,
            totalAmount: $totalAmount,
            paidAmount: $paidAmount,
            dueAmount: $dueAmount,
            currency: $currency,
            precision: $precision,
            calculationVersion: $version,
            status: $invoice->status?->value ?? (is_string($invoice->status) ? $invoice->status : null),
        );
    }

    public static function fromPreview(
        float $membershipFee,
        float $admissionFee,
        float $discountAmount,
        ?float $discountRate,
        ?float $taxRate,
        float $taxAmount,
        float $totalAmount,
        float $paidAmount,
        float $dueAmount,
        ?string $currency = null,
        int $calculationVersion = InvoiceCalculator::CALCULATION_VERSION_TAX_AFTER_DISCOUNT,
        ?string $status = null,
    ): self {
        $currency ??= Helpers::getCurrencyCode();
        $precision = Currency::precision($currency);
        $fee = max(round($membershipFee, $precision), 0.0);
        $admission = max(round($admissionFee, $precision), 0.0);
        $discount = max(round($discountAmount, $precision), 0.0);
        $subtotal = round($fee + $admission, $precision);
        $taxable = $calculationVersion === InvoiceCalculator::CALCULATION_VERSION_LEGACY
            ? $fee
            : round(max($fee - $discount, 0.0) + $admission, $precision);

        return new self(
            membershipFee: $fee,
            admissionFee: $admission,
            subtotal: $subtotal,
            discountAmount: $discount,
            discountRate: ($discountRate !== null && $discountRate > 0) ? $discountRate : null,
            taxableAmount: $taxable,
            taxRate: $taxRate,
            taxAmount: max(round($taxAmount, $precision), 0.0),
            totalAmount: max(round($totalAmount, $precision), 0.0),
            paidAmount: max(round($paidAmount, $precision), 0.0),
            dueAmount: max(round($dueAmount, $precision), 0.0),
            currency: $currency,
            precision: $precision,
            calculationVersion: $calculationVersion,
            status: $status,
        );
    }

    public function showAdmissionFee(): bool
    {
        return $this->admissionFee > 0;
    }

    public function showSubtotal(): bool
    {
        return $this->admissionFee > 0;
    }

    public function showDiscount(): bool
    {
        return $this->discountAmount > 0;
    }

    public function showTax(): bool
    {
        if ($this->taxAmount > 0) {
            return true;
        }

        return $this->taxRate !== null && $this->taxRate > 0 && $this->taxableAmount > 0;
    }

    public function showTaxableAmount(): bool
    {
        return $this->calculationVersion !== InvoiceCalculator::CALCULATION_VERSION_LEGACY
            && $this->showTax()
            && ($this->showDiscount() || $this->showAdmissionFee());
    }

    public function isComplimentary(): bool
    {
        return $this->totalAmount <= 0
            && $this->paidAmount <= 0
            && ! in_array($this->status, [Status::Cancelled->value, Status::Refund->value], true);
    }

    public function showPaidAmount(): bool
    {
        return $this->paidAmount > 0 || ! $this->isComplimentary();
    }

    public function discountLabel(): string
    {
        if ($this->discountRate !== null && $this->discountRate > 0) {
            $rate = rtrim(rtrim(number_format($this->discountRate, 2, '.', ''), '0'), '.');

            return __('app.fields.membership_discount_with_rate', ['rate' => $rate]);
        }

        return __('app.fields.membership_discount');
    }

    public function taxLabel(): string
    {
        if ($this->taxRate === null) {
            return __('app.fields.tax');
        }

        if ($this->calculationVersion === InvoiceCalculator::CALCULATION_VERSION_LEGACY && $this->showDiscount()) {
            $rate = rtrim(rtrim(number_format($this->taxRate, 6, '.', ''), '0'), '.');

            return __('app.fields.tax_with_rate_on_basis', [
                'rate' => $rate,
                'basis' => $this->format($this->membershipFee),
            ]);
        }

        return TaxRate::label($this->taxRate);
    }

    public function format(float $amount): string
    {
        return Currency::format($amount, $this->currency);
    }
}
