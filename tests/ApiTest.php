<?php

declare(strict_types=1);

use TennisDraw\Http\ApiRouter;
use TennisDraw\Tests\InMemoryRepository;

/**
 * HTTP/JSON 路由层测试（直接调用路由器，不起 socket）。
 *
 * @return list<array{0:string,1:callable}>
 */
return [
    ['API：healthz 与一次性抽签/查询/复现/校验', function () {
        $repo = new InMemoryRepository();
        $router = new ApiRouter($repo);

        $h = $router->dispatch('GET', '/healthz');
        Assert::equals(200, $h['status']);
        Assert::true($h['body']['ok']);

        $samplePath = dirname(__DIR__) . '/examples/sample_request.json';
        $body = json_decode((string) file_get_contents($samplePath), true, 512, JSON_THROW_ON_ERROR);

        $created = $router->dispatch('POST', '/api/draws', $body);
        Assert::equals(201, $created['status'], json_encode($created['body'], JSON_UNESCAPED_UNICODE));
        $rec = $created['body'];
        Assert::true(preg_match('/^draw_[0-9a-f]{16}$/', $rec['id']) === 1);
        Assert::count(32, $rec['assignment']);
        Assert::equals(4, count($rec['byes']));
        Assert::true(strlen($rec['checksum']) === 64);

        $id = $rec['id'];
        $got = $router->dispatch('GET', "/api/draws/{$id}");
        Assert::equals(200, $got['status']);
        Assert::equals($id, $got['body']['id']);

        $list = $router->dispatch('GET', '/api/draws');
        Assert::equals(200, $list['status']);
        Assert::count(1, $list['body']['draws']);

        $replay = $router->dispatch('POST', "/api/draws/{$id}/replay");
        Assert::equals(200, $replay['status']);
        Assert::true($replay['body']['verified'], json_encode($replay['body'], JSON_UNESCAPED_UNICODE));

        $verify = $router->dispatch('POST', "/api/draws/{$id}/verify");
        Assert::equals(200, $verify['status']);
        Assert::true($verify['body']['checksumMatches']);

        $redraw = $router->dispatch('POST', "/api/draws/{$id}/redraw");
        Assert::equals(201, $redraw['status']);
        Assert::equals($id, $redraw['body']['redrawOf']);
    }],

    ['API：错误映射为 4xx，未知记录 404', function () {
        $router = new ApiRouter(new InMemoryRepository());
        $bad = ['eventName' => '坏赛事', 'config' => ['drawSize' => 30], 'players' => []];
        $res = $router->dispatch('POST', '/api/draws', $bad);
        Assert::equals(400, $res['status']);
        Assert::equals('BAD_CONFIG', $res['body']['error']);

        $missing = $router->dispatch('GET', '/api/draws/draw_nope');
        Assert::equals(404, $missing['status']);

        $unknownRoute = $router->dispatch('DELETE', '/api/nope');
        Assert::equals(404, $unknownRoute['status']);
    }],

    ['API：仪式会话完整流程（创建→逐阶段→回滚→完成）经仓库持久化', function () {
        $repo = new InMemoryRepository();
        $router = new ApiRouter($repo);
        $players = Fixtures::players(10, ['CHN' => 3, 'ESP' => 3, 'USA' => 2, 'FRA' => 2], [
            7 => 'qualifier', 8 => 'qualifier', 9 => 'lucky_loser', 10 => 'lucky_loser',
        ]);
        $req = Fixtures::request(16, $players, seedCount: 4, depth: 1, optimize: false, seed: str_repeat('9e', 16));
        $create = $router->dispatch('POST', '/api/sessions', $req->toArray());
        Assert::equals(201, $create['status'], json_encode($create['body'], JSON_UNESCAPED_UNICODE));
        $sid = $create['body']['id'];
        Assert::false($create['body']['complete']);

        // 抽两个阶段后回滚到 seed-fixed（清空已抽），再一路抽到完成
        $router->dispatch('POST', "/api/sessions/{$sid}/next");
        $router->dispatch('POST', "/api/sessions/{$sid}/next");
        $rb = $router->dispatch('POST', "/api/sessions/{$sid}/rollback", ['stageId' => 'seed-fixed']);
        Assert::equals(200, $rb['status']);
        Assert::count(0, $rb['body']['drawn']);

        $guard = 0;
        while (true) {
            $st = $router->dispatch('GET', "/api/sessions/{$sid}");
            if ($st['body']['complete']) {
                break;
            }
            $next = $router->dispatch('POST', "/api/sessions/{$sid}/next");
            Assert::equals(200, $next['status'], json_encode($next['body'], JSON_UNESCAPED_UNICODE));
            if (++$guard > 20) {
                throw new \AssertionError('会话阶段死循环');
            }
        }
        $final = $router->dispatch('POST', "/api/sessions/{$sid}/finalize");
        Assert::equals(201, $final['status'], json_encode($final['body'], JSON_UNESCAPED_UNICODE));
        Assert::true(strlen($final['body']['checksum'] ?? '') === 64);
        Assert::equals('staged', $final['body']['mode']);

        // 会话 finalize 已把正式记录入库，校验端点应通过
        $verify = $router->dispatch('POST', "/api/draws/{$final['body']['id']}/verify");
        Assert::equals(200, $verify['status']);
        Assert::true($verify['body']['checksumMatches']);

        $after = $router->dispatch('GET', "/api/sessions/{$sid}");
        Assert::equals($final['body']['id'], $after['body']['finalRecordId']);
    }],

    ['API：会话重抽末阶段端点可用', function () {
        $repo = new InMemoryRepository();
        $router = new ApiRouter($repo);
        $players = Fixtures::players(10, ['CHN' => 3, 'ESP' => 3, 'USA' => 2, 'FRA' => 2]);
        $req = Fixtures::request(16, $players, seedCount: 4, depth: 1, optimize: false, seed: str_repeat('af', 16));
        $create = $router->dispatch('POST', '/api/sessions', $req->toArray());
        $sid = $create['body']['id'];
        $router->dispatch('POST', "/api/sessions/{$sid}/next");
        $router->dispatch('POST', "/api/sessions/{$sid}/next"); // 到 3-4 档
        $redraw = $router->dispatch('POST', "/api/sessions/{$sid}/redraw-last");
        Assert::equals(200, $redraw['status'], json_encode($redraw['body'], JSON_UNESCAPED_UNICODE));
        Assert::equals('seed-tier-2', $redraw['body']['stage']['phaseId']);
    }],
];
