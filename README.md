# Gambling wallet ledger — money core demo

The part of a betting platform that must be right: **balances, bets and payouts
under retries and concurrency**. Double-entry ledger, idempotent bet lifecycle,
row-level locking, database-enforced invariants.

PHP 8.3 · PostgreSQL 16 · Docker · zero runtime dependencies.

```
POST /api/wallets/{id}/bets      stake debited, bet recorded, ledger posted
POST /api/bets/{id}/settle       win pays stake × odds once, loss moves nothing
POST /api/bets/{id}/cancel       stake refunded once
GET  /api/wallets/{id}/ledger     the two legs of every money movement
```

## Why this exists

A gambling backend is a money system with a game attached. The interesting
failures are not "the button is blue": they are a double payout after a retried
webhook, a balance that drifts from the ledger after a partial write, a negative
balance produced by two requests that both read 100.00 and both spent it.

This repository is a small, runnable slice of that core, built as a work sample:
about 2.2k lines of PHP, tests included, one database schema, and a stress command that
proves the invariants under real contention.

## What it guarantees, and how

| Guarantee | Mechanism | Proof |
| --- | --- | --- |
| A balance never goes negative | domain guard + `CHECK (balance_minor >= 0)` + row lock | `tests/Integration/*`, stress run |
| Every money movement is balanced | two ledger legs per `txn_id`, deferred constraint trigger checks debits = credits at COMMIT | `the database rejects an unbalanced ledger transaction` |
| A retried request never moves money twice | `UNIQUE (wallet_id, idempotency_key)` + request fingerprint | idempotency tests, HTTP `replayed: true` |
| A bet is settled exactly once | explicit state machine `placed → won/lost/cancelled`, terminal states reject different outcomes | settlement tests |
| The stored balance equals the ledger | append-only journal + `reconcile` audit | `php bin/console reconcile` |
| Money is exact | integer minor units, no floats anywhere | `tests/Unit/MoneyTest.php` |
| Concurrent settles do not deadlock | fixed lock order: wallet first, bet second | stress run with 8 processes |

## Quickstart

```bash
docker compose up --build
curl -s localhost:18080/health
```

Create a wallet, fund it, place and settle a bet:

```bash
WALLET=$(curl -s -X POST localhost:18080/api/wallets \
  -H 'Content-Type: application/json' \
  -d '{"player_id":"player-1","currency":"EUR"}' | jq -r .id)

curl -s -X POST "localhost:18080/api/wallets/$WALLET/deposits" \
  -H 'Content-Type: application/json' -H 'Idempotency-Key: deposit-0001' \
  -d '{"amount_minor":10000}'          # 100.00 EUR

BET=$(curl -s -X POST "localhost:18080/api/wallets/$WALLET/bets" \
  -H 'Content-Type: application/json' -H 'Idempotency-Key: bet-0001' \
  -d '{"stake_minor":1000,"odds_milli":2500}' | jq -r .id)   # 10.00 @ 2.50x

curl -s -X POST "localhost:18080/api/bets/$BET/settle" \
  -H 'Content-Type: application/json' -d '{"outcome":"won"}'

curl -s "localhost:18080/api/wallets/$WALLET" | jq .balance   # 115.00
curl -s "localhost:18080/api/wallets/$WALLET/ledger?limit=6" | jq '.entries'
```

Repeat the bet request with the same `Idempotency-Key` and the same payload:
you get `200` with `"replayed": true` and the same bet id. Change the payload
under the same key and you get `409`.

Without Docker (PHP 8.3+ with `pdo_pgsql`):

```bash
php bin/console migrate
php bin/console serve --port=8080
```

## The concurrency demo

```bash
php bin/console stress --workers=8 --bets=300
```

Eight OS processes fight for one wallet funded with 100.00 EUR: each tries to
place 300 bets of 1.00 at 2.50x and settle every bet immediately. The load is
deliberately larger than the bankroll, so the interesting path is the rejection
path, under contention.

Output of an actual run:

```
Money core stress test
  workload     8 workers x 300 bets = 2400 attempts, stake EUR 1.00, odds 2.50x, bankroll EUR 100.00
  accepted     745 (won 258 / lost 487)
  rejected     1655 (insufficient funds)
  duration     7.04s, 212 transactions/s
  final balance EUR 0.00
  ledger       1 wallets / 745 bets / 2008 entries, all reconciled
  workers finished cleanly     ok
  all accepted bets settled    ok
  no negative balance          ok
  balance equals ledger        ok
  every transaction balanced   ok
  bet state machine consistent ok

RESULT: PASS
```

