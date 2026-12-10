<?php

declare(strict_types=1);

namespace Ledger\Domain;

/**
 * Wallet is the player's side of the ledger. The balance is a materialised
 * cache of the ledger and can never go below zero - both here and in the
 * database CHECK constraint, so a bug in one layer is caught by the other.
 */
final class Wallet
{
    public function __construct(
        public readonly string $id,
        public readonly string $playerId,
        public readonly string $currency,
        private Money $balance,
        public readonly \DateTimeImmutable $createdAt,
        public \DateTimeImmutable $updatedAt,
    ) {
    }

    public function balance(): Money
    {
        return $this->balance;
    }

    public function debit(Money $amount, \DateTimeImmutable $at): void
    {
        $this->assertSameCurrency($amount);

        if ($this->balance->minor < $amount->minor) {
            throw new InsufficientFunds(sprintf(
                'Insufficient funds: balance %s, required %s.',
                $this->balance->format(),
                $amount->format(),
            ));
        }

        $this->balance = $this->balance->subtract($amount);
        $this->updatedAt = $at;
    }

    public function credit(Money $amount, \DateTimeImmutable $at): void
    {
        $this->assertSameCurrency($amount);
        $this->balance = $this->balance->add($amount);
        $this->updatedAt = $at;
    }

    private function assertSameCurrency(Money $amount): void
    {
        if ($amount->currency !== $this->currency) {
            throw new Conflict('Wallet currency mismatch.');
        }
    }
}
