<?php

declare(strict_types=1);

use Ledger\Domain\InsufficientFunds;

$service = TestDb::service();

Harness::test('a bankroll funds exactly as many stakes as it can afford', static function () use ($service): void {
    $wallet = $service->createWallet('boundary-' . bin2hex(random_bytes(6)), 'EUR');
    [$wallet] = $service->deposit($wallet->id, 1000, 'seed');

    for ($i = 0; $i < 10; $i++) {
        $service->placeBet($wallet->id, 100, 2000, 'boundary-' . $i);
    }

    Harness::same(0, $service->getWallet($wallet->id)->balance()->minor);

    Harness::throws(InsufficientFunds::class, static fn () => $service->placeBet($wallet->id, 100, 2000, 'boundary-10'));
    Harness::same(0, $service->getWallet($wallet->id)->balance()->minor);
});
