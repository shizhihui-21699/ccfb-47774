<?php

declare(strict_types=1);

use TennisDraw\Draw\BatchAssigner;
use TennisDraw\Draw\DrawService;
use TennisDraw\Draw\InfeasibleDrawException;
use TennisDraw\Draw\SeparationCost;
use TennisDraw\Bracket\BracketGeometry;
use TennisDraw\Draw\AssignmentState;
use TennisDraw\Model\DrawConfig;
use TennisDraw\Model\Player;
use TennisDraw\Random\XorShiftRng;
use TennisDraw\DrawException;

/**
 * 轮空规则、配置校验、同国分离策略与回溯阶梯。
 *
 * @return list<array{0:string,1:callable}>
 */
return [
    ['轮空：32签28人 => 4个轮空只给前4号种子且配对结构正确', function () {
        $req = Fixtures::sample32();
        $svc = new DrawService();
        $r = $svc->generate($req);
        Assert::count(4, $r->byes);
        $recipientIds = array_map(static fn ($b) => $b['playerId'], $r->byes);
        sort($recipientIds);
        Assert::equals(['p001', 'p002', 'p003', 'p004'], $recipientIds);

        $bySlot = [];
        foreach ($r->assignment as $row) {
            $bySlot[$row['slot']] = $row;
        }
        foreach ($r->byes as $bye) {
            $bs = $bye['byeSlot'];
            $partner = ($bs ^ 1);
            $partnerRow = $bySlot[$partner];
            Assert::false(!empty($partnerRow['bye']), '轮空槽的搭档必须是真实选手');
            Assert::equals($bye['playerId'], $partnerRow['playerId'], '轮空获得者与搭档槽选手一致');
            // 同对不能有第二个轮空
            Assert::true(empty($bySlot[$partner]['bye']));
        }
        // 每个槽位恰好一行
        Assert::count(32, $r->assignment);
        $playersAssigned = array_filter($r->assignment, static fn ($row) => empty($row['bye']));
        Assert::count(28, $playersAssigned);
    }],

    ['轮空：16签10人 => 6轮空覆盖种子与非种子 Top6，含 bye-field 批次', function () {
        $players = Fixtures::players(10, ['CHN' => 3, 'ESP' => 3, 'USA' => 2, 'FRA' => 2]);
        $req = Fixtures::request(16, $players, seedCount: 4, depth: 1, optimize: false, seed: str_repeat('ab', 16));
        $r = (new DrawService())->generate($req);
        Assert::count(6, $r->byes);
        $top6 = ['p001', 'p002', 'p003', 'p004', 'p005', 'p006'];
        $got = array_map(static fn ($b) => $b['playerId'], $r->byes);
        sort($got);
        Assert::equals($top6, $got);
        // 阶段里应出现 field-bye
        $phaseIds = array_column($r->phases, 'phase');
        Assert::contains('field-bye', implode(',', $phaseIds));
    }],

    ['轮空：人数恰好为签位一半时所有首轮对都是“一人一轮空”', function () {
        $players = Fixtures::players(8, ['CHN' => 2, 'ESP' => 2, 'USA' => 2, 'FRA' => 2]);
        $req = Fixtures::request(16, $players, seedCount: 4, depth: 0, optimize: false, seed: str_repeat('cd', 16));
        $r = (new DrawService())->generate($req);
        Assert::count(8, $r->byes);
        $bySlot = [];
        foreach ($r->assignment as $row) {
            $bySlot[$row['slot']] = $row;
        }
        for ($j = 0; $j < 8; $j++) {
            $a = 2 * $j;
            $b = $a + 1;
            $aBye = !empty($bySlot[$a]['bye']);
            $bBye = !empty($bySlot[$b]['bye']);
            Assert::true($aBye !== $bBye, "首轮对 {$j} 必须恰有一个轮空槽");
        }
    }],

    ['轮空：满员无轮空', function () {
        $players = Fixtures::players(16);
        $req = Fixtures::request(16, $players, seedCount: 4, depth: 1, optimize: false, seed: str_repeat('ef', 16));
        $r = (new DrawService())->generate($req);
        Assert::count(0, $r->byes);
        Assert::count(16, array_filter($r->assignment, static fn ($row) => empty($row['bye'])));
    }],

    ['配置校验：人数少于签位一半给出可操作错误', function () {
        $players = Fixtures::players(12);
        $req = Fixtures::request(32, $players, seedCount: 4);
        Assert::throws(DrawException::class, fn () => (new DrawService())->generate($req));
        Assert::equals(16, DrawConfig::recommendedSize(12));
    }],

    ['配置校验：非 2 幂签位/非法种子数/重复选手被拒绝', function () {
        Assert::throws(DrawException::class, fn () => new DrawConfig(drawSize: 30));
        Assert::throws(DrawException::class, fn () => new DrawConfig(drawSize: 32, seedCount: 99));
        $dup = [
            new Player('p1', '甲', 'CHN', 1),
            new Player('p1', '乙', 'CHN', 2),
        ];
        Assert::throws(DrawException::class, fn () => Fixtures::request(8, $dup));
    }],

    ['同国分离：可行场景下首轮同国对阵被 CSP 硬性消除', function () {
        // 16 签满员；AAA 国只有排名1（1号种子固定位置1）与排名16两人，其余各国唯一
        $players = [];
        for ($i = 1; $i <= 16; $i++) {
            $country = ($i === 1 || $i === 16) ? 'AAA' : 'C' . str_pad((string) $i, 3, '0', STR_PAD_LEFT);
            $players[] = new Player(
                'p' . str_pad((string) $i, 3, '0', STR_PAD_LEFT),
                "选手{$i}", $country, $i
            );
        }
        for ($seedIdx = 0; $seedIdx < 12; $seedIdx++) {
            $seed = substr(hash('sha256', "r1-sep-{$seedIdx}"), 0, 32);
            $req = Fixtures::request(16, $players, seedCount: 4, depth: 1, optimize: false, seed: $seed);
            $r = (new DrawService())->generate($req);
            Assert::equals(0, $r->cost[1], "seed#{$seedIdx} 出现首轮同国: " . json_encode($r->cost));
            // 1 号固定位置 1（槽 0）
            Assert::equals('p001', $r->assignment[0]['playerId']);
            Assert::equals(1, $r->assignment[0]['seedRank']);
            // 排名16 的 AAA 选手不得落在位置 2（槽 1，1 号的首轮搭档）
            $slotOf = [];
            foreach ($r->assignment as $row) {
                if ($row['playerId'] !== null) {
                    $slotOf[$row['playerId']] = $row['slot'];
                }
            }
            Assert::true(!in_array($slotOf['p016'], [0, 1], true), 'p016 与 p001 同处首轮对');
        }
    }],

    ['同国分离：一国人数超过深度容量时阶梯放宽并记录', function () {
        // 8 签 8 人全部来自 A 国：D=1 需要 8 个首轮对但每对至多1人 => 必然失败，放宽到 D=0
        $players = Fixtures::players(8, ['AAA' => 8]);
        $req = Fixtures::request(8, $players, seedCount: 2, depth: 1, optimize: false, seed: str_repeat('12', 16));
        $r = (new DrawService())->generate($req);
        Assert::equals(0, $r->policy['protectionDepthAchieved']);
        $depths = array_column($r->ladder, 'depth');
        Assert::contains('1', implode(',', $depths));
        $lastStep = $r->ladder[count($r->ladder) - 1];
        Assert::equals('success', $lastStep['status']);
        // 结果仍然完整合法（服务内部校验通过才会返回）
        Assert::count(8, $r->assignment);
    }],

    ['回溯：批次 CSP 在容量不足时抛 Infeasible 而非返回重复槽', function () {
        $g = new BracketGeometry(8);
        $state = new AssignmentState($g, Fixtures::players(5, ['A' => 5]));
        $players = Fixtures::players(5, ['A' => 5]);
        $rng = new XorShiftRng(str_repeat('09', 16));
        // 池只有 4 个槽且深度1（首轮对）容量最多 2 个 A 国人
        Assert::throws(InfeasibleDrawException::class, fn () => BatchAssigner::assign(
            $players, [0, 1, 2, 3], $state, 1, $rng, 10000
        ));
    }],

    ['优化器：同种子请求开启优化后字典序代价不劣于纯约束结果', function () {
        $plan = ['CHN' => 7, 'ESP' => 4, 'USA' => 4, 'FRA' => 3, 'ARG' => 3, 'GBR' => 2, 'JPN' => 2, 'ITA' => 2, 'GER' => 1];
        $roles = [17 => 'qualifier', 19 => 'qualifier', 20 => 'qualifier', 23 => 'lucky_loser', 24 => 'qualifier', 25 => 'lucky_loser', 26 => 'qualifier', 27 => 'lucky_loser', 28 => 'qualifier'];
        $players = Fixtures::players(28, $plan, $roles);
        $rawReq = Fixtures::request(32, $players, seedCount: 8, depth: 1, optimize: false,
            seed: '0123456789abcdef0123456789abcdef');
        $optReq = Fixtures::request(32, $players, seedCount: 8, depth: 1, optimize: true,
            seed: '0123456789abcdef0123456789abcdef', extra: ['passes' => 12, 'restarts' => 3]);
        $svc = new DrawService();
        $raw = $svc->generate($rawReq);
        $opt = $svc->generate($optReq);
        $cmp = SeparationCost::compare($opt->cost, $raw->cost);
        Assert::true($cmp <= 0, "优化后代价应字典序不劣：raw=" . json_encode($raw->cost) . " opt=" . json_encode($opt->cost));
        Assert::greaterThan(0, $opt->optimization['acceptedSwaps']);
        Assert::lessThan($opt->optimization['scoreBefore'], $opt->optimization['scoreAfter']);
        // 关键硬规则在优化后依然成立：1/2 号位置不变
        Assert::equals('p001', $opt->assignment[0]['playerId']);
        Assert::equals('p002', $opt->assignment[31]['playerId']);
    }],
];
