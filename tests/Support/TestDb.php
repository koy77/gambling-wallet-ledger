<?php

declare(strict_types=1);

use Ledger\Application\LedgerService;
use Ledger\Infrastructure\PdoFactory;
use Ledger\Support\SystemClock;

final class TestDb
{
    private static ?\PDO $pdo = null;
    private static ?LedgerService $service = null;

    public static function available(): bool
    {
        try {
            self::pdo();

            return true;
        } catch (\PDOException) {
            return false;
        }
    }

    public static function pdo(): \PDO
    {
        return self::$pdo ??= PdoFactory::connect(PdoFactory::configFromEnv());
    }

    public static function service(): LedgerService
    {
        return self::$service ??= new LedgerService(self::pdo(), new SystemClock());
    }
}
