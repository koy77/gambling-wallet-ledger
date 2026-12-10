<?php

declare(strict_types=1);

namespace Ledger\Application;

use Ledger\Domain\Bet;
use Ledger\Domain\Conflict;
use Ledger\Domain\LedgerException;
use Ledger\Domain\Money;
use Ledger\Domain\NotFound;
use Ledger\Domain\Wallet;
use Ledger\Support\Clock;
use Ledger\Support\Uuid;

/**
 * The money core. Every operation that moves money is one database transaction:
 *
 *   lock wallet -> validate/decide -> update balance -> append ledger legs -> commit
 *
 * Lock order is always wallet first, bet second (the bet's wallet_id is
 * immutable), so concurrent settles of different bets of the same wallet
 * queue up instead of deadlocking.
 */
final class LedgerService
{
    public function __construct(
        private readonly \PDO $pdo,
        private readonly Clock $clock,
    ) {
    }

    public function createWallet(string $playerId, string $currency): Wallet
    {
        $currency = strtoupper($currency);
        $now = $this->clock->now();
        $wallet = new Wallet(Uuid::v4(), $playerId, $currency, Money::zero($currency), $now, $now);

        try {
            $this->pdo->prepare(
                'INSERT INTO wallets (id, player_id, currency, balance_minor, created_at, updated_at)
                 VALUES (:id, :player_id, :currency, :balance, :created_at, :updated_at)'
            )->execute([
                'id' => $wallet->id,
                'player_id' => $wallet->playerId,
                'currency' => $wallet->currency,
                'balance' => $wallet->balance()->minor,
                'created_at' => $this->ts($now),
                'updated_at' => $this->ts($now),
            ]);
        } catch (\PDOException $e) {
            if ($this->isUniqueViolation($e)) {
                throw new Conflict('This player already has a wallet.');
            }

            throw $e;
        }

        return $wallet;
    }

    public function getWallet(string $walletId): Wallet
    {
        $stmt = $this->pdo->prepare('SELECT * FROM wallets WHERE id = :id');
        $stmt->execute(['id' => $walletId]);
        $row = $stmt->fetch();

        if ($row === false) {
            throw new NotFound('Wallet not found.');
        }

        return $this->hydrateWallet($row);
    }

    /**
     * Funding path used by the demo and the console seeder. Real platforms put
     * a payment provider in front of this; the ledger contract stays the same.
     *
     * @return array{0: Wallet, 1: bool} wallet and "was a replay" flag
     */
    public function deposit(string $walletId, int $amountMinor, string $idempotencyKey): array
    {
        if ($amountMinor <= 0) {
            throw new LedgerException('Deposit amount must be positive.');
        }

        return $this->transactional(function () use ($walletId, $amountMinor, $idempotencyKey): array {
            $wallet = $this->lockWallet($walletId);
            $hash = $this->requestHash([$amountMinor, $wallet->currency]);
            $existing = $this->findDeposit($walletId, $idempotencyKey);

            if ($existing !== null) {
                if (!hash_equals($existing, $hash)) {
                    throw new Conflict('Idempotency key reused with a different payload.');
                }

                return [$wallet, true];
            }

            $now = $this->clock->now();
            $money = Money::of($amountMinor, $wallet->currency);
            $wallet->credit($money, $now);

            $this->pdo->prepare(
                'INSERT INTO deposits (id, wallet_id, amount_minor, idempotency_key, request_hash, created_at)
                 VALUES (:id, :wallet_id, :amount, :key, :hash, :created_at)'
            )->execute([
                'id' => Uuid::v4(),
                'wallet_id' => $walletId,
                'amount' => $amountMinor,
                'key' => $idempotencyKey,
                'hash' => $hash,
                'created_at' => $this->ts($now),
            ]);

            $this->updateWallet($wallet);
            $this->post($walletId, $now, [
                ['house', 'D', $amountMinor],
                ['player', 'C', $amountMinor],
            ], 'deposit');

            return [$wallet, false];
        });
    }

    /**
     * @return array{0: Bet, 1: bool} bet and "was a replay" flag
     */
    public function placeBet(string $walletId, int $stakeMinor, int $oddsMilli, string $idempotencyKey): array
    {
        if ($stakeMinor <= 0) {
            throw new LedgerException('Stake must be positive.');
        }

        return $this->transactional(function () use ($walletId, $stakeMinor, $oddsMilli, $idempotencyKey): array {
            $wallet = $this->lockWallet($walletId);
            $hash = $this->requestHash([$stakeMinor, $oddsMilli, $wallet->currency]);
            $existing = $this->findBetByKey($walletId, $idempotencyKey);

            if ($existing !== null) {
                if (!hash_equals($existing->requestHash, $hash)) {
                    throw new Conflict('Idempotency key reused with a different payload.');
                }

                return [$existing, true];
            }

            $now = $this->clock->now();
            $stake = Money::of($stakeMinor, $wallet->currency);
            $bet = Bet::place(Uuid::v4(), $walletId, $stake, $oddsMilli, $idempotencyKey, $hash, $now);

            $wallet->debit($stake, $now);
            $this->insertBet($bet);
            $this->updateWallet($wallet);
            $this->post($walletId, $now, [
                ['player', 'D', $stakeMinor],
                ['house', 'C', $stakeMinor],
            ], 'bet_placed', $bet->id);

            return [$bet, false];
        });
    }

