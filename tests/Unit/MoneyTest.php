<?php

declare(strict_types=1);

use Ledger\Domain\LedgerException;
use Ledger\Domain\Money;

Harness::test('money adds and subtracts in minor units', static function (): void {
    $a = Money::of(1050, 'EUR');
    $b = Money::of(325, 'EUR');

    Harness::same(1375, $a->add($b)->minor);
    Harness::same(725, $a->subtract($b)->minor);
    Harness::same('10.50', $a->format());
});

Harness::test('money refuses mixed currencies', static function (): void {
    Harness::throws(LedgerException::class, static fn () => Money::of(100, 'EUR')->add(Money::of(100, 'USD')));
});

Harness::test('money never uses floats', static function (): void {
    $sum = Money::of(10, 'EUR');
    for ($i = 0; $i < 9; $i++) {
        $sum = $sum->add(Money::of(10, 'EUR'));
    }

    Harness::same(100, $sum->minor);
    Harness::same('1.00', $sum->format());
});

Harness::test('negative amounts format with a sign', static function (): void {
    Harness::same('-0.05', Money::of(-5, 'EUR')->format());
});

Harness::test('currency must be ISO-4217 shaped', static function (): void {
    Harness::throws(LedgerException::class, static fn () => Money::of(100, 'eur'));
});
