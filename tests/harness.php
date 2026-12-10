<?php

declare(strict_types=1);

/**
 * Tiny zero-dependency test harness: the demo has no vendor directory, so
 * pulling PHPUnit in would add install friction to every clone.
 */
final class Harness
{
    public static int $passed = 0;
    public static int $failed = 0;

    /** @var list<string> */
    public static array $failures = [];

    public static function test(string $name, callable $body): void
    {
        try {
            $body();
            self::$passed++;
            fwrite(STDOUT, "  ok    {$name}\n");
        } catch (\Throwable $e) {
            self::$failed++;
            self::$failures[] = $name . ': ' . $e->getMessage();
            fwrite(STDOUT, "  FAIL  {$name}\n        " . str_replace("\n", "\n        ", $e->getMessage()) . "\n");
        }
    }

    public static function same(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new \RuntimeException(sprintf(
                '%sexpected %s, got %s',
                $message !== '' ? $message . ': ' : '',
                var_export($expected, true),
                var_export($actual, true),
            ));
        }
    }

    public static function true(bool $condition, string $message): void
    {
        if (!$condition) {
            throw new \RuntimeException($message);
        }
    }

    public static function throws(string $class, callable $body, string $message = ''): void
    {
        try {
            $body();
        } catch (\Throwable $e) {
            if (!$e instanceof $class) {
                throw new \RuntimeException(sprintf(
                    '%sexpected %s, got %s: %s',
                    $message !== '' ? $message . ': ' : '',
                    $class,
                    $e::class,
                    $e->getMessage(),
                ));
            }

            return;
        }

        throw new \RuntimeException(sprintf('%sexpected %s, nothing thrown', $message !== '' ? $message . ': ' : '', $class));
    }

    public static function summary(): int
    {
        $total = self::$passed + self::$failed;
        fwrite(STDOUT, sprintf("\n%d tests, %d passed, %d failed\n", $total, self::$passed, self::$failed));

        return self::$failed === 0 ? 0 : 1;
    }
}