    /**
     * @return array{0: Bet, 1: bool} bet and "was a replay" flag
     */
    public function settleBet(string $betId, string $outcome): array
    {
        if (!in_array($outcome, [Bet::WON, Bet::LOST], true)) {
            throw new LedgerException('Outcome must be "won" or "lost".');
        }

        return $this->transactional(function () use ($betId, $outcome): array {
            $reference = $this->getBet($betId);
            $wallet = $this->lockWallet($reference->walletId);
            $bet = $this->lockBet($betId);

            $now = $this->clock->now();
            if (!$bet->settle($outcome, $now)) {
                return [$bet, true];
            }

            $this->updateBet($bet);

            if ($bet->payout()->minor > 0) {
                $wallet->credit($bet->payout(), $now);
                $this->updateWallet($wallet);
                $this->post($bet->walletId, $now, [
                    ['house', 'D', $bet->payout()->minor],
                    ['player', 'C', $bet->payout()->minor],
                ], 'bet_won', $bet->id);
            }

            return [$bet, false];
        });
    }

    /**
     * @return array{0: Bet, 1: bool} bet and "was a replay" flag
     */
    public function cancelBet(string $betId): array
    {
        return $this->transactional(function () use ($betId): array {
            $reference = $this->getBet($betId);
            $wallet = $this->lockWallet($reference->walletId);
            $bet = $this->lockBet($betId);

            $now = $this->clock->now();
            if (!$bet->cancel($now)) {
                return [$bet, true];
            }

            $this->updateBet($bet);
            $wallet->credit($bet->payout(), $now);
            $this->updateWallet($wallet);
            $this->post($bet->walletId, $now, [
                ['house', 'D', $bet->stake->minor],
                ['player', 'C', $bet->stake->minor],
            ], 'bet_cancelled', $bet->id);

            return [$bet, false];
        });
    }

    public function getBet(string $betId): Bet
    {
        $stmt = $this->pdo->prepare(
            'SELECT b.*, w.currency AS wallet_currency
               FROM bets b JOIN wallets w ON w.id = b.wallet_id
              WHERE b.id = :id'
        );
        $stmt->execute(['id' => $betId]);
        $row = $stmt->fetch();

        if ($row === false) {
            throw new NotFound('Bet not found.');
        }

        return $this->hydrateBet($row);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function ledger(string $walletId, int $limit = 50): array
    {
        $this->getWallet($walletId);
        $limit = max(1, min($limit, 500));

        $stmt = $this->pdo->prepare(
            'SELECT id, txn_id, account, direction, amount_minor, reason, bet_id, created_at
               FROM ledger_entries
              WHERE wallet_id = :wallet_id
              ORDER BY id DESC
              LIMIT :limit'
        );
        $stmt->bindValue('wallet_id', $walletId);
        $stmt->bindValue('limit', $limit, \PDO::PARAM_INT);
        $stmt->execute();

        return array_map(static fn (array $row): array => [
            'entry_id' => (int) $row['id'],
            'txn_id' => $row['txn_id'],
            'account' => $row['account'],
            'direction' => $row['direction'],
            'amount_minor' => (int) $row['amount_minor'],
            'reason' => $row['reason'],
            'bet_id' => $row['bet_id'],
            'created_at' => $row['created_at'],
        ], $stmt->fetchAll());
    }

    private function transactional(callable $operation): mixed
    {
        $this->pdo->beginTransaction();

        try {
            $result = $operation();
            $this->pdo->commit();

            return $result;
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $e;
        }
    }

    private function lockWallet(string $walletId): Wallet
    {
        $stmt = $this->pdo->prepare('SELECT * FROM wallets WHERE id = :id FOR UPDATE');
        $stmt->execute(['id' => $walletId]);
        $row = $stmt->fetch();

        if ($row === false) {
            throw new NotFound('Wallet not found.');
        }

        return $this->hydrateWallet($row);
    }

    private function lockBet(string $betId): Bet
    {
        $stmt = $this->pdo->prepare(
            'SELECT b.*, w.currency AS wallet_currency
               FROM bets b JOIN wallets w ON w.id = b.wallet_id
              WHERE b.id = :id
                FOR UPDATE OF b'
        );
        $stmt->execute(['id' => $betId]);
        $row = $stmt->fetch();

        if ($row === false) {
            throw new NotFound('Bet not found.');
        }

        return $this->hydrateBet($row);
    }

    private function findBetByKey(string $walletId, string $key): ?Bet
    {
        $stmt = $this->pdo->prepare(
            'SELECT b.*, w.currency AS wallet_currency
               FROM bets b JOIN wallets w ON w.id = b.wallet_id
              WHERE b.wallet_id = :wallet_id AND b.idempotency_key = :key'
        );
        $stmt->execute(['wallet_id' => $walletId, 'key' => $key]);
        $row = $stmt->fetch();

        return $row === false ? null : $this->hydrateBet($row);
    }

    private function findDeposit(string $walletId, string $key): ?string
    {
        $stmt = $this->pdo->prepare('SELECT request_hash FROM deposits WHERE wallet_id = :wallet_id AND idempotency_key = :key');
        $stmt->execute(['wallet_id' => $walletId, 'key' => $key]);
        $row = $stmt->fetch();

        return $row === false ? null : (string) $row['request_hash'];
    }

    private function insertBet(Bet $bet): void
    {
        $this->pdo->prepare(
            'INSERT INTO bets (id, wallet_id, stake_minor, odds_milli, status, payout_minor,
                               idempotency_key, request_hash, created_at, settled_at)
             VALUES (:id, :wallet_id, :stake, :odds, :status, :payout, :key, :hash, :created_at, :settled_at)'
        )->execute([
            'id' => $bet->id,
            'wallet_id' => $bet->walletId,
            'stake' => $bet->stake->minor,
            'odds' => $bet->oddsMilli,
            'status' => $bet->status(),
            'payout' => $bet->payout()->minor,
            'key' => $bet->idempotencyKey,
            'hash' => $bet->requestHash,
            'created_at' => $this->ts($bet->createdAt),
            'settled_at' => $bet->settledAt() !== null ? $this->ts($bet->settledAt()) : null,
        ]);
    }

