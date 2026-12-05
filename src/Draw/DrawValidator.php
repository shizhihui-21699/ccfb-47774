<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

use TennisDraw\Bracket\BracketGeometry;
use TennisDraw\Bracket\SeedTier;
use TennisDraw\Model\DrawConfig;
use TennisDraw\Model\DrawRequest;

/**
 * 出签后的硬规则校验。任何一条不满足都说明引擎有 bug，应抛异常而不是把坏签表给裁判。
 */
final class DrawValidator
{
    /**
     * @param SeedTier[] $tiers
     * @param array<string,true> $byeRecipientIds
     * @return string[] 违规描述列表（空 = 通过）
     */
    public static function validate(
        AssignmentState $state,
        DrawRequest $request,
        DrawConfig $config,
        BracketGeometry $geo,
        array $tiers,
        array $byeRecipientIds,
    ): array {
        $errors = [];
        $s = $geo->size;
        $players = $request->normalizedPlayers();
        $pCount = count($players);
        $byeCount = $s - $pCount;

        // 1. 人数与签位
        if ($pCount > $s) {
            $errors[] = "参赛人数 {$pCount} 超过签位 {$s}";
        }
        if ($pCount < intdiv($s, 2)) {
            $errors[] = "参赛人数 {$pCount} 少于签位一半 " . intdiv($s, 2) . '，轮空规则无法表达';
        }

        // 2. 每个选手恰好占一个槽，槽位合法且不重复
        $seenPlayer = [];
        $seenSlot = [];
        foreach ($state->slotPlayer as $slot => $pid) {
            if ($slot < 0 || $slot >= $s) {
                $errors[] = "槽位越界: {$slot}";
                continue;
            }
            if (isset($seenSlot[$slot])) {
                $errors[] = "槽位 {$slot} 被重复占用";
            }
            $seenSlot[$slot] = true;
            if (!isset($state->playersById[$pid])) {
                $errors[] = "槽位 {$slot} 上的选手 {$pid} 不在名单中";
            }
            if (isset($seenPlayer[$pid])) {
                $errors[] = "选手 {$pid} 被分配到多个槽位";
            }
            $seenPlayer[$pid] = true;
        }
        foreach ($players as $p) {
            if (!isset($seenPlayer[$p->id])) {
                $errors[] = "选手 {$p->id}（{$p->name}）未被分配";
            }
        }

        // 3. 轮空槽数量与结构
        if (count($state->byeMarker) !== $byeCount) {
            $errors[] = "轮空槽数量 " . count($state->byeMarker) . " 与应为的 {$byeCount} 不一致";
        }
        $pairsWithBye = [];
        foreach ($state->byeMarker as $byeSlot => $recipientId) {
            $partner = $geo->pairPartner($byeSlot);
            if (isset($state->byeMarker[$partner])) {
                $errors[] = "首轮对中出现两个轮空槽: 位置 " . ($byeSlot + 1) . ' / ' . ($partner + 1);
            }
            $occupant = $state->playerAt($partner);
            if ($occupant === null) {
                $errors[] = "轮空槽位置 " . ($byeSlot + 1) . " 的搭档位置 " . ($partner + 1) . ' 没有选手';
                continue;
            }
            if ($occupant !== $recipientId) {
                $errors[] = "轮空标记的获得者 {$recipientId} 与搭档槽选手 {$occupant} 不一致";
            }
            if (!isset($byeRecipientIds[$occupant])) {
                $errors[] = "轮空给了排名前 {$byeCount} 之外的选手 {$occupant}（违反“轮空只给排名最高者”）";
            }
            $pairsWithBye[$geo->pairIndex($byeSlot)] = true;
        }
        // 每个轮空获得者的搭档必须是轮空槽
        foreach ($byeRecipientIds as $pid => $_) {
            $slot = $state->playerSlot[$pid] ?? null;
            if ($slot === null) {
                $errors[] = "轮空获得者 {$pid} 没有分配槽位";
                continue;
            }
            $partner = $geo->pairPartner($slot);
            if (!isset($state->byeMarker[$partner])) {
                $errors[] = "排名最高的轮空获得者 {$pid}（位置 " . ($slot + 1) . "）没有对应的轮空搭档";
            }
        }

        // 4. 种子位置结构
        $ranked = self::rankedPlayers($players);
        $k = $config->effectiveSeedCount($pCount);
        foreach ($tiers as $tier) {
            for ($r = $tier->rankStart; $r <= $tier->rankEnd; $r++) {
                $seedPlayer = $ranked[$r - 1] ?? null;
                if ($seedPlayer === null) {
                    $errors[] = "缺少第 {$r} 号种子";
                    continue;
                }
                $pid = $seedPlayer->id;
                $slot = $state->playerSlot[$pid] ?? null;
                if ($slot === null) {
                    $errors[] = "第 {$r} 号种子 {$pid} 未落位";
                    continue;
                }
                if ($tier->fixed) {
                    $expected = $tier->slots[0];
                    if ($slot !== $expected) {
                        $errors[] = "第 {$r} 号种子应固定在位置 " . ($expected + 1) . '，实际在 ' . ($slot + 1);
                    }
                } elseif (!in_array($slot, $tier->slots, true)) {
                    $errors[] = "第 {$r} 号种子落在档位 {$tier->label()} 指定区段之外（位置 " . ($slot + 1) . '）';
                }
                if (($state->seedRankByPlayer[$pid] ?? null) !== $r) {
                    $errors[] = "第 {$r} 号种子的 seedRank 标记错误";
                }
            }
        }
        // 1/2 号种子必须在两端且不同半区（上面 fixed 已覆盖槽位，这里再断言）
        if ($k >= 1 && ($state->playerSlot[$ranked[0]->id] ?? null) !== 0) {
            $errors[] = '1 号种子不在签表顶端位置 1';
        }
        if ($k >= 2 && ($state->playerSlot[$ranked[1]->id] ?? null) !== $s - 1) {
            $errors[] = '2 号种子不在签表底端位置 ' . $s;
        }

        return $errors;
    }

    /**
     * @param Player[] $players
     * @return Player[] 按排名升序（无排名排最后），排名相同按 id 稳定
     */
    public static function rankedPlayers(array $players): array
    {
        $list = array_values($players);
        usort($list, static function (\TennisDraw\Model\Player $a, \TennisDraw\Model\Player $b): int {
            $ra = $a->ranking ?? PHP_INT_MAX;
            $rb = $b->ranking ?? PHP_INT_MAX;
            if ($ra !== $rb) {
                return $ra <=> $rb;
            }
            return strcmp($a->id, $b->id);
        });
        return $list;
    }
}
