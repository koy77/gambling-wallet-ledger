<?php

declare(strict_types=1);

namespace Ledger\Infrastructure;

final class PdoFactory
{
    /**
     * @param array{host: string, port: int, name: string, user: string, password: string} $config
     */
    public static function connect(array $config): \PDO
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%d;dbname=%s;options=--client_encoding=UTF8',
            $config['host'],
            $config['port'],
            $config['name'],
        );

        return new \PDO($dsn, $config['user'], $config['password'], [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
            \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
            \PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    /**
     * @return array{host: string, port: int, name: string, user: string, password: string}
     */
    public static function configFromEnv(): array
    {
        return [
            'host' => getenv('DB_HOST') ?: '127.0.0.1',
            'port' => (int) (getenv('DB_PORT') ?: '55432'),
            'name' => getenv('DB_NAME') ?: 'ledger',
            'user' => getenv('DB_USER') ?: 'ledger',
            'password' => getenv('DB_PASSWORD') ?: 'ledger',
        ];
    }
}
