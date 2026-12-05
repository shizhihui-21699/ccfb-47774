<?php

declare(strict_types=1);

namespace TennisDraw\Draw;

use TennisDraw\Bracket\BracketGeometry;
use TennisDraw\Bracket\SeedTier;
use TennisDraw\Model\DrawConfig;
use TennisDraw\Model\EntryRole;
use TennisDraw\Model\Player;
use TennisDraw\Random\Rng;

/**
 * 抽签阶段落位器：一次性管线 {@see DrawService} 与仪式会话 {@see StagedDrawSession}
 * 共用同一套阶段规则，保证两种入口行为一致。
 *
 * 阶段类型：
 * - fixed-seeds：1/2 号种子固定两端（同时产生其轮空标记）；
 * - seed-tier：3-4 / 5-8 / … 档在指定区段内随机（CSP + 轮空配对约束）；
 * - bye-field：排名前 B 中的非种子选手落进轮空对的选手侧；
 * - role-batch：direct / qualifier / lucky_loser 各自独立批次分抽。
 */
final class StagePlacer
{
    /**
     * 轮空配对约束闭包（传给 BatchAssigner 的 extraLegal）。
     *
     * @param array<string,true> $byeIds
     */
    public static function pairRule(array $byeIds, BracketGeometry $geo): callable
    {
        return static function (Player $p, int $slot, array $tent, AssignmentState $st) use ($geo, $byeIds): bool {
            // 当前选手是轮空获得者：其首轮搭档槽必须能留空
            if (isset($byeIds[$p->id])) {
                $partner = $geo->pairPartner($slot);
                if ($st->playerAt($partner) !== null
                    || isset($st->byeMarker[$partner])
                    || isset($tent[$partner])) {
                    return false;
                }
            }
            // 任何候选槽都不能占用“已落位/已试探的轮空获得者”的搭档槽
            $partner = $geo->pairPartner($slot);
            $occupant = $tent[$partner] ?? $st->playerAt($partner);
            if ($occupant !== null && isset($byeIds[$occupant])) {
                return false;
            }
            return true;
        };
    }

    /** 1/2 号种子固定落位（两个固定档合并为一个仪式阶段）。 */
    public static function placeFixedSeeds(
        array $fixedTiers,
        array $seedByRank,
        AssignmentState $state,
        array $byeIds,
        BracketGeometry $geo,
        string $streamSeed = 'fixed',
    ): StageResult {
        $assignments = [];
        $seedRanks = [];
        $players = [];
        foreach ($fixedTiers as $tier) {
            for ($r = $tier->rankStart; $r <= $tier->rankEnd; $r++) {
                $p = $seedByRank[$r];
                $slot = $tier->slots[0];
                $assignments[$p->id] = $slot;
                $seedRanks[$p->id] = $r;
                $players[] = $p;
            }
        }
        $byeMarkers = self::byeMarkersFor($assignments, $byeIds, $geo, $state);
        $trace = self::trace('seed-fixed', '1/2号种子·签表两端固定', 'fixed', $streamSeed, $players, $assignments, 0);
        return new StageResult($assignments, 'seed-fixed', 'seed-fixed', $seedRanks, $byeMarkers, $trace, 0);
    }

    /** 单个随机种子档位。 */
    public static function placeSeedTier(
        SeedTier $tier,
        array $seedByRank,
        AssignmentState $state,
        array $byeIds,
        BracketGeometry $geo,
        Rng $stream,
        DrawConfig $config,
    ): StageResult {
        $tierPlayers = [];
        $seedRanks = [];
        for ($r = $tier->rankStart; $r <= $tier->rankEnd; $r++) {
            $p = $seedByRank[$r];
            $tierPlayers[] = $p;
            $seedRanks[$p->id] = $r;
        }
        $phaseId = 'seed-tier-' . $tier->id;
        $pool = array_values(array_filter($tier->slots, static fn (int $s) => $state->isSlotFree($s)));
        $batch = BatchAssigner::assign(
            $tierPlayers, $pool, $state, 0, $stream, $config->searchNodeLimit,
            self::pairRule($byeIds, $geo)
        );
        $byeMarkers = self::byeMarkersFor($batch->assignments, $byeIds, $geo, $state);
        $trace = self::trace(
            $phaseId, $tier->label(), 'random-tier', $stream->seedHex(),
            $tierPlayers, $batch->assignments, $batch->nodes
        );
        return new StageResult($batch->assignments, $phaseId, $phaseId, $seedRanks, $byeMarkers, $trace, $batch->nodes);
    }

