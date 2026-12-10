<?php

declare(strict_types=1);

/*
 * No Composer dependencies: a small PSR-4 loader keeps the demo clone-and-run.
 * If you prefer Composer, `composer.json` declares the same mapping.
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'Ledger\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }

    $file = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});
