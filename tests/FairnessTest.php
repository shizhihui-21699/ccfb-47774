<?php

declare(strict_types=1);

use TennisDraw\Bracket\BracketGeometry;
use TennisDraw\Bracket\SeedPlacement;
use TennisDraw\Draw\AssignmentState;
use TennisDraw\Draw\StagePlacer;
use TennisDraw\Model\DrawConfig;
use TennisDraw\Model\Player;
use TennisDraw\Random\XorShiftRng;

/**
 * 随机公平性：档内抽签的边缘分布必须均匀（统计容差），
 * 且端到端多次抽签中 1/2 号位置恒定、3/4 档只在指定两槽。
 *
 * @return list<array{0:string,1:callable}>
 */
return [
    ['公平性：3-4 档经生产 CSP 路径后两名种子在两槽上近似均匀', function () {
        $g = new BracketGeometry(32);
        $tier = SeedPlacement::tiers($g, 4)[2]; // slots [15,16]
        $p3 = new Player('p003', '三号', 'USA', 3);
        $p4 = new Player('p004', '四号', 'FRA', 4);
        $config = new DrawConfig(drawSize: 32, optimize: false);
        $trials = 4000;
        $p3At15 = 0;
        $p4At16 = 0;
        for ($i = 0; $i < $trials; $i++) {
            $seed = substr(hash('sha256', "fair-34-{$i}"), 0, 32);
            $rng = new XorShiftRng($seed);
            $state = new AssignmentState($g, [$p3, $p4]);
            $res = StagePlacer::placeSeedTier($tier, [3 => $p3, 4 => $p4], $state, [], $g, $rng, $config);
            if ($res->assignments['p003'] === 15) {
                $p3At15++;
            }
            if ($res->assignments['p004'] === 16) {
                $p4At16++;
            }
        }
        $freq3 = $p3At15 / $trials;
        $freq4 = $p4At16 / $trials;
        // 二项分布标准差约 0.0079；放宽容差到 ±0.05（约 6σ 内几乎不会 flaky）
        Assert::inRange(0.45, 0.55, $freq3, "3号落槽15频率 {$freq3} 偏离 0.5");
        Assert::inRange(0.45, 0.55, $freq4, "4号落槽16频率 {$freq4} 偏离 0.5");
    }],

    ['公平性：5-8 档每颗种子在 4 个指定槽上近似均匀', function () {
        $g = new BracketGeometry(32);
        $tier = SeedPlacement::tiers($g, 8)[3]; // slots [7,8,23,24]
        $players = [];
        $byRank = [];
        for ($r = 5; $r <= 8; $r++) {
            $p = new Player('p00' . $r, "种子{$r}", ['ARG', 'GBR', 'JPN', 'ITA'][$r - 5], $r);
            $players[] = $p;
            $byRank[$r] = $p;
        }
        $config = new DrawConfig(drawSize: 32, optimize: false);
        $trials = 2400;
        $counts = array_fill_keys(['p005', 'p006', 'p007', 'p008'], array_fill(0, 4, 0));
        foreach ($tier->slots as $idx => $slot) {
            $slotIndex[$slot] = $idx;
        }
        for ($i = 0; $i < $trials; $i++) {
            $seed = substr(hash('sha256', "fair-58-{$i}"), 0, 32);
            $rng = new XorShiftRng($seed);
            $state = new AssignmentState($g, $players);
            $res = StagePlacer::placeSeedTier($tier, $byRank, $state, [], $g, $rng, $config);
            foreach ($res->assignments as $pid => $slot) {
                $counts[$pid][$slotIndex[$slot]]++;
            }
        }
        foreach ($counts as $pid => $c) {
            foreach ($c as $slotIdx => $n) {
                $freq = $n / $trials;
                Assert::inRange(0.19, 0.31, $freq, "{$pid} 落槽序{$slotIdx} 频率 {$freq} 偏离 0.25");
            }
        }
    }],

    ['公平性：XorShiftRng 洗牌满足排列覆盖且可复现', function () {
        $r1 = new XorShiftRng('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
        $r2 = new XorShiftRng('aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
        $items = range(0, 9);
        Assert::equals($r1->shuffle($items), $r2->shuffle($items));
        $r3 = new XorShiftRng('bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb');
        $seen = [];
        for ($i = 0; $i < 200; $i++) {
            $s = $r3->shuffle($items);
            Assert::count(10, $s);
            sort($s);
            Assert::equals($items, $s);
            $seen[implode(',', $r3->shuffle($items))] = true;
        }
        Assert::greaterThan(50, count($seen), '200 次洗牌应产生大量不同排列');
    }],
];