    /** 非种子轮空获得者批次（排名 K+1..B）。 */
    public static function placeByeField(
        array $ranked,
        int $seedCount,
        int $byeCount,
        AssignmentState $state,
        array $byeIds,
        BracketGeometry $geo,
        Rng $stream,
        DrawConfig $config,
        int $depth,
    ): StageResult {
        $players = [];
        for ($r = $seedCount + 1; $r <= $byeCount; $r++) {
            $players[] = $ranked[$r - 1];
        }
        $pool = self::freeSlots($state, $geo);
        $batch = BatchAssigner::assign(
            $players, $pool, $state, $depth, $stream, $config->searchNodeLimit,
            self::pairRule($byeIds, $geo)
        );
        $byeMarkers = self::byeMarkersFor($batch->assignments, $byeIds, $geo, $state);
        $trace = self::trace(
            'field-bye', '轮空名额落位（排名最高的非种子选手）', 'bye-field',
            $stream->seedHex(), $players, $batch->assignments, $batch->nodes
        );
        return new StageResult($batch->assignments, 'field-bye', 'field-bye-recipients', [], $byeMarkers, $trace, $batch->nodes);
    }

    /** 某个身份批次（direct / qualifier / lucky_loser）分抽。 */
    public static function placeRoleBatch(
        string $role,
        array $players,
        AssignmentState $state,
        BracketGeometry $geo,
        Rng $stream,
        DrawConfig $config,
        int $depth,
    ): StageResult {
        $batchPlayers = array_values(array_filter(
            $players,
            static fn (Player $p) => $p->role === $role && !isset($state->playerSlot[$p->id])
        ));
        if ($batchPlayers === []) {
            // 空批次：返回空结果（会话计划中不应出现）
            return new StageResult([], 'role:' . $role, 'role-' . $role);
        }
        $pool = self::freeSlots($state, $geo);
        $batch = BatchAssigner::assign(
            $batchPlayers, $pool, $state, $depth, $stream, $config->searchNodeLimit, null
        );
        $trace = self::trace(
            'role-' . $role, EntryRole::label($role) . '位置另抽', 'role-batch',
            $stream->seedHex(), $batchPlayers, $batch->assignments, $batch->nodes
        );
        return new StageResult($batch->assignments, 'role:' . $role, 'role-' . $role, [], [], $trace, $batch->nodes);
    }

    /** 把一个阶段结果提交到状态（分配 + 轮空标记）。 */
    public static function commit(AssignmentState $state, StageResult $result): void
    {
        $state->applyBatch($result->assignments, $result->classId, $result->phaseId, $result->seedRanks === [] ? null : $result->seedRanks);
        foreach ($result->byeMarkers as $byeSlot => $recipientId) {
            if (!isset($state->byeMarker[$byeSlot])) {
                $state->markBye($byeSlot, $recipientId);
            }
        }
    }

    /** @return int[] */
    public static function freeSlots(AssignmentState $state, BracketGeometry $geo): array
    {
        $pool = [];
        foreach ($geo->allSlots() as $s) {
            if ($state->isSlotFree($s)) {
                $pool[] = $s;
            }
        }
        return $pool;
    }

    /**
     * 计算本阶段分配中轮空获得者对应的轮空槽（搭档位）。
     *
     * @param array<string,int> $assignments
     * @param array<string,true> $byeIds
     * @return array<int,string>
     */
    private static function byeMarkersFor(array $assignments, array $byeIds, BracketGeometry $geo, AssignmentState $state): array
    {
        $markers = [];
        foreach ($assignments as $pid => $slot) {
            if (!isset($byeIds[$pid])) {
                continue;
            }
            $byeSlot = $geo->pairPartner($slot);
            if (isset($state->byeMarker[$byeSlot])) {
                continue;
            }
            // 正常情况下 CSP 配对约束已保证搭档为空；双保险
            if ($state->playerAt($byeSlot) !== null) {
                throw new InfeasibleDrawException(
                    "轮空配对冲突：选手 {$pid} 落在位置 " . ($slot + 1) . "，其搭档位置 " . ($byeSlot + 1) . ' 已被占用',
                    'BYE_PAIR_CONFLICT'
                );
            }
            $markers[$byeSlot] = $pid;
        }
        return $markers;
    }

    /**
     * @param Player[] $players
     * @param array<string,int> $assignments
     * @return array<string,mixed>
     */
    public static function trace(
        string $phaseId,
        string $title,
        string $kind,
        string $streamSeed,
        array $players,
        array $assignments,
        int $nodes,
    ): array {
        $rows = [];
        foreach ($players as $p) {
            $slot = $assignments[$p->id] ?? null;
            $rows[] = [
                'playerId' => $p->id,
                'name' => $p->name,
                'country' => $p->country,
                'ranking' => $p->ranking,
                'role' => $p->role,
                'slot' => $slot,
                'position' => $slot === null ? null : $slot + 1,
            ];
        }
        return [
            'phase' => $phaseId,
            'title' => $title,
            'kind' => $kind,
            'rngStreamSeed' => $streamSeed,
            'searchNodes' => $nodes,
            'draw' => $rows,
        ];
    }
}