Every accepted bet is settled, no bet is settled twice, the balance equals the
sum of ledger legs, and the wallet ends below one stake — never negative, and
the journal explains every cent of what is left. Numbers vary between runs; the
invariants do not.

## How the money moves

One money movement = one `ledger_entries.txn_id` = two legs that must balance.
The journal is append-only; the wallet keeps a materialised balance for fast
reads and the reconciler proves the two agree.

```
deposit 100.00     player C 10000  |  house D 10000
place bet 10.00    player D  1000  |  house C  1000
win at 2.50x       player C  2500  |  house D  2500
cancel             player C  1000  |  house D  1000   (refund of the stake)
loss               no legs — the stake was already debited at placement
```

`php bin/console reconcile` re-derives every wallet balance from the journal and
fails on: a balance that disagrees, a transaction with legs that do not balance,
a bet whose status contradicts its payout. Run it as a cron job in production;
a mismatch is an incident, not a warning.

## Design decisions

**Integer minor units, not floats.** `0.1 + 0.2 != 0.3` is not an acceptable
property for a wallet. Odds are integers too: `odds_milli = 2500` is 2.50x, and
the payout is `intdiv(stake_minor * odds_milli, 1000)` — rounded down, so the
same inputs always produce the same payout.

**Pessimistic locking, wallet first.** `SELECT … FOR UPDATE` on the wallet row
serialises money movements per wallet; the lock order `wallet → bet` is fixed,
so concurrent settles of different bets of the same wallet queue up instead of
deadlocking. This is deliberately simpler than optimistic retries: a wallet is
a hot row, and a queue is cheaper than a retry storm.

**Idempotency is part of the schema, not the controller.** `UNIQUE (wallet_id,
idempotency_key)` plus a SHA-256 fingerprint of the payload. A retry returns
the original result; a different payload under the same key is a conflict, not
a silent overwrite.

**The database is the second pair of eyes.** The application checks funds and
state transitions; the schema also has `CHECK` constraints, `UNIQUE` keys and a
deferred trigger that refuses to commit an unbalanced transaction. A bug in the
service layer fails a test or an insert, not a month-end reconciliation.

**Framework-agnostic core.** Domain and application layers know nothing about
HTTP or a framework. In a Laravel app `LedgerService` is a singleton bound in a
service provider and the controllers are thin; in Symfony it is a service with
`PDO` injected. The demo ships a minimal router only to keep the clone runnable
without Composer.

In a Laravel app the wiring is one provider:

```php
// app/Providers/LedgerServiceProvider.php
public function register(): void
{
    $this->app->singleton(LedgerService::class, fn () => new LedgerService(
        DB::connection()->getPdo(),
        new SystemClock(),
    ));
}
```

In Symfony it is two service definitions:

```yaml
# config/services.yaml
services:
  Ledger\Application\LedgerService:
    arguments:
      $pdo: '@ledger.pdo'
      $clock: '@Ledger\Support\SystemClock'

  ledger.pdo:
    factory: ['Ledger\Infrastructure\PdoFactory', 'connect']
    arguments: ['%ledger.db%']
```

## Scope

Deliberately not included: authentication and rate limiting (gateway concern),
multi-currency FX, house accounts as first-class entities, outbox/event bus,
Kubernetes manifests, PCI/AML workflows. Each is a platform layer around this
core, not a gap in the invariants above.

`docker-compose.yml` uses `restart: "no"` on purpose: the demo is started
explicitly, not left running in the background.

## Testing

```bash
php tests/run.php        # 24 tests: unit + integration against real PostgreSQL
php bin/console reconcile
```

Integration tests run against a real database because the guarantees under
test — row locks, unique constraints, deferred triggers — do not exist in a
mock. CI (`.github/workflows/ci.yml`) runs lint, migrations, tests, the
concurrency demo, the reconcile audit and an HTTP smoke test on every push.

## Layout

```
bin/console              CLI: migrate, serve, seed, stress, reconcile
db/schema.sql            tables, constraints, deferred balance trigger
src/Domain               Money, Wallet, Bet (pure PHP, no I/O)
src/Application          LedgerService, Reconciler
src/Infrastructure       PDO factory
src/Http                 JSON API
src/Console              stress workload and operational commands
tests                    zero-dependency harness + unit/integration suites
```

## License

MIT
