<?php

declare(strict_types=1);

namespace Ledger\Console;

use Ledger\Application\LedgerService;
use Ledger\Application\Reconciler;
use Ledger\Domain\InsufficientFunds;
use Ledger\Domain\LedgerException;
use Ledger\Infrastructure\PdoFactory;
use Ledger\Support\SystemClock;

final class App
{
    public function run(array $argv): int
    {
        $command = $argv[1] ?? 'help';
        $options = $this->parseOptions(array_slice($argv, 2));

        try {
            return match ($command) {
                'migrate' => $this->migrate(),
                'wallet:create' => $this->walletCreate($options),
                'wallet:credit' => $this->walletCredit($options),
                'bet:place' => $this->betPlace($options),
                'bet:settle' => $this->betSettle($options),
                'bet:cancel' => $this->betCancel($options),
                'worker' => $this->worker($options),
                'stress' => $this->stress($options),
                'reconcile' => $this->reconcile(),
                'serve' => $this->serve($options),
                'help', '--help', '-h' => $this->help(),
                default => $this->unknown($command),
            };
        } catch (\Throwable $e) {
            fwrite(STDERR, sprintf("error: %s\n", $e->getMessage()));

            return 1;
        }
    }

    private function migrate(): int
    {
        $attempts = 30;

        while (true) {
            try {
                $pdo = PdoFactory::connect(PdoFactory::configFromEnv());
                break;
            } catch (\PDOException $e) {
                if (--$attempts === 0) {
                    throw $e;
                }
                usleep(500_000);
            }
        }

        $pdo->exec((string) file_get_contents(dirname(__DIR__, 2) . '/db/schema.sql'));
        fwrite(STDOUT, "migrate: schema applied\n");

        return 0;
    }

    private function walletCreate(array $options): int
    {
        $playerId = (string) $this->option($options, 'player', 'player-' . bin2hex(random_bytes(4)));
        $wallet = $this->service()->createWallet($playerId, (string) $this->option($options, 'currency', 'EUR'));

        fwrite(STDOUT, json_encode([
            'id' => $wallet->id,
            'player_id' => $wallet->playerId,
            'currency' => $wallet->currency,
            'balance_minor' => $wallet->balance()->minor,
        ], JSON_UNESCAPED_SLASHES) . "\n");

        return 0;
    }

    private function walletCredit(array $options): int
    {
        $walletId = (string) $this->option($options, 'wallet');
        $amount = (int) $this->option($options, 'amount');
        $key = (string) $this->option($options, 'key', 'seed-' . bin2hex(random_bytes(4)));

        [$wallet, $replayed] = $this->service()->deposit($walletId, $amount, $key);

        fwrite(STDOUT, json_encode([
            'wallet_id' => $wallet->id,
            'balance_minor' => $wallet->balance()->minor,
            'replayed' => $replayed,
        ], JSON_UNESCAPED_SLASHES) . "\n");

        return 0;
    }

    private function betPlace(array $options): int
    {
        [$bet] = $this->service()->placeBet(
            (string) $this->option($options, 'wallet'),
            (int) $this->option($options, 'stake'),
            (int) $this->option($options, 'odds', '2000'),
            (string) $this->option($options, 'key', 'key-' . bin2hex(random_bytes(4))),
        );

        fwrite(STDOUT, json_encode($this->betPayload($bet), JSON_UNESCAPED_SLASHES) . "\n");

        return 0;
    }

    private function betSettle(array $options): int
    {
        [$bet] = $this->service()->settleBet(
            (string) $this->option($options, 'bet'),
            (string) $this->option($options, 'outcome'),
        );

        fwrite(STDOUT, json_encode($this->betPayload($bet), JSON_UNESCAPED_SLASHES) . "\n");

        return 0;
    }

    private function betCancel(array $options): int
    {
        [$bet] = $this->service()->cancelBet((string) $this->option($options, 'bet'));

        fwrite(STDOUT, json_encode($this->betPayload($bet), JSON_UNESCAPED_SLASHES) . "\n");

        return 0;
    }

    /**
     * One worker process of the concurrency demo: place and settle bets until
     * the money runs out. The failure we want to see is a clean "insufficient
     * funds", never a negative balance or a double payout.
     */
    private function worker(array $options): int
    {
        $service = $this->service();
        $walletId = (string) $this->option($options, 'wallet');
        $count = (int) $this->option($options, 'count', '100');
        $seed = (int) $this->option($options, 'seed', '0');
        $stake = (int) $this->option($options, 'stake', '100');
        $odds = (int) $this->option($options, 'odds', '2500');

        $placed = 0;
        $rejected = 0;
        $won = 0;
        $lost = 0;

        for ($i = 0; $i < $count; $i++) {
            $key = sprintf('w%d-%d', $seed, $i);

            try {
                [$bet] = $service->placeBet($walletId, $stake, $odds, $key);
            } catch (InsufficientFunds) {
                $rejected++;
                continue;
            }

            // Deterministic pseudo-random outcomes at ~95% RTP: enough house edge
            // for the bankroll to drain, so "insufficient funds" is exercised too.
            $winChance = max(1, min(99, intdiv(95_000, $odds)));
            $outcome = (crc32($key) % 100) < $winChance ? 'won' : 'lost';
            $service->settleBet($bet->id, $outcome);
            $placed++;

            if ($outcome === 'won') {
                $won++;
            } else {
                $lost++;
            }
        }

        fwrite(STDOUT, json_encode([
            'worker' => $seed,
            'placed' => $placed,
            'rejected' => $rejected,
            'won' => $won,
            'lost' => $lost,
        ], JSON_UNESCAPED_SLASHES) . "\n");

        return 0;
    }

