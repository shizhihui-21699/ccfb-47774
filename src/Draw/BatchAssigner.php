<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

use TennisDraw\Bracket\BracketGeometry;
use TennisDraw\Model\Player;
use TennisDraw\Random\Rng;

/**
 * 单批次随机约束分配器（带回溯的 CSP 求解器）。
 *
 * 把一批选手分配到一个槽位池：
 * - 所有槽位至多一人（all-different）；
 * - 保护深度 D>0 时，每个深度 D 区段内同一国家至多 1 人（D=1 即首轮对不同国）；
 * - 可选 $extraLegal 表达轮空配对等额外约束；
 * - 变量选择用 MRV（合法槽最少的选手先分配），同分时随机；
 * - 合法值顺序用 RNG 均匀洗牌——因此在满足硬约束的前提下，每个可行分配路径都有正概率，
 *   回溯由完整搜索保证（不是“抽错了就从头再来”的偏置重试）。
 *
 * 搜索成功返回 playerId => slot；无解抛 {@see InfeasibleDrawException}，
 * 由上层执行保护深度阶梯重抽或会话回滚。
 */
final class BatchAssigner
{
    /**
     * @param Player[] $players 本批次选手
     * @param int[] $slotPool 本批次可选槽位（调用方保证相对前缀可用）
     * @param callable|null $extraLegal function(Player $p, int $slot, array $tentSlotPlayer, AssignmentState $state): bool
     * @return BatchAssignment
     */
    public static function assign(
        array $players,
        array $slotPool,
        AssignmentState $state,
        int $depth,
        Rng $rng,
        int $nodeLimit = 500_000,
        ?callable $extraLegal = null,
    ): BatchAssignment {
        $geo = $state->geo;
        $players = array_values($players);
        $pool = array_values(array_unique(array_map(static fn ($s) => (int) $s, $slotPool)));
        if ($players === []) {
            return new BatchAssignment([], 0, []);
        }
        if (count($pool) < count($players)) {
            throw new InfeasibleDrawException(
                "批次选手数 " . count($players) . " 超过可用槽位 " . count($pool),
                'BATCH_NO_SLOTS'
            );
        }

        $byId = [];
        foreach ($players as $p) {
            $byId[$p->id] = $p;
        }

        // 前缀（已落位阶段）在深度 D 区段上的国家计数
        $secCount = [];
        if ($depth > 0) {
            foreach ($state->slotPlayer as $slot => $pid) {
                $c = $state->countryOf($pid);
                if ($c === '') {
                    continue;
                }
                $key = self::countKey($geo, $depth, $slot, $c);
                $secCount[$key] = ($secCount[$key] ?? 0) + 1;
            }
        }

        /** @var array<int,string> 试探分配 slot => playerId */
        $tentSlot = [];
        /** @var array<string,int> 试探分配 playerId => slot */
        $tentPlayer = [];
        /** @var list<array{playerId:string,slot:int}> 成功路径的分配顺序 */
        $path = [];
        $nodes = 0;

        $legalSlots = static function (Player $p) use (
            $pool, $state, $geo, $depth, &$secCount, &$tentSlot, $extraLegal
        ): array {
            $legal = [];
            $country = $p->country;
            foreach ($pool as $s) {
                if (isset($tentSlot[$s])) {
                    continue;
                }
                if ($depth > 0 && $country !== '') {
                    $key = self::countKey($geo, $depth, $s, $country);
                    if (($secCount[$key] ?? 0) > 0) {
                        continue; // 该深度区段已有同国选手（cap=1）
                    }
                }
                if ($extraLegal !== null && !$extraLegal($p, $s, $tentSlot, $state)) {
                    continue;
                }
                $legal[] = $s;
            }
            return $legal;
        };

        $search = null;
        $search = function (array $remaining) use (
            &$search, &$nodes, $nodeLimit, $byId, $rng, $legalSlots,
            &$tentSlot, &$tentPlayer, &$secCount, &$path, $geo, $depth
        ): bool {
            $nodes++;
            if ($nodes > $nodeLimit) {
                throw new InfeasibleDrawException(
                    "批次回溯超过节点上限 {$nodeLimit}（可增大 searchNodeLimit 或降低保护深度）",
                    'SEARCH_BUDGET'
                );
            }
            if ($remaining === []) {
                return true;
            }

            // MRV：选合法槽最少的选手；并列随机
            $bestPid = null;
            $bestLegal = null;
            foreach ($remaining as $pid) {
                $legal = $legalSlots($byId[$pid]);
                if ($legal === []) {
                    return false; // 该选手当前无合法值，回溯
                }
                if ($bestLegal === null
                    || count($legal) < count($bestLegal)
                    || (count($legal) === count($bestLegal) && $rng->nextInt(2) === 0)) {
                    $bestPid = $pid;
                    $bestLegal = $legal;
                }
            }

            // 合法值均匀随机顺序（完整搜索：所有合法值都会被尝试）
            $values = $rng->shuffle($bestLegal);
            $nextRemaining = array_values(array_filter($remaining, static fn ($id) => $id !== $bestPid));
            $bestPlayer = $byId[$bestPid];

            foreach ($values as $s) {
                // 放置
                $tentSlot[$s] = $bestPid;
                $tentPlayer[$bestPid] = $s;
                if ($depth > 0 && $bestPlayer->country !== '') {
                    $key = self::countKey($geo, $depth, $s, $bestPlayer->country);
                    $secCount[$key] = ($secCount[$key] ?? 0) + 1;
                }
                $path[] = ['playerId' => $bestPid, 'slot' => $s];

                if ($search($nextRemaining)) {
                    return true;
                }

                // 撤销
                array_pop($path);
                unset($tentSlot[$s], $tentPlayer[$bestPid]);
                if ($depth > 0 && $bestPlayer->country !== '') {
                    $key = self::countKey($geo, $depth, $s, $bestPlayer->country);
                    $secCount[$key]--;
                    if ($secCount[$key] <= 0) {
                        unset($secCount[$key]);
                    }
                }
            }
            return false;
        };

        $ok = $search(array_keys($byId));
        if (!$ok) {
            throw new InfeasibleDrawException(
                "批次「" . implode(',', array_map(static fn (Player $p) => $p->name, $players))
                . "」在保护深度 D={$depth} 下无解（受同国分离/轮空配对约束）",
                'BATCH_INFEASIBLE'
            );
        }

        return new BatchAssignment($tentPlayer, $nodes, $path);
    }

    private static function countKey(BracketGeometry $geo, int $depth, int $slot, string $country): string
    {
        return $depth . ':' . $geo->sectionAtDepth($slot, $depth) . ':' . $country;
    }
}
