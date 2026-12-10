<?php

declare(strict_types=1);

require dirname(__DIR__) . '/autoload.php';
require __DIR__ . '/harness.php';
require __DIR__ . '/Support/TestDb.php';

$files = [
    'Unit/MoneyTest.php',
    'Unit/BetTest.php',
    'Integration/LedgerFlowTest.php',
    'Integration/ConcurrencyTest.php',
];

foreach ($files as $file) {
    fwrite(STDOUT, $file . "\n");
    require __DIR__ . '/' . $file;
}

exit(Harness::summary());
