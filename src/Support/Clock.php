<?php

declare(strict_types=1);

namespace Ledger\Support;

interface Clock
{
    public function now(): \DateTimeImmutable;
}
