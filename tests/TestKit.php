<?php

declare(strict_types=1);

namespace TennisDraw\Tests;

/**
 * Tiny zero-dependency test harness (the project targets plain PHP with no
 * PHPUnit requirement). `php tests/run.php` exits non-zero on any failure.
 */
final class TestKit
{
    public static int $pass = 0;
    public static int $fail = 0;

    /** @var array<int,array{name:string,error:string}> */
    public static array $failures = [];

    public static function test(string $name, callable $fn): void
    {
        try {
            $fn();
            self::$pass++;
            echo "  ✓ {$name}\n";
        } catch (\Throwable $e) {
            self::$fail++;
            self::$failures[] = ['name' => $name, 'error' => $e->getMessage()];
            echo "  ✗ {$name}: {$e->getMessage()}\n";
            $trace = $e->getTrace()[0] ?? null;
            if ($trace !== null && isset($trace['file'], $trace['line'])) {
                echo "      at {$trace['file']}:{$trace['line']}\n";
            }
        }
    }

    public static function assertTrue(mixed $value, string $message = ''): void
    {
        if ($value !== true) {
            throw new \AssertionError($message !== '' ? $message : 'Expected true, got ' . var_export($value, true));
        }
    }

    public static function assertFalse(mixed $value, string $message = ''): void
    {
        if ($value !== false) {
            throw new \AssertionError($message !== '' ? $message : 'Expected false, got ' . var_export($value, true));
        }
    }

    public static function assertEquals(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected != $actual) {
            throw new \AssertionError(
                ($message !== '' ? $message . ' — ' : '')
                . 'expected ' . var_export($expected, true) . ' got ' . var_export($actual, true),
            );
        }
    }

    public static function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new \AssertionError(
                ($message !== '' ? $message . ' — ' : '')
                . 'expected identical ' . var_export($expected, true) . ' got ' . var_export($actual, true),
            );
        }
    }

    public static function assertCount(int $expected, mixed $countable, string $message = ''): void
    {
        $actual = is_countable($countable) ? count($countable) : null;
        if ($actual !== $expected) {
            throw new \AssertionError(
                ($message !== '' ? $message . ' — ' : '') . "expected count {$expected}, got " . var_export($actual, true),
            );
        }
    }

    public static function assertNotNull(mixed $value, string $message = ''): void
    {
        if ($value === null) {
            throw new \AssertionError($message !== '' ? $message : 'Expected non-null value');
        }
    }

    public static function assertEmpty(mixed $value, string $message = ''): void
    {
        if ($value !== [] && $value !== null && $value !== '' && count((array) $value) !== 0) {
            throw new \AssertionError($message !== '' ? $message : 'Expected empty, got ' . var_export($value, true));
        }
    }

    public static function assertContains(mixed $needle, array $haystack, string $message = ''): void
    {
        if (!in_array($needle, $haystack, true)) {
            throw new \AssertionError(
                ($message !== '' ? $message . ' — ' : '') . 'missing ' . var_export($needle, true)
                . ' in [' . implode(', ', array_map(static fn ($v) => var_export($v, true), $haystack)) . ']',
            );
        }
    }

    public static function summary(): int
    {
        $script = $GLOBALS['_argv'][0] ?? 'tests';
        echo "\n----------------------------------------\n";
        echo "{$script}: " . self::$pass . " passed, " . self::$fail . " failed\n";
        return self::$fail === 0 ? 0 : 1;
    }
}
