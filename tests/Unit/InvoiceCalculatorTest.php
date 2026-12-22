<?php

use App\Support\Billing\InvoiceCalculator;

it('calculates an invoice summary with rounding and clamping', function (): void {
    $summary = InvoiceCalculator::summary(
        fee: 1000.4,
        taxRatePercent: 10,
        discountAmount: 1500,
        paidAmount: 200,
    );

    expect($summary)->toMatchArray([
        'fee' => 1000.4,
        'admission_fee' => 0.0,
        'tax' => 0.0,
        'discount_amount' => 1000.4,
        'total' => 0.0,
        'paid' => 0.0,
        'due' => 0.0,
    ]);

    $legacySummary = InvoiceCalculator::summary(
        fee: 1000.4,
        taxRatePercent: 10,
        discountAmount: 1500,
        paidAmount: 200,
        calculationVersion: InvoiceCalculator::CALCULATION_VERSION_LEGACY,
    );

    expect($legacySummary)->toMatchArray([
        'fee' => 1000.4,
        'tax' => 100.04,
        'discount_amount' => 1000.4,
        'total' => 100.04,
        'paid' => 100.04,
        'due' => 0.0,
    ]);
});

it('never returns negative totals or dues', function (): void {
    $summary = InvoiceCalculator::summary(
        fee: -100,
        taxRatePercent: -10,
        discountAmount: -50,
        paidAmount: -25,
    );

    expect($summary['fee'])->toBe(0.0);
    expect($summary['tax'])->toBe(0.0);
    expect($summary['total'])->toBe(0.0);
    expect($summary['paid'])->toBe(0.0);
    expect($summary['due'])->toBe(0.0);
});

it('rejects negative totals in ledger reconciliation', function (): void {
    expect(fn () => InvoiceCalculator::ledger(
        totalAmount: -10.0,
        paymentsTotal: 0.0,
        refundsTotal: 0.0,
        currentStatus: 'issued',
        isPastDue: false,
    ))->toThrow(InvalidArgumentException::class);
});

it('reconciles invoice ledger balances and statuses', function (
    float $total,
    float $payments,
    float $refunds,
    ?string $currentStatus,
    bool $isPastDue,
    array $expected,
): void {
    expect(InvoiceCalculator::ledger(
        totalAmount: $total,
        paymentsTotal: $payments,
        refundsTotal: $refunds,
        currentStatus: $currentStatus,
        isPastDue: $isPastDue,
    ))->toBe($expected);
})->with([
    'issued' => [100, 0, 0, 'issued', false, ['paid' => 0.0, 'due' => 100.0, 'status' => 'issued']],
    'zero_total_paid' => [0, 0, 0, 'issued', false, ['paid' => 0.0, 'due' => 0.0, 'status' => 'paid']],
    'zero_total_cancelled' => [0, 0, 0, 'cancelled', false, ['paid' => 0.0, 'due' => 0.0, 'status' => 'cancelled']],
    'partial' => [100, 40, 0, 'issued', false, ['paid' => 40.0, 'due' => 60.0, 'status' => 'partial']],
    'paid' => [100, 100, 0, 'issued', false, ['paid' => 100.0, 'due' => 0.0, 'status' => 'paid']],
    'no floating point residue' => [0.3, 0.1 + 0.2, 0, 'issued', false, ['paid' => 0.3, 'due' => 0.0, 'status' => 'paid']],
    'refunded' => [100, 100, 100, 'paid', false, ['paid' => 0.0, 'due' => 0.0, 'status' => 'refund']],
    'cancelled' => [100, 0, 0, 'cancelled', false, ['paid' => 0.0, 'due' => 0.0, 'status' => 'cancelled']],
    'overdue' => [100, 0, 0, 'issued', true, ['paid' => 0.0, 'due' => 100.0, 'status' => 'overdue']],
]);
