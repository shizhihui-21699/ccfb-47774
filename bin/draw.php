#!/usr/bin/env php
<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use TennisDraw\Cli\BracketPrinter;
use TennisDraw\Draw\DrawRecord;
use TennisDraw\Draw\DrawService;
use TennisDraw\Model\DrawRequest;
use TennisDraw\Storage\FileDrawRepository;

$command = $argv[1] ?? 'demo';

$loadRequest = static function (string $path): DrawRequest {
    if (!is_file($path)) {
        fwrite(STDERR, "找不到请求文件: {$path}\n");
        exit(2);
    }
    $data = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
    return DrawRequest::fromArray($data);
};

switch ($command) {
    case 'demo':
        $requestFile = $argv[2] ?? (__DIR__ . '/../examples/sample_request.json');
        $seed = $argv[3] ?? null; // 可选：固定种子便于复现演示
        $request = $loadRequest($requestFile);
        $service = new DrawService(new FileDrawRepository());
        $record = $service->generate($request, $seed);
        echo BracketPrinter::render($record), "\n";
        echo "提示: 固定种子重跑 `php bin/draw.php demo examples/sample_request.json {$record->seed}` 结果完全一致。\n";
        echo "记录已保存到 var/draws/{$record->id}.json\n";
        break;

    case 'draw':
        $requestFile = $argv[2] ?? null;
        if ($requestFile === null) {
            fwrite(STDERR, "用法: php bin/draw.php draw <request.json> [seed]\n");
            exit(2);
        }
        $seed = $argv[3] ?? null;
        $request = $loadRequest($requestFile);
        $service = new DrawService(new FileDrawRepository());
        $record = $service->generate($request, $seed);
        echo BracketPrinter::render($record), "\n";
        break;

    case 'replay':
        $recordFile = $argv[2] ?? null;
        if ($recordFile === null) {
            fwrite(STDERR, "用法: php bin/draw.php replay <record.json>\n");
            exit(2);
        }
        $record = DrawRecord::fromArray(json_decode((string) file_get_contents($recordFile), true, flags: JSON_THROW_ON_ERROR));
        $service = new DrawService();
        $result = $service->replay($record);
        echo json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), "\n";
        exit($result['verified'] ? 0 : 1);

    case 'serve':
        echo "启动 HTTP 服务: php -S 127.0.0.1:8765 -t public public/index.php\n";
        echo "或执行: composer http\n";
        break;

    default:
        fwrite(STDERR, <<<HELP
网球赛事签表抽签服务 CLI

用法:
  php bin/draw.php demo [examples/sample_request.json] [seedHex]   运行示例并打印签表
  php bin/draw.php draw <request.json> [seedHex]                  对任意请求 JSON 抽签
  php bin/draw.php replay <record.json>                           复现并校验历史记录
  php bin/draw.php serve                                          查看 HTTP 启动方式

测试: php tests/run.php
HELP
        );
        exit(2);
}
