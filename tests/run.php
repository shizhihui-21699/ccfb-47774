<?php

declare(strict_types=1);

require __DIR__ . '/bootstrap.php';

$runner = new TennisDraw\Tests\TestRunner();

foreach (glob(__DIR__ . '/*Test.php') ?: [] as $file) {
    $cases = require $file;
    foreach ($cases as [$name, $fn]) {
        $runner->add(basename($file, 'Test.php') . ' :: ' . $name, $fn);
    }
}

exit($runner->run());
