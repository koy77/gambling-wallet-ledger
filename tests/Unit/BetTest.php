<?php

declare(strict_types=1);

use Ledger\Domain\Bet;
use Ledger\Domain\Conflict;
use Ledger\Domain\LedgerException;
use Ledger\Domain\Money;

$makeBet = static function (int $stake = 100, int $odds = 2500): Bet {
    return Bet::place(
        '11111111-1111-4111-8111-111111111111',
        '22222222-2222-4222-8222-222222222222',
        Money::of($stake, 'EUR'),
        $odds,
        'test-key-1',
        str_repeat('a', 64),
        new \DateTimeImmutable('2026-01-01 12:00:00 UTC'),
    );
};

Harness::test('winning payout is stake times odds, rounded down', static function () use ($makeBet): void {
    Harness::same(250, $makeBet(100, 2500)->payoutIfWon()->minor);
    Harness::same(176, $makeBet(101, 1750)->payoutIfWon()->minor);
});

Harness::test('settle moves placed bet to a terminal state once', static function () use ($makeBet): void {
    $bet = $makeBet();
    $at = new \DateTimeImmutable('2026-01-01 12:05:00 UTC');

    Harness::true($bet->settle(Bet::WON, $at), 'first settle must change state');
    Harness::same(Bet::WON, $bet->status());
    Harness::same(250, $bet->payout()->minor);
    Harness::same($at, $bet->settledAt());

    Harness::true(!$bet->settle(Bet::WON, $at), 'replaying the same outcome must be a no-op');
    Harness::same(250, $bet->payout()->minor);
});

Harness::test('settling with the opposite outcome conflicts', static function () use ($makeBet): void {
    $bet = $makeBet();
    $bet->settle(Bet::WON, new \DateTimeImmutable('2026-01-01 12:05:00 UTC'));

    Harness::throws(Conflict::class, static fn () => $bet->settle(Bet::LOST, new \DateTimeImmutable('2026-01-01 12:06:00 UTC')));
});

Harness::test('cancel refunds the stake exactly once', static function () use ($makeBet): void {
    $bet = $makeBet();
    $at = new \DateTimeImmutable('2026-01-01 12:05:00 UTC');

    Harness::true($bet->cancel($at), 'first cancel must change state');
    Harness::same(Bet::CANCELLED, $bet->status());
    Harness::same(100, $bet->payout()->minor);
    Harness::true(!$bet->cancel($at), 'second cancel must be a no-op');
});

Harness::test('a settled bet cannot be cancelled', static function () use ($makeBet): void {
    $bet = $makeBet();
    $bet->settle(Bet::LOST, new \DateTimeImmutable('2026-01-01 12:05:00 UTC'));

    Harness::throws(Conflict::class, static fn () => $bet->cancel(new \DateTimeImmutable('2026-01-01 12:06:00 UTC')));
});

Harness::test('odds and stake are validated', static function () use ($makeBet): void {
    Harness::throws(LedgerException::class, static fn () => $makeBet(0));
    Harness::throws(LedgerException::class, static fn () => $makeBet(100, 999));
    Harness::throws(LedgerException::class, static fn () => $makeBet(100, 100001));
});
