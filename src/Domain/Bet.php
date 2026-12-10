<?php

declare(strict_types=1);

namespace Ledger\Domain;

/**
 * Bet is a small explicit state machine:
 *
 *   placed ──settle(won)──▶ won
 *      │
 *      ├──settle(lost)──▶ lost
 *      └──cancel────────▶ cancelled
 *
 * Once terminal, the only accepted call is a replay of the same outcome;
 * anything else is a conflict. This is what makes settlement idempotent.
 */
final class Bet
{
    public const PLACED = 'placed';
    public const WON = 'won';
    public const LOST = 'lost';
    public const CANCELLED = 'cancelled';

    private Money $payout;

    public function __construct(
        public readonly string $id,
        public readonly string $walletId,
        public readonly Money $stake,
        public readonly int $oddsMilli,
        public readonly string $idempotencyKey,
        public readonly string $requestHash,
        public readonly \DateTimeImmutable $createdAt,
        private string $status,
        ?Money $payout = null,
        private ?\DateTimeImmutable $settledAt = null,
    ) {
        $this->payout = $payout ?? Money::zero($stake->currency);
    }

    public static function place(
        string $id,
        string $walletId,
        Money $stake,
        int $oddsMilli,
        string $idempotencyKey,
        string $requestHash,
        \DateTimeImmutable $at,
    ): self {
        if ($stake->minor <= 0) {
            throw new LedgerException('Stake must be a positive amount.');
        }

        if ($oddsMilli < 1000 || $oddsMilli > 100000) {
            throw new LedgerException('Odds must be between 1000 and 100000 milli (1.00x - 100.00x).');
        }

        return new self($id, $walletId, $stake, $oddsMilli, $idempotencyKey, $requestHash, $at, self::PLACED);
    }

    public function status(): string
    {
        return $this->status;
    }

    public function payout(): Money
    {
        return $this->payout;
    }

    public function settledAt(): ?\DateTimeImmutable
    {
        return $this->settledAt;
    }

    public function isSettled(): bool
    {
        return $this->status !== self::PLACED;
    }

    /**
     * Payout is rounded down to the minor unit: the house never pays a fraction
     * it cannot represent, and the same inputs always produce the same payout.
     */
    public function payoutIfWon(): Money
    {
        return Money::of(intdiv($this->stake->minor * $this->oddsMilli, 1000), $this->stake->currency);
    }

    /**
     * @return bool true when the state changed, false on an idempotent replay
     */
    public function settle(string $outcome, \DateTimeImmutable $at): bool
    {
        if ($outcome !== self::WON && $outcome !== self::LOST) {
            throw new LedgerException('Outcome must be "won" or "lost".');
        }

        if ($this->isSettled()) {
            if ($this->status === $outcome) {
                return false;
            }

            throw new Conflict(sprintf('Bet is already %s.', $this->status));
        }

        $this->status = $outcome;
        $this->payout = $outcome === self::WON ? $this->payoutIfWon() : Money::zero($this->stake->currency);
        $this->settledAt = $at;

        return true;
    }

    /**
     * @return bool true when the state changed, false on an idempotent replay
     */
    public function cancel(\DateTimeImmutable $at): bool
    {
        if ($this->status === self::CANCELLED) {
            return false;
        }

        if ($this->isSettled()) {
            throw new Conflict(sprintf('Bet is already %s.', $this->status));
        }

        $this->status = self::CANCELLED;
        $this->payout = Money::of($this->stake->minor, $this->stake->currency);
        $this->settledAt = $at;

        return true;
    }
}
