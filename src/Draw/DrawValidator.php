<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

/**
 * Independent rule checker for a finished DrawResult. The engine runs it before
 * returning and the test suite uses it as the oracle for "is this draw legal".
 * Every structural rule from the requirements is checked here.
 *
 * @return string[] list of violations (empty == valid)
 */
final class DrawValidator
{
    public static function errors(DrawResult $r): array
    {
        $errors = [];
        $n = $r->bracketSize;
        $sCount = $r->config->resolvedSeedCount();
        $byId = $r->playersById;

        if (!BracketTemplate::isPowerOfTwo($n)) {
            $errors[] = "签位 {$n} 不是 2 的幂";
        }
        if ($sCount < 2 || $sCount > $n) {
            $errors[] = "种子数 {$sCount} 非法";
        }

        // --- Slot completeness and unique player usage ---------------------
        $used = [];
        $byeCount = 0;
        for ($s = 1; $s <= $n; $s++) {
            $occ = $r->slotPlayer[$s] ?? null;
            if ($occ === null) {
                $errors[] = "位置 {$s} 为空";
            } elseif ($occ === SolverState::BYE) {
                $byeCount++;
            } elseif (!isset($byId[$occ])) {
                $errors[] = "位置 {$s} 引用了未知玩家 {$occ}";
            } elseif (isset($used[$occ])) {
                $errors[] = "玩家 {$occ} 同时出现在位置 {$used[$occ]} 和 {$s}";
            } else {
                $used[$occ] = $s;
            }
        }
        foreach ($r->players as $p) {
            if (!isset($used[$p->id])) {
                $errors[] = "玩家 {$p->id} ({$p->name}) 没有进入签表";
            }
        }

        // --- Seed geometry ---------------------------------------------------
        if (count($r->seedPlacements) !== $sCount) {
            $errors[] = "种子安置记录数 " . count($r->seedPlacements) . " != 种子数 {$sCount}";
        }
        $seenRanks = [];
        $seenSeedPlayers = [];
        foreach ($r->seedPlacements as $sp) {
            $rank = (int) $sp['rank'];
            $pid = (string) $sp['playerId'];
            $slot = (int) $sp['slot'];
            if (isset($seenRanks[$rank])) {
                $errors[] = "种子排名 #{$rank} 重复安置";
            }
            $seenRanks[$rank] = true;
            if (isset($seenSeedPlayers[$pid])) {
                $errors[] = "种子玩家 {$pid} 被安置两次";
            }
            $seenSeedPlayers[$pid] = true;
            $allowed = BracketTemplate::slotsForSeedRank($n, $rank);
            if (!in_array($slot, $allowed, true)) {
                $errors[] = "种子 #{$rank}({$pid}) 落在位置 {$slot}，超出其指定档区 [" . implode(',', $allowed) . ']';
            }
            if (($r->slotPlayer[$slot] ?? null) !== $pid) {
                $errors[] = "种子 #{$rank} 的安置记录与槽位内容不一致";
            }
        }

        // --- Byes: count, recipients = top B ranked, adjacency --------------
        $pCount = count($r->players);
        $expectedB = $n - $pCount;
        if ($byeCount !== $expectedB) {
            $errors[] = "轮空标记数 {$byeCount} != 应有轮空数 {$expectedB} (N={$n}, P={$pCount})";
        }
        $expectedRecipients = self::topRankedIds($r->players, max(0, $expectedB));
        if ($r->byePlan['recipientIds'] !== $expectedRecipients) {
            $errors[] = '轮空获得者集合/顺序与“排名最高的 B 人”不符';
        }
        foreach ($r->byePlan['recipientIds'] as $pid) {
            $slot = $used[$pid] ?? null;
            if ($slot === null) {
                continue;
            }
            $partner = BracketTemplate::partner($slot);
            if (($r->slotPlayer[$partner] ?? null) !== SolverState::BYE) {
                $errors[] = "轮空获得者 {$pid} 所在位置 {$slot} 的搭档位 {$partner} 不是轮空";
            }
        }
        for ($s = 1; $s <= $n; $s++) {
            if (($r->slotPlayer[$s] ?? null) !== SolverState::BYE) {
                continue;
            }
            $partner = BracketTemplate::partner($s);
            $occ = $r->slotPlayer[$partner] ?? null;
            if ($occ === null || $occ === SolverState::BYE || !in_array($occ, $r->byePlan['recipientIds'], true)) {
                $errors[] = "轮空位 {$s} 的搭档位置 {$partner} 不是轮空获得者";
            }
        }
        foreach ($r->byePlan['anchors'] as $a) {
            if (($r->slotPlayer[$a['slot']] ?? null) !== $a['playerId']) {
                $errors[] = "轮空锚点记录与槽位不符 (player {$a['playerId']} @ {$a['slot']})";
            }
            if (($r->slotPlayer[$a['byeSlot']] ?? null) !== SolverState::BYE) {
                $errors[] = "轮空锚点 {$a['slot']} 的轮空位 {$a['byeSlot']} 不是 BYE";
            }
            if (BracketTemplate::partner((int) $a['slot']) !== (int) $a['byeSlot']) {
                $errors[] = "轮空锚点 {$a['slot']} 与轮空位 {$a['byeSlot']} 不是首轮搭档";
            }
        }

        // --- Separate qualifier / lucky-loser pools --------------------------
        self::checkPool($r, $r->qualifierDraw, Player::QUALIFIER, '资格赛晋级者', $errors);
        self::checkPool($r, $r->luckyLoserDraw, Player::LUCKY_LOSER, '幸运落败者', $errors);

        return $errors;
    }

    /**
     * @param Player[] $players
     * @return string[]
     */
    private static function topRankedIds(array $players, int $b): array
    {
        $sorted = $players;
        usort($sorted, [Player::class, 'compareRanking']);
        return array_map(static fn (Player $p): string => $p->id, array_slice($sorted, 0, $b));
    }

    /** @param string[] $errors */
    private static function checkPool(DrawResult $r, array $draw, string $type, string $label, array &$errors): void
    {
        $poolSlots = $draw['poolSlots'] ?? [];
        $assign = $draw['assignments'] ?? [];
        $recipientSet = array_flip($r->byePlan['recipientIds']);

        $expectedIds = [];
        foreach ($r->players as $p) {
            if ($p->entryType === $type && !isset($recipientSet[$p->id])) {
                $expectedIds[] = $p->id;
            }
        }
        $assignedIds = array_values(array_map('strval', $assign));
        $expectedSorted = $expectedIds;
        $assignedSorted = $assignedIds;
        sort($expectedSorted);
        sort($assignedSorted);
        if ($expectedSorted !== $assignedSorted) {
            $errors[] = "{$label} 单独抽签名单与实际该类选手（扣除轮空获得者）不一致";
        }
        foreach ($assign as $slot => $pid) {
            $slot = (int) $slot;
            $pid = (string) $pid;
            if (!in_array($slot, $poolSlots, true)) {
                $errors[] = "{$label} 选手 {$pid} 被分到位置 {$slot}，不在其预留池内";
            }
            if (($r->slotPlayer[$slot] ?? null) !== $pid) {
                $errors[] = "{$label} 抽签记录与槽位 {$slot} 内容不符";
            }
            $p = $r->playersById[$pid] ?? null;
            if ($p === null || $p->entryType !== $type) {
                $errors[] = "位置 {$slot} 的 {$label} 玩家 {$pid} 类型不符";
            }
        }
        foreach ($poolSlots as $s) {
            if (!array_key_exists($s, $assign)) {
                $errors[] = "{$label} 预留池位置 {$s} 没有分配选手";
            }
        }
    }
}
