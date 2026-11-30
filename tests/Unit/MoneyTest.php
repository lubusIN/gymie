<?php

use App\Support\Payments\Money;

it('converts decimal amounts to exact minor units', function (string $amount, string $currency, int $minorAmount): void {
    $money = Money::fromDecimal($amount, $currency);

    expect($money->minorAmount)->toBe($minorAmount)
        ->and($money->currency)->toBe(strtoupper($currency));
})->with([
    'Indian rupees' => ['199.99', 'inr', 19999],
    'US dollars' => ['0.10', 'USD', 10],
    'zero-decimal yen' => ['1200', 'JPY', 1200],
    'three-decimal dinar' => ['1.234', 'KWD', 1234],
    'negative adjustment' => ['-10.50', 'INR', -1050],
]);

it('renders minor units without using floating point arithmetic', function (): void {
    expect(Money::fromMinor(19999, 'INR')->toDecimal())->toBe('199.99')
        ->and(Money::fromMinor(-1050, 'INR')->toDecimal())->toBe('-10.50')
        ->and(Money::fromMinor(1200, 'JPY')->toDecimal())->toBe('1200');
});

it('rejects precision unsupported by the currency', function (): void {
    expect(fn (): Money => Money::fromDecimal('10.001', 'INR'))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects arithmetic across currencies', function (): void {
    $rupees = Money::fromMinor(100, 'INR');
    $dollars = Money::fromMinor(100, 'USD');

    expect(fn (): Money => $rupees->add($dollars))
        ->toThrow(InvalidArgumentException::class);
});
