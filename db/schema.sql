-- Money schema for the betting ledger demo.
-- Every guarantee here is enforced by the database as well as by the domain:
-- a second layer catches bugs in the first one.

CREATE TABLE IF NOT EXISTS wallets (
    id            uuid PRIMARY KEY,
    player_id     text        NOT NULL UNIQUE,
    currency      char(3)     NOT NULL CHECK (currency ~ '^[A-Z]{3}$'),
    -- Materialised cache of the ledger; the reconciler proves it never drifts.
    balance_minor bigint      NOT NULL DEFAULT 0 CHECK (balance_minor >= 0),
    created_at    timestamptz NOT NULL,
    updated_at    timestamptz NOT NULL
);

CREATE TABLE IF NOT EXISTS bets (
    id              uuid PRIMARY KEY,
    wallet_id       uuid        NOT NULL REFERENCES wallets (id),
    stake_minor     bigint      NOT NULL CHECK (stake_minor > 0),
    odds_milli      integer     NOT NULL CHECK (odds_milli BETWEEN 1000 AND 100000),
    status          text        NOT NULL CHECK (status IN ('placed', 'won', 'lost', 'cancelled')),
    payout_minor    bigint      NOT NULL DEFAULT 0 CHECK (payout_minor >= 0),
    idempotency_key text        NOT NULL,
    request_hash    char(64)    NOT NULL,
    created_at      timestamptz NOT NULL,
    settled_at      timestamptz,
    CONSTRAINT bets_idempotency UNIQUE (wallet_id, idempotency_key),
    CONSTRAINT bets_settled_at_consistent CHECK (
        (status = 'placed' AND settled_at IS NULL)
        OR (status <> 'placed' AND settled_at IS NOT NULL)
    ),
    CONSTRAINT bets_payout_consistent CHECK (
        (status = 'placed' AND payout_minor = 0)
        OR (status = 'won' AND payout_minor > 0)
        OR (status = 'lost' AND payout_minor = 0)
        OR (status = 'cancelled' AND payout_minor = stake_minor)
    )
);

CREATE INDEX IF NOT EXISTS bets_wallet_status_idx ON bets (wallet_id, status);
CREATE INDEX IF NOT EXISTS bets_settled_idx ON bets (wallet_id, settled_at DESC);

CREATE TABLE IF NOT EXISTS deposits (
    id              uuid PRIMARY KEY,
    wallet_id       uuid        NOT NULL REFERENCES wallets (id),
    amount_minor    bigint      NOT NULL CHECK (amount_minor > 0),
    idempotency_key text        NOT NULL,
    request_hash    char(64)    NOT NULL,
    created_at      timestamptz NOT NULL,
    CONSTRAINT deposits_idempotency UNIQUE (wallet_id, idempotency_key)
);

-- Append-only double-entry journal. One txn_id = one money movement = two legs.
CREATE TABLE IF NOT EXISTS ledger_entries (
    id           bigserial PRIMARY KEY,
    txn_id       uuid        NOT NULL,
    wallet_id    uuid        NOT NULL REFERENCES wallets (id),
    account      text        NOT NULL CHECK (account IN ('player', 'house')),
    direction    char(1)     NOT NULL CHECK (direction IN ('D', 'C')),
    amount_minor bigint      NOT NULL CHECK (amount_minor > 0),
    reason       text        NOT NULL CHECK (reason IN ('deposit', 'bet_placed', 'bet_won', 'bet_cancelled')),
    bet_id       uuid        REFERENCES bets (id),
    created_at   timestamptz NOT NULL,
    CONSTRAINT ledger_txn_legs UNIQUE (txn_id, account)
);

CREATE INDEX IF NOT EXISTS ledger_entries_wallet_idx ON ledger_entries (wallet_id, id);
CREATE INDEX IF NOT EXISTS ledger_entries_bet_idx ON ledger_entries (bet_id) WHERE bet_id IS NOT NULL;

-- The balance rule: inside a transaction, debits and credits must be equal.
-- Deferred to COMMIT, so the two legs can be inserted one after another.
CREATE OR REPLACE FUNCTION ledger_transaction_balanced() RETURNS trigger AS $$
DECLARE
    debit_total  bigint;
    credit_total bigint;
    legs         integer;
BEGIN
    SELECT COALESCE(SUM(amount_minor) FILTER (WHERE direction = 'D'), 0),
           COALESCE(SUM(amount_minor) FILTER (WHERE direction = 'C'), 0),
           COUNT(*)
      INTO debit_total, credit_total, legs
      FROM ledger_entries
     WHERE txn_id = NEW.txn_id;

    IF legs <> 2 OR debit_total <> credit_total THEN
        RAISE EXCEPTION 'unbalanced ledger transaction %: % legs, debit %, credit %',
            NEW.txn_id, legs, debit_total, credit_total;
    END IF;

    RETURN NULL;
END;
$$ LANGUAGE plpgsql;

DROP TRIGGER IF EXISTS ledger_entries_balanced ON ledger_entries;
CREATE CONSTRAINT TRIGGER ledger_entries_balanced
    AFTER INSERT ON ledger_entries
    DEFERRABLE INITIALLY DEFERRED
    FOR EACH ROW
    EXECUTE FUNCTION ledger_transaction_balanced();
