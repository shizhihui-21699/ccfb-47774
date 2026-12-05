<?php

declare(strict_types=1);

/**
 * 极简自动加载：不依赖 composer install 即可运行（composer.json 仍提供 PSR-4 映射）。
 */
spl_autoload_register(static function (string $class): void {
    $prefix = 'TennisDraw\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = substr($class, strlen($prefix));
    $file = __DIR__ . '/' . str_replace('\\', '/', $relative) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

date_default_timezone_set('Asia/Shanghai');
