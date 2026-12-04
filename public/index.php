<?php

declare(strict_types=1);

/**
 * Tennis draw service — JSON HTTP endpoint (front controller).
 *
 * Run locally with the PHP built-in server:
 *   php -S 127.0.0.1:8090 public/index.php
 *
 * Routes:
 *   GET  /health        -> {"ok":true,"service":"tennis-draw",...}
 *   GET  /              -> short usage page
 *   POST /draw          -> draw, body: {"tournament":{"name":...},
 *                                       "config":{...}, "players":[...]}
 *   POST /              -> same as /draw
 *
 * Under Apache/PHP-FPM point the document root at /public; this file is the
 * single entry point (route via PATH_INFO or rewrite to /index.php).
 */

require __DIR__ . '/../src/autoload.php';

use TennisDraw\Draw\DrawConfig;
use TennisDraw\Draw\DrawEngine;
use TennisDraw\Draw\DrawException;

header('Content-Type: application/json; charset=utf-8');
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit(0);
}

if ($method === 'GET' && ($path === '/health' || $path === '/health.php')) {
    echo json_encode([
        'ok' => true,
        'service' => 'tennis-draw-service',
        'version' => '1.0.0',
        'php' => PHP_VERSION,
        'endpoints' => ['POST /draw' => 'run a draw'],
        'rules' => [
            'seeds_1_2_fixed_ends',
            'seeds_3_4_random_half_slots',
            'tiers_shuffled_into_section_slots',
            'same_country_lexicographic_early_round_separation',
            'byes_to_top_ranked_only',
            'qualifier_lucky_loser_separate_pools',
            'seeded_backtracking_with_retry_audit',
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit(0);
}

if ($method === 'GET' && $path === '/') {
    header('Content-Type: text/html; charset=utf-8');
    echo '<!doctype html><html lang="zh"><head><meta charset="utf-8"><title>网球抽签服务</title>'
        . '<style>body{font:15px/1.7 system-ui,sans-serif;max-width:760px;margin:40px auto;padding:0 16px;color:#1a1a1a}'
        . 'code,pre{background:#f4f4f5;padding:2px 6px;border-radius:4px}pre{padding:14px;overflow:auto}</style></head><body>'
        . '<h1>网球协会 · 赛事签表抽签服务</h1>'
        . '<p>POST <code>/draw</code>，JSON 请求体示例：</p>'
        . '<pre>{
  "tournament": {"name": "春季公开赛"},
  "config": {"bracketSize": 32, "seedCount": 8, "policy": "strict-r1", "maxAttempts": 16, "seed": 20261205},
  "players": [
    {"id": "P001", "name": "L. Moreau", "country": "FRA", "ranking": 1, "entryType": "direct"}
  ]
}</pre>'
        . '<p>健康检查：<a href="/health">/health</a>；命令行演示：<code>php bin/draw.php</code>；测试：<code>php tests/run.php</code>。</p>'
        . '</body></html>';
    exit(0);
}

if ($method !== 'POST' || !in_array($path, ['/draw', '/', '/index.php'], true)) {
    http_response_code(404);
    echo json_encode(['ok' => false, 'error' => 'Not Found', 'routes' => ['GET /health', 'POST /draw']], JSON_UNESCAPED_UNICODE);
    exit(0);
}

try {
    $raw = file_get_contents('php://input') ?: '';
    if ($raw === '') {
        throw new DrawException('请求体为空，请发送 JSON');
    }
    $payload = json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    if (!is_array($payload)) {
        throw new DrawException('请求体必须是 JSON 对象');
    }

    // Accept either {"players":[...], "config":{...}} or a bare players list.
    $players = isset($payload['players']) && is_array($payload['players'])
        ? $payload['players']
        : (array_is_list($payload) ? $payload : []);
    if ($players === []) {
        throw new DrawException('缺少 players 数组');
    }

    $configArray = is_array($payload['config'] ?? null) ? $payload['config'] : [];
    if (isset($payload['tournament']['name']) && !isset($configArray['tournamentName'])) {
        $configArray['tournamentName'] = (string) $payload['tournament']['name'];
    }
    $config = DrawConfig::fromArray($configArray);

    $result = (new DrawEngine())->draw($players, $config);

    http_response_code(200);
    echo json_encode(['ok' => true, 'result' => $result->toArray()], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit(0);
} catch (DrawException $e) {
    http_response_code(422);
    echo json_encode([
        'ok' => false,
        'error' => $e->getMessage(),
        'errors' => $e->errors,
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit(0);
} catch (\Throwable $e) {
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'error' => 'internal error: ' . $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE);
    exit(0);
}
