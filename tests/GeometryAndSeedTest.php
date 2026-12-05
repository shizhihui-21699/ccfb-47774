<?php

declare(strict_types=1);

use TennisDraw\Bracket\BracketGeometry;
use TennisDraw\Bracket\SeedPlacement;
use TennisDraw\DrawException;

/**
 * 签表几何与标准种子位置表。
 *
 * @return list<array{0:string,1:callable}>
 */
return [
    ['几何：首轮配对与相遇轮次正确', function () {
        $g = new BracketGeometry(32);
        Assert::equals(5, $g->rounds);
        Assert::equals(1, $g->meetingRound(0, 1));   // 位置1 vs 2 = 首轮
        Assert::equals(2, $g->meetingRound(0, 2));   // 位置1 vs 3 = 第二轮
        Assert::equals(3, $g->meetingRound(0, 7));   // 位置1 vs 8 = 1/4决赛
        Assert::equals(4, $g->meetingRound(0, 15));  // 位置1 vs 16 = 半决赛
        Assert::equals(5, $g->meetingRound(0, 31));  // 位置1 vs 32 = 决赛
        Assert::equals(1, $g->pairPartner(0));       // 位置 1 的首轮搭档是位置 2（槽 1）
        Assert::equals(0, $g->pairPartner(1));
    }],

    ['几何：XOR 配对对称性与区段编号', function () {
        foreach ([2, 4, 8, 16, 32, 64, 128] as $s) {
            $g = new BracketGeometry($s);
            for ($slot = 0; $slot < $s; $slot++) {
                $p = $g->pairPartner($slot);
                Assert::equals($slot, $g->pairPartner($p), "配对不对称 slot={$slot} S={$s}");
                Assert::equals(1, $g->meetingRound($slot, $p), "首轮对应 h=1 slot={$slot}");
                Assert::equals($slot >> 1, $g->pairIndex($slot));
            }
            Assert::equals($s >> 1, $g->sectionCountAtDepth(1));
            Assert::equals(1, $g->sectionCountAtDepth($g->rounds));
        }
    }],

    ['几何：非法签位被拒绝', function () {
        Assert::throws(DrawException::class, fn () => new BracketGeometry(30));
        Assert::throws(DrawException::class, fn () => new BracketGeometry(1));
    }],

    ['种子表 S=32：各档指定位置集合与标准惯例一致', function () {
        $g = new BracketGeometry(32);
        $tiers = SeedPlacement::tiers($g, 16);
        $byId = [];
        foreach ($tiers as $t) {
            $byId[$t->id] = $t;
        }
        Assert::equals([0], $byId[0]->slots);                 // 1 号 -> 位置 1
        Assert::equals([31], $byId[1]->slots);                // 2 号 -> 位置 32
        Assert::equals([15, 16], $byId[2]->slots);            // 3-4 -> 位置 16/17
        Assert::equals([7, 8, 23, 24], $byId[3]->slots);      // 5-8
        Assert::equals([3, 4, 11, 12, 19, 20, 27, 28], $byId[4]->slots); // 9-16

        // 所有档槽位互不重叠，且数量覆盖种子数
        $all = [];
        foreach ($tiers as $t) {
            foreach ($t->slots as $s) {
                Assert::false(isset($all[$s]), "槽位 {$s} 被多个档位占用");
                $all[$s] = true;
            }
            Assert::true(count($t->slots) >= $t->seedCount());
        }
        Assert::equals(16, count($all));
    }],

    ['种子表：3/4 档两个位置分属两个半区且互为中央边界', function () {
        foreach ([16 => [7, 8], 32 => [15, 16], 64 => [31, 32], 128 => [63, 64]] as $s => $expect) {
            $g = new BracketGeometry($s);
            $tiers = SeedPlacement::tiers($g, 4);
            $t34 = $tiers[2];
            $slots = $t34->slots;
            sort($slots);
            Assert::equals($expect, $slots, "S={$s} 的 3/4 档");
            // 一个在上半区（< S/2），一个在下半区
            Assert::true($slots[0] < $s / 2);
            Assert::true($slots[1] >= $s / 2);
            // 两槽的选手最早只能在决赛相遇（LCA 高度 = k）
            Assert::equals($g->rounds, $g->meetingRound($slots[0], $slots[1]));
        }
    }],

    ['种子表：不满员的最后一档返回完整区段池', function () {
        $g = new BracketGeometry(32);
        $tiers = SeedPlacement::tiers($g, 10); // 10 号种子落在 9-16 档（池 8 槽）
        $last = end($tiers);
        Assert::equals(9, $last->rankStart);
        Assert::equals(10, $last->rankEnd);
        Assert::equals(2, $last->seedCount());
        Assert::equals(8, count($last->slots)); // 候选区段完整保留，抽签时取 2
    }],

    ['种子表：档位保证同档种子的最早相遇轮次不早于规则递进', function () {
        // 5-8 档任一槽与同 quarter 的前四种子槽，最早相遇为 QF(h=3 for S=32)
        $g = new BracketGeometry(32);
        $tiers = SeedPlacement::tiers($g, 8);
        $seedSlot = [];
        foreach ($tiers as $t) {
            for ($r = $t->rankStart; $r <= $t->rankEnd; $r++) {
                // 规范参照位置（确定性）
                $seedSlot[$r] = SeedPlacement::canonicalSlot($g, $r);
            }
        }
        // 1 号(槽0) 与 5-8 档所有槽的相遇轮次 >= 3（QF 或更晚）
        foreach ($tiers[3]->slots as $s) {
            Assert::true($g->meetingRound(0, $s) >= 3, "1号与5-8槽 {$s} 过早相遇");
        }
        // 1 号与 3/4 档槽最早半决赛 h=4
        foreach ($tiers[2]->slots as $s) {
            Assert::true(in_array($g->meetingRound(0, $s), [4, 5], true));
        }
    }],
];
