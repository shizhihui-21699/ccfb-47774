<?php

declare(strict_types=1);

/**
 * 零依赖断言工具（全局命名空间，测试用）。失败抛 AssertionError 由 TestRunner 捕获。
 */
final class Assert
{
    public static function true(mixed $value, string $message = ''): void
    {
        if ($value !== true) {
            throw new \AssertionError($message ?: '断言为 true 失败，实际: ' . json_encode($value, JSON_UNESCAPED_UNICODE));
        }
    }

    public static function false(mixed $value, string $message = ''): void
    {
        if ($value !== false) {
            throw new \AssertionError($message ?: '断言为 false 失败，实际: ' . json_encode($value, JSON_UNESCAPED_UNICODE));
        }
    }

    public static function equals(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new \AssertionError($message ?: "断言相等失败： expected " . json_encode($expected, JSON_UNESCAPED_UNICODE)
                . '，实际 ' . json_encode($actual, JSON_UNESCAPED_UNICODE));
        }
    }

    public static function notEquals(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected === $actual) {
            throw new \AssertionError($message ?: "断言不相等失败，两边都是 " . json_encode($expected, JSON_UNESCAPED_UNICODE));
        }
    }

    public static function count(int $expected, mixed $value, string $message = ''): void
    {
        $n = is_countable($value) ? count($value) : null;
        if ($n !== $expected) {
            throw new \AssertionError($message ?: "断言数量 {$expected} 失败，实际 " . json_encode($n));
        }
    }

    public static function greaterThan(mixed $lower, mixed $actual, string $message = ''): void
    {
        if (!($actual > $lower)) {
            throw new \AssertionError($message ?: "断言 {$actual} > {$lower} 失败");
        }
    }

    public static function lessThan(mixed $upper, mixed $actual, string $message = ''): void
    {
        if (!($actual < $upper)) {
            throw new \AssertionError($message ?: "断言 {$actual} < {$upper} 失败");
        }
    }

    public static function inRange(float $min, float $max, mixed $actual, string $message = ''): void
    {
        if (!is_numeric($actual) || $actual < $min || $actual > $max) {
            throw new \AssertionError($message ?: "断言 {$actual} 位于 [{$min}, {$max}] 失败");
        }
    }

    public static function instanceOf(string $class, mixed $obj, string $message = ''): void
    {
        if (!$obj instanceof $class) {
            throw new \AssertionError($message ?: '断言 instanceof ' . $class . ' 失败，实际 ' . (is_object($obj) ? get_class($obj) : gettype($obj)));
        }
    }

    public static function same(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            throw new \AssertionError($message ?: '断言同一对象/严格相等失败');
        }
    }

    public static function notNull(mixed $value, string $message = ''): void
    {
        if ($value === null) {
            throw new \AssertionError($message ?: '断言非 null 失败');
        }
    }

    public static function throws(string $exceptionClass, callable $fn, string $message = ''): void
    {
        try {
            $fn();
        } catch (\Throwable $e) {
            if ($e instanceof $exceptionClass) {
                return;
            }
            throw new \AssertionError($message ?: "期望抛出 {$exceptionClass}，实际抛出 " . get_class($e) . ': ' . $e->getMessage());
        }
        throw new \AssertionError($message ?: "期望抛出 {$exceptionClass}，但没有异常");
    }

    public static function contains(string $needle, string $haystack, string $message = ''): void
    {
        if (!str_contains($haystack, $needle)) {
            throw new \AssertionError($message ?: "字符串中找不到 {$needle}：{$haystack}");
        }
    }
}
