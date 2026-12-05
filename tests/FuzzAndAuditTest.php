<?php

declare(strict_types=1);

use TennisDraw\Draw\DrawService;
use TennisDraw\Draw\DrawRecord;
use TennisDraw\Model\DrawConfig;
use TennisDraw\Model\Player;

/**
 * 随机场景模糊测试：多种签位/人数/国家集中度/身份混合下，
 * 引擎必须始终产出满足全部硬规则、可校验、可复现的记录。
 *
 * @return list<array{0:string,1:callable}>
 */
return [
    ['模糊：24 组随机场景全部满足不变量且可复现', function () {
        $svc = new DrawService();
        $scenarios = [];
        $seed = 12345;
        for ($i = 0; $i < 24; $i++) {
            // 确定性伪随机（不用 Date/random 于测试逻辑外）
            $seed = ($seed * 1103515245 + 12345) & 0x7fffffff;
            $sizeChoices = [8, 16, 32, 64];
            $size = $sizeChoices[$seed % count($sizeChoices)];
            $minP = intdiv($size, 2);
            $pCount = $minP + ($seed >> 3) % ($size - $minP + 1); // [S/2, S]
            // 国家集中度随机：1~8 个国家，分配保证总人数 = pCount
            $countryCount = 1 + ($seed >> 5) % min(8, $pCount);
            $alloc = array_fill(0, $countryCount, 1);
            $left = $pCount - $countryCount;
            $x = $seed;
            while ($left > 0) {
                $x = ($x * 1103515245 + 12345) & 0x7fffffff;
                $c = $x % $countryCount;
                $add = min(1 + ($x >> 4) % max(1, min(5, $left)), $left);
                $alloc[$c] += $add;
                $left -= $add;
            }
            $plan = [];
            for ($c = 0; $c < $countryCount; $c++) {
                $plan['C' . str_pad((string) ($c + 1), 2, '0', STR_PAD_LEFT)] = $alloc[$c];
            }

            $roleMap = [];
            for ($r = 1; $r <= $pCount; $r++) {
                $x = ($seed + $r * 7919) % 100;
                if ($x < 8) {
                    $roleMap[$r] = 'qualifier';
                } elseif ($x < 12) {
                    $roleMap[$r] = 'lucky_loser';
                }
            }
            $players = Fixtures::players($pCount, $plan, $roleMap);
            $depth = ($seed >> 11) % 3; // 0..2（不超过 k）
            $depth = min($depth, (int) log($size, 2));
            $seedChoices = [null, 1, 2, 4, intdiv($size, 4)];
            $seedChoice = $seedChoices[$seed % count($seedChoices)];
            $req = Fixtures::request(
                $size, $players,
                seedCount: $seedChoice !== null ? min($seedChoice, $pCount) : null,
                depth: $depth,
                optimize: ($i % 2 === 0),
                seed: substr(hash('sha256', "fuzz-{$i}"), 0, 32),
                extra: ['passes' => 4, 'restarts' => 1]
            );
            $record = $svc->generate($req);
            $scenarios[] = [$req, $record];

            // 显式不变量
            Assert::count($size, $record->assignment, "场景{$i} 行数");
            $playerRows = array_filter($record->assignment, static fn ($row) => empty($row['bye']));
            Assert::count($pCount, $playerRows, "场景{$i} 选手行数");
            $seen = [];
            foreach ($record->assignment as $row) {
                if (!empty($row['bye'])) {
                    continue;
                }
                Assert::false(isset($seen[$row['playerId']]), "场景{$i} 选手重复 {$row['playerId']}");
                $seen[$row['playerId']] = true;
            }
            // 校验和自洽
            Assert::true($record->checksumMatches(), "场景{$i} checksum");
            // 复现
            $replay = $svc->replay($record);
            Assert::true($replay['verified'], "场景{$i} replay 失败: " . json_encode($replay));
        }
        Assert::greaterThan(0, count($scenarios));
    }],

    ['审计：篡改签表行后校验和/复现能发现', function () {
        $svc = new DrawService();
        $r = $svc->generate(Fixtures::sample32(), '0123456789abcdef0123456789abcdef');
        Assert::true($r->checksumMatches());
        $tampered = DrawRecord::fromArray($r->toArray());
        // 直接改内部行（模拟存储篡改）
        $arr = $tampered->toArray();
        $arr['assignment'][2]['playerId'] = 'p999';
        $tampered2 = DrawRecord::fromArray($arr);
        Assert::false($tampered2->checksumMatches());
        $replay = $svc->replay($tampered2);
        Assert::false($replay['verified']);
        Assert::false($replay['assignmentMatch']);
    }],

    ['重抽：redraw 生成新种子与关联，且各自可复现', function () {
        $repo = new TennisDraw\Tests\InMemoryRepository();
        $svc = new DrawService($repo);
        $r1 = $svc->generate(Fixtures::sample32(), 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
        $r2 = $svc->redraw($r1, 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb');
        Assert::equals($r1->id, $r2->redrawOf);
        Assert::notEquals($r1->id, $r2->id);
        Assert::notEquals($r1->checksum, $r2->checksum);
        Assert::true($svc->replay($r1)['verified']);
        Assert::true($svc->replay($r2)['verified']);
        Assert::same($r1, $repo->find($r1->id));
        Assert::same($r2, $repo->find($r2->id));
        Assert::count(2, $repo->all());
    }],

    ['审计记录包含完整策略说明、阶段流种子与阶梯', function () {
        $r = (new DrawService())->generate(Fixtures::sample32(), '0123456789abcdef0123456789abcdef');
        foreach (['seedStructureHard', 'byeRule', 'batchSeparation', 'tradeoff', 'backtracking', 'seedDrawFairness'] as $key) {
            Assert::true(isset($r->policy[$key]), "policy 缺少 {$key}");
        }
        Assert::greaterThan(0, count($r->phases));
        foreach ($r->phases as $p) {
            Assert::true(preg_match('/^[0-9a-f]{32}$/', $p['rngStreamSeed']) === 1 || $p['rngStreamSeed'] === 'fixed',
                "阶段流种子异常: {$p['rngStreamSeed']}");
        }
        Assert::true(isset($r->optimization['costBefore'], $r->optimization['costAfter']));
    }],
];
