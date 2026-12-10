<?php

declare(strict_types=1);

namespace Ledger\Domain;

/**
 * Money is an integer amount of minor units (cents) plus an ISO-4217 currency.
 * Floats never touch a balance: 0.1 + 0.2 is not 0.3 in binary floating point,
 * and a betting ledger cannot afford that class of bug.
 */
final readonly class Money
{
    private function __construct(public int $minor, public string $currency)
    {
    }

    public static function of(int $minor, string $currency): self
    {
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw new LedgerException('Currency must be an ISO-4217 code, e.g. EUR.');
        }

        return new self($minor, $currency);
    }

    public static function zero(string $currency): self
    {
        return self::of(0, $currency);
    }

    public function add(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor + $other->minor, $this->currency);
    }

    public function subtract(self $other): self
    {
        $this->assertSameCurrency($other);

        return new self($this->minor - $other->minor, $this->currency);
    }

    public function isNegative(): bool
    {
        return $this->minor < 0;
    }

    public function equals(self $other): bool
    {
        return $this->currency === $other->currency && $this->minor === $other->minor;
    }

    public function format(): string
    {
        $abs = abs($this->minor);

        return sprintf('%s%d.%02d', $this->minor < 0 ? '-' : '', intdiv($abs, 100), $abs % 100);
    }

    private function assertSameCurrency(self $other): void
    {
        if ($this->currency !== $other->currency) {
            throw new LedgerException(sprintf('Currency mismatch: %s vs %s.', $this->currency, $other->currency));
        }
    }
}
