<?php

declare(strict_types=1);

use Ledger\Application\Reconciler;
use Ledger\Domain\Conflict;
use Ledger\Domain\InsufficientFunds;

$service = TestDb::service();
$pdo = TestDb::pdo();
$newWallet = static function (int $deposit = 1000) use ($service): \Ledger\Domain\Wallet {
    $wallet = $service->createWallet('test-' . bin2hex(random_bytes(6)), 'EUR');
    if ($deposit > 0) {
        [$wallet] = $service->deposit($wallet->id, $deposit, 'seed');
    }

    return $wallet;
};
$ledgerCount = static function (string $walletId) use ($pdo): int {
    $stmt = $pdo->prepare('SELECT COUNT(*) FROM ledger_entries WHERE wallet_id = :id');
    $stmt->execute(['id' => $walletId]);

    return (int) $stmt->fetchColumn();
};

Harness::test('deposit credits the wallet with a balanced pair of legs', static function () use ($newWallet, $ledgerCount): void {
    $wallet = $newWallet(2500);

    Harness::same(2500, $wallet->balance()->minor);
    Harness::same(2, $ledgerCount($wallet->id));
});

Harness::test('placing a bet debits exactly the stake', static function () use ($service, $newWallet, $ledgerCount): void {
    $wallet = $newWallet(1000);
    [$bet, $replayed] = $service->placeBet($wallet->id, 100, 2500, 'flow-bet-1');

    Harness::same(false, $replayed);
    Harness::same(900, $service->getWallet($wallet->id)->balance()->minor);
    Harness::same(4, $ledgerCount($wallet->id));
    Harness::same('placed', $bet->status());
});

Harness::test('insufficient funds leaves no trace', static function () use ($service, $newWallet, $pdo): void {
    $wallet = $newWallet(50);
    $before = (int) $pdo->query('SELECT COUNT(*) FROM bets')->fetchColumn();

    Harness::throws(InsufficientFunds::class, static fn () => $service->placeBet($wallet->id, 100, 2000, 'flow-bet-2'));

    Harness::same(50, $service->getWallet($wallet->id)->balance()->minor);
    Harness::same($before, (int) $pdo->query('SELECT COUNT(*) FROM bets')->fetchColumn());
});

Harness::test('the same idempotency key returns the same bet without a second debit', static function () use ($service, $newWallet): void {
    $wallet = $newWallet(1000);
    [$first] = $service->placeBet($wallet->id, 100, 2500, 'flow-bet-3');
    [$second, $replayed] = $service->placeBet($wallet->id, 100, 2500, 'flow-bet-3');

    Harness::same($first->id, $second->id);
    Harness::true($replayed, 'second call must be flagged as a replay');
    Harness::same(900, $service->getWallet($wallet->id)->balance()->minor);
});

Harness::test('reusing a key with a different payload conflicts', static function () use ($service, $newWallet): void {
    $wallet = $newWallet(1000);
    $service->placeBet($wallet->id, 100, 2500, 'flow-bet-4');

    Harness::throws(Conflict::class, static fn () => $service->placeBet($wallet->id, 200, 2500, 'flow-bet-4'));
});

Harness::test('a win pays out once and only once', static function () use ($service, $newWallet): void {
    $wallet = $newWallet(1000);
    [$bet] = $service->placeBet($wallet->id, 100, 2500, 'flow-bet-5');

    [$settled, $replayed] = $service->settleBet($bet->id, 'won');
    Harness::same(false, $replayed);
    Harness::same('won', $settled->status());
    Harness::same(250, $settled->payout()->minor);
    Harness::same(1150, $service->getWallet($wallet->id)->balance()->minor);

    [$again, $replayedAgain] = $service->settleBet($bet->id, 'won');
    Harness::true($replayedAgain, 'settle replay must be flagged');
    Harness::same(1150, $service->getWallet($wallet->id)->balance()->minor);
    Harness::same($settled->payout()->minor, $again->payout()->minor);
});

Harness::test('a settled bet cannot be settled with another outcome', static function () use ($service, $newWallet): void {
    $wallet = $newWallet(1000);
    [$bet] = $service->placeBet($wallet->id, 100, 2500, 'flow-bet-6');
    $service->settleBet($bet->id, 'lost');

    Harness::throws(Conflict::class, static fn () => $service->settleBet($bet->id, 'won'));
});

Harness::test('a loss moves no money on settlement', static function () use ($service, $newWallet, $ledgerCount): void {
    $wallet = $newWallet(1000);
    [$bet] = $service->placeBet($wallet->id, 100, 2500, 'flow-bet-7');
    $before = $ledgerCount($wallet->id);

    $service->settleBet($bet->id, 'lost');

    Harness::same(900, $service->getWallet($wallet->id)->balance()->minor);
    Harness::same($before, $ledgerCount($wallet->id));
});

Harness::test('cancel refunds the stake once', static function () use ($service, $newWallet): void {
    $wallet = $newWallet(1000);
    [$bet] = $service->placeBet($wallet->id, 100, 2500, 'flow-bet-8');

    [$cancelled, $replayed] = $service->cancelBet($bet->id);
    Harness::same(false, $replayed);
    Harness::same('cancelled', $cancelled->status());
    Harness::same(1000, $service->getWallet($wallet->id)->balance()->minor);

    [$again, $replayedAgain] = $service->cancelBet($bet->id);
    Harness::true($replayedAgain, 'cancel replay must be flagged');
    Harness::same(1000, $service->getWallet($wallet->id)->balance()->minor);
    Harness::same(100, $again->payout()->minor);
});

Harness::test('the database rejects an unbalanced ledger transaction', static function () use ($pdo, $newWallet): void {
    $wallet = $newWallet(100);
    $pdo->beginTransaction();

    try {
        $pdo->prepare(
            "INSERT INTO ledger_entries (txn_id, wallet_id, account, direction, amount_minor, reason, created_at)
             VALUES ('33333333-3333-4333-8333-333333333333', :wallet, 'player', 'D', 100, 'deposit', now())"
        )->execute(['wallet' => $wallet->id]);
        $pdo->commit();
    } catch (\PDOException $e) {
        Harness::true(str_contains($e->getMessage(), 'unbalanced ledger transaction'), 'trigger must name the problem');

        try {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
        } catch (\PDOException) {
            // PostgreSQL already rolled the failed transaction back.
        }

        return;
    }

    throw new \RuntimeException('the deferred trigger did not fire');
});

Harness::test('the database rejects a negative balance', static function () use ($pdo, $newWallet): void {
    $wallet = $newWallet(100);

    Harness::throws(\PDOException::class, static function () use ($pdo, $wallet): void {
        $pdo->prepare('UPDATE wallets SET balance_minor = -1 WHERE id = :id')->execute(['id' => $wallet->id]);
    });
});

Harness::test('reconcile reports a healthy ledger', static function () use ($pdo): void {
    $report = (new Reconciler($pdo))->report();

    Harness::true(Reconciler::isHealthy($report), 'reconcile must be clean: ' . json_encode($report, JSON_UNESCAPED_SLASHES));
});
