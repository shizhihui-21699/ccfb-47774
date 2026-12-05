<?php

declare(strict_types=1);

require __DIR__ . '/../src/bootstrap.php';

use TennisDraw\Http\ApiRouter;
use TennisDraw\Storage\FileDrawRepository;

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = $_SERVER['REQUEST_URI'] ?? '/';

$raw = file_get_contents('php://input');
$body = null;
if ($raw !== false && $raw !== '') {
    $decoded = json_decode($raw, true);
    if (is_array($decoded)) {
        $body = $decoded;
    } else {
        http_response_code(400);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['error' => 'BAD_JSON', 'message' => '请求体不是合法 JSON'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

$repo = new FileDrawRepository();
$router = new ApiRouter($repo);
$result = $router->dispatch($method, $path, $body);

http_response_code($result['status']);
header('Content-Type: application/json; charset=utf-8');
header('X-Draw-Service: tennis-draw/1');
echo json_encode($result['body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
