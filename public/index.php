<?php

declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';

use Ledger\Application\LedgerService;
use Ledger\Http\Api;
use Ledger\Infrastructure\PdoFactory;
use Ledger\Support\SystemClock;

ini_set('display_errors', '0');

try {
    $pdo = PdoFactory::connect(PdoFactory::configFromEnv());
} catch (\PDOException $e) {
    http_response_code(503);
    header('Content-Type: application/json; charset=utf-8');
    error_log(json_encode(['level' => 'error', 'message' => 'database unavailable: ' . $e->getMessage()]) ?: 'db error');
    echo json_encode(['error' => 'database_unavailable', 'message' => 'Database is not reachable.']), PHP_EOL;

    return;
}

(new Api(new LedgerService($pdo, new SystemClock()), $pdo))->handle();