    private function updateBet(Bet $bet): void
    {
        $this->pdo->prepare(
            'UPDATE bets SET status = :status, payout_minor = :payout, settled_at = :settled_at WHERE id = :id'
        )->execute([
            'status' => $bet->status(),
            'payout' => $bet->payout()->minor,
            'settled_at' => $bet->settledAt() !== null ? $this->ts($bet->settledAt()) : null,
            'id' => $bet->id,
        ]);
    }

    private function updateWallet(Wallet $wallet): void
    {
        $this->pdo->prepare(
            'UPDATE wallets SET balance_minor = :balance, updated_at = :updated_at WHERE id = :id'
        )->execute([
            'balance' => $wallet->balance()->minor,
            'updated_at' => $this->ts($wallet->updatedAt),
            'id' => $wallet->id,
        ]);
    }

    /**
     * Every money movement is posted twice, as debit and credit, under one txn_id.
     * A deferred constraint trigger checks at COMMIT that the legs balance.
     *
     * @param list<array{0: string, 1: string, 2: int}> $legs [account, direction, amount]
     */
    private function post(string $walletId, \DateTimeImmutable $at, array $legs, string $reason, ?string $betId = null): void
    {
        $txnId = Uuid::v4();
        $stmt = $this->pdo->prepare(
            'INSERT INTO ledger_entries (txn_id, wallet_id, account, direction, amount_minor, reason, bet_id, created_at)
             VALUES (:txn_id, :wallet_id, :account, :direction, :amount, :reason, :bet_id, :created_at)'
        );

        foreach ($legs as [$account, $direction, $amount]) {
            $stmt->execute([
                'txn_id' => $txnId,
                'wallet_id' => $walletId,
                'account' => $account,
                'direction' => $direction,
                'amount' => $amount,
                'reason' => $reason,
                'bet_id' => $betId,
                'created_at' => $this->ts($at),
            ]);
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateWallet(array $row): Wallet
    {
        return new Wallet(
            (string) $row['id'],
            (string) $row['player_id'],
            (string) $row['currency'],
            Money::of((int) $row['balance_minor'], (string) $row['currency']),
            new \DateTimeImmutable((string) $row['created_at']),
            new \DateTimeImmutable((string) $row['updated_at']),
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateBet(array $row): Bet
    {
        $currency = $this->currencyOf($row);

        return new Bet(
            (string) $row['id'],
            (string) $row['wallet_id'],
            Money::of((int) $row['stake_minor'], $currency),
            (int) $row['odds_milli'],
            (string) $row['idempotency_key'],
            (string) $row['request_hash'],
            new \DateTimeImmutable((string) $row['created_at']),
            (string) $row['status'],
            Money::of((int) $row['payout_minor'], $currency),
            $row['settled_at'] !== null ? new \DateTimeImmutable((string) $row['settled_at']) : null,
        );
    }

    /**
     * @param array<string, mixed> $row
     */
    private function currencyOf(array $row): string
    {
        if (isset($row['wallet_currency'])) {
            return (string) $row['wallet_currency'];
        }

        if (isset($row['currency'])) {
            return (string) $row['currency'];
        }

        $stmt = $this->pdo->prepare('SELECT currency FROM wallets WHERE id = :id');
        $stmt->execute(['id' => $row['wallet_id']]);
        $currency = $stmt->fetchColumn();

        if ($currency === false) {
            throw new NotFound('Wallet not found for bet.');
        }

        return (string) $currency;
    }

    private function requestHash(array $payload): string
    {
        return hash('sha256', json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function ts(\DateTimeImmutable $at): string
    {
        return $at->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    private function isUniqueViolation(\PDOException $e): bool
    {
        return $e->getCode() === '23505'; // SQLSTATE unique_violation (PostgreSQL)
    }
}
