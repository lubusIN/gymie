<?php

namespace App\Support\Payments;

use InvalidArgumentException;
use Stringable;

final readonly class Money implements Stringable
{
    /** @var array<string, int> */
    private const array CURRENCY_EXPONENTS = [
        'BHD' => 3,
        'BIF' => 0,
        'CLP' => 0,
        'DJF' => 0,
        'GNF' => 0,
        'IQD' => 3,
        'JOD' => 3,
        'JPY' => 0,
        'KMF' => 0,
        'KRW' => 0,
        'KWD' => 3,
        'LYD' => 3,
        'MGA' => 0,
        'OMR' => 3,
        'PYG' => 0,
        'RWF' => 0,
        'TND' => 3,
        'VND' => 0,
        'VUV' => 0,
        'XAF' => 0,
        'XOF' => 0,
        'XPF' => 0,
    ];

    private function __construct(
        public int $minorAmount,
        public string $currency,
    ) {}

    public static function fromMinor(int $minorAmount, string $currency): self
    {
        return new self($minorAmount, self::normalizeCurrency($currency));
    }

    public static function fromDecimal(int|string $amount, string $currency): self
    {
        $currency = self::normalizeCurrency($currency);
        $value = trim((string) $amount);

        if (! preg_match('/^(?<sign>-?)(?<whole>\d+)(?:\.(?<fraction>\d+))?$/', $value, $matches)) {
            throw new InvalidArgumentException('The money amount must be a decimal number.');
        }

        $exponent = self::exponent($currency);
        $fraction = rtrim((string) ($matches['fraction'] ?? ''), '0');

        if (strlen($fraction) > $exponent) {
            throw new InvalidArgumentException("The amount has unsupported precision for {$currency}.");
        }

        $factor = 10 ** $exponent;
        $fractionMinor = $fraction === '' ? 0 : (int) str_pad($fraction, $exponent, '0');
        $minorAmount = ((int) $matches['whole'] * $factor) + $fractionMinor;

        if (($matches['sign'] ?? '') === '-') {
            $minorAmount *= -1;
        }

        return new self($minorAmount, $currency);
    }

    public function toDecimal(): string
    {
        $exponent = self::exponent($this->currency);

        if ($exponent === 0) {
            return (string) $this->minorAmount;
        }

        $factor = 10 ** $exponent;
        $absoluteAmount = abs($this->minorAmount);
        $whole = intdiv($absoluteAmount, $factor);
        $fraction = str_pad((string) ($absoluteAmount % $factor), $exponent, '0', STR_PAD_LEFT);
        $sign = $this->minorAmount < 0 ? '-' : '';

        return "{$sign}{$whole}.{$fraction}";
    }

    public function add(self $money): self
    {
        $this->ensureSameCurrency($money);

        return new self($this->minorAmount + $money->minorAmount, $this->currency);
    }

    public function subtract(self $money): self
    {
        $this->ensureSameCurrency($money);

        return new self($this->minorAmount - $money->minorAmount, $this->currency);
    }

    public function __toString(): string
    {
        return $this->toDecimal();
    }

    private static function exponent(string $currency): int
    {
        return self::CURRENCY_EXPONENTS[$currency] ?? 2;
    }

    private static function normalizeCurrency(string $currency): string
    {
        $currency = strtoupper(trim($currency));

        if (! preg_match('/^[A-Z]{3}$/', $currency)) {
            throw new InvalidArgumentException('The currency must be a three-letter ISO code.');
        }

        return $currency;
    }

    private function ensureSameCurrency(self $money): void
    {
        if ($this->currency !== $money->currency) {
            throw new InvalidArgumentException('Money values must use the same currency.');
        }
    }
}