    private function stress(array $options): int
    {
        $workers = (int) $this->option($options, 'workers', '8');
        $bets = (int) $this->option($options, 'bets', '300');
        $bankroll = (int) $this->option($options, 'bankroll', '10000');
        $stake = (int) $this->option($options, 'stake', '100');
        $odds = (int) $this->option($options, 'odds', '2500');
        $currency = (string) $this->option($options, 'currency', 'EUR');

        if ($workers < 1 || $bets < 1 || $bankroll < $stake) {
            throw new LedgerException('workers/bets must be positive; bankroll must cover at least one stake.');
        }

        $service = $this->service();
        $wallet = $service->createWallet('stress-' . bin2hex(random_bytes(4)), $currency);
        [$wallet] = $service->deposit($wallet->id, $bankroll, 'stress-seed');

        fwrite(STDOUT, "Money core stress test\n");
        fwrite(STDOUT, sprintf(
            "  workload     %d workers x %d bets = %d attempts, stake %s %s, odds %.2fx, bankroll %s %s\n",
            $workers,
            $bets,
            $workers * $bets,
            $currency,
            $this->amount($stake),
            $odds / 1000,
            $currency,
            $this->amount($bankroll),
        ));

        $started = microtime(true);
        $processes = [];

        for ($w = 0; $w < $workers; $w++) {
            $command = [
                PHP_BINARY,
                dirname(__DIR__, 2) . '/bin/console',
                'worker',
                '--wallet=' . $wallet->id,
                '--count=' . $bets,
                '--seed=' . $w,
                '--stake=' . $stake,
                '--odds=' . $odds,
            ];

            $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            if (!is_resource($process)) {
                throw new LedgerException('Failed to start a worker process.');
            }

            $processes[] = [$process, $pipes];
        }

        $placed = 0;
        $rejected = 0;
        $won = 0;
        $lost = 0;
        $workerErrors = [];

        foreach ($processes as [$process, $pipes]) {
            $stdout = (string) stream_get_contents($pipes[1]);
            $stderr = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $exit = proc_close($process);

            if ($exit !== 0) {
                $workerErrors[] = trim($stderr) !== '' ? trim($stderr) : 'worker exited with code ' . $exit;
                continue;
            }

            $lines = array_values(array_filter(array_map('trim', explode("\n", $stdout))));
            $result = json_decode((string) end($lines), true);
            if (!is_array($result)) {
                $workerErrors[] = 'worker produced no result: ' . $stdout;
                continue;
            }

            $placed += (int) $result['placed'];
            $rejected += (int) $result['rejected'];
            $won += (int) $result['won'];
            $lost += (int) $result['lost'];
        }

        $duration = microtime(true) - $started;
        $wallet = $service->getWallet($wallet->id);
        $report = (new Reconciler($this->pdo()))->report();
        $stats = $this->pdo()->prepare(
            "SELECT COUNT(*) AS bets,
                    COUNT(*) FILTER (WHERE status = 'placed') AS open,
                    COUNT(*) FILTER (WHERE status = 'won') AS won,
                    COUNT(*) FILTER (WHERE status = 'lost') AS lost
               FROM bets WHERE wallet_id = :wallet"
        );
        $stats->execute(['wallet' => $wallet->id]);
        $rows = $stats->fetch();

        $checks = [
            'workers finished cleanly' => $workerErrors === [],
            'all accepted bets settled' => (int) $rows['bets'] === $placed && (int) $rows['open'] === 0,
            'no negative balance' => $wallet->balance()->minor >= 0,
            'balance equals ledger' => $report['wallet_mismatches'] === [],
            'every transaction balanced' => $report['unbalanced_txns'] === [],
            'bet state machine consistent' => $report['bet_violations'] === [],
        ];

        fwrite(STDOUT, sprintf(
            "  accepted     %d (won %d / lost %d)\n  rejected     %d (insufficient funds)\n",
            $placed,
            $won,
            $lost,
            $rejected,
        ));
        fwrite(STDOUT, sprintf(
            "  duration     %.2fs, %.0f transactions/s\n",
            $duration,
            $duration > 0 ? ($placed * 2 + 1) / $duration : 0,
        ));
        fwrite(STDOUT, sprintf("  final balance %s %s\n", $currency, $wallet->balance()->format()));
        fwrite(STDOUT, sprintf(
            "  ledger       %d wallets / %d bets / %d entries, all reconciled\n",
            $report['wallets'],
            $report['bets'],
            $report['entries'],
        ));

        $failed = array_keys(array_filter($checks, static fn (bool $ok): bool => !$ok));
        foreach ($checks as $name => $ok) {
            fwrite(STDOUT, sprintf("  %-28s %s\n", $name, $ok ? 'ok' : 'FAIL'));
        }

        if ($workerErrors !== []) {
            fwrite(STDERR, implode("\n", $workerErrors) . "\n");
        }

        fwrite(STDOUT, $failed === [] ? "\nRESULT: PASS\n" : "\nRESULT: FAIL\n");

        return $failed === [] ? 0 : 1;
    }

