<?php

declare(strict_types=1);

use TennisDraw\Draw\DrawService;
use TennisDraw\Draw\StagedDrawSession;
use TennisDraw\Tests\InMemoryRepository;

/**
 * 仪式化分步会话：逐阶段抽签、检查点回滚、末阶段 nonce 重抽的随机性与最终出记录。
 *
 * @return list<array{0:string,1:callable}>
 */
return [
    ['会话：按计划逐阶段完成并生成合法 staged 记录', function () {
        $players = Fixtures::players(10, ['CHN' => 3, 'ESP' => 3, 'USA' => 2, 'FRA' => 2], [
            7 => 'qualifier', 8 => 'qualifier', 9 => 'lucky_loser', 10 => 'lucky_loser',
        ]);
        $req = Fixtures::request(16, $players, seedCount: 4, depth: 1, optimize: false, seed: str_repeat('5a', 16));
        $session = StagedDrawSession::start($req);
        $st = $session->status();
        Assert::count(5, $st['plan']);
        Assert::equals('seed-fixed', $st['nextStage']['id']);

        $drawn = 0;
        while (!$session->status()['complete']) {
            $row = $session->next();
            $drawn++;
            Assert::true(isset($row['assignments']) && count($row['assignments']) > 0);
        }
        Assert::equals(5, $drawn);

        $record = $session->finalize(new DrawService());
        Assert::equals('staged', $record->mode);
        Assert::true($record->checksumMatches());
        Assert::count(16, $record->assignment);
        Assert::count(6, $record->byes);
        // 1/2 号固定
        Assert::equals('p001', $record->assignment[0]['playerId']);
        Assert::equals('p002', $record->assignment[15]['playerId']);
        // 各身份批次阶段都在审计中
        $phaseIds = array_column($record->phases, 'phase');
        Assert::contains('role-qualifier', implode(',', $phaseIds));
        Assert::contains('role-lucky_loser', implode(',', $phaseIds));
    }],

    ['会话：末阶段多次重抽在两个指定槽间产生随机变化（回溯不固化）', function () {
        $players = Fixtures::players(10, ['CHN' => 3, 'ESP' => 3, 'USA' => 2, 'FRA' => 2], [
            7 => 'qualifier', 8 => 'qualifier', 9 => 'lucky_loser', 10 => 'lucky_loser',
        ]);
        $req = Fixtures::request(16, $players, seedCount: 4, depth: 1, optimize: false, seed: str_repeat('6b', 16));
        $session = StagedDrawSession::start($req);
        $session->next(); // seed-fixed
        $firstTier = $session->next(); // seed-tier-2（3-4 档，槽 7/8）
        Assert::equals('seed-tier-2', $firstTier['phaseId']);
        $initial = $firstTier['assignments']['p003'];
        Assert::true(in_array($initial, [7, 8], true));

        $slotsSeen = [$initial];
        for ($i = 0; $i < 12; $i++) {
            $row = $session->redrawLast();
            Assert::equals('seed-tier-2', $row['phaseId']);
            $slotsSeen[] = $row['assignments']['p003'];
        }
        $distinct = array_unique($slotsSeen);
        sort($distinct);
        Assert::equals([7, 8], $distinct, '12 次重抽应覆盖 3/4 档两个位置，实际: ' . implode(',', $slotsSeen));
        // 重抽日志有记录，nonce 递增
        $log = $session->toArray()['redrawLog'];
        Assert::greaterThan(0, count($log));
        Assert::equals('redraw-last', $log[0]['action']);

        // 重抽后继续完成剩余阶段并出记录
        while (!$session->status()['complete']) {
            $session->next();
        }
        $record = $session->finalize(new DrawService());
        Assert::true($record->checksumMatches());
        Assert::count(6, $record->byes);
    }],

    ['会话：回滚到中间阶段后前缀作废、可重新抽签并完成', function () {
        $players = Fixtures::players(10, ['CHN' => 3, 'ESP' => 3, 'USA' => 2, 'FRA' => 2], [
            7 => 'qualifier', 8 => 'qualifier', 9 => 'lucky_loser', 10 => 'lucky_loser',
        ]);
        $req = Fixtures::request(16, $players, seedCount: 4, depth: 1, optimize: true,
            seed: str_repeat('7c', 16), extra: ['passes' => 4, 'restarts' => 1]);
        $session = StagedDrawSession::start($req);
        while (!$session->status()['complete']) {
            $session->next();
        }
        Assert::count(5, $session->status()['drawn']);

        // 回滚到 role-qualifier：保留前 3 阶段（fixed / tier2 / bye-field）
        $status = $session->rollbackTo('role-qualifier');
        Assert::count(3, $status['drawn']);
        Assert::equals('role-qualifier', $status['nextStage']['id']);

        // 回滚到不存在的阶段报错
        Assert::throws(\TennisDraw\DrawException::class, fn () => $session->rollbackTo('nope'));

        while (!$session->status()['complete']) {
            $session->next();
        }
        $record = $session->finalize(new DrawService());
        Assert::true($record->checksumMatches());
        Assert::equals('staged', $record->mode);
    }],

    ['会话：状态可 JSON 持久化到仓库并跨“请求”恢复', function () {
        $repo = new InMemoryRepository();
        $players = Fixtures::players(10, ['CHN' => 3, 'ESP' => 3, 'USA' => 2, 'FRA' => 2]);
        $req = Fixtures::request(16, $players, seedCount: 4, depth: 1, optimize: false, seed: str_repeat('8d', 16));
        $session = StagedDrawSession::start($req);
        $session->next();
        $repo->saveSession($session->id(), $session->toArray());

        // 模拟新请求：从仓库恢复
        $restored = StagedDrawSession::fromArray($repo->findSession($session->id()));
        Assert::equals(1, count($restored->status()['drawn']));
        while (!$restored->status()['complete']) {
            $restored->next();
        }
        $record = $restored->finalize(new DrawService(), $repo);
        Assert::notNull($repo->find($record->id));
        Assert::equals($record->id, $repo->findSession($restored->id())['finalRecordId']);
    }],
];
