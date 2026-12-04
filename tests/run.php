<?php

declare(strict_types=1);

/**
 * Test runner: php tests/run.php
 * No PHPUnit dependency — uses tests/TestKit.php.
 */

require __DIR__ . '/../src/autoload.php';
require __DIR__ . '/TestKit.php';
require __DIR__ . '/DrawEngineTest.php';

use TennisDraw\Tests\DrawEngineTest;
use TennisDraw\Tests\TestKit;

echo "Tennis Draw Service — test suite (PHP " . PHP_VERSION . ")\n";
echo str_repeat('-', 60) . "\n";

DrawEngineTest::run();

exit(TestKit::summary());