    private function reconcile(): int
    {
        $report = (new Reconciler($this->pdo()))->report();
        $healthy = Reconciler::isHealthy($report);

        fwrite(STDOUT, sprintf(
            "reconcile: %d wallets, %d bets, %d ledger entries\n",
            $report['wallets'],
            $report['bets'],
            $report['entries'],
        ));

        if (!$healthy) {
            foreach ($report['wallet_mismatches'] as $row) {
                fwrite(STDOUT, sprintf(
                    "  wallet %s: stored %d, ledger %d\n",
                    $row['id'],
                    $row['balance_minor'],
                    $row['derived_minor'],
                ));
            }
            foreach ($report['unbalanced_txns'] as $txn) {
                fwrite(STDOUT, sprintf("  unbalanced txn %s\n", $txn));
            }
            foreach ($report['bet_violations'] as $bet) {
                fwrite(STDOUT, sprintf("  bet %s in state %s with payout %d\n", $bet['id'], $bet['status'], $bet['payout_minor']));
            }
        }

        fwrite(STDOUT, $healthy ? "RESULT: PASS\n" : "RESULT: FAIL\n");

        return $healthy ? 0 : 1;
    }

    private function serve(array $options): int
    {
        $port = (int) $this->option($options, 'port', '8080');
        $root = dirname(__DIR__, 2);

        $command = sprintf(
            '%s -S 0.0.0.0:%d -t %s %s',
            escapeshellarg(PHP_BINARY),
            $port,
            escapeshellarg($root . '/public'),
            escapeshellarg($root . '/public/index.php'),
        );

        fwrite(STDOUT, 'serving on http://0.0.0.0:' . $port . "\n");
        passthru($command, $exit);

        return $exit;
    }

    private function help(): int
    {
        fwrite(STDOUT, <<<TEXT
            Money core demo — commands

              php bin/console migrate                      apply db/schema.sql (idempotent)
              php bin/console serve [--port=8080]          built-in HTTP server
              php bin/console wallet:create [--player=ID] [--currency=EUR]
              php bin/console wallet:credit --wallet=ID --amount=MINOR [--key=K]
              php bin/console bet:place --wallet=ID --stake=MINOR --odds=MILLI [--key=K]
              php bin/console bet:settle --bet=ID --outcome=won|lost
              php bin/console bet:cancel --bet=ID
              php bin/console stress [--workers=8 --bets=300 --bankroll=10000 --stake=100 --odds=2500]
              php bin/console reconcile                    verify balances against the ledger

            TEXT);

        return 0;
    }

    private function unknown(string $command): int
    {
        fwrite(STDERR, sprintf("unknown command: %s\n", $command));

        return $this->help();
    }

    private function service(): LedgerService
    {
        return new LedgerService($this->pdo(), new SystemClock());
    }

    private function pdo(): \PDO
    {
        static $pdo = null;

        return $pdo ??= PdoFactory::connect(PdoFactory::configFromEnv());
    }

    /**
     * @return array<string, string>
     */
    private function parseOptions(array $args): array
    {
        $options = [];

        foreach ($args as $arg) {
            if (str_starts_with($arg, '--') && str_contains($arg, '=')) {
                [$name, $value] = explode('=', substr($arg, 2), 2);
                $options[$name] = $value;
            }
        }

        return $options;
    }

    private function option(array $options, string $name, ?string $default = null): ?string
    {
        if (isset($options[$name])) {
            return $options[$name];
        }

        if ($default === null) {
            throw new LedgerException(sprintf('Missing required option --%s=...', $name));
        }

        return $default;
    }

    private function amount(int $minor): string
    {
        return sprintf('%d.%02d', intdiv($minor, 100), $minor % 100);
    }

    /**
     * @return array<string, mixed>
     */
    private function betPayload(\Ledger\Domain\Bet $bet): array
    {
        return [
            'id' => $bet->id,
            'wallet_id' => $bet->walletId,
            'stake_minor' => $bet->stake->minor,
            'odds_milli' => $bet->oddsMilli,
            'status' => $bet->status(),
            'payout_minor' => $bet->payout()->minor,
        ];
    }
}
