<?php

declare(strict_types=1);

namespace TennisDraw\Tests;

/**
 * 零依赖极简测试运行器（不要求 composer install / phpunit）。
 * 用法：tests/*Test.php 返回 [['用例名', callable], ...]，由 tests/run.php 汇总执行。
 */
final class TestRunner
{
    /** @var list<array{name:string,fn:callable}> */
    private array $tests = [];
    private int $passed = 0;
    private int $failed = 0;
    private float $startedAt;

    public function __construct()
    {
        $this->startedAt = microtime(true);
    }

    public function add(string $name, callable $fn): void
    {
        $this->tests[] = ['name' => $name, 'fn' => $fn];
    }

    public function run(): int
    {
        foreach ($this->tests as $case) {
            $name = $case['name'];
            $fn = $case['fn'];
            try {
                $fn();
                $this->passed++;
                echo sprintf("  \033[32mPASS\033[0m %s\n", $name);
            } catch (\Throwable $e) {
                $this->failed++;
                echo sprintf("  \033[31mFAIL\033[0m %s\n", $name);
                echo '       ' . get_class($e) . ': ' . $e->getMessage() . "\n";
            }
        }
        $elapsed = round(microtime(true) - $this->startedAt, 2);
        echo "\n========================================\n";
        echo "总计 " . count($this->tests) . " 用例：{$this->passed} 通过，{$this->failed} 失败（{$elapsed}s）\n";
        return $this->failed === 0 ? 0 : 1;
    }
}
