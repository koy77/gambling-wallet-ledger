<?php

declare(strict_types=1);

namespace Ledger\Application;

/**
 * Read-only integrity audit. Runs as a cron job on the real platform: a balance
 * that disagrees with the ledger is an incident, not a "small inconsistency".
 */
final class Reconciler
{
    public function __construct(private readonly \PDO $pdo)
    {
    }

    /**
     * @return array{
     *     wallets: int,
     *     entries: int,
     *     bets: int,
     *     wallet_mismatches: list<array<string, mixed>>,
     *     unbalanced_txns: list<string>,
     *     bet_violations: list<array<string, mixed>>
     * }
     */
    public function report(): array
    {
        $walletMismatches = $this->pdo->query(
            "SELECT * FROM (
                SELECT w.id,
                       w.balance_minor,
                       COALESCE(SUM(CASE
                           WHEN l.account = 'player' AND l.direction = 'C' THEN l.amount_minor
                           WHEN l.account = 'player' AND l.direction = 'D' THEN -l.amount_minor
                           ELSE 0 END), 0) AS derived_minor
                  FROM wallets w
                  LEFT JOIN ledger_entries l ON l.wallet_id = w.id
                 GROUP BY w.id
             ) balances
             WHERE balance_minor <> derived_minor"
        )->fetchAll();

        $unbalanced = $this->pdo->query(
            "SELECT txn_id
               FROM ledger_entries
              GROUP BY txn_id
             HAVING COUNT(*) <> 2
                 OR SUM(CASE WHEN direction = 'D' THEN amount_minor ELSE -amount_minor END) <> 0"
        )->fetchAll(\PDO::FETCH_COLUMN);

        $betViolations = $this->pdo->query(
            "SELECT id, status, stake_minor, payout_minor, settled_at
               FROM bets
              WHERE (status = 'placed'    AND payout_minor <> 0)
                 OR (status = 'won'       AND payout_minor <= 0)
                 OR (status = 'lost'      AND payout_minor <> 0)
                 OR (status = 'cancelled' AND payout_minor <> stake_minor)
                 OR (status <> 'placed'   AND settled_at IS NULL)"
        )->fetchAll();

        return [
            'wallets' => (int) $this->pdo->query('SELECT COUNT(*) FROM wallets')->fetchColumn(),
            'entries' => (int) $this->pdo->query('SELECT COUNT(*) FROM ledger_entries')->fetchColumn(),
            'bets' => (int) $this->pdo->query('SELECT COUNT(*) FROM bets')->fetchColumn(),
            'wallet_mismatches' => $walletMismatches,
            'unbalanced_txns' => array_map('strval', $unbalanced),
            'bet_violations' => $betViolations,
        ];
    }

    /**
     * @param array<string, mixed> $report
     */
    public static function isHealthy(array $report): bool
    {
        return $report['wallet_mismatches'] === []
            && $report['unbalanced_txns'] === []
            && $report['bet_violations'] === [];
    }
}
